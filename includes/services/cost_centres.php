<?php
/**
 * CostCentresService - the rules for cost centres (GH #160, stage 1), ONCE.
 *
 * Shared by System -> Cost Centres (api/system/cost_centres.php), its spreadsheet
 * import, and the REST API (api/v1/resources/cost_centres.php). Each caller
 * passes an ActorContext; this layer validates, writes and returns, or throws
 * ServiceError. It never emits HTTP.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * WHAT A COST CENTRE IS HERE
 *
 * A code, a name, an optional description, an optional parent (the hierarchy)
 * and active/inactive. Always ONE company's: two companies can both have 0010.
 *
 * 🔑 THE CODE IS TEXT. "0010" and "N1414" are both real codes. It is trimmed and
 * nothing else - never cast, never padded, never upper-cased. It is unique per
 * company IGNORING CASE (the column's collation does that, and so does every
 * comparison in here), so n1414 and N1414 are the same cost centre, not two.
 *
 * 🔑 THE CODE IS THE KEY FOR SYNCING. Most organisations keep the real list in
 * their accounting/ERP system and copy it in. sync() matches on code, so the
 * same file or API call can be sent every night: new codes are added, changed
 * ones updated, and nothing is duplicated.
 *
 * 🔑 INACTIVE MEANS "NOT FOR NEW ASSIGNMENTS". Whatever is already charged to an
 * inactive cost centre keeps it (stage 2). Retiring, not deleting, is the normal
 * path; delete is for a mistake, and is refused while it has children.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * COMPANIES
 *
 * Every by-id method starts with load(), which 404s a cost centre in a company
 * the caller cannot reach - never 403, so ids cannot be probed. A parent must
 * be in the same company, and can never be the cost centre itself or anything
 * below it (that would be a loop, and a loop has no top).
 */

require_once __DIR__ . '/../service_context.php';
require_once __DIR__ . '/../tenancy.php';

class CostCentresService
{
    /**
     * TRAP: the same gate the screen's endpoint has (administrators only) - every door in goes through
     * this service: the screens, the REST API, the AI. The REST routes used to skip it,
     * so any key with write permission on the resource could change it. Actor 0 is the
     * system (an import, a job), not a person, and is not asked.
     */
    private static function mustManage(PDO $conn, ActorContext $ctx): void
    {
        if ($ctx->actorId <= 0) return;
        require_once __DIR__ . '/../rbac.php';
        if (!analystIsAdmin($conn, $ctx->actorId)) {
            throw new ServiceError('forbidden', 'forbidden', 'Only an administrator can change these.');
        }
    }

    const CODE_MAX = 50;
    const NAME_MAX = 150;
    const DESC_MAX = 500;

