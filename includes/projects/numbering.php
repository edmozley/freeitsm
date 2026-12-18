<?php
/**
 * Projects - numbering (6.4.0): project codes in an organisation's own format.
 *
 * Off by default: every project is PRJ-0042, as it always was. Switched on in
 * Projects -> Settings -> Numbering, a project gets a number such as
 * ORG-AP-IT-2027-0001, built from:
 *
 *   - FIXED TEXT the administrator types (the organisation, "ORG");
 *   - LISTS the administrator defines - Department (IT, HR, OPS), Plan
 *     (AP, SP) - each project choosing one value from each list;
 *   - THE YEAR (the day the number is issued, or the project's start date);
 *   - THE COUNTER, padded to a number of digits.
 *
 * The parts are joined by one separator. The format is stored as JSON parts
 * (project_number_format), never as a typed template - see "No typed config".
 *
 * THE RULES, and why (agreed 30 Nov 2026 - wiki Project-Numbering-Nesting-Accounts-Design):
 *
 *  - ISSUED ONCE, NEVER CHANGED. A number is written when every value the format
 *    needs is there, and never rewritten - not when a list value, the format or
 *    the project's dates change later. People quote these numbers on paper.
 *  - UNTIL THEN, PRJ-0042. A project waiting for its values shows its PRJ- code,
 *    and the PRJ- code keeps working everywhere a project is looked up, for ever.
 *  - ONE COUNTER PER SCOPE AND YEAR. The counter counts within the lists ticked as
 *    its scope (default: every list in the format), so IT-2027-0001 and
 *    HR-2027-0001 can both exist. A yearly reset is part of the counter's KEY,
 *    not a stored date: next year is simply another counter, so nothing has to
 *    run at midnight on 31 December (the ticket numbering design, GH #71).
 *
 * TRAP: the counter is claimed with ONE statement (INSERT ... ON DUPLICATE KEY
 *   UPDATE next_value = LAST_INSERT_ID(next_value + 1)), which takes the row lock
 *   and moves the counter in the same breath. A SELECT then an UPDATE would let
 *   two projects saved in the same second take the same number. rowCount() === 1
 *   means the row was just created - the first number, which lastInsertId()
 *   cannot give (the table has no AUTO_INCREMENT).
 * TRAP: a yearly reset needs the year IN the number, or IT-0001 would be issued
 *   again next January. projectNumberingValidate() refuses that combination, and
 *   the unique index on projects.number is the last line of defence: a clash
 *   winds the counter on and tries again.
 *
 * @wiki Project-Numbering-Developer-Guide
 */

require_once __DIR__ . '/../tenancy.php';   // allAccessibleTenantsFilter()
require_once __DIR__ . '/read.php';         // projectCodeRemember(), projectPrjCode()
require_once __DIR__ . '/../numbering_engine.php';   // NumberingEngine - shared with Purchase orders (6.10.0)

