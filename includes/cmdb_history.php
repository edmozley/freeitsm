<?php
/**
 * A change history for each CMDB configuration item (GH #508).
 *
 * A CI showed what it looked like now, not how it got there: "what changed on this
 * server last week, and who changed it?" had no answer. Every write to a CI now
 * leaves a row in cmdb_object_history - who (a person, an API key, discovery, the
 * assistant, a workflow), when, which field, the old and the new value, and where
 * the change came from - written by CmdbService (and by Hyper-V discovery's own
 * rename and relationship removal) in the same transaction as the change.
 *
 *   created / deleted          one row each (a delete names the class and how many
 *                              descendants went with it; the rows SURVIVE the delete)
 *   name / parent / planned    the CI's own fields
 *   property                   field_key = the property key; a reference value is
 *                              stored as its id with value_ref_kind, and READ as the
 *                              target's current name, or "(removed)"
 *   relationship               stored ONCE, on the "from" CI with ref_object_id = the
 *                              "to" CI, and shown on BOTH - each end reads it with its
 *                              own verb (verb / inverse_verb)
 *
 * Before Database Verification (no table) nothing is written and nothing fails.
 *
 * @wiki CMDB-History-Developer-Guide
 */
require_once __DIR__ . '/services/task_history.php';   // TaskHistory::actor(): who, from an ActorContext

/** Has Database Verification made cmdb_object_history yet? Cached per connection. */
function cmdbHistoryReady(PDO $conn): bool
{
    static $ready = [];
    $k = spl_object_id($conn);
    if (!isset($ready[$k])) {
        try { $conn->query("SELECT 1 FROM cmdb_object_history LIMIT 0"); $ready[$k] = true; }
        catch (Throwable $e) { $ready[$k] = false; }
    }
    return $ready[$k];
}

/**
 * Where a change came from, in four words a person reads: app, api, discovery,
 * assistant (or workflow). From the ActorContext the service was given.
 */
function cmdbHistorySource(?ActorContext $ctx): string
{
    // A caller acting for something else (the CMDB assistant) says so for its own writes.
    if (!empty($GLOBALS['cmdb_history_source'])) return (string)$GLOBALS['cmdb_history_source'];
    if ($ctx === null) return 'system';
    if ($ctx->source === 'api') return 'api';
    if ($ctx->source === 'workflow') return 'workflow';
    if ($ctx->actorId > 0) return 'app';
    // ActorContext::system('Hyper-V' / 'CMDB assistant' / ...): no person.
    return str_contains(strtolower((string)$ctx->actorName), 'assistant') ? 'assistant' : 'discovery';
}

/**
 * Write history rows for one CI. Each row: kind, key?, old?, new?, ref_object_id?,
 * value_ref_kind?. Values are stored as strings (booleans '1'/'0').
 *
 * @param array<int,array<string,mixed>> $rows
 */
function cmdbHistoryWrite(PDO $conn, int $objectId, ?ActorContext $ctx, array $rows): void
{
    if (!$rows || !cmdbHistoryReady($conn)) return;
    [$analystId, $kind, $name] = TaskHistory::actor($ctx);
    $source = cmdbHistorySource($ctx);
    $st = $conn->prepare(
        "INSERT INTO cmdb_object_history (object_id, field_kind, field_key, old_value, new_value, value_ref_kind, ref_object_id,
                                          analyst_id, actor_kind, actor_name, source, created_datetime)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())");
    $str = function ($v): ?string {
        if ($v === null) return null;
        if (is_bool($v)) return $v ? '1' : '0';
        if (is_array($v)) return json_encode($v, JSON_UNESCAPED_UNICODE);
        return mb_substr((string)$v, 0, 4000);
    };
    foreach ($rows as $r) {
        $st->execute([$objectId, (string)$r['kind'], $r['key'] ?? null, $str($r['old'] ?? null), $str($r['new'] ?? null),
                      $r['ref_kind'] ?? null, isset($r['ref_object_id']) ? (int)$r['ref_object_id'] : null,
                      $analystId ?: null, $kind, $name !== null ? mb_substr((string)$name, 0, 255) : null, $source]);
    }
}

/**
 * The difference between two property maps ([key => value], as TypedFields reads
 * them) for the keys that were written, as history rows. Equal values make no row.
 *
 * @param array $defs  [key => ['type' => ..., 'ref_kind' => ...]] for the class
 */
function cmdbHistoryPropertyRows(array $before, array $after, array $keys, array $defs): array
{
    $rows = [];
    $norm = fn($v) => $v === null ? null : (is_bool($v) ? ($v ? '1' : '0') : (string)$v);
    foreach (array_unique($keys) as $key) {
        $old = $norm($before[$key] ?? null);
        $new = $norm($after[$key] ?? null);
        if ($old === $new) continue;
        $rows[] = ['kind' => 'property', 'key' => $key, 'old' => $old, 'new' => $new,
                   'ref_kind' => $defs[$key]['ref_kind'] ?? null];
    }
    return $rows;
}