    /** Has Database Verification created the table yet? */
    public static function ready(PDO $conn): bool
    {
        try {
            $conn->query("SELECT 1 FROM cost_centres LIMIT 0");
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The companies this caller may manage cost centres for: [[id, name, is_default], ...].
     *
     * @param ActorContext $actor  who is acting; their companyScope decides which companies are listed
     */
    public static function companiesFor(PDO $conn, ActorContext $actor): array
    {
        $out = [];
        foreach (getAllTenants($conn) as $t) {
            if (self::canReach($actor, (int)$t['id'])) {
                $out[] = ['id' => (int)$t['id'], 'name' => $t['name'], 'is_default' => (bool)(int)($t['is_default'] ?? 0)];
            }
        }
        // getAllTenants() is empty before multi-tenancy was ever migrated.
        if (!$out) $out[] = ['id' => getDefaultTenantId($conn), 'name' => 'Default', 'is_default' => true];
        return $out;
    }

    /**
     * True when the actor may reach the company.
     *
     * @param ActorContext $actor  who is acting; a null companyScope reaches every company
     */
    private static function canReach(ActorContext $actor, int $tenantId): bool
    {
        return $actor->companyScope === null || in_array($tenantId, array_map('intval', $actor->companyScope), true);
    }

    /**
     * The company exists and this caller may use it - or a ServiceError.
     *
     * @param ActorContext $actor  who is acting
     */
    public static function assertCompany(PDO $conn, ActorContext $actor, int $tenantId): void
    {
        $known = tenancyTablesReady($conn) ? getTenantById($conn, $tenantId) !== null : $tenantId === getDefaultTenantId($conn);
        if (!$known) throw new ServiceError('validation', 'invalid_field', "Unknown company id: {$tenantId}");
        if (!self::canReach($actor, $tenantId)) throw new ServiceError('forbidden', 'forbidden', 'You cannot manage cost centres for that company.');
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Reads
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Every cost centre of one company, active and inactive, ordered by code,
     * each with its parent's code and how many children it has.
     *
     * @param ActorContext $actor  who is acting; must reach $tenantId
     */
    public static function listForCompany(PDO $conn, ActorContext $actor, int $tenantId): array
    {
        self::assertCompany($conn, $actor, $tenantId);
        $st = $conn->prepare(
            "SELECT c.*, p.code AS parent_code, p.name AS parent_name,
                    (SELECT COUNT(*) FROM cost_centres k WHERE k.parent_id = c.id) AS child_count" . (self::peopleReady($conn) ? ",
                    ou.display_name AS owner_name, ou.email AS owner_email, ou.is_active AS owner_active,
                    og.name AS owner_group_name, og.is_active AS owner_group_active,
                    du.display_name AS deputy_name, du.email AS deputy_email, du.is_active AS deputy_active
               FROM cost_centres c
          LEFT JOIN cost_centres p ON p.id = c.parent_id
          LEFT JOIN users ou ON ou.id = c.owner_user_id
          LEFT JOIN knowledge_user_groups og ON og.id = c.owner_group_id
          LEFT JOIN users du ON du.id = c.deputy_user_id" : "
               FROM cost_centres c
          LEFT JOIN cost_centres p ON p.id = c.parent_id") . "
              WHERE c.tenant_id = ?
           ORDER BY c.code"
        );
        $st->execute([$tenantId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * One cost centre, or not_found (also when it is in a company the caller cannot reach).
     *
     * @param ActorContext $actor  who is acting; a cost centre outside their companies reads as not found
     * @param int $id  the cost_centres row to load
     */
    public static function load(PDO $conn, ActorContext $actor, int $id): array
    {
        $st = $conn->prepare(
            "SELECT c.*, p.code AS parent_code, p.name AS parent_name, t.name AS company_name,
                    (SELECT COUNT(*) FROM cost_centres k WHERE k.parent_id = c.id) AS child_count" . (self::peopleReady($conn) ? ",
                    ou.display_name AS owner_name, ou.email AS owner_email, ou.is_active AS owner_active,
                    og.name AS owner_group_name, og.is_active AS owner_group_active,
                    du.display_name AS deputy_name, du.email AS deputy_email, du.is_active AS deputy_active
               FROM cost_centres c
          LEFT JOIN cost_centres p ON p.id = c.parent_id
          LEFT JOIN tenants t ON t.id = c.tenant_id
          LEFT JOIN users ou ON ou.id = c.owner_user_id
          LEFT JOIN knowledge_user_groups og ON og.id = c.owner_group_id
          LEFT JOIN users du ON du.id = c.deputy_user_id" : "
               FROM cost_centres c
          LEFT JOIN cost_centres p ON p.id = c.parent_id
          LEFT JOIN tenants t ON t.id = c.tenant_id") . "
              WHERE c.id = ?"
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || !self::canReach($actor, (int)$row['tenant_id'])) {
            throw new ServiceError('not_found', 'not_found', 'Cost centre not found.');
        }
        return $row;
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Writes, one at a time (the screen; POST/PATCH in the API)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Add one. $in: code, name (required); description, parent_id OR parent_code,
     * is_active (optional).
     *
     * @param ActorContext $actor  who is acting; must reach $tenantId
     * @param array $in  code and name (required); description, parent_id or parent_code, is_active
     */
    public static function create(PDO $conn, ActorContext $actor, int $tenantId, array $in): int
    {
        self::mustManage($conn, $actor);   // see mustManage()
        self::assertCompany($conn, $actor, $tenantId);
        $code = self::cleanCode($in['code'] ?? null);
        $name = self::cleanName($in['name'] ?? null);
        $desc = self::cleanDescription($in['description'] ?? null);
        $active = array_key_exists('is_active', $in) ? self::cleanBool($in['is_active'], 'is_active') : 1;
        self::assertCodeFree($conn, $tenantId, $code, null);
        $parentId = self::resolveParentInput($conn, $tenantId, $in, null);
        $people = self::resolvePeopleInput($conn, $tenantId, $in, null) + self::resolveBillingInput($conn, $in);

        $st = $conn->prepare("INSERT INTO cost_centres (tenant_id, code, name, description, parent_id, is_active) VALUES (?, ?, ?, ?, ?, ?)");
        try {
            $st->execute([$tenantId, $code, $name, $desc, $parentId, $active]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) == 1062) self::codeTaken($code);   // lost a race to the same code
            throw $e;
        }
        $id = (int)$conn->lastInsertId();
        if ($people) {
            $cols = implode(', ', array_map(fn($c) => "$c = ?", array_keys($people)));
            $conn->prepare("UPDATE cost_centres SET $cols WHERE id = ?")->execute(array_merge(array_values($people), [$id]));
        }
        return $id;
    }

    /**
     * Change one. Only the keys present in $in are touched (PATCH semantics).
     *
     * @param ActorContext $actor  who is acting
     * @param int $id  the cost_centres row to change
     * @param array $in  any of code, name, description, is_active, parent_id or parent_code; absent keys are left alone
     */
    public static function update(PDO $conn, ActorContext $actor, int $id, array $in): void
    {
        self::mustManage($conn, $actor);   // see mustManage()
        $row = self::load($conn, $actor, $id);
        $tenantId = (int)$row['tenant_id'];
        $set = [];
        if (array_key_exists('code', $in)) {
            $code = self::cleanCode($in['code']);
            self::assertCodeFree($conn, $tenantId, $code, $id);
            $set['code'] = $code;
        }
        if (array_key_exists('name', $in))        $set['name'] = self::cleanName($in['name']);
        if (array_key_exists('description', $in)) $set['description'] = self::cleanDescription($in['description']);
        if (array_key_exists('is_active', $in))   $set['is_active'] = self::cleanBool($in['is_active'], 'is_active');
        if (array_key_exists('parent_id', $in) || array_key_exists('parent_code', $in)) {
            $set['parent_id'] = self::resolveParentInput($conn, $tenantId, $in, $id);
        }
        $set += self::resolvePeopleInput($conn, $tenantId, $in, $row);
        $set += self::resolveBillingInput($conn, $in);
        if (!$set) return;

        $cols = implode(', ', array_map(fn($c) => "$c = ?", array_keys($set)));
        $st = $conn->prepare("UPDATE cost_centres SET $cols WHERE id = ?");
        try {
            $st->execute(array_merge(array_values($set), [$id]));
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) == 1062) self::codeTaken((string)$set['code']);
            throw $e;
        }
    }

    /**
     * Delete one - refused while anything sits below it. Make it inactive instead.
     *
     * @param ActorContext $actor  who is acting
     * @param int $id  the cost_centres row to delete
     */
    public static function delete(PDO $conn, ActorContext $actor, int $id): void
    {
        self::mustManage($conn, $actor);   // see mustManage()
        $row = self::load($conn, $actor, $id);
        if ((int)$row['child_count'] > 0) {
            throw new ServiceError('conflict', 'conflict',
                "Cost centre {$row['code']} has " . (int)$row['child_count'] . " cost centre(s) below it. Move or delete those first, or make it inactive instead.");
        }
        // Stage 2: nor while anything is charged to it. Inactive is the way to
        // retire one - what it was charged with keeps it.
        require_once __DIR__ . '/../cost_centre_assign.php';
        $used = costCentreUsage($conn, (int)$id);
        if ($used) {
            $parts = [];
            foreach ($used as $what => $n) $parts[] = "$n $what";
            throw new ServiceError('conflict', 'conflict',
                "Cost centre {$row['code']} is still charged with " . implode(', ', $parts) . ". Make it inactive instead, or move those to another cost centre first.");
        }
        $conn->prepare("DELETE FROM cost_centres WHERE id = ?")->execute([$id]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Sync - the spreadsheet import and POST /cost-centres/sync
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Bring a company's list into line with an incoming one, matched on CODE.
     *
     * $rows: [['line' => n, 'code' => ..., 'name' => ..., 'description' => ...,
     *          'parent_code' => ..., 'is_active' => bool|string], ...]
     * A key that is ABSENT means "leave that field as it is" - so an API caller
     * can send only codes and names. A key present but empty means empty:
     * parent_code '' = top level, description '' = none, observers '' = none.
     * 'observers' is People group names ("Research; Controlling", or an array) -
     * the WHOLE list for that cost centre, not additions (31 Dec 2026).
     *
     * $opts: dry_run (bool)            work it all out, write nothing
     *        deactivate_missing (bool) make active cost centres that are NOT in
     *                                  $rows inactive - for a full list from the
     *                                  finance system. Never deletes.
     *
     * 🔑 ALL OR NOTHING. If any row has a problem, nothing is written and every
     * problem is reported, with its line. A half-applied nightly sync is worse
     * than none: the next one cannot tell what the last one did.
     *
     * @param ActorContext $actor  who is acting; must reach $tenantId
     * @param array $rows  the incoming list, each {line?, code, name?, description?, parent_code?, is_active?, owner_email?, owner_group?, deputy_email?, observers?} - see above
     * @param array $opts  dry_run and deactivate_missing, both bool - see above
     * @return array{applied: bool, dry_run: bool, counts: array, errors: array, rows: array}
     */
    public static function sync(PDO $conn, ActorContext $actor, int $tenantId, array $rows, array $opts = []): array
    {
        self::assertCompany($conn, $actor, $tenantId);
        $dryRun = !empty($opts['dry_run']);
        $deactivateMissing = !empty($opts['deactivate_missing']);

        // What is there now, keyed by lower-cased code.
        $existing = [];
        $byId = [];
        foreach (self::listForCompany($conn, $actor, $tenantId) as $r) {
            $existing[mb_strtolower($r['code'])] = $r;
            $byId[(int)$r['id']] = $r;
        }

        // 31 Dec 2026 (Daniel): the observer groups each existing cost centre has now - what an
        // Observers column is compared with, and what lets a switched-off group stay.
        $obsNow = self::observersReady($conn) ? self::observers($conn, array_keys($byId)) : [];
        $obsIds = fn(int $id) => array_map('intval', array_column($obsNow[$id] ?? [], 'id'));

        $errors = [];
        $incoming = [];     // lower(code) => normalised row
        foreach (array_values($rows) as $i => $r) {
            $line = (int)($r['line'] ?? ($i + 1));
            $err = function (string $msg, string $code = '') use (&$errors, $line) {
                $errors[] = ['line' => $line, 'code' => $code, 'message' => $msg];
            };
            try {
                $code = self::cleanCode($r['code'] ?? null);
            } catch (ServiceError $e) {
                $err($e->getMessage());
                continue;
            }
            $key = mb_strtolower($code);
            if (isset($incoming[$key])) {
                $err("Code {$code} appears more than once (also line {$incoming[$key]['line']}). Codes are matched ignoring capitals, so N1414 and n1414 are the same.", $code);
                continue;
            }
            $was = $existing[$key] ?? null;
            $n = ['line' => $line, 'code' => $code, 'was' => $was];
            try {
                if (array_key_exists('name', $r) && trim((string)$r['name']) !== '') {
                    $n['name'] = self::cleanName($r['name']);
                } elseif (!$was) {
                    throw new ServiceError('validation', 'missing_field', "Code {$code} is new, so it needs a name.");
                }
                if (array_key_exists('description', $r)) $n['description'] = self::cleanDescription($r['description']);
                if (array_key_exists('is_active', $r) && !($r['is_active'] === '' || $r['is_active'] === null)) {
                    $n['is_active'] = self::cleanBool($r['is_active'], 'active');
                }
                if (array_key_exists('parent_code', $r)) {
                    $pc = trim((string)$r['parent_code']);
                    if ($pc !== '' && mb_strtolower($pc) === $key) throw new ServiceError('validation', 'invalid_field', "Code {$code} cannot be its own parent.");
                    $n['parent_code'] = $pc;
                }
                // GH #160 Part B: owner and deputy by email / group name. A column the file
                // does not have changes nothing - an older import must never wipe the owners.
                $pin = array_intersect_key($r, array_flip(['owner_email', 'owner_group', 'deputy_email']));
                if ($pin) $n['people'] = self::resolvePeopleInput($conn, $tenantId, $pin, $was);
                // Observers by group name (31 Dec 2026). Like the owners: no column, no change;
                // a blank cell in the column = no observers.
                if (array_key_exists('observers', $r)) {
                    $n['observers'] = self::resolveObserverNames($conn, $r['observers'], $was ? $obsIds((int)$was['id']) : []);
                }
            } catch (ServiceError $e) {
                $err($e->getMessage(), $code);
                continue;
            }
            $incoming[$key] = $n;
        }

        // Every parent must exist once the sync is done: already there, or in
        // this same list. Then the finished tree must have no loops.
        $parentOf = [];   // lower(code) => lower(parent code) | null, for the FINISHED state
        foreach ($existing as $k => $r) {
            $parentOf[$k] = $r['parent_id'] !== null && isset($byId[(int)$r['parent_id']]) ? mb_strtolower($byId[(int)$r['parent_id']]['code']) : null;
        }
        foreach ($incoming as $k => $n) {
            if (!array_key_exists('parent_code', $n)) {
                if (!isset($parentOf[$k])) $parentOf[$k] = null;
                continue;
            }
            if ($n['parent_code'] === '') { $parentOf[$k] = null; continue; }
            $pk = mb_strtolower($n['parent_code']);
            if (!isset($incoming[$pk]) && !isset($existing[$pk])) {
                $errors[] = ['line' => $n['line'], 'code' => $n['code'], 'message' => "Parent {$n['parent_code']} of {$n['code']} is neither in this list nor already a cost centre for this company."];
                $parentOf[$k] = null;
                continue;
            }
            $parentOf[$k] = $pk;
        }
        foreach ($incoming as $k => $n) {
            $seen = [$k => true];
            for ($p = $parentOf[$k] ?? null, $hops = 0; $p !== null && $hops < 10000; $p = $parentOf[$p] ?? null, $hops++) {
                if (isset($seen[$p])) {
                    $errors[] = ['line' => $n['line'], 'code' => $n['code'], 'message' => "Code {$n['code']} would end up below itself - the parents go round in a loop."];
                    break;
                }
                $seen[$p] = true;
            }
        }

        // What each row will do.
        $plan = [];
        $counts = ['create' => 0, 'update' => 0, 'unchanged' => 0, 'deactivate' => 0];
        foreach ($incoming as $k => $n) {
            $was = $n['was'];
            if (!$was) {
                $plan[] = ['line' => $n['line'], 'code' => $n['code'], 'name' => $n['name'], 'action' => 'create', 'changes' => []];
                $counts['create']++;
                continue;
            }
            $changes = [];
            if ($was['code'] !== $n['code']) $changes[] = 'code';
            if (isset($n['name']) && $was['name'] !== $n['name']) $changes[] = 'name';
            if (array_key_exists('description', $n) && (string)$was['description'] !== (string)$n['description']) $changes[] = 'description';
            if (isset($n['is_active']) && (int)$was['is_active'] !== $n['is_active']) $changes[] = 'is_active';
            if (array_key_exists('parent_code', $n)) {
                $wasParent = $was['parent_id'] !== null && isset($byId[(int)$was['parent_id']]) ? mb_strtolower($byId[(int)$was['parent_id']]['code']) : null;
                if ($wasParent !== ($parentOf[$k] ?? null)) $changes[] = 'parent';
            }
            foreach ($n['people'] ?? [] as $col => $v) {
                $label = $col === 'deputy_user_id' ? 'deputy' : 'owner';
                if ((string)($was[$col] ?? '') !== (string)($v ?? '') && !in_array($label, $changes, true)) $changes[] = $label;
            }
            if (array_key_exists('observers', $n)) {
                $now = $obsIds((int)$was['id']);
                sort($now);
                if ($now !== $n['observers']) $changes[] = 'observers';
            }
            $action = $changes ? 'update' : 'unchanged';
            $plan[] = ['line' => $n['line'], 'code' => $n['code'], 'name' => $n['name'] ?? $was['name'], 'action' => $action, 'changes' => $changes];
            $counts[$action]++;
        }
        $toDeactivate = [];
        if ($deactivateMissing) {
            foreach ($existing as $k => $r) {
                if (!isset($incoming[$k]) && (int)$r['is_active'] === 1) {
                    $toDeactivate[] = (int)$r['id'];
                    $plan[] = ['line' => null, 'code' => $r['code'], 'name' => $r['name'], 'action' => 'deactivate', 'changes' => ['is_active']];
                    $counts['deactivate']++;
                }
            }
        }

        $report = ['applied' => false, 'dry_run' => $dryRun, 'counts' => $counts, 'errors' => $errors, 'rows' => $plan];
        if ($errors || $dryRun) return $report;

        // Join a caller's transaction rather than fail on a nested one (the
        // test runs inside one it rolls back).
        $own = !$conn->inTransaction();
        if ($own) $conn->beginTransaction();
        try {
            $ids = [];   // lower(code) => id, for every cost centre once written
            foreach ($existing as $k => $r) $ids[$k] = (int)$r['id'];

            $ins = $conn->prepare("INSERT INTO cost_centres (tenant_id, code, name, description, is_active) VALUES (?, ?, ?, ?, ?)");
            foreach ($incoming as $k => $n) {
                if ($n['was']) {
                    $set = ['code' => $n['code']];
                    if (isset($n['name']))                        $set['name'] = $n['name'];
                    if (array_key_exists('description', $n))      $set['description'] = $n['description'];
                    if (isset($n['is_active']))                   $set['is_active'] = $n['is_active'];
                    $cols = implode(', ', array_map(fn($c) => "$c = ?", array_keys($set)));
                    $conn->prepare("UPDATE cost_centres SET $cols WHERE id = ?")->execute(array_merge(array_values($set), [(int)$n['was']['id']]));
                } else {
                    $ins->execute([$tenantId, $n['code'], $n['name'], $n['description'] ?? null, $n['is_active'] ?? 1]);
                    $ids[$k] = (int)$conn->lastInsertId();
                }
            }
            // GH #160 Part B: owners and deputies, for new and existing rows alike.
            foreach ($incoming as $k => $n) {
                if (empty($n['people'])) continue;
                $cols = implode(', ', array_map(fn($c) => "$c = ?", array_keys($n['people'])));
                $conn->prepare("UPDATE cost_centres SET $cols WHERE id = ?")->execute(array_merge(array_values($n['people']), [$ids[$k]]));
            }
            // Parents second, once every code in the list has an id.
            $par = $conn->prepare("UPDATE cost_centres SET parent_id = ? WHERE id = ?");
            foreach ($incoming as $k => $n) {
                if (!array_key_exists('parent_code', $n)) continue;
                $pk = $parentOf[$k] ?? null;
                $par->execute([$pk === null ? null : $ids[$pk], $ids[$k]]);
            }
            // Observers last, once every cost centre has an id.
            foreach ($incoming as $k => $n) {
                if (array_key_exists('observers', $n)) self::writeObservers($conn, $ids[$k], $n['observers']);
            }
            if ($toDeactivate) {
                $conn->prepare("UPDATE cost_centres SET is_active = 0 WHERE tenant_id = ? AND id IN (" . implode(',', array_fill(0, count($toDeactivate), '?')) . ")")
                     ->execute(array_merge([$tenantId], $toDeactivate));
            }
            if ($own) $conn->commit();
        } catch (Throwable $e) {
            if ($own) $conn->rollBack();
            throw $e;
        }
        $report['applied'] = true;
        return $report;
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Owner and deputy (GH #160 Part B)
    // ─────────────────────────────────────────────────────────────────────────

    /** Have the owner columns been added (Database Verification since 5.10.0)? */
    // ======================================================================
    //  7.1: observers - People groups who may SEE what is charged to a cost centre
    // ======================================================================

    /** The People groups who observe EVERY cost centre (Controlling), comma-separated ids. */
    const OBSERVE_ALL_SETTING = 'cost_centre_observe_all_groups';

    /** Has Database Verification made cost_centre_observers? */
    public static function observersReady(PDO $conn): bool
    {
        static $ok = null;
        if ($ok === null) {
            try { $conn->query('SELECT 1 FROM cost_centre_observers LIMIT 0'); $ok = true; }
            catch (Throwable $e) { $ok = false; }
        }
        return $ok;
    }

    /**
     * The observer groups of some cost centres: [cost_centre_id => [{id, name, left}]] - a group
     * switched off since is kept and flagged (left), never silently dropped.
     *
     * @param int[] $ids
     */
    public static function observers(PDO $conn, array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids), fn($i) => $i > 0));
        if (!$ids || !self::observersReady($conn)) return [];
        $st = $conn->prepare("SELECT o.cost_centre_id, g.id, g.name, g.is_active FROM cost_centre_observers o JOIN knowledge_user_groups g ON g.id = o.group_id
                               WHERE o.cost_centre_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") ORDER BY g.name");
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['cost_centre_id']][] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'left' => !(int)$r['is_active']];
        return $out;
    }

    /**
     * Replace a cost centre's observer groups with this list. Only active groups may be added;
     * a group already there stays even if it has since been switched off (shown as left).
     *
     * @param int[] $groupIds
     */
    public static function setObservers(PDO $conn, ActorContext $actor, int $id, array $groupIds): void
    {
        if (!self::observersReady($conn)) throw new ServiceError('validation', 'invalid_field', 'Run Database Verification first.');
        self::load($conn, $actor, $id);   // 404s a cost centre in a company the caller cannot reach
        $want = array_values(array_unique(array_filter(array_map('intval', $groupIds), fn($i) => $i > 0)));
        $have = array_column(self::observers($conn, [$id])[$id] ?? [], 'id');
        $add = array_values(array_diff($want, $have));
        if ($add) {
            $st = $conn->prepare("SELECT id FROM knowledge_user_groups WHERE is_active = 1 AND id IN (" . implode(',', array_fill(0, count($add), '?')) . ")");
            $st->execute($add);
            $ok = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            if (count($ok) !== count($add)) throw new ServiceError('validation', 'invalid_field', 'One of those groups does not exist or is switched off.');
            $ins = $conn->prepare("INSERT IGNORE INTO cost_centre_observers (cost_centre_id, group_id) VALUES (?, ?)");
            foreach ($add as $g) $ins->execute([$id, $g]);
        }
        $remove = array_values(array_diff($have, $want));
        if ($remove) {
            $del = $conn->prepare("DELETE FROM cost_centre_observers WHERE cost_centre_id = ? AND group_id = ?");
            foreach ($remove as $g) $del->execute([$id, $g]);
        }
    }

    /**
     * Observer groups given by NAME (a spreadsheet's Observers column, the REST API) -> group ids.
     * Daniel's ask (31 Dec 2026): keep a long observer list up to date by import and API.
     *
     * Names are matched ignoring capitals; People group names are unique (uq_knowledge_user_groups_name).
     * A name that matches no group is refused, never guessed. A switched-off group may STAY where it
     * already observes (so re-importing an export changes nothing), but cannot be added.
     *
     * TRAP: names are split on semicolons and line breaks only, never commas - a group may be
     * called "Research, Teaching". The export joins with "; " so it reads back the same.
     *
     * @param mixed $v  "Research; Controlling", or an array of names (or group ids); blank = none
     * @param int[] $current  the groups observing it now
     * @return int[]  sorted group ids
     */
    public static function resolveObserverNames(PDO $conn, $v, array $current = []): array
    {
        if (!self::observersReady($conn)) {
            throw new ServiceError('validation', 'invalid_field', 'Run Database Verification first (System -> Database Verification) to give cost centres observers.');
        }
        $names = is_array($v) ? $v : preg_split('/[;\r\n]+/', (string)$v);
        $ids = [];
        foreach ($names as $name) {
            if (is_array($name) || is_object($name)) throw new ServiceError('validation', 'invalid_field', 'Observers must be a list of People group names.');
            // A JSON number is a group id; a string is always a name (a group may be called "2024").
            $byId = is_int($name);
            $name = trim((string)$name);
            if ($name === '') continue;
            $st = $conn->prepare('SELECT id, is_active FROM knowledge_user_groups WHERE ' . ($byId ? 'id = ?' : 'LOWER(name) = LOWER(?)'));
            $st->execute([$name]);
            $g = $st->fetch(PDO::FETCH_ASSOC);
            if (!$g) throw new ServiceError('validation', 'invalid_field', $byId ? "No People group has id {$name}." : "No People group is called {$name}. Make it in Tickets -> Users -> Groups first, or check the spelling.");
            $gid = (int)$g['id'];
            if (!(int)$g['is_active'] && !in_array($gid, array_map('intval', $current), true)) {
                throw new ServiceError('validation', 'invalid_field', "The People group {$name} is switched off, so it cannot be added as an observer.");
            }
            $ids[$gid] = $gid;
        }
        $ids = array_values($ids);
        sort($ids);
        return $ids;
    }

    /** Make a cost centre's observer groups exactly $want (ids already checked). */
    private static function writeObservers(PDO $conn, int $id, array $want): void
    {
        $have = array_column(self::observers($conn, [$id])[$id] ?? [], 'id');
        $ins = $conn->prepare("INSERT IGNORE INTO cost_centre_observers (cost_centre_id, group_id) VALUES (?, ?)");
        foreach (array_diff($want, $have) as $g) $ins->execute([$id, (int)$g]);
        $del = $conn->prepare("DELETE FROM cost_centre_observers WHERE cost_centre_id = ? AND group_id = ?");
        foreach (array_diff($have, $want) as $g) $del->execute([$id, (int)$g]);
    }

    /** The groups who observe every cost centre (ids of active groups). */
    public static function observeAllGroups(PDO $conn): array
    {
        $st = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $st->execute([self::OBSERVE_ALL_SETTING]);
        $ids = array_values(array_filter(array_map('intval', explode(',', (string)$st->fetchColumn())), fn($i) => $i > 0));
        if (!$ids) return [];
        $chk = $conn->prepare("SELECT id FROM knowledge_user_groups WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
        $chk->execute($ids);
        return array_map('intval', $chk->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Set the groups who observe every cost centre; groups that do not exist are dropped. */
    public static function setObserveAllGroups(PDO $conn, array $groupIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $groupIds), fn($i) => $i > 0)));
        if ($ids) {
            $st = $conn->prepare("SELECT id FROM knowledge_user_groups WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
            $st->execute($ids);
            $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            sort($ids);
        }
        $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
             ->execute([self::OBSERVE_ALL_SETTING, implode(',', $ids)]);
        return $ids;
    }

    /**
     * Which cost centres may this person observe? The rule the observers' view will use.
     *
     *   - null  = every cost centre (they are in an observe-all group);
     *   - [ids] = the cost centres one of their ACTIVE groups observes, and every cost centre
     *             beneath those (a parent's observer sees its children);
     *   - []    = none.
     *
     * Records with NO cost centre are never in an observer's list - only observe-all groups (and
     * administrators) see those, so the gap can be found and fixed.
     *
     * @param string $memberType  'analyst' or 'user' - People groups hold either (knowledge_user_group_members)
     */
    public static function observedCostCentreIds(PDO $conn, string $memberType, int $memberId): ?array
    {
        if ($memberId <= 0 || !self::observersReady($conn)) return [];
        $st = $conn->prepare("SELECT m.group_id FROM knowledge_user_group_members m JOIN knowledge_user_groups g ON g.id = m.group_id AND g.is_active = 1
                               WHERE m.member_type = ? AND m.member_id = ?");
        $st->execute([$memberType, $memberId]);
        $groups = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if (!$groups) return [];
        if (array_intersect($groups, self::observeAllGroups($conn))) return null;
        $st = $conn->prepare("SELECT DISTINCT cost_centre_id FROM cost_centre_observers WHERE group_id IN (" . implode(',', array_fill(0, count($groups), '?')) . ")");
        $st->execute($groups);
        $all = $frontier = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        for ($depth = 0; $frontier && $depth < 10; $depth++) {
            $st = $conn->prepare("SELECT id FROM cost_centres WHERE parent_id IN (" . implode(',', array_fill(0, count($frontier), '?')) . ")");
            $st->execute($frontier);
            $frontier = array_values(array_diff(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), $all));
            $all = array_merge($all, $frontier);
        }
        sort($all);
        return $all;
    }

    /**
     * Billing details (GH #614): whom a purchase order charged to this cost centre is billed to -
     * the organisation (or site) name and its billing address. Both optional; a cost centre with
     * none uses its parent's, so a department under a site needs nothing of its own.
     */
    public static function billingReady(PDO $conn): bool
    {
        static $ok = null;
        if ($ok === null) {
            try { $conn->query('SELECT billing_name, billing_address FROM cost_centres LIMIT 0'); $ok = true; }
            catch (Throwable $e) { $ok = false; }
        }
        return $ok;
    }

    /**
     * The billing columns to write, from whichever of billing_name / billing_address $in has.
     * Absent changes nothing; present but blank clears it.
     *
     * @return array<string,?string>  columns => value
     */
    public static function resolveBillingInput(PDO $conn, array $in): array
    {
        $set = [];
        foreach (['billing_name' => 150, 'billing_address' => 1000] as $k => $max) {
            if (!array_key_exists($k, $in)) continue;
            if (!self::billingReady($conn)) {
                throw new ServiceError('validation', 'invalid_field', 'Run Database Verification first (System -> Database Verification) to give cost centres billing details.');
            }
            // The address keeps its line breaks (it is printed line by line); other control characters go.
            $v = str_replace(["\r\n", "\r"], "\n", (string)$in[$k]);
            $v = trim(preg_replace($k === 'billing_address' ? '/[\x00-\x09\x0B-\x1F\x7F]+/' : '/[\x00-\x1F\x7F]+/', ' ', $v));
            if (mb_strlen($v) > $max) throw new ServiceError('validation', 'invalid_field', ($k === 'billing_name' ? 'The bill-to name' : 'The billing address') . " is longer than $max characters.");
            $set[$k] = $v === '' ? null : $v;
        }
        return $set;
    }

    /**
     * Whom a PO charged to this cost centre is billed to: its own billing details, or the nearest
     * parent's that has any (a department under a site). Null when none up the chain has any.
     * TRAP: name and address come from the SAME cost centre - mixing a child's name with a
     * parent's address would print a bill-to that exists nowhere.
     *
     * @return ?array{name: ?string, address: ?string, from_code: string, from_name: string}
     */
    public static function billTo(PDO $conn, ?int $costCentreId): ?array
    {
        if (!$costCentreId || !self::billingReady($conn)) return null;
        $st = $conn->prepare("SELECT id, code, name, parent_id, billing_name, billing_address FROM cost_centres WHERE id = ?");
        $seen = [];
        for ($id = $costCentreId; $id && !isset($seen[$id]) && count($seen) < 20; ) {
            $seen[$id] = true;
            $st->execute([$id]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) return null;
            if (trim((string)$r['billing_name']) !== '' || trim((string)$r['billing_address']) !== '') {
                return ['name' => $r['billing_name'], 'address' => $r['billing_address'], 'from_code' => (string)$r['code'], 'from_name' => (string)$r['name']];
            }
            $id = $r['parent_id'] !== null ? (int)$r['parent_id'] : 0;
        }
        return null;
    }

    public static function peopleReady(PDO $conn): bool
    {
        static $ok = null;
        if ($ok === null) {
            try { $conn->query('SELECT owner_user_id, owner_group_id, deputy_user_id FROM cost_centres LIMIT 0'); $ok = true; }
            catch (Throwable $e) { $ok = false; }
        }
        return $ok;
    }

    /**
     * The owner and deputy columns to write, from whichever of these keys $in has:
     *
     *   owner_user_id | owner_email     a person (users) - clears any owner group
     *   owner_group_id | owner_group    a people group, by id or name - clears any owner person
     *   deputy_user_id | deputy_email   a person
     *
     * A key that is ABSENT changes nothing; present but empty clears it. A named
     * person must be active and in the cost centre's own company (a person with no
     * company counts as the Default company's) - the rule approvals rely on, so
     * nothing can route across companies. People groups belong to the whole install.
     * An email or group that matches nothing is refused, never guessed.
     *
     * @param ?array $current  the cost centre as it is (null when new) - for the deputy-is-owner check
     * @return array<string,?int>  columns => value
     */
    public static function resolvePeopleInput(PDO $conn, int $tenantId, array $in, ?array $current): array
    {
        $has = fn(string ...$k) => (bool)array_intersect($k, array_keys($in));
        if (!$has('owner_user_id', 'owner_email', 'owner_group_id', 'owner_group', 'deputy_user_id', 'deputy_email')) return [];
        if (!self::peopleReady($conn)) {
            throw new ServiceError('validation', 'invalid_field', 'Run Database Verification first (System -> Database Verification) to give cost centres an owner.');
        }
        $set = [];
        $blank = fn($v) => $v === null || trim((string)$v) === '';
        if ($has('owner_user_id', 'owner_email')) {
            $v = array_key_exists('owner_user_id', $in) ? $in['owner_user_id'] : $in['owner_email'];
            $set['owner_user_id'] = $blank($v) ? null : self::resolvePerson($conn, $tenantId, $v, 'owner');
            if ($set['owner_user_id'] !== null) $set['owner_group_id'] = null;
        }
        if ($has('owner_group_id', 'owner_group')) {
            $v = array_key_exists('owner_group_id', $in) ? $in['owner_group_id'] : $in['owner_group'];
            $gid = $blank($v) ? null : self::resolveGroup($conn, $v);
            if ($gid !== null && ($set['owner_user_id'] ?? null) !== null) {
                throw new ServiceError('validation', 'invalid_field', 'An owner is a person or a people group, not both.');
            }
            $set['owner_group_id'] = $gid;
            if ($gid !== null) $set['owner_user_id'] = null;
        }
        if ($has('deputy_user_id', 'deputy_email')) {
            $v = array_key_exists('deputy_user_id', $in) ? $in['deputy_user_id'] : $in['deputy_email'];
            $set['deputy_user_id'] = $blank($v) ? null : self::resolvePerson($conn, $tenantId, $v, 'deputy');
        }
        $owner  = array_key_exists('owner_user_id', $set) ? $set['owner_user_id'] : ($current['owner_user_id'] ?? null);
        $deputy = array_key_exists('deputy_user_id', $set) ? $set['deputy_user_id'] : ($current['deputy_user_id'] ?? null);
        if ($owner !== null && $deputy !== null && (int)$owner === (int)$deputy) {
            throw new ServiceError('validation', 'invalid_field', 'The deputy must be someone other than the owner.');
        }
        return $set;
    }

    /** A person by id or email: active, and in the cost centre's company. */
    private static function resolvePerson(PDO $conn, int $tenantId, $v, string $role): int
    {
        $v = trim((string)$v);
        $byEmail = !ctype_digit($v);
        $st = $conn->prepare('SELECT id, tenant_id, is_active, email FROM users WHERE ' . ($byEmail ? 'LOWER(email) = LOWER(?)' : 'id = ?'));
        $st->execute([$v]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) {
            throw new ServiceError('validation', 'invalid_field', $byEmail ? "No person has the email address {$v} (the {$role})." : "Person {$v} not found (the {$role}).");
        }
        if (!(int)$u['is_active']) {
            throw new ServiceError('validation', 'invalid_field', "{$u['email']} has been deactivated, so cannot be the {$role}.");
        }
        $theirs = $u['tenant_id'] === null ? (int)getDefaultTenantId($conn) : (int)$u['tenant_id'];
        if ($theirs !== $tenantId) {
            throw new ServiceError('validation', 'invalid_field', "{$u['email']} belongs to another company, so cannot be the {$role} of this cost centre.");
        }
        return (int)$u['id'];
    }

    /** An active people group by id or exact name (ignoring capitals); an ambiguous name is refused. */
    private static function resolveGroup(PDO $conn, $v): int
    {
        $v = trim((string)$v);
        $st = $conn->prepare('SELECT id FROM knowledge_user_groups WHERE is_active = 1 AND ' . (ctype_digit($v) ? 'id = ?' : 'LOWER(name) = LOWER(?)'));
        $st->execute([$v]);
        $ids = $st->fetchAll(PDO::FETCH_COLUMN);
        if (!$ids) throw new ServiceError('validation', 'invalid_field', "No active people group is called {$v}.");
        if (count($ids) > 1) throw new ServiceError('validation', 'invalid_field', "More than one people group is called {$v} - rename one so the owner is clear.");
        return (int)$ids[0];
    }

    /**
     * The cost centres a person answers for, as owner or deputy - for their page and
     * the leaver flow. Owner through a people group is not listed (the group owns it).
     *
     * @return list<array{id:int,code:string,name:string,tenant_id:int,role:string}>
     */
    public static function responsibleFor(PDO $conn, int $userId): array
    {
        if (!self::peopleReady($conn) || $userId <= 0) return [];
        $st = $conn->prepare("SELECT id, code, name, tenant_id, is_active,
                                     CASE WHEN owner_user_id = ? THEN 'owner' ELSE 'deputy' END AS role
                                FROM cost_centres WHERE owner_user_id = ? OR deputy_user_id = ? ORDER BY code");
        $st->execute([$userId, $userId, $userId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Field rules
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Trimmed, never otherwise changed: "0010" stays "0010".
     *
     * @param mixed $v  the code as sent
     */
    public static function cleanCode($v): string
    {
        $v = trim((string)$v);
        if ($v === '') throw new ServiceError('validation', 'missing_field', 'A code is required.');
        if (preg_match('/[\x00-\x1F\x7F]/', $v)) throw new ServiceError('validation', 'invalid_field', 'The code contains a line break or other control character.');
        if (mb_strlen($v) > self::CODE_MAX) throw new ServiceError('validation', 'invalid_field', "Code {$v} is longer than " . self::CODE_MAX . " characters.");
        return $v;
    }

    /**
     * A cost centre name with control characters removed; throws when blank or too long.
     *
     * @param mixed $v  the name as sent
     */
    private static function cleanName($v): string
    {
        $v = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string)$v));
        if ($v === '') throw new ServiceError('validation', 'missing_field', 'A name is required.');
        if (mb_strlen($v) > self::NAME_MAX) throw new ServiceError('validation', 'invalid_field', 'The name is longer than ' . self::NAME_MAX . ' characters.');
        return $v;
    }

    /**
     * A cost centre description with control characters removed, or null when blank; throws when too long.
     *
     * @param mixed $v  the description as sent; blank gives null
     */
    private static function cleanDescription($v): ?string
    {
        $v = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', ' ', (string)$v));
        if ($v === '') return null;
        if (mb_strlen($v) > self::DESC_MAX) throw new ServiceError('validation', 'invalid_field', 'The description is longer than ' . self::DESC_MAX . ' characters.');
        return $v;
    }

    /**
     * true/false, 1/0, yes/no, y/n, active/inactive - what a spreadsheet or an ERP export says.
     *
     * @param mixed $v  a bool, 0/1, or a word such as yes, no, active, inactive (English or German)
     * @param string $field  the field name, used in the error message
     */
    public static function cleanBool($v, string $field): int
    {
        if (is_bool($v)) return $v ? 1 : 0;
        if (is_int($v) && ($v === 0 || $v === 1)) return $v;
        $s = mb_strtolower(trim((string)$v));
        // ja/nein/aktiv/inaktiv too: the import already reads German headings.
        if (in_array($s, ['1', 'true', 'yes', 'y', 'active', 'on', 'ja', 'j', 'aktiv'], true)) return 1;
        if (in_array($s, ['0', 'false', 'no', 'n', 'inactive', 'off', 'nein', 'inaktiv'], true)) return 0;
        throw new ServiceError('validation', 'invalid_field', "'{$v}' is not a valid value for {$field} - use Yes or No.");
    }

    /**
     * Throws the "code already used" conflict.
     *
     * @param string $code  the code that clashed, for the message
     */
    private static function codeTaken(string $code): void
    {
        throw new ServiceError('conflict', 'conflict', "Code {$code} is already used by another cost centre in this company. Codes are matched ignoring capitals.");
    }

    /**
     * Throws when another cost centre in the company has the same code, ignoring case.
     *
     * @param string $code  the code to check, compared ignoring case
     * @param ?int $exceptId  the cost centre allowed to hold it (the one being changed), or null
     */
    private static function assertCodeFree(PDO $conn, int $tenantId, string $code, ?int $exceptId): void
    {
        // The column's _ci collation makes = ignore case, matching the unique key.
        $st = $conn->prepare("SELECT id FROM cost_centres WHERE tenant_id = ? AND code = ?" . ($exceptId ? " AND id <> ?" : ''));
        $st->execute($exceptId ? [$tenantId, $code, $exceptId] : [$tenantId, $code]);
        if ($st->fetchColumn() !== false) self::codeTaken($code);
    }

    /**
     * parent_id or parent_code from the input -> a parent id or null, checked:
     * same company, not itself, not below itself.
     *
     * @param array $in  the request fields; parent_id, or parent_code within the same company - blank or 0 means top level
     * @param ?int $selfId  the cost centre being changed, for the loop check; null on create
     */
    private static function resolveParentInput(PDO $conn, int $tenantId, array $in, ?int $selfId): ?int
    {
        if (array_key_exists('parent_id', $in)) {
            $v = $in['parent_id'];
            if ($v === null || $v === '' || (string)$v === '0') return null;
            if (!is_numeric($v)) throw new ServiceError('validation', 'invalid_field', 'parent_id must be a number.');
            $st = $conn->prepare("SELECT id, tenant_id FROM cost_centres WHERE id = ?");
            $st->execute([(int)$v]);
        } elseif (array_key_exists('parent_code', $in)) {
            $v = trim((string)$in['parent_code']);
            if ($v === '') return null;
            $st = $conn->prepare("SELECT id, tenant_id FROM cost_centres WHERE tenant_id = ? AND code = ?");
            $st->execute([$tenantId, $v]);
        } else {
            return null;
        }
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p || (int)$p['tenant_id'] !== $tenantId) {
            throw new ServiceError('validation', 'invalid_field', 'The parent cost centre was not found in this company.');
        }
        $parentId = (int)$p['id'];
        if ($selfId !== null) {
            if ($parentId === $selfId) throw new ServiceError('validation', 'invalid_field', 'A cost centre cannot be its own parent.');
            // Walk up from the new parent; meeting ourselves means a loop.
            $up = $conn->prepare("SELECT parent_id FROM cost_centres WHERE id = ?");
            for ($at = $parentId, $hops = 0; $at !== null && $hops < 10000; $hops++) {
                $up->execute([$at]);
                $next = $up->fetchColumn();
                $at = ($next === false || $next === null) ? null : (int)$next;
                if ($at === $selfId) throw new ServiceError('validation', 'invalid_field', 'That parent is below this cost centre, which would make a loop.');
            }
        }
        return $parentId;
    }
}