if (!defined('PROJECT_NUMBERING_LOADED')) {
    define('PROJECT_NUMBERING_LOADED', true);

    /** The separators offered between parts - a dropdown, never typed. */
    define('PROJECT_NUMBER_SEPARATORS', NumberingEngine::SEPARATORS);

    /**
     * Projects' profile for the shared numbering engine (6.10.0, extracted for Purchase
     * orders): its own tables and settings, unchanged since 6.4.0. Everything below
     * delegates to NumberingEngine with it - see includes/numbering_engine.php.
     */
    function projectNumberingProfile(): array
    {
        return [
            'settings'   => ['enabled' => 'project_number_enabled', 'format' => 'project_number_format',
                             'separator' => 'project_number_separator', 'scope' => 'project_number_scope',
                             'reset' => 'project_number_reset', 'year' => 'project_number_year'],
            'defaults'   => projectNumberingDefaults(),
            'lists'      => 'project_number_lists',
            'values'     => 'project_number_list_values',
            'chosen'     => 'project_number_values',
            'record_col' => 'project_id',
            'counters'   => 'project_number_counters',
            'records'    => 'projects',
            'number_col' => 'number',
            'issued_col' => 'number_issued_datetime',
            'date_col'   => 'start_date',
            'extra'      => [],
            'noun'       => 'project',
        ];
    }

    /** The setting keys and their defaults. Written only by api/projects/numbering.php. */
    function projectNumberingDefaults(): array
    {
        return [
            'project_number_enabled'   => '0',
            'project_number_format'    => '',        // JSON parts; '' = not designed yet
            'project_number_separator' => '-',
            'project_number_scope'     => 'all',     // 'all' or a JSON array of list ids
            'project_number_reset'     => 'yearly',  // yearly | never
            'project_number_year'      => 'issued',  // issued | start
        ];
    }

    /** True once Database Verification has added the numbering tables and projects.number. */
    function projectNumberingReady(PDO $conn): bool
    {
        return NumberingEngine::ready($conn, projectNumberingProfile());
    }

    /**
     * The numbering settings, decoded: enabled (bool), parts (array), separator,
     * scope ('all' or int[]), reset, year. Cached per request; $fresh after a save.
     */
    function projectNumberingConfig(PDO $conn, bool $fresh = false): array
    {
        return NumberingEngine::config($conn, projectNumberingProfile(), $fresh);
    }

    /** The list ids the format uses, in format order. */
    function projectNumberFormatLists(array $parts): array
    {
        return NumberingEngine::formatLists($parts);
    }

    /** The list ids the counter counts within: the scope setting, kept to lists the format uses. */
    function projectNumberScopeLists(array $cfg): array
    {
        return NumberingEngine::scopeLists($cfg);
    }

    /**
     * Checks a format before it is saved. Returns the cleaned parts; throws
     * InvalidArgumentException with words for the person.
     *
     * @param mixed $parts  untrusted: [{t:'text',v}, {t:'list',id}, {t:'year'}, {t:'seq',digits}]
     * @param string $reset  yearly | never - a yearly reset needs the year in the number
     */
    function projectNumberingValidate(PDO $conn, $parts, string $reset): array
    {
        return NumberingEngine::validate($conn, projectNumberingProfile(), $parts, $reset);
    }

    /**
     * Every list with its values, in order - for the settings screen and the project form.
     *
     * @param bool $activeOnly  leave out switched-off values (the project form), keep them (settings)
     */
    function projectNumberLists(PDO $conn, bool $activeOnly = false): array
    {
        return NumberingEngine::lists($conn, projectNumberingProfile(), $activeOnly);
    }

    /** A project's chosen value per list: [list_id => value_id]. */
    function projectNumberValuesFor(PDO $conn, int $projectId): array
    {
        return NumberingEngine::valuesFor($conn, projectNumberingProfile(), $projectId);
    }

    /**
     * Sets a project's list values (the dropdowns on its form). Once the project HAS a
     * number its values are fixed - they are part of a number people have quoted.
     *
     * @param array $values  [list_id => value_id|null], untrusted
     * @return bool  true when something changed
     */
    function projectNumberSetValues(PDO $conn, int $projectId, array $values): bool
    {
        return NumberingEngine::setValues($conn, projectNumberingProfile(), $projectId, $values);
    }

    /**
     * Issues the project's number if numbering is on, it has none yet, and every value
     * the format needs is there. Returns the number issued, or null.
     *
     * Safe to call after any save - it does nothing when there is nothing to do.
     */
    function projectNumberIssueIfReady(PDO $conn, int $projectId): ?string
    {
        return NumberingEngine::issueIfReady($conn, projectNumberingProfile(), $projectId,
            function (int $id, string $number) { projectCodeRemember($id, $number); });
    }

    /**
     * Which counter a project draws from: its values in the scope lists, and the
     * year when the counter restarts yearly. "y2027|1=5|2=9".
     *
     * @param array $vals  [list_id => value_id]
     */
    function projectNumberCounterKey(array $cfg, array $vals, int $year): string
    {
        return NumberingEngine::counterKey($cfg, $vals, $year);
    }

    /** Takes the next value of a counter - see the TRAP in includes/numbering_engine.php. */
    function projectNumberClaim(PDO $conn, string $key): int
    {
        return NumberingEngine::claim($conn, projectNumberingProfile(), $key);
    }

    /**
     * The number from its parts. The counter's digits are a floor, never a cut: an
     * install that outgrows 9999 just gets 10000.
     *
     * @param array $codes  [value_id => code]
     */
    function projectNumberBuild(array $cfg, array $vals, array $codes, int $year, int $n): string
    {
        return NumberingEngine::build($cfg, $vals, $codes, $year, $n);
    }

    /** An example of the format, for the settings screen: the first value of each list, this year, 1. */
    function projectNumberExample(PDO $conn, array $cfg): string
    {
        return NumberingEngine::example($conn, projectNumberingProfile(), $cfg);
    }

    /**
     * The projects that have no number yet, sorted into those that can be numbered now
     * and those still waiting for a value - for "Number existing projects" (Ed, 9 Dec 2026).
     *
     * Counts cover every project. The NAMES of the waiting ones are only those $analystId
     * may see (their companies, members-only rules): the settings page must not become a
     * way to read another company's project names.
     *
     * @param ?int $analystId  whose view the list of waiting names follows; null = no names
     * @return array  unnumbered, eligible (ids, oldest first), waiting (count), waiting_list
     *                [{id, name, code, missing: [list names / 'start_date']}], waiting_hidden
     */
    function projectNumberingBacklog(PDO $conn, ?int $analystId = null, int $limit = 50): array
    {
        $out = ['unnumbered' => 0, 'eligible' => [], 'waiting' => 0, 'waiting_list' => [], 'waiting_hidden' => 0];
        if (!projectNumberingReady($conn)) return $out;
        $cfg = projectNumberingConfig($conn);
        if (!$cfg['parts']) return $out;
        $rows = $conn->query("SELECT id, name, start_date, tenant_id FROM projects WHERE number IS NULL ORDER BY created_datetime, id")->fetchAll(PDO::FETCH_ASSOC);
        $out['unnumbered'] = count($rows);
        if (!$rows) return $out;
        $vals = [];
        foreach ($conn->query("SELECT v.project_id, v.list_id FROM project_number_values v JOIN projects p ON p.id = v.project_id WHERE p.number IS NULL")->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $vals[(int)$v['project_id']][(int)$v['list_id']] = true;
        }
        $names = [];
        foreach (projectNumberLists($conn) as $l) $names[$l['id']] = $l['name'];
        $needStart = $cfg['year'] === 'start'
            && ((bool)array_filter($cfg['parts'], fn($x) => ($x['t'] ?? '') === 'year') || $cfg['reset'] === 'yearly');
        $visible = null;
        if ($analystId !== null) {
            require_once __DIR__ . '/visibility.php';
            [$tSql, $tArgs] = allAccessibleTenantsFilter($conn, $analystId, 'p.tenant_id');
            [$vSql, $vArgs] = projectVisibleSql($conn, $analystId, 'p');
            $st = $conn->prepare("SELECT p.id FROM projects p WHERE p.number IS NULL" . $tSql . $vSql);
            $st->execute(array_merge($tArgs, $vArgs));
            $visible = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
        }
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $missing = [];
            foreach (projectNumberFormatLists($cfg['parts']) as $lid) if (empty($vals[$id][$lid])) $missing[] = $names[$lid] ?? ('#' . $lid);
            if ($needStart && empty($r['start_date'])) $missing[] = 'start_date';
            if (!$missing) { $out['eligible'][] = $id; continue; }
            $out['waiting']++;
            if ($visible !== null && isset($visible[$id]) && count($out['waiting_list']) < $limit) {
                $out['waiting_list'][] = ['id' => $id, 'name' => $r['name'], 'code' => projectPrjCode($id), 'missing' => $missing];
            } else {
                $out['waiting_hidden']++;
            }
        }
        return $out;
    }

    /**
     * "Number existing projects" (Ed, 9 Dec 2026): gives a number, once, to every project
     * that has none yet and has every value the format needs - oldest first (created, then
     * id), each through the same locked counter claim as a new project. Projects still
     * waiting for a value are skipped and counted. A project that has a number is never
     * touched, so pressing it again numbers only the newly eligible ones.
     *
     * @return array  numbered: [id => number], waiting: count still waiting
     */
    function projectNumberExisting(PDO $conn): array
    {
        $cfg = projectNumberingConfig($conn);
        if (!$cfg['enabled']) throw new ServiceError('validation', 'invalid_field', 'Switch numbering on and save it first.');
        $backlog = projectNumberingBacklog($conn);
        $done = [];
        foreach ($backlog['eligible'] as $id) {
            $n = projectNumberIssueIfReady($conn, $id);   // null if another save numbered it meanwhile
            if ($n !== null) $done[$id] = $n;
        }
        return ['numbered' => $done, 'waiting' => $backlog['waiting']];
    }

    /**
     * Finds a project id from what a person typed: its id, its PRJ- code (always), or
     * its issued number (case-insensitive). Null when nothing matches. No scope check:
     * the caller still asks whether this person may see it.
     */
    function projectIdFromRef(PDO $conn, string $ref): ?int
    {
        $ref = trim($ref);
        if ($ref === '') return null;
        if (preg_match('/^(?:PRJ-?)?0*(\d+)$/i', $ref, $m)) return (int)$m[1];
        if (!projectNumberingReady($conn)) return null;
        $st = $conn->prepare("SELECT id FROM projects WHERE number = ?");
        $st->execute([$ref]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int)$id;
    }
}
