<?php
/**
 * Delete records made by mistake - with a bin to put them back (GH #530).
 *
 * System -> Maintenance -> Delete records, administrators only. Agreed design:
 * wiki Delete-Records-Design (Ed, 5 Dec 2026) - one tool with its own bin, NOT a
 * soft-delete flag on every table (weeks of work, and one missed filter shows
 * deleted data), and NOT a delete with no way back.
 *
 * HOW IT WORKS
 *   recordDeletePlan()     every row anywhere that names the record, and what a
 *                          delete does to it: 'delete' (the record's own rows and
 *                          link rows) or 'null' (a record that outlives it lets go)
 *   recordDeletePreview()  the plan as counts, plus Retire where the type has it
 *                          and the reasons a delete is refused - changes nothing
 *   recordDeleteExecute()  in one transaction: SNAPSHOT every row the plan touches
 *                          (whole rows), apply the plan, delete the record, and keep
 *                          the snapshot in record_bin
 *   recordBinRestore()     in one transaction: the record, its deleted rows and its
 *                          cleared references back as they were - or refused, with
 *                          the reason, when something now clashes
 *   recordBinPurge()       snapshots older than record_bin_days go for good
 *
 * WHERE THE PLAN COMES FROM - never a second list kept by hand:
 *   asset   AssetMergeService::REFERENCES (+ its POLYMORPHIC ones) - the list a
 *           merge moves, guarded by tests/asset-merge.php against a missed column
 *   person  userReferences() (every FK to users, every *user_id column), the
 *           lists userDeletePerson() works from, and tickets.user_id
 * What a delete does to each column is the rule database/freeitsm.sql declares for
 * it (ON DELETE CASCADE -> delete, SET NULL -> null); with none declared, a column
 * that may be empty is cleared and one that may not is deleted. The explicit lists
 * win over that rule (USER_DELETE_CASCADE, USER_DELETE_SET_NULL, USER_DELETE_LOGS).
 *
 * TRAP: a verified install has no foreign keys, so nothing here can lean on the
 * database to cascade. Every touched row is in the plan, or it is left pointing at
 * a record that no longer exists.
 *
 * @wiki Delete-Records-Developer-Guide
 */
require_once __DIR__ . '/service_context.php';
require_once __DIR__ . '/tenancy.php';

const RECORD_DELETE_TYPES = ['asset', 'person', 'company'];

/**
 * Companies (Ed, 5 Dec 2026): deleted ONLY WHEN EMPTY. A company's own settings - every
 * table the schema says goes with it (ON DELETE CASCADE: its domains, senders, categories,
 * fields, access lists...) - go into the bin with it. Anything else that still names it
 * (tickets, people, assets, articles...) refuses the delete and is listed, to be moved
 * or deleted first.
 * TRAP: never "clear" a company reference the way a person's is cleared. For most
 * records an empty tenant_id MEANS the Default company, so clearing it would quietly
 * move the record into Default.
 * Logs that only remember the company as a fact about the past are left as they are.
 */
const RECORD_DELETE_COMPANY_LOGS = ['workflow_executions.tenant_id', 'record_bin.tenant_id'];
const RECORD_BIN_DAYS_CHOICES = [7, 30, 90, 365];
const RECORD_BIN_DAYS_DEFAULT = 30;

/**
 * Assignments that name a record in a column that may be empty (because the same row
 * can name something else instead), with no rule declared - the "empty means clear"
 * fallback would leave an asset held by nobody, a licence seat given to nobody. They go
 * with the record, as unassigning would.
 * TRAP: a new table like these (a row that IS the record's assignment, with a nullable
 * column) belongs here - check the "Kept, no longer naming it" rows of a preview.
 */
const RECORD_DELETE_ASSIGNMENTS = ['users_assets.user_id', 'software_licence_assignments.user_id', 'software_licence_assignments.asset_id'];

/** Has Database Verification made record_bin? */
function recordBinReady(PDO $conn): bool
{
    static $r = [];
    $k = spl_object_id($conn);
    if (!isset($r[$k])) {
        try { $conn->query("SELECT 1 FROM record_bin LIMIT 0"); $r[$k] = true; } catch (Throwable $e) { $r[$k] = false; }
    }
    return $r[$k];
}

/** How many days a deleted record stays in the bin (System -> Maintenance -> Delete records -> Bin). */
function recordBinDays(PDO $conn): int
{
    try {
        $v = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'record_bin_days'")->fetchColumn();
    } catch (Throwable $e) { $v = false; }
    $v = (int)$v;
    return in_array($v, RECORD_BIN_DAYS_CHOICES, true) ? $v : RECORD_BIN_DAYS_DEFAULT;
}