/**
 * One CI's history, newest first - its own rows plus relationship rows stored on
 * the other end. Names are resolved NOW: a parent, a related CI or a CI-reference
 * property shows its current name, or null when it is gone (the screen says
 * "(removed)"). Property labels are the class's current labels.
 *
 * TRAP: the names of OTHER CIs are read only through $canSee - the caller's own
 * company check (analystCanAccessCmdbObject(), the API key's scope). CmdbService keeps
 * a CI's neighbours in its company, but this read must not lean on that: old data can
 * straddle companies, and one stray row would name another client's CI. A CI that
 * exists but may not be seen comes back with no name and *_hidden = true.
 *
 * @param callable(int):bool $canSee  may the reader see this CI?
 * @return array<int,array<string,mixed>>
 */
function cmdbHistoryFor(PDO $conn, int $objectId, callable $canSee, int $limit = 200): array
{
    if (!cmdbHistoryReady($conn)) return [];
    $st = $conn->prepare(
        "SELECT h.*, CASE WHEN h.object_id = ? THEN 'from' ELSE 'to' END AS seen_from
           FROM cmdb_object_history h
          WHERE h.object_id = ? OR (h.field_kind = 'relationship' AND h.ref_object_id = ?)
          ORDER BY h.created_datetime DESC, h.id DESC
          LIMIT " . max(1, min(1000, $limit)));
    $st->execute([$objectId, $objectId, $objectId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];

    // Names of every CI the rows mention, in one query.
    $ciIds = [];
    foreach ($rows as $r) {
        if ($r['field_kind'] === 'relationship') { $ciIds[] = (int)$r['object_id']; $ciIds[] = (int)$r['ref_object_id']; }
        if ($r['field_kind'] === 'parent' || ($r['field_kind'] === 'property' && $r['value_ref_kind'] === 'cmdb_object')) {
            foreach (['old_value', 'new_value'] as $c) if (ctype_digit((string)$r[$c])) $ciIds[] = (int)$r[$c];
        }
    }
    $names = [];
    $ciIds = array_values(array_unique(array_filter($ciIds)));
    if ($ciIds) {
        $q = $conn->prepare("SELECT id, name FROM cmdb_objects WHERE id IN (" . implode(',', array_fill(0, count($ciIds), '?')) . ")");
        $q->execute($ciIds);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $n) $names[(int)$n['id']] = $canSee((int)$n['id']) ? $n['name'] : false;   // false = exists, not visible
    }
    // Relationship verbs and property labels.
    $verbs = [];
    foreach ($conn->query("SELECT id, verb, inverse_verb FROM cmdb_relationship_types")->fetchAll(PDO::FETCH_ASSOC) as $v) $verbs[(int)$v['id']] = $v;
    $labels = [];
    $lq = $conn->prepare("SELECT p.property_key, p.label FROM cmdb_class_properties p JOIN cmdb_objects o ON o.class_id = p.class_id WHERE o.id = ?");
    $lq->execute([$objectId]);
    foreach ($lq->fetchAll(PDO::FETCH_ASSOC) as $l) $labels[$l['property_key']] = $l['label'];

    $out = [];
    foreach ($rows as $r) {
        $e = ['id' => (int)$r['id'], 'kind' => $r['field_kind'], 'when' => $r['created_datetime'],
              'who' => $r['actor_name'], 'who_kind' => $r['actor_kind'], 'source' => $r['source'],
              'field' => $r['field_key'], 'label' => null, 'old' => $r['old_value'], 'new' => $r['new_value']];
        if ($r['field_kind'] === 'relationship') {
            $from = $r['seen_from'] === 'from';
            $other = $from ? (int)$r['ref_object_id'] : (int)$r['object_id'];
            $t = $verbs[(int)$r['field_key']] ?? null;
            $e['verb'] = $t ? ($from ? $t['verb'] : $t['inverse_verb']) : null;
            $e['other_id'] = $other;
            $e['other_name'] = ($names[$other] ?? null) ?: null;   // null = removed since, or not visible
            $e['other_hidden'] = ($names[$other] ?? null) === false;
            $e['action'] = $r['new_value'];              // 'added' | 'removed'
        } elseif ($r['field_kind'] === 'parent' || ($r['field_kind'] === 'property' && $r['value_ref_kind'] === 'cmdb_object')) {
            foreach (['old', 'new'] as $c) {
                $id = ctype_digit((string)$e[$c]) ? (int)$e[$c] : 0;
                $e[$c . '_name'] = $id ? (($names[$id] ?? null) ?: null) : null;
                $e[$c . '_hidden'] = $id && ($names[$id] ?? null) === false;
                $e[$c . '_id'] = $id ?: null;
            }
        }
        if ($r['field_kind'] === 'property') $e['label'] = $labels[$r['field_key']] ?? $r['field_key'];
        $out[] = $e;
    }
    return $out;
}
