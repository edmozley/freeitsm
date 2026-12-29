<?php
/**
 * Completion checks by change type (GH #652, from @Dr4inder).
 *
 * WHAT: for each change type, an administrator chooses Off, Warn or Required for a short list
 * of things a change should have before it is completed - both risk ratings, the risk
 * evaluation, the test plan, the rollback plan, the post-implementation review, and every
 * mandatory checklist step answered. Required refuses the move into the Done stage; Warn is
 * shown to the analyst and never blocks.
 *
 * WHERE: Changes -> Settings -> Types, per type (change_types.completion_checks, JSON
 * {item: 'warn'|'required'}; an item not listed is Off). NULL - every existing type - is all
 * Off, so nothing changes on upgrade until someone sets a rule.
 *
 * HOW IT IS ENFORCED: ChangesService::create() and ::update() call changeCompletionAssert()
 * for every move INTO the Done stage (Completed, Failed), after the row is written and inside
 * the save's transaction - so the change is judged as it will stand, and a refusal rolls the
 * save back. Every way in goes through those two: the editor, the table, REST, MCP, workflows.
 *
 * TRAP: a missing rating is never supplied by anything else. General Impact, the risk
 * evaluation text and "successful implementation" are different facts; a change with no
 * likelihood or no impact rating is Not assessed, whatever else it says (GH #652).
 *
 * @wiki Change-Completion-Checks
 */

require_once __DIR__ . '/field_labels.php';

/** The things a rule can be set for, in the order they are shown. */
const CHANGE_COMPLETION_ITEMS = ['risk_ratings', 'risk_evaluation', 'test_plan', 'rollback_plan', 'pir', 'checklist'];
const CHANGE_COMPLETION_LEVELS = ['off', 'warn', 'required'];

/** Whether Database Verification has added change_types.completion_checks. */
function changeCompletionReady(PDO $conn): bool
{
    static $ready = null;
    if ($ready === null) {
        try { $conn->query('SELECT completion_checks FROM change_types LIMIT 0'); $ready = true; }
        catch (PDOException $e) { $ready = false; }
    }
    return $ready;
}

/**
 * A type's rules, cleaned: only known items, only warn/required (off is simply absent).
 *
 * @param mixed $raw  the stored JSON, or an array from a form
 * @return array<string,string>  item => 'warn'|'required'
 */
function changeCompletionClean($raw): array
{
    $in = is_array($raw) ? $raw : (is_string($raw) && $raw !== '' ? (json_decode($raw, true) ?: []) : []);
    $out = [];
    foreach (CHANGE_COMPLETION_ITEMS as $item) {
        $lvl = is_string($in[$item] ?? null) ? $in[$item] : 'off';
        if ($lvl === 'warn' || $lvl === 'required') $out[$item] = $lvl;
    }
    return $out;
}

/** The rules for one change type. No type, or before Database Verification: none. */
function changeCompletionRules(PDO $conn, ?int $typeId): array
{
    if (!$typeId || !changeCompletionReady($conn)) return [];
    $st = $conn->prepare('SELECT completion_checks FROM change_types WHERE id = ?');
    $st->execute([$typeId]);
    return changeCompletionClean($st->fetchColumn() ?: null);
}

/** Every type's rules, for the editor (it checks as the analyst picks a status). */
function changeCompletionAllRules(PDO $conn): array
{
    if (!changeCompletionReady($conn)) return [];
    $out = [];
    foreach ($conn->query('SELECT id, completion_checks FROM change_types') as $r) {
        $rules = changeCompletionClean($r['completion_checks']);
        if ($rules) $out[(int)$r['id']] = $rules;
    }
    return $out;
}

/** The words for an item, using the install's own field labels where it has them. */
function changeCompletionLabel(PDO $conn, string $item): string
{
    switch ($item) {
        case 'risk_ratings':    return t('change-management.completion.item_risk_ratings');
        case 'risk_evaluation': return changeFieldLabel($conn, 'risk');
        case 'test_plan':       return changeFieldLabel($conn, 'testplan');
        case 'rollback_plan':   return changeFieldLabel($conn, 'rollback');
        case 'pir':             return changeFieldLabel($conn, 'pir');
        case 'checklist':       return t('change-management.completion.item_checklist');
    }
    return $item;
}

/** Stored rich text with nothing in it - an empty paragraph from the editor counts as empty. */
function changeCompletionBlank($html): bool
{
    $txt = html_entity_decode(strip_tags((string)$html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(str_replace("\xC2\xA0", ' ', $txt)) === '';
}

/**
 * What a change is missing, against its type's rules.
 *
 * @param array $row  the change as it stands (changes.*), with change_type_id
 * @return array{required: string[], warn: string[]}  the items missing at each level
 */
function changeCompletionMissing(PDO $conn, array $row): array
{
    $rules = changeCompletionRules($conn, isset($row['change_type_id']) ? (int)$row['change_type_id'] : null);
    $out = ['required' => [], 'warn' => []];
    foreach ($rules as $item => $level) {
        $missing = false;
        switch ($item) {
            // Both ratings, each on its own - see the TRAP in the header.
            case 'risk_ratings':    $missing = empty($row['risk_likelihood']) || empty($row['risk_impact_score']); break;
            case 'risk_evaluation': $missing = changeCompletionBlank($row['risk_evaluation'] ?? ''); break;
            case 'test_plan':       $missing = changeCompletionBlank($row['test_plan'] ?? ''); break;
            case 'rollback_plan':   $missing = changeCompletionBlank($row['rollback_plan'] ?? ''); break;
            case 'pir':
                // The review: its text, or its structured fields (lessons learned, follow-up).
                $missing = changeCompletionBlank($row['post_implementation_review'] ?? '')
                    && changeCompletionBlank($row['pir_lessons_learned'] ?? '') && changeCompletionBlank($row['pir_follow_up'] ?? '');
                break;
            case 'checklist':
                if (!empty($row['id']) && class_exists('ChecklistsService') && ChecklistsService::changeChecklistsReady($conn)) {
                    $missing = (bool)ChecklistsService::changeUnansweredSteps($conn, (int)$row['id']);
                }
                break;
        }
        if ($missing) $out[$level][] = $item;
    }
    return $out;
}

/**
 * Refuse a move into the Done stage while a Required item is missing. Call it after the row
 * is written, inside the save's transaction (see the header).
 *
 * @param int $changeId  the change, as it now stands in this transaction
 */
function changeCompletionAssert(PDO $conn, int $changeId): void
{
    if (!changeCompletionReady($conn)) return;
    $st = $conn->prepare('SELECT * FROM changes WHERE id = ?');
    $st->execute([$changeId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return;
    $missing = changeCompletionMissing($conn, $row)['required'];
    if (!$missing) return;
    $names = array_map(fn($i) => changeCompletionLabel($conn, $i), $missing);
    throw new ServiceError('validation', 'completion_checks',
        t('change-management.completion.refused', ['items' => implode(', ', $names)]));
}