function recordBinSetDays(PDO $conn, int $days): void
{
    if (!in_array($days, RECORD_BIN_DAYS_CHOICES, true)) throw new ServiceError('validation', 'invalid_field', 'Choose how long the bin keeps a record.');
    $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('record_bin_days', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
         ->execute([(string)$days]);
}

// ─── The schema's own rules ───────────────────────────────────────────────────

/**
 * What database/freeitsm.sql declares a delete of a $target row does to each column
 * pointing at it: ['table.column' => 'CASCADE' | 'SET NULL' | 'RESTRICT'].
 * Read from the file, because a verified install has no foreign keys to ask.
 */
function recordDeleteSchemaRules(string $target): array
{
    static $all = null;
    if ($all === null) {
        $all = [];
        $sql = @file_get_contents(__DIR__ . '/../database/freeitsm.sql') ?: '';
        if (preg_match_all('/CREATE TABLE IF NOT EXISTS `([a-z0-9_]+)`\s*\((.*?)\)\s*ENGINE/s', $sql, $tables, PREG_SET_ORDER)) {
            foreach ($tables as [, $table, $body]) {
                if (preg_match_all('/FOREIGN KEY\s*\(`([a-z0-9_]+)`\)\s*REFERENCES\s*`([a-z0-9_]+)`\s*\(`id`\)(\s*ON DELETE (CASCADE|SET NULL|RESTRICT|NO ACTION))?/i', $body, $fks, PREG_SET_ORDER)) {
                    foreach ($fks as $fk) {
                        $rule = strtoupper($fk[4] ?? '') ?: 'RESTRICT';
                        $all[$fk[2]]["$table.{$fk[1]}"] = $rule === 'NO ACTION' ? 'RESTRICT' : $rule;
                    }
                }
            }
        }
    }
    return $all[$target] ?? [];
}

/** Whether a column may be empty, on this install. Unknown counts as "may not". */
function recordDeleteNullable(PDO $conn, string $table, string $col): bool
{
    static $c = [];
    $k = "$table.$col";
    if (!array_key_exists($k, $c)) {
        $s = $conn->prepare("SELECT IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
        $s->execute([$table, $col]);
        $c[$k] = $s->fetchColumn() === 'YES';
    }
    return $c[$k];
}

/** 'delete' or 'null' for a column pointing at a deleted row: the schema's rule, else whether it may be empty. */
function recordDeleteAction(PDO $conn, string $target, string $table, string $col): string
{
    $rule = recordDeleteSchemaRules($target)["$table.$col"] ?? null;
    if ($rule === 'CASCADE') return 'delete';
    if ($rule === 'SET NULL') return 'null';
    return recordDeleteNullable($conn, $table, $col) ? 'null' : 'delete';
}

/** The primary key columns of a table on this install. */
function recordDeletePrimaryKey(PDO $conn, string $table): array
{
    static $c = [];
    if (!isset($c[$table])) {
        $s = $conn->prepare("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
                              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = 'PRIMARY' ORDER BY ORDINAL_POSITION");
        $s->execute([$table]);
        $c[$table] = $s->fetchAll(PDO::FETCH_COLUMN);
    }
    return $c[$table];
}

/** The columns a table has on this install - a snapshot is put back only into those. */
function recordDeleteColumns(PDO $conn, string $table): array
{
    $s = $conn->prepare("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $s->execute([$table]);
    return $s->fetchAll(PDO::FETCH_COLUMN);
}

function recordDeleteTableExists(PDO $conn, string $table): bool
{
    $s = $conn->prepare("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $s->execute([$table]);
    return (bool)$s->fetchColumn();
}

// ─── The records ──────────────────────────────────────────────────────────────

/** The table a record type lives in. */
function recordDeleteTable(string $type): string
{
    return ['asset' => 'assets', 'person' => 'users', 'company' => 'tenants'][$type] ?? throw new ServiceError('validation', 'invalid_field', 'Unknown kind of record.');
}

/** A record's name, as shown and as typed to confirm. */
function recordDeleteLabel(string $type, array $row): string
{
    if ($type === 'asset') {
        $n = trim((string)($row['hostname'] ?? ''));
        return $n !== '' ? $n : (trim((string)($row['asset_tag'] ?? '')) ?: (trim((string)($row['service_tag'] ?? '')) ?: 'Asset #' . (int)$row['id']));
    }
    if ($type === 'company') return trim((string)($row['name'] ?? '')) ?: 'Company #' . (int)$row['id'];
    require_once __DIR__ . '/people.php';
    return peopleName($row);
}

/** Where a record opens in FreeITSM (relative to BASE_URL). */
function recordDeleteLink(string $type, int $id): string
{
    return match ($type) { 'asset' => 'asset-management/?asset_id=' . $id, 'company' => 'people/company.php?id=' . $id, default => 'people/person.php?id=' . $id };
}

/**
 * The record, if it exists and is in a company the analyst can reach - else not_found
 * (never "forbidden", which would confirm it exists).
 */
function recordDeleteLoad(PDO $conn, ActorContext $ctx, string $type, int $id): array
{
    $table = recordDeleteTable($type);
    $s = $conn->prepare("SELECT * FROM `$table` WHERE id = ?");
    $s->execute([$id]);
    $row = $s->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new ServiceError('not_found', 'not_found', 'That record no longer exists.');
    if ($type === 'company' && !in_array((int)$row['id'], getAccessibleTenantIds($conn, $ctx->actorId), true)) {
        throw new ServiceError('not_found', 'not_found', 'That record no longer exists.');
    }
    if (isMultiTenant($conn) && array_key_exists('tenant_id', $row)) {
        $t = $row['tenant_id'] === null ? getDefaultTenantId($conn) : (int)$row['tenant_id'];
        if (!in_array($t, getAccessibleTenantIds($conn, $ctx->actorId), true)) throw new ServiceError('not_found', 'not_found', 'That record no longer exists.');
    }
    return $row;
}

/** Records of a type matching what was typed - in the analyst's companies, up to 20. */
function recordDeleteFind(PDO $conn, ActorContext $ctx, string $type, string $q): array
{
    $table = recordDeleteTable($type);
    $q = trim($q);
    if ($q === '') return [];
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $cols = match ($type) { 'asset' => ['hostname', 'asset_tag', 'service_tag'], 'company' => ['name'], default => ['display_name', 'preferred_name', 'email', 'username'] };
    $have = recordDeleteColumns($conn, $table);
    $cols = array_values(array_intersect($cols, $have));
    $where = '(' . implode(' OR ', array_map(fn($c) => "`$c` LIKE ?", $cols)) . (ctype_digit($q) ? ' OR id = ?' : '') . ')';
    $args = array_fill(0, count($cols), $like);
    if (ctype_digit($q)) $args[] = (int)$q;
    [$scope, $sArgs] = $type === 'company'
        ? [' AND id IN (' . implode(',', array_map('intval', getAccessibleTenantIds($conn, $ctx->actorId) ?: [0])) . ')', []]
        : (isMultiTenant($conn) ? allAccessibleTenantsFilter($conn, $ctx->actorId, 'tenant_id') : ['', []]);
    $s = $conn->prepare("SELECT * FROM `$table` WHERE $where $scope ORDER BY id DESC LIMIT 20");
    $s->execute(array_merge($args, $sArgs));
    $out = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $sub = match ($type) {
            'asset'   => trim(implode(' · ', array_filter([$r['manufacturer'] ?? '', $r['model'] ?? '', $r['service_tag'] ?? '']))),
            'company' => !empty($r['is_default']) ? 'Default' : '',
            default   => (string)($r['email'] ?? ''),
        };
        $out[] = ['id' => (int)$r['id'], 'name' => recordDeleteLabel($type, $r), 'sub' => $sub,
                  'inactive' => isset($r['is_active']) && !(int)$r['is_active']];
    }
    return $out;
}

/**
 * Every column that names the record and what a delete does to it, with how many rows:
 * [['table', 'col', 'action' => delete|null, 'where' => extra SQL, 'args' => [], 'rows' => n]].
 * Only columns with rows are returned.
 */
function recordDeletePlan(PDO $conn, string $type, int $id): array
{
    $steps = [];
    $add = function (string $t, string $c, string $action, string $where = '', array $args = []) use (&$steps, $conn, $id) {
        $key = "$t.$c.$where";
        if (isset($steps[$key]) || !recordDeleteTableExists($conn, $t)) return;
        try {
            $s = $conn->prepare("SELECT COUNT(*) FROM `$t` WHERE `$c` = ?$where");
            $s->execute(array_merge([$id], $args));
            $n = (int)$s->fetchColumn();
        } catch (PDOException $e) { return; }   // a column this install has not got
        if ($n) $steps[$key] = ['table' => $t, 'col' => $c, 'action' => $action, 'where' => $where, 'args' => $args, 'rows' => $n];
    };
    if ($type === 'company') {
        // Its own settings: what the schema says goes with it.
        foreach (recordDeleteSchemaRules('tenants') as $tc => $rule) {
            if ($rule !== 'CASCADE') continue;
            [$t, $c] = explode('.', $tc, 2);
            $add($t, $c, 'delete');
        }
        return array_values($steps);
    }
    if ($type === 'asset') {
        require_once __DIR__ . '/services/asset_merge.php';
        foreach (AssetMergeService::REFERENCES as [$t, $c]) $add($t, $c, in_array("$t.$c", RECORD_DELETE_ASSIGNMENTS, true) ? 'delete' : recordDeleteAction($conn, 'assets', $t, $c));
        // The POLYMORPHIC ones: a document's link to it, another asset's field naming it, the recent trail.
        $add('document_links', 'parent_id', 'delete', " AND parent_type = 'asset'");
        $add('analyst_recent_trail', 'entity_id', 'delete', " AND entity_type = 'asset'");
        // Another asset's field naming it: fields of type 'ref' whose config says ref_kind asset (as the merge reads them).
        if (recordDeleteTableExists($conn, 'asset_fields')) {
            $refFields = [];
            foreach ($conn->query("SELECT id, config FROM asset_fields WHERE field_type = 'ref'")->fetchAll(PDO::FETCH_ASSOC) as $f) {
                if ((json_decode((string)$f['config'], true)['ref_kind'] ?? '') === 'asset') $refFields[] = (int)$f['id'];
            }
            if ($refFields) $add('asset_field_values', 'value_ref_id', 'null', ' AND field_id IN (' . implode(',', $refFields) . ')');
        }
    } else {
        require_once __DIR__ . '/users.php';
        require_once __DIR__ . '/user_emails.php';
        // What is theirs goes with them; tickets, and records that outlive them, let go.
        foreach (USER_DELETE_CASCADE as $t => $c) $add($t, $c, 'delete');
        foreach (['user_email_addresses', 'user_email_claims', 'user_audit', 'ticket_participants'] as $t) $add($t, 'user_id', 'delete');
        foreach (USER_DELETE_SET_NULL as [$t, $c]) $add($t, $c, 'null');
        $add('tickets', 'user_id', 'null');
        foreach (array_keys(userReferences($conn, $id)) as $key) {
            if (in_array($key, USER_DELETE_LOGS, true) || !str_contains($key, '.')) continue;
            [$t, $c] = explode('.', $key, 2);
            $add($t, $c, in_array($key, RECORD_DELETE_ASSIGNMENTS, true) ? 'delete' : recordDeleteAction($conn, 'users', $t, $c));
        }
    }
    return array_values($steps);
}

/**
 * What is still IN a company - every column naming it that is not one of its own settings
 * (CASCADE) or a log: [['table', 'column', 'rows']]. A company is deleted only when this is
 * empty (Ed, 5 Dec 2026).
 */
function recordDeleteCompanyContents(PDO $conn, int $id): array
{
    $own = array_keys(array_filter(recordDeleteSchemaRules('tenants'), fn($r) => $r === 'CASCADE'));
    $cols = $conn->query("SELECT c.TABLE_NAME, c.COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS c
                            JOIN INFORMATION_SCHEMA.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME AND t.TABLE_TYPE = 'BASE TABLE'
                           WHERE c.TABLE_SCHEMA = DATABASE() AND (c.COLUMN_NAME = 'tenant_id' OR c.COLUMN_NAME LIKE '%\\_tenant\\_id')
                        ORDER BY c.TABLE_NAME, c.COLUMN_NAME")->fetchAll(PDO::FETCH_NUM);
    $out = [];
    foreach ($cols as [$t, $c]) {
        $k = "$t.$c";
        if ($t === 'tenants' || in_array($k, $own, true) || in_array($k, RECORD_DELETE_COMPANY_LOGS, true)) continue;
        try {
            $s = $conn->prepare("SELECT COUNT(*) FROM `$t` WHERE `$c` = ?");
            $s->execute([$id]);
            if ($n = (int)$s->fetchColumn()) $out[] = ['table' => $t, 'column' => $c, 'rows' => $n];
        } catch (Throwable $e) { /* a view or an odd table - skip */ }
    }
    return $out;
}

/**
 * Why this record may not be deleted here, or null. A person who would simply come
 * back (a directory source that still imports them), or who signs in as an analyst.
 */
function recordDeleteBlocked(PDO $conn, string $type, array $row): ?string
{
    if ($type === 'company') {
        if (!empty($row['is_default'])) return 'default_company';
        if (recordDeleteCompanyContents($conn, (int)$row['id'])) return 'not_empty';
        return null;
    }
    if ($type === 'person' && (int)($row['is_managed'] ?? 0) === 1 && !empty($row['auth_provider_id'])) {
        $s = $conn->prepare("SELECT display_name, enabled, sync_enabled FROM auth_providers WHERE id = ?");
        $s->execute([(int)$row['auth_provider_id']]);
        $src = $s->fetch(PDO::FETCH_ASSOC);
        if ($src && (int)$src['enabled'] === 1 && (int)$src['sync_enabled'] === 1) {
            return 'source_imports:' . $src['display_name'];
        }
    }
    return null;
}

/** A warning that changes nothing: an asset an inventory source still reports would be made again by its next run. */
function recordDeleteWarnings(PDO $conn, string $type, int $id): array
{
    $w = [];
    if ($type === 'asset' && recordDeleteTableExists($conn, 'asset_inventory_sources')) {
        $s = $conn->prepare("SELECT COUNT(*) FROM asset_inventory_sources WHERE asset_id = ?");
        $s->execute([$id]);
        if ((int)$s->fetchColumn() > 0) $w[] = 'inventory_reports';
    }
    return $w;
}

/** Retire instead: what it would do, or null when the type cannot be retired or already is. */
function recordDeleteRetireOption(PDO $conn, string $type, array $row): ?array
{
    if ($type === 'person') {
        return (int)($row['is_active'] ?? 1) === 1 ? ['kind' => 'person_left'] : null;
    }
    if ($type === 'company') {
        return (int)($row['is_active'] ?? 1) === 1 && empty($row['is_default']) ? ['kind' => 'company_inactive'] : null;
    }
    try {
        $cur = $conn->prepare("SELECT is_retired FROM asset_status_types WHERE id = ?");
        $cur->execute([(int)($row['asset_status_id'] ?? 0)]);
        if ((int)$cur->fetchColumn() === 1) return null;
        $st = $conn->query("SELECT id, name FROM asset_status_types WHERE is_active = 1 AND is_retired = 1 ORDER BY display_order, id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return null; }
    return $st ? ['kind' => 'asset_status', 'status_id' => (int)$st['id'], 'status' => $st['name']] : null;
}

/** Is the record retired already - a person marked as left, an asset in a retired status? */
function recordDeleteIsRetired(PDO $conn, string $type, array $row): bool
{
    if ($type === 'person' || $type === 'company') return (int)($row['is_active'] ?? 1) === 0;
    try {
        $s = $conn->prepare("SELECT is_retired FROM asset_status_types WHERE id = ?");
        $s->execute([(int)($row['asset_status_id'] ?? 0)]);
        return (int)$s->fetchColumn() === 1;
    } catch (Throwable $e) { return false; }
}

/** What deleting would do - changes nothing. */
function recordDeletePreview(PDO $conn, ActorContext $ctx, string $type, int $id): array
{
    $row = recordDeleteLoad($conn, $ctx, $type, $id);
    $plan = recordDeletePlan($conn, $type, $id);
    return [
        'type'     => $type,
        'id'       => $id,
        'name'     => recordDeleteLabel($type, $row),
        'link'     => recordDeleteLink($type, $id),
        'inactive' => isset($row['is_active']) && !(int)$row['is_active'],
        'blocked'  => recordDeleteBlocked($conn, $type, $row),
        'warnings' => recordDeleteWarnings($conn, $type, $id),
        'retire'   => $retire = recordDeleteRetireOption($conn, $type, $row),
        // Why Retire is not offered: it already is, or no asset status is ticked as retired.
        'retire_why' => $retire ? null : (recordDeleteIsRetired($conn, $type, $row) ? 'already' : 'no_status'),
        'touches'  => array_map(fn($s) => ['table' => $s['table'], 'column' => $s['col'], 'action' => $s['action'], 'rows' => $s['rows']], $plan),
        // A company: what is still in it (deleted only when this is empty).
        'contents' => $type === 'company' ? recordDeleteCompanyContents($conn, $id) : [],
    ];
}

/** Retire: an asset into the first retired status (through the asset service, so it has history), a person marked as left. */
function recordDeleteRetire(PDO $conn, ActorContext $ctx, string $type, int $id): void
{
    $row = recordDeleteLoad($conn, $ctx, $type, $id);
    $opt = recordDeleteRetireOption($conn, $type, $row);
    if (!$opt) throw new ServiceError('validation', 'invalid_field', 'This record cannot be retired - it already is, or there is no retired status.');
    if ($opt['kind'] === 'company_inactive') {
        $conn->prepare("UPDATE tenants SET is_active = 0 WHERE id = ?")->execute([$id]);
    } elseif ($opt['kind'] === 'asset_status') {
        require_once __DIR__ . '/services/assets.php';
        AssetsService::updateFields($conn, $ctx, $id, ['asset_status_id' => $opt['status_id']]);
    } else {
        $conn->prepare("UPDATE users SET is_active = 0, deactivated_datetime = COALESCE(deactivated_datetime, UTC_TIMESTAMP()) WHERE id = ?")->execute([$id]);
    }
    recordDeleteLog($conn, $ctx, ['action' => 'retire', 'type' => $type, 'id' => $id, 'name' => recordDeleteLabel($type, $row)]);
}

/**
 * Delete into the bin. $typed must be the record's name (any case) - the typed
 * confirmation. Returns the bin entry's id.
 */
function recordDeleteExecute(PDO $conn, ActorContext $ctx, string $type, int $id, string $typed): int
{
    if (!recordBinReady($conn)) throw new ServiceError('conflict', 'not_ready', 'Run Database Verification first: the bin is not there yet.');
    $table = recordDeleteTable($type);
    if ($conn->inTransaction()) throw new LogicException('A delete must own its transaction.');
    $conn->beginTransaction();
    try {
        $row = recordDeleteLoad($conn, $ctx, $type, $id);
        $name = recordDeleteLabel($type, $row);
        if (mb_strtolower(trim($typed)) !== mb_strtolower(trim($name))) {
            throw new ServiceError('validation', 'confirm_mismatch', 'Type the name exactly as shown to confirm.');
        }
        if ($why = recordDeleteBlocked($conn, $type, $row)) {
            throw new ServiceError('conflict', 'blocked', match (true) {
                str_starts_with($why, 'source_imports:') => 'The directory source "' . substr($why, 15) . '" still imports this person: the next run would create them again. Switch its import off, or narrow it, first.',
                $why === 'default_company' => 'The Default company cannot be deleted.',
                $why === 'not_empty' => 'This company still has records in it. Move them to another company or delete them first - the preview lists them.',
                default => $why,
            });
        }
        $snap = ['v' => 1, 'record' => $row, 'steps' => []];
        foreach (recordDeletePlan($conn, $type, $id) as $s) {
            $sel = $conn->prepare("SELECT * FROM `{$s['table']}` WHERE `{$s['col']}` = ?{$s['where']}");
            $sel->execute(array_merge([$id], $s['args']));
            $rows = $sel->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) continue;
            $snap['steps'][] = ['table' => $s['table'], 'col' => $s['col'], 'action' => $s['action'], 'rows' => $rows];
            $sql = $s['action'] === 'delete'
                ? "DELETE FROM `{$s['table']}` WHERE `{$s['col']}` = ?{$s['where']}"
                : "UPDATE `{$s['table']}` SET `{$s['col']}` = NULL WHERE `{$s['col']}` = ?{$s['where']}";
            $conn->prepare($sql)->execute(array_merge([$id], $s['args']));
        }
        $conn->prepare("DELETE FROM `$table` WHERE id = ?")->execute([$id]);
        // A deleted company is no longer anybody's company: its entry is the Default company's.
        $tenant = $type === 'company' ? getDefaultTenantId($conn) : (array_key_exists('tenant_id', $row) && $row['tenant_id'] !== null ? (int)$row['tenant_id'] : null);
        $conn->prepare("INSERT INTO record_bin (record_type, record_id, record_name, tenant_id, snapshot, rows_touched, deleted_by_id, deleted_datetime)
                        VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())")
             ->execute([$type, $id, mb_substr($name, 0, 255), $tenant, json_encode($snap, JSON_INVALID_UTF8_SUBSTITUTE),
                        array_sum(array_map(fn($s) => count($s['rows']), $snap['steps'])), $ctx->actorId ?: null]);
        $binId = (int)$conn->lastInsertId();
        recordDeleteLog($conn, $ctx, ['action' => 'delete', 'type' => $type, 'id' => $id, 'name' => $name, 'bin_id' => $binId,
                                      'touched' => array_map(fn($s) => "{$s['table']}.{$s['col']} {$s['action']} " . count($s['rows']), $snap['steps'])]);
        $conn->commit();
        return $binId;
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        throw $e;
    }
}

/** What is in the bin, newest first, in the analyst's companies. */
function recordBinList(PDO $conn, ActorContext $ctx): array
{
    if (!recordBinReady($conn)) return [];
    [$scope, $sArgs] = isMultiTenant($conn) ? allAccessibleTenantsFilter($conn, $ctx->actorId, 'b.tenant_id') : ['', []];
    $s = $conn->prepare("SELECT b.id, b.record_type, b.record_id, b.record_name, b.rows_touched, b.deleted_datetime, b.restored_datetime, b.purged_datetime,
                                a.full_name AS deleted_by, r.full_name AS restored_by
                           FROM record_bin b
                      LEFT JOIN analysts a ON a.id = b.deleted_by_id
                      LEFT JOIN analysts r ON r.id = b.restored_by_id
                          WHERE 1 = 1 $scope
                       ORDER BY b.id DESC LIMIT 500");
    $s->execute($sArgs);
    $days = recordBinDays($conn);
    return array_map(fn($r) => [
        'id' => (int)$r['id'], 'type' => $r['record_type'], 'record_id' => (int)$r['record_id'], 'name' => $r['record_name'],
        'rows' => (int)$r['rows_touched'], 'deleted' => $r['deleted_datetime'], 'deleted_by' => $r['deleted_by'],
        'restored' => $r['restored_datetime'], 'restored_by' => $r['restored_by'], 'purged' => $r['purged_datetime'],
        'purge_on' => gmdate('Y-m-d', strtotime($r['deleted_datetime'] . ' UTC') + $days * 86400),
    ], $s->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Why a record could not go back now, or null: its id taken, or - for the things a
 * person would notice - a live record with the same identity (a re-imported person,
 * an asset with the same service tag or asset tag).
 */
function recordBinClash(PDO $conn, string $type, array $row): ?string
{
    $table = recordDeleteTable($type);
    $s = $conn->prepare("SELECT COUNT(*) FROM `$table` WHERE id = ?");
    $s->execute([(int)$row['id']]);
    if ((int)$s->fetchColumn()) return 'Its number (#' . (int)$row['id'] . ') is in use again.';
    if ($type === 'company') {
        $s = $conn->prepare("SELECT id FROM tenants WHERE LOWER(name) = LOWER(?) LIMIT 1");
        $s->execute([(string)$row['name']]);
        if ($other = $s->fetchColumn()) return "Another company (#$other) now has the same name. Rename one first.";
        return null;
    }
    if ($type === 'person') {
        foreach (['email', 'username'] as $c) {
            if (empty($row[$c])) continue;
            $s = $conn->prepare("SELECT id FROM users WHERE `$c` = ? LIMIT 1");
            $s->execute([$row[$c]]);
            if ($other = $s->fetchColumn()) return "Another person (#$other) now has the same $c - perhaps imported again. Merge or delete that one first.";
        }
    } else {
        foreach (['service_tag', 'asset_tag'] as $c) {
            if (empty($row[$c])) continue;
            $s = $conn->prepare("SELECT id FROM assets WHERE `$c` = ? AND " . ($row['tenant_id'] === null ? 'tenant_id IS NULL' : 'tenant_id = ' . (int)$row['tenant_id']) . " LIMIT 1");
            $s->execute([$row[$c]]);
            if ($other = $s->fetchColumn()) return "Another asset (#$other) now has the same " . str_replace('_', ' ', $c) . " - perhaps found again by an inventory source. Merge or delete that one first.";
        }
    }
    return null;
}

/** Inserts a snapshot row back, into the columns the table has now. */
function recordBinInsertRow(PDO $conn, string $table, array $row, array $have): void
{
    $row = array_intersect_key($row, array_flip($have));
    if (!$row) return;
    $cols = array_keys($row);
    $conn->prepare("INSERT INTO `$table` (`" . implode('`, `', $cols) . "`) VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")")
         ->execute(array_values($row));
}

/**
 * Put a deleted record back, with everything its delete removed or cleared. All or
 * nothing: a clash anywhere refuses the whole restore, with the reason.
 */
function recordBinRestore(PDO $conn, ActorContext $ctx, int $binId): array
{
    if ($conn->inTransaction()) throw new LogicException('A restore must own its transaction.');
    $conn->beginTransaction();
    try {
        $s = $conn->prepare("SELECT * FROM record_bin WHERE id = ? FOR UPDATE");
        $s->execute([$binId]);
        $bin = $s->fetch(PDO::FETCH_ASSOC);
        $reach = $bin && (!isMultiTenant($conn) || in_array($bin['tenant_id'] === null ? getDefaultTenantId($conn) : (int)$bin['tenant_id'], getAccessibleTenantIds($conn, $ctx->actorId), true));
        if (!$bin || !$reach) throw new ServiceError('not_found', 'not_found', 'That is no longer in the bin.');
        if ($bin['restored_datetime'] !== null) throw new ServiceError('conflict', 'already_restored', 'This has already been restored.');
        if ($bin['snapshot'] === null) throw new ServiceError('conflict', 'purged', 'The bin kept this for its days and it has gone for good.');
        $snap = json_decode((string)$bin['snapshot'], true);
        $type = $bin['record_type'];
        $table = recordDeleteTable($type);
        if ($why = recordBinClash($conn, $type, $snap['record'])) throw new ServiceError('conflict', 'clash', 'It cannot go back: ' . $why);
        recordBinInsertRow($conn, $table, $snap['record'], recordDeleteColumns($conn, $table));
        $id = (int)$snap['record']['id'];
        $back = 0;
        foreach ($snap['steps'] as $step) {
            $t = $step['table'];
            if (!recordDeleteTableExists($conn, $t)) continue;
            if ($step['action'] === 'delete') {
                $have = recordDeleteColumns($conn, $t);
                foreach ($step['rows'] as $r) {
                    try {
                        recordBinInsertRow($conn, $t, $r, $have);
                    } catch (PDOException $e) {
                        if ($e->getCode() === '23000') throw new ServiceError('conflict', 'clash', "It cannot go back: a row in $t clashes with one made since it was deleted.");
                        throw $e;
                    }
                    $back++;
                }
            } else {
                // Cleared references: set again only where nothing else has been put there since.
                $pk = recordDeletePrimaryKey($conn, $t);
                if (!$pk) continue;
                $where = implode(' AND ', array_map(fn($c) => "`$c` = ?", $pk));
                $u = $conn->prepare("UPDATE `$t` SET `{$step['col']}` = ? WHERE $where AND `{$step['col']}` IS NULL");
                foreach ($step['rows'] as $r) {
                    if (array_diff($pk, array_keys($r))) continue;
                    $u->execute(array_merge([$id], array_map(fn($c) => $r[$c], $pk)));
                    $back += $u->rowCount();
                }
            }
        }
        $conn->prepare("UPDATE record_bin SET restored_datetime = UTC_TIMESTAMP(), restored_by_id = ?, snapshot = NULL WHERE id = ?")
             ->execute([$ctx->actorId ?: null, $binId]);
        recordDeleteLog($conn, $ctx, ['action' => 'restore', 'type' => $type, 'id' => $id, 'name' => $bin['record_name'], 'bin_id' => $binId, 'rows' => $back]);
        $conn->commit();
        return ['type' => $type, 'id' => $id, 'link' => recordDeleteLink($type, $id), 'rows' => $back];
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        throw $e;
    }
}

/**
 * Snapshots older than the bin's days go for good. The entry stays (the record of
 * the delete), only its snapshot is dropped - so it can no longer be restored.
 */
function recordBinPurge(PDO $conn): int
{
    if (!recordBinReady($conn)) return 0;
    $s = $conn->prepare("UPDATE record_bin SET snapshot = NULL, purged_datetime = UTC_TIMESTAMP()
                          WHERE snapshot IS NOT NULL AND restored_datetime IS NULL AND deleted_datetime < UTC_TIMESTAMP() - INTERVAL ? DAY");
    $s->execute([recordBinDays($conn)]);
    return $s->rowCount();
}

/** One system log row per retire, delete and restore. */
function recordDeleteLog(PDO $conn, ActorContext $ctx, array $details): void
{
    $conn->prepare("INSERT INTO system_logs (log_type, analyst_id, details, created_datetime) VALUES ('record_delete', ?, ?, UTC_TIMESTAMP())")
         ->execute([$ctx->actorId ?: null, json_encode($details)]);
}
