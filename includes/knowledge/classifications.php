<?php
/**
 * Knowledge: information classification (GH #640).
 *
 * A label for what an article IS - Public, Internal, Confidential, Restricted, or whatever an
 * install keeps in Knowledge -> Settings -> Classifications. It is independent of the audience
 * and the access list and decides nothing about who may read an article: it is for governance -
 * seeing, filtering and reporting what is sensitive.
 *
 * TRAP: never use a classification to decide visibility. Readers are decided by the audience and
 * the access list (knowledgeVisibilitySql()); a label that also gated reading would be a second,
 * hidden permission system that nobody could reason about.
 *
 * Off until Knowledge -> Settings -> Classifications -> "Use classifications" is ticked
 * (system_settings.knowledge_classification_on = '1'), so an install that never asked for it sees
 * nothing new. Before Database Verification there is no table and no column: kbClassReady() is
 * false and every caller behaves as if it were off.
 */

require_once __DIR__ . '/../service_context.php';   // ServiceError

/** The badge colours offered - names, mapped to theme tokens in knowledge.css (never typed colours). */
const KB_CLASS_COLOURS = ['grey', 'blue', 'green', 'amber', 'red', 'purple'];
const KB_CLASS_NAME_MAX = 60;

/** Has Database Verification made the table and the article column? */
function kbClassReady(PDO $conn): bool
{
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        $conn->query('SELECT id FROM knowledge_classifications LIMIT 0');
        $conn->query('SELECT classification_id FROM knowledge_articles LIMIT 0');
        return $ok = true;
    } catch (Throwable $e) {
        return $ok = false;
    }
}

/** Is classification switched on (and possible)? */
function kbClassOn(PDO $conn): bool
{
    if (!kbClassReady($conn)) return false;
    $s = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'knowledge_classification_on'");
    $s->execute();
    return (string)$s->fetchColumn() === '1';
}

/**
 * The classifications, in order, each with how many articles carry it.
 *
 * @return array<int, array{id:int, name:string, colour:string, sort_order:int, is_active:bool, article_count:int}>
 */
function kbClassList(PDO $conn, bool $activeOnly = false): array
{
    if (!kbClassReady($conn)) return [];
    $rows = $conn->query('SELECT c.id, c.name, c.colour, c.sort_order, c.is_active,
                                 (SELECT COUNT(*) FROM knowledge_articles a WHERE a.classification_id = c.id) AS article_count
                            FROM knowledge_classifications c ORDER BY c.sort_order, c.name')->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        if ($activeOnly && !(int)$r['is_active']) continue;
        $out[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'],
                  'colour' => in_array($r['colour'], KB_CLASS_COLOURS, true) ? $r['colour'] : 'grey',
                  'sort_order' => (int)$r['sort_order'], 'is_active' => (bool)$r['is_active'],
                  'article_count' => (int)$r['article_count']];
    }
    return $out;
}

/**
 * Add or change one. Returns its id.
 *
 * @param array $in  {id?, name, colour, is_active?}
 */
function kbClassSave(PDO $conn, array $in): int
{
    if (!kbClassReady($conn)) throw new ServiceError('conflict', 'not_ready', 'Run System -> Database Verification first.');
    $name = trim(preg_replace('/\s+/u', ' ', strip_tags((string)($in['name'] ?? ''))));
    if ($name === '') throw new ServiceError('validation', 'invalid_field', 'A classification needs a name.');
    if (mb_strlen($name) > KB_CLASS_NAME_MAX) throw new ServiceError('validation', 'invalid_field', 'The name is longer than ' . KB_CLASS_NAME_MAX . ' characters.');
    $colour = (string)($in['colour'] ?? 'grey');
    if (!in_array($colour, KB_CLASS_COLOURS, true)) throw new ServiceError('validation', 'invalid_field', 'Choose one of the colours offered.');
    $active = !array_key_exists('is_active', $in) || !empty($in['is_active']) ? 1 : 0;
    $id = (int)($in['id'] ?? 0);

    $dup = $conn->prepare('SELECT id FROM knowledge_classifications WHERE LOWER(name) = LOWER(?) AND id <> ?');
    $dup->execute([$name, $id]);
    if ($dup->fetchColumn()) throw new ServiceError('conflict', 'duplicate', 'There is already a classification called "' . $name . '".');

    if ($id > 0) {
        $chk = $conn->prepare('SELECT id FROM knowledge_classifications WHERE id = ?');
        $chk->execute([$id]);
        if (!$chk->fetchColumn()) throw new ServiceError('not_found', 'not_found', 'Classification not found.');
        $conn->prepare('UPDATE knowledge_classifications SET name = ?, colour = ?, is_active = ? WHERE id = ?')->execute([$name, $colour, $active, $id]);
        return $id;
    }
    $next = (int)$conn->query('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM knowledge_classifications')->fetchColumn();
    $conn->prepare('INSERT INTO knowledge_classifications (name, colour, sort_order, is_active, created_datetime) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())')
         ->execute([$name, $colour, $next, $active]);
    return (int)$conn->lastInsertId();
}

/**
 * Delete one nobody uses. One that articles carry is refused - switch it off instead, so those
 * articles keep their label and nothing is silently declassified.
 */
function kbClassDelete(PDO $conn, int $id): void
{
    if (!kbClassReady($conn)) throw new ServiceError('conflict', 'not_ready', 'Run System -> Database Verification first.');
    $n = $conn->prepare('SELECT COUNT(*) FROM knowledge_articles WHERE classification_id = ?');
    $n->execute([$id]);
    $used = (int)$n->fetchColumn();
    if ($used > 0) throw new ServiceError('conflict', 'in_use', $used . ' article(s) carry this classification. Switch it off instead, or reclassify them first.');
    $conn->prepare('DELETE FROM knowledge_classifications WHERE id = ?')->execute([$id]);
}

/** Put them in this order (ids). Unknown ids are ignored; ones left out keep their place after. */
function kbClassOrder(PDO $conn, array $ids): void
{
    if (!kbClassReady($conn)) return;
    $u = $conn->prepare('UPDATE knowledge_classifications SET sort_order = ? WHERE id = ?');
    foreach (array_values(array_unique(array_map('intval', $ids))) as $i => $id) $u->execute([($i + 1) * 10, $id]);
}

/**
 * The value to store on an article: null for none, else a classification that exists and is
 * switched on - or the one the article already has (so switching one off never breaks a save).
 *
 * @param mixed $value  the id sent ('' / null = none)
 */
function kbClassResolve(PDO $conn, $value, ?int $current): ?int
{
    if ($value === '' || $value === null || (int)$value === 0) return null;
    $id = (int)$value;
    if ($current !== null && $id === $current) return $id;
    $s = $conn->prepare('SELECT id FROM knowledge_classifications WHERE id = ? AND is_active = 1');
    $s->execute([$id]);
    if (!$s->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'Unknown or switched-off classification.');
    return $id;
}
