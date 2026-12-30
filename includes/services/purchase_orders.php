<?php
/**
 * Purchase orders - the service (7.0.0, stage 1 of discussion #559, wiki Purchase-Orders-Design).
 *
 * The ONE place a purchase order is read, written, numbered, linked and given its documents.
 * The screens (api/purchase-orders/*), the REST API (api/v1/resources/purchase_orders.php)
 * and the AI tools (includes/mcp/tools.php) all come through here, so none of them can see
 * or change more than another.
 *
 * WHO SEES WHAT
 *   - Module access to Purchase orders (System -> Modules) lets a person see POs - in the
 *     companies they can reach (allAccessibleTenantsFilter). @acelr22's secretary is exactly
 *     this: an analyst with only this module.
 *   - Cap::PURCHASE_ORDERS_REGISTER registers and edits; Cap::PURCHASE_ORDERS_DELETE deletes.
 *
 * A PO
 *   - direction: received (someone sent it to us) | issued (we sent it);
 *   - the other party: a supplier, a customer company (+ a person there), or a one-off
 *     organisation named on the PO (party_type other - @acelr22);
 *   - a status whose STAGE the module acts on (new | documents | approval | returned |
 *     rejected | approved | archived) - names are the team's own;
 *   - a number from the shared NumberingEngine (on by default: PO-2026-0001, yearly);
 *   - optional line items (a setting, off by default) - the total then adds up from them;
 *   - documents in a module-managed Files folder (FilesAcl::withManaged()) - the ORIGINAL is
 *     locked: a later file never replaces it (@acelr22: "the original PO is never overwritten").
 *
 * @wiki Purchase-Orders-Developer-Guide
 */

require_once __DIR__ . '/../service_context.php';
require_once __DIR__ . '/../tenancy.php';
require_once __DIR__ . '/../numbering_engine.php';
require_once __DIR__ . '/../money.php';
require_once __DIR__ . '/../cost_centre_assign.php';
require_once __DIR__ . '/../entity_links.php';   // entityLink() for linked records
require_once __DIR__ . '/../rbac.php';
require_once __DIR__ . '/../approvals.php';      // 7.0.0 stage 2: the approval engine (POs are a subject)
require_once __DIR__ . '/purchase_order_tax.php'; // 7.0.0 stage 3: tax rates and the net/tax/gross split
require_once __DIR__ . '/purchase_order_budgets.php'; // 7.0.0 stage 3: budgets (#533)

final class PurchaseOrdersService
{
    // 7.0.0 stage 3 (#533): ordered (sent to the supplier) and delivered (it arrived) - an
    // issued PO's life after approval, and what budgets count as committed and spent.
    // Discussion #603: part_delivered (some of it has arrived - still awaiting the rest) and
    // closed (Completed: nothing more to do, e.g. the invoice is paid). In the order a PO lives them.
    public const STAGES = ['new', 'documents', 'approval', 'returned', 'rejected', 'approved', 'ordered', 'part_delivered', 'delivered', 'closed', 'archived'];
    /** Awaiting delivery: sent to the supplier, not all of it here yet (#603). */
    public const DELIVERY_STAGES = ['ordered', 'part_delivered'];
    /**
     * The Dashboard's tiles, in their order (#603: each can be switched off - Settings ->
     * General -> Dashboard tiles). 'approval' is the group of one tile per In approval status.
     */
    public const DASHBOARD_TILES = ['mine', 'open', 'received', 'new', 'approval', 'returned', 'overdue', 'approved', 'ordered', 'delivered', 'closed'];
    /** The meanings a tile counts - with none of them in use, and nothing in it, a tile hides itself (#603). */
    private const TILE_STAGES = ['new' => ['new', 'documents'], 'returned' => ['returned'], 'approved' => ['approved'],
                                 'ordered' => ['ordered', 'part_delivered'], 'delivered' => ['delivered'], 'closed' => ['closed']];
    /** The stages a PO is "waiting" in - what Overdue counts. */
    public const WAITING_STAGES = ['new', 'documents', 'approval', 'returned'];
    public const DIRECTIONS = ['received', 'issued'];
    public const PARTY_TYPES = ['supplier', 'customer', 'other'];
    /** What a PO can be linked to in stage 1, and where each lives. */
    public const LINK_TYPES = [
        'ticket'           => ['module' => 'tickets',  'table' => 'tickets',           'label' => "CONCAT(ticket_number, ' - ', COALESCE(subject, ''))", 'tenant' => 'tenant_id', 'find' => 'ticket_number'],
        'change'           => ['module' => 'changes',  'table' => 'changes',           'label' => "CONCAT('CHG-', id, ' - ', title)",                     'tenant' => 'tenant_id', 'find' => null],
        'project'          => ['module' => 'projects', 'table' => 'projects',          'label' => 'name',                                                 'tenant' => 'tenant_id', 'find' => 'number'],
        'asset'            => ['module' => 'assets',   'table' => 'assets',            'label' => "COALESCE(NULLIF(asset_tag, ''), hostname)",            'tenant' => 'tenant_id', 'find' => 'asset_tag'],
        // 7.0.0 stage 3: a delivery into consumable stock made from a line (Stock on the line).
        'consumable_delivery' => ['module' => 'assets', 'table' => 'consumable_deliveries', 'label' => "CONCAT('Delivery ', id, IF(order_ref IS NULL OR order_ref = '', '', CONCAT(' - ', order_ref)))", 'tenant' => 'tenant_id', 'find' => null],
        'software_licence' => ['module' => 'software', 'table' => 'software_licences', 'label' => "(SELECT display_name FROM software_inventory_apps a WHERE a.id = software_licences.app_id)", 'tenant' => null, 'find' => null],
    ];

    // ---------------------------------------------------------------- readiness

    /** True once Database Verification has added the tables. */
    public static function ready(PDO $conn): bool
    {
        static $ready = null;
        if ($ready !== null) return $ready;
        try {
            $conn->query("SELECT original_item_id, status_changed_datetime, party_name FROM purchase_orders LIMIT 0");
            $conn->query("SELECT managed_module FROM files_folders LIMIT 0");
            return $ready = true;
        } catch (Throwable $e) {
            return $ready = false;
        }
    }

    private static function need(PDO $conn): void
    {
        if (!self::ready($conn)) throw new ServiceError('validation', 'not_ready', 'Run System -> Database Verification first.');
    }

    // ---------------------------------------------------------------- settings

    /** The module's own settings and their defaults (numbering ones are in numberingProfile()). */
    public static function defaults(): array
    {
        return [
            'po_lines_enabled'     => '0',     // line items - off: a total only (@acelr22)
            'po_default_currency'  => '',      // '' = the install's currency
            'po_dir_code_received' => 'RCV',
            'po_dir_code_issued'   => 'ISS',
            'po_overdue_days'      => '5',     // working days in a waiting status
            'po_approval_restart'  => '0',     // 7.0.0 stage 2: a returned PO carries on from the step that returned it; '1' = from step 1
            'po_after_approval'    => 'lock',  // 7.0.0 slice 6: lock what it was approved on ('lock'), or allow changes with a warning ('warn') - Ed: a setting
            'po_record_on_reject'  => '1',     // 7.0.0 slice 6: write a signed record when a PO is rejected too - Ed: a setting
            'po_calendar_deliveries' => '0',   // 7.0.0: expected deliveries on the Calendar - off: the Calendar is open to everybody
            'po_portal_documents'  => '0',     // 7.0.0 stage 2: people approving on the portal may download the PO's documents (Ed: a setting, off)
            'po_amounts_entered'   => 'net',   // 7.0.0 stage 3: amounts are typed net (or 'gross', tax included) - stamped on each PO
            // 7.0.0 stage 3 - budgets (#533; wiki Purchase-Orders-Design "Stage 3"), each a setting:
            'po_budget_year_month' => '1',     // the budget year starts on this month...
            'po_budget_year_day'   => '1',     // ...and day (default 1 January; #533 would pick 1 June)
            'po_budget_over'       => 'warn',  // going over: warn, or 'block'
            'po_budget_commit'     => 'approved', // a PO counts once approved, or once 'ordered'
            'po_budget_counts'     => 'net',   // budgets count net, or 'gross'
            // 7.0.0 stage 3 slice 4 - an issued PO sent to its supplier:
            'po_send_mailbox_id'   => '0',     // the mailbox it is sent from (0 = none chosen: Send explains what to set up)
            'po_send_logo'         => '1',     // your own logo on it (System -> Branding), or none
            'po_send_terms'        => '',      // your terms, printed under the totals
            'po_received_qty'      => '0',     // 7.0.0 stage 3: record how many of each line arrived (off: delivered or not)
            'po_finished_at'       => 'delivered', // #603: a PO stops counting as open once Delivered, or only once Completed
            'po_dashboard_tiles'   => '',      // #603: the Dashboard tiles switched off (JSON list of DASHBOARD_TILES keys); '' = every tile
            'po_other_orgs'        => '1',     // #603: other organisations on a PO (a reseller, the manufacturer...) - on: nothing shows until one is added
            // 7.0.0 stage 4 - the PO assistant (wiki Purchase-Orders-Design "Stage 4"):
            'po_ai_documents'      => '0',     // let it read a supplier's quote or invoice - off: sending one to the AI is a disclosure
            'po_assistant_memory'  => 'person', // one conversation per person per PO, or 'po' - one the team shares
        ];
    }

    public static function settings(PDO $conn): array
    {
        $raw = self::defaults();
        try {
            $keys = array_keys($raw);
            $st = $conn->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN (" . implode(',', array_fill(0, count($keys), '?')) . ")");
            $st->execute($keys);
            foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) if ($v !== null) $raw[$k] = (string)$v;
        } catch (Throwable $e) { /* defaults */ }
        $cur = Money::normalise($raw['po_default_currency']) ?: Money::defaultCurrency();
        return [
            'lines_enabled'     => $raw['po_lines_enabled'] === '1',
            'default_currency'  => $cur,
            'dir_code_received' => $raw['po_dir_code_received'] !== '' ? $raw['po_dir_code_received'] : 'RCV',
            'dir_code_issued'   => $raw['po_dir_code_issued'] !== '' ? $raw['po_dir_code_issued'] : 'ISS',
            'overdue_days'      => max(1, min(90, (int)$raw['po_overdue_days'])),
            'approval_restart'  => $raw['po_approval_restart'] === '1',
            'portal_documents'  => $raw['po_portal_documents'] === '1',
            'calendar_deliveries' => $raw['po_calendar_deliveries'] === '1',
            'after_approval'    => $raw['po_after_approval'] === 'warn' ? 'warn' : 'lock',
            'record_on_reject'  => $raw['po_record_on_reject'] !== '0',
            'amounts_entered'   => $raw['po_amounts_entered'] === 'gross' ? 'gross' : 'net',
            'budget_year_month' => max(1, min(12, (int)$raw['po_budget_year_month'])),
            'budget_year_day'   => max(1, min(31, (int)$raw['po_budget_year_day'])),
            'budget_over'       => $raw['po_budget_over'] === 'block' ? 'block' : 'warn',
            'budget_commit'     => $raw['po_budget_commit'] === 'ordered' ? 'ordered' : 'approved',
            'budget_counts'     => $raw['po_budget_counts'] === 'gross' ? 'gross' : 'net',
            'send_mailbox_id'   => max(0, (int)$raw['po_send_mailbox_id']),
            'send_logo'         => $raw['po_send_logo'] !== '0',
            'send_terms'        => (string)$raw['po_send_terms'],
            'received_qty'      => $raw['po_received_qty'] === '1',
            'finished_at'       => $raw['po_finished_at'] === 'closed' ? 'closed' : 'delivered',
            'dashboard_hidden'  => self::tileList($raw['po_dashboard_tiles']),
            'other_orgs'        => $raw['po_other_orgs'] !== '0',
            'ai_documents'      => $raw['po_ai_documents'] === '1',
            'assistant_memory'  => $raw['po_assistant_memory'] === 'po' ? 'po' : 'person',
        ];
    }

    /**
     * Saves the General tab. Every value is checked here - the tab has no setting_keys in
     * its manifest, so this is the only way in.
     */
    public static function saveSettings(PDO $conn, array $in): array
    {
        $code = function ($v, string $what): string {
            $v = strtoupper(trim((string)$v));
            if (!preg_match('/^[A-Z0-9]{1,8}$/', $v)) throw new ServiceError('validation', 'invalid_field', "The code for $what is 1 to 8 letters or numbers.");
            return $v;
        };
        $vals = [];
        if (array_key_exists('lines_enabled', $in)) $vals['po_lines_enabled'] = !empty($in['lines_enabled']) ? '1' : '0';
        if (array_key_exists('default_currency', $in)) {
            $c = Money::normalise($in['default_currency']);
            if ($in['default_currency'] !== '' && !$c) throw new ServiceError('validation', 'invalid_field', 'Choose a currency from the list.');
            $vals['po_default_currency'] = $c ?: '';
        }
        if (array_key_exists('dir_code_received', $in)) $vals['po_dir_code_received'] = $code($in['dir_code_received'], 'received');
        if (array_key_exists('dir_code_issued', $in)) $vals['po_dir_code_issued'] = $code($in['dir_code_issued'], 'issued');
        if (array_key_exists('overdue_days', $in)) {
            $d = (int)$in['overdue_days'];
            if ($d < 1 || $d > 90) throw new ServiceError('validation', 'invalid_field', 'Overdue after is 1 to 90 working days.');
            $vals['po_overdue_days'] = (string)$d;
        }
        if (array_key_exists('approval_restart', $in)) $vals['po_approval_restart'] = !empty($in['approval_restart']) ? '1' : '0';
        if (array_key_exists('portal_documents', $in)) $vals['po_portal_documents'] = !empty($in['portal_documents']) ? '1' : '0';
        if (array_key_exists('calendar_deliveries', $in)) $vals['po_calendar_deliveries'] = !empty($in['calendar_deliveries']) ? '1' : '0';
        if (array_key_exists('after_approval', $in)) $vals['po_after_approval'] = $in['after_approval'] === 'warn' ? 'warn' : 'lock';
        if (array_key_exists('record_on_reject', $in)) $vals['po_record_on_reject'] = !empty($in['record_on_reject']) ? '1' : '0';
        if (array_key_exists('amounts_entered', $in)) $vals['po_amounts_entered'] = $in['amounts_entered'] === 'gross' ? 'gross' : 'net';
        if (array_key_exists('budget_year_month', $in) || array_key_exists('budget_year_day', $in)) {
            $m = (int)($in['budget_year_month'] ?? 1); $d = (int)($in['budget_year_day'] ?? 1);
            if ($m < 1 || $m > 12 || $d < 1 || $d > 31 || !checkdate($m, $d, 2024)) throw new ServiceError('validation', 'invalid_field', 'Choose the day the budget year starts on.');
            $vals['po_budget_year_month'] = (string)$m; $vals['po_budget_year_day'] = (string)$d;
        }
        if (array_key_exists('budget_over', $in)) $vals['po_budget_over'] = $in['budget_over'] === 'block' ? 'block' : 'warn';
        if (array_key_exists('budget_commit', $in)) $vals['po_budget_commit'] = $in['budget_commit'] === 'ordered' ? 'ordered' : 'approved';
        if (array_key_exists('budget_counts', $in)) $vals['po_budget_counts'] = $in['budget_counts'] === 'gross' ? 'gross' : 'net';
        if (array_key_exists('send_mailbox_id', $in)) {
            $mb = (int)$in['send_mailbox_id'];
            if ($mb) {
                $chk = $conn->prepare("SELECT 1 FROM target_mailboxes WHERE id = ? AND is_active = 1");
                $chk->execute([$mb]);
                if (!$chk->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'Choose a mailbox from the list.');
            }
            $vals['po_send_mailbox_id'] = (string)$mb;
        }
        if (array_key_exists('send_logo', $in)) $vals['po_send_logo'] = !empty($in['send_logo']) ? '1' : '0';
        if (array_key_exists('received_qty', $in)) $vals['po_received_qty'] = !empty($in['received_qty']) ? '1' : '0';
        if (array_key_exists('finished_at', $in)) $vals['po_finished_at'] = $in['finished_at'] === 'closed' ? 'closed' : 'delivered';
        if (array_key_exists('dashboard_hidden', $in)) $vals['po_dashboard_tiles'] = json_encode(self::tileList($in['dashboard_hidden']));
        if (array_key_exists('other_orgs', $in)) $vals['po_other_orgs'] = !empty($in['other_orgs']) ? '1' : '0';
        if (array_key_exists('ai_documents', $in)) $vals['po_ai_documents'] = !empty($in['ai_documents']) ? '1' : '0';
        if (array_key_exists('assistant_memory', $in)) $vals['po_assistant_memory'] = $in['assistant_memory'] === 'po' ? 'po' : 'person';
        if (array_key_exists('send_terms', $in)) {
            // Plain text - printed into the PDF as text, never read as HTML.
            $terms = str_replace("\r\n", "\n", trim((string)$in['send_terms']));
            if (mb_strlen($terms) > 4000) throw new ServiceError('validation', 'invalid_field', 'The terms are up to 4,000 characters.');
            $vals['po_send_terms'] = $terms;
        }
        self::writeSettings($conn, $vals);
        if (array_key_exists('po_calendar_deliveries', $vals)) self::syncCalendar($conn);
        return self::settings($conn);
    }

    /** A list of Dashboard tile keys, kept to the known ones (stored JSON, or an array from the screen). */
    private static function tileList($v): array
    {
        if (is_string($v)) $v = $v === '' ? [] : (json_decode($v, true) ?: []);
        return is_array($v) ? array_values(array_intersect(self::DASHBOARD_TILES, array_map('strval', $v))) : [];
    }

    /** Every company's own Dashboard tile choice: tenant_id => hidden keys, or null = the install's (#603). */
    public static function companyDashboardTiles(PDO $conn): array
    {
        $out = [];
        try {
            foreach ($conn->query("SELECT tenant_id, dashboard_tiles FROM purchase_order_company_settings WHERE dashboard_tiles IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(int)$r['tenant_id']] = self::tileList((string)$r['dashboard_tiles']);
            }
        } catch (Throwable $e) { /* before Database Verification: the install's for everyone */ }
        return $out;
    }

    /** Saves companies' own tile choices. @param array $rows  [{tenant_id, hidden: [keys] | null (= the install's)}] */
    public static function saveCompanyDashboardTiles(PDO $conn, array $rows): void
    {
        $up = $conn->prepare("INSERT INTO purchase_order_company_settings (tenant_id, dashboard_tiles) VALUES (?, ?)
                              ON DUPLICATE KEY UPDATE dashboard_tiles = VALUES(dashboard_tiles)");
        foreach ($rows as $r) {
            $tid = (int)($r['tenant_id'] ?? 0);
            $chk = $conn->prepare("SELECT 1 FROM tenants WHERE id = ?");
            $chk->execute([$tid]);
            if (!$chk->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'Choose companies from the list.');
            $up->execute([$tid, array_key_exists('hidden', $r) && is_array($r['hidden']) ? json_encode(self::tileList($r['hidden'])) : null]);
        }
    }

    public static function writeSettings(PDO $conn, array $vals): void
    {
        $st = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        foreach ($vals as $k => $v) $st->execute([$k, $v]);
    }

    // ---------------------------------------------------------------- numbering

    /** Purchase orders' profile for the shared NumberingEngine (includes/numbering_engine.php). */
    public static function numberingProfile(): array
    {
        return [
            'settings'   => ['enabled' => 'po_number_enabled', 'format' => 'po_number_format',
                             'separator' => 'po_number_separator', 'scope' => 'po_number_scope',
                             'reset' => 'po_number_reset', 'year' => 'po_number_year'],
            // ON by default, unlike Projects: every PO needs a number from the first one.
            'defaults'   => [
                'po_number_enabled'   => '1',
                'po_number_format'    => '[{"t":"text","v":"PO"},{"t":"year"},{"t":"seq","digits":4}]',
                'po_number_separator' => '-',
                'po_number_scope'     => 'all',
                'po_number_reset'     => 'yearly',
                'po_number_year'      => 'issued',
            ],
            'lists'      => 'purchase_order_number_lists',
            'values'     => 'purchase_order_number_list_values',
            'chosen'     => 'purchase_order_number_values',
            'record_col' => 'purchase_order_id',
            'counters'   => 'purchase_order_number_counters',
            'records'    => 'purchase_orders',
            'number_col' => 'number',
            'issued_col' => 'number_issued_datetime',
            'date_col'   => 'po_date',
            'select_extra' => ['direction'],
            // The direction as a part of the number, with the team's own codes. Scoped: a
            // received and an issued PO count separately when the direction is in the number.
            'extra'      => [
                'dir' => [
                    'scoped'  => true,
                    'example' => 'RCV',
                    'code'    => function (PDO $conn, array $row): string {
                        $s = self::settings($conn);
                        return ($row['direction'] ?? '') === 'issued' ? $s['dir_code_issued'] : $s['dir_code_received'];
                    },
                ],
            ],
            'noun'       => 'purchase order',
        ];
    }

    // ---------------------------------------------------------------- statuses

    /**
     * Every status. Discussion #603 (answer 2a - one shared list, tailored per company): each
     * also says whose it is (tenant_id: NULL = shared by every company, set = one company's own)
     * and which companies hide it (hidden_in - a shared one only, kept in tenant_config_hidden
     * as entity_type 'po_status', the add + hide model ticket types and asset statuses use).
     * statusesFor() is one company's list.
     */
    public static function statuses(PDO $conn, bool $activeOnly = false): array
    {
        $own = self::statusCompaniesReady($conn);
        try {
            $rows = $conn->query("SELECT id, name, stage, colour, is_default, display_order, is_active" . ($own ? ', tenant_id' : ', NULL AS tenant_id') . ",
                                         (SELECT COUNT(*) FROM purchase_orders po WHERE po.status_id = s.id) AS in_use
                                    FROM purchase_order_statuses s ORDER BY display_order, id")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
        $hidden = [];
        if ($own) {
            try {
                foreach ($conn->query("SELECT entity_id, tenant_id FROM tenant_config_hidden WHERE entity_type = 'po_status'")->fetchAll(PDO::FETCH_ASSOC) as $h) {
                    $hidden[(int)$h['entity_id']][] = (int)$h['tenant_id'];
                }
            } catch (Throwable $e) { /* no hide layer yet: nothing hidden */ }
        }
        $out = [];
        foreach ($rows as $r) {
            if ($activeOnly && !(int)$r['is_active']) continue;
            $out[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'stage' => $r['stage'], 'colour' => $r['colour'],
                      'is_default' => (bool)$r['is_default'], 'display_order' => (int)$r['display_order'],
                      'is_active' => (bool)$r['is_active'], 'in_use' => (int)$r['in_use'],
                      'tenant_id' => $r['tenant_id'] !== null ? (int)$r['tenant_id'] : null,
                      'hidden_in' => $hidden[(int)$r['id']] ?? []];
        }
        return $out;
    }

    /** Has Database Verification added statuses per company (#603)? */
    public static function statusCompaniesReady(PDO $conn): bool
    {
        static $known = null;
        if ($known !== null) return $known;
        try { $conn->query("SELECT tenant_id FROM purchase_order_statuses LIMIT 0"); return $known = true; }
        catch (Throwable $e) { return $known = false; }
    }

    /**
     * The statuses ONE company uses (#603): the shared ones it has not hidden, and its own.
     * TRAP: every status a PO is MOVED to (send -> Ordered, receiving, approvals, a new PO's
     * default) comes from here with the PO's company - never the first row of the whole table,
     * or a company that hid "Ordered" for its own "Placed with supplier" gets the shared one.
     *
     * @param ?int $tenantId  the PO's company; null = the Default company
     * @param ?int $keep  a status that stays in the list although hidden - the one the PO has now
     */
    public static function statusesFor(PDO $conn, ?int $tenantId, bool $activeOnly = true, ?int $keep = null): array
    {
        $all = self::statuses($conn, $activeOnly);
        if (!isMultiTenant($conn)) return $all;   // one company: the whole list, as before
        $tid = $tenantId ?: getDefaultTenantId($conn);
        return array_values(array_filter($all, function ($s) use ($tid, $keep) {
            if ($keep && $s['id'] === $keep) return true;
            return $s['tenant_id'] === null ? !in_array($tid, $s['hidden_in'], true) : $s['tenant_id'] === $tid;
        }));
    }

    /** The stages a PO can be marked Completed from (GH #614): approved and everything after, up to delivered. */
    public const COMPLETABLE_STAGES = ['approved', 'ordered', 'part_delivered', 'delivered'];

    /**
     * The status Complete would move this PO to - its company's first status meaning Completed -
     * or null when the PO cannot be completed now (not yet approved, already finished) or the
     * company has no such status. The PO page offers Complete only when this is not null.
     *
     * @return ?array{id: int, name: string}
     */
    public static function completeStatus(PDO $conn, int $id): ?array
    {
        $po = self::summaryRow($conn, $id);
        if (!$po || !in_array($po['stage'], self::COMPLETABLE_STAGES, true)) return null;
        foreach (self::statusesFor($conn, $po['tenant_id'] !== null ? (int)$po['tenant_id'] : null) as $s) {
            if ($s['stage'] === 'closed') return ['id' => (int)$s['id'], 'name' => (string)$s['name']];
        }
        return null;
    }

    /**
     * Marks a PO Completed (GH #614: "how do we close a PO once the purchasing is finished?").
     * One click on the PO page instead of Edit -> Status. Goes through save(), so the history,
     * the delivered date, budgets and workflows see an ordinary status change.
     */
    public static function complete(PDO $conn, ActorContext $ctx, int $id): void
    {
        self::mustSee($conn, $ctx, $id);
        $to = self::completeStatus($conn, $id);
        if (!$to) {
            $po = self::summaryRow($conn, $id);
            throw new ServiceError('validation', 'invalid_field', $po && in_array($po['stage'], self::COMPLETABLE_STAGES, true)
                ? 'There is no status meaning Completed for this company - add one in Purchase orders -> Settings -> Statuses.'
                : 'Only an approved, ordered or delivered purchase order can be marked completed.');
        }
        self::save($conn, $ctx, ['status_id' => $to['id']], $id);
    }

    /** The first status in use with this meaning in a PO's company, or null when it has none. */
    public static function statusIdFor(PDO $conn, string $stage, ?int $tenantId): ?int
    {
        foreach (self::statusesFor($conn, $tenantId) as $s) if ($s['stage'] === $stage) return $s['id'];
        return null;
    }

    /**
     * Adds or changes a status. #603: a new one with tenant_id is that company's own (the
     * Statuses tab with a company chosen); a status keeps its owner when changed. Only a shared
     * status can be the default - a company's own one would leave every other company without.
     *
     * @param ?int $id  null adds
     */
    public static function saveStatus(PDO $conn, array $in, ?int $id = null): int
    {
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 60) throw new ServiceError('validation', 'invalid_field', 'A status needs a name of up to 60 characters.');
        $stage = (string)($in['stage'] ?? 'new');
        if (!in_array($stage, self::STAGES, true)) throw new ServiceError('validation', 'invalid_field', 'Choose what the status means from the list.');
        $colour = (string)($in['colour'] ?? '');
        if ($colour !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $colour)) $colour = '';
        $active = !array_key_exists('is_active', $in) || !empty($in['is_active']) ? 1 : 0;
        $order = (int)($in['display_order'] ?? 0);
        if ($id) {
            // Discussion #603: never take a status out of use - or give it another meaning -
            // while the approvals depend on it.
            $was = $conn->prepare("SELECT stage, is_active FROM purchase_order_statuses WHERE id = ?");
            $was->execute([$id]);
            $w = $was->fetch(PDO::FETCH_ASSOC);
            if ($w && (int)$w['is_active'] === 1 && (!$active || $w['stage'] !== $stage)) {
                $why = self::statusNeededBy($conn, $id, (string)$w['stage']);
                if ($why !== null) throw new ServiceError('conflict', 'in_use', $why);
            }
            $conn->prepare("UPDATE purchase_order_statuses SET name = ?, stage = ?, colour = ?, is_active = ?, display_order = ? WHERE id = ?")
                 ->execute([$name, $stage, $colour ?: null, $active, $order, $id]);
        } else {
            $owner = (int)($in['tenant_id'] ?? 0) ?: null;
            if ($owner) {
                if (!self::statusCompaniesReady($conn)) throw new ServiceError('validation', 'not_ready', 'Run System -> Database Verification first.');
                $t = $conn->prepare("SELECT 1 FROM tenants WHERE id = ?");
                $t->execute([$owner]);
                if (!$t->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'Choose a company from the list.');
            }
            if (!$order) $order = (int)$conn->query("SELECT COALESCE(MAX(display_order), 0) + 10 FROM purchase_order_statuses")->fetchColumn();
            $conn->prepare("INSERT INTO purchase_order_statuses (name, stage, colour, is_active, display_order" . ($owner ? ', tenant_id' : '') . ") VALUES (?, ?, ?, ?, ?" . ($owner ? ', ?' : '') . ")")
                 ->execute(array_merge([$name, $stage, $colour ?: null, $active, $order], $owner ? [$owner] : []));
            $id = (int)$conn->lastInsertId();
        }
        $mine = self::statusCompaniesReady($conn) ? $conn->query("SELECT tenant_id FROM purchase_order_statuses WHERE id = " . (int)$id)->fetchColumn() : null;
        if (!empty($in['is_default']) && ($mine === null || $mine === false)) {
            $conn->exec("UPDATE purchase_order_statuses SET is_default = 0");
            $conn->prepare("UPDATE purchase_order_statuses SET is_default = 1, is_active = 1 WHERE id = ?")->execute([$id]);
        }
        return $id;
    }

    /**
     * Why a status cannot be taken out of use, or null when it can (discussion #603: "prevent
     * administrators from disabling stages that are required for an active workflow").
     *   - an ACTIVE approval chain names it for one of its steps - each step shows the PO in
     *     its own status (Awaiting supervisor approval...), and a status out of use would make
     *     the step quietly fall back to another one;
     *   - it is the last status in use with a meaning the approvals move POs to (in approval,
     *     approved, returned, rejected) while any chain is active.
     * The meanings after approval (Ordered, Partially delivered, Delivered, Completed) are
     * optional on purpose: a team that only registers, approves and completes switches the
     * rest off. Nothing is ever deleted by switching a status off - its POs keep it.
     *
     * @param string $stage  the status's meaning as it is now
     * @param ?int $tenantId  #603: hiding it from ONE company - "the last one" counts that company's list
     */
    public static function statusNeededBy(PDO $conn, int $id, string $stage, ?int $tenantId = null): ?string
    {
        try {
            $chains = $conn->query("SELECT name, steps FROM approval_chains WHERE subject_type = 'purchase_order' AND is_active = 1")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return null;   // approvals not set up (before Database Verification)
        }
        foreach ($chains as $c) {
            foreach ((json_decode((string)$c['steps'], true) ?: []) as $i => $step) {
                if ((int)($step['status_id'] ?? 0) === $id) {
                    return 'The approval chain "' . $c['name'] . '" uses this status for step ' . ($i + 1) . '. Choose another status for that step first (Settings -> Approvals).';
                }
            }
        }
        if ($chains && in_array($stage, ['approval', 'approved', 'returned', 'rejected'], true)) {
            if ($tenantId !== null) {
                $left = count(array_filter(self::statusesFor($conn, $tenantId), function ($s) use ($stage, $id) { return $s['stage'] === $stage && $s['id'] !== $id; }));
            } else {
                $others = $conn->prepare("SELECT COUNT(*) FROM purchase_order_statuses WHERE stage = ? AND is_active = 1 AND id <> ?");
                $others->execute([$stage, $id]);
                $left = (int)$others->fetchColumn();
            }
            if ($left === 0) {
                $names = ['approval' => 'In approval', 'approved' => 'Approved', 'returned' => 'Returned for corrections', 'rejected' => 'Rejected'];
                return 'Approvals need a status in use that means "' . $names[$stage] . '", and this is the last one. Add another first, or switch the approval chains off.';
            }
        }
        return null;
    }

    public static function deleteStatus(PDO $conn, int $id): void
    {
        $st = $conn->prepare("SELECT COUNT(*) FROM purchase_orders WHERE status_id = ?");
        $st->execute([$id]);
        if ((int)$st->fetchColumn() > 0) throw new ServiceError('conflict', 'in_use', 'POs use this status - switch it off instead, or move them to another status first.');
        // #603: nor while the approvals depend on it.
        $was = $conn->prepare("SELECT stage, is_active FROM purchase_order_statuses WHERE id = ?");
        $was->execute([$id]);
        $w = $was->fetch(PDO::FETCH_ASSOC);
        if ($w && (int)$w['is_active'] === 1) {
            $why = self::statusNeededBy($conn, $id, (string)$w['stage']);
            if ($why !== null) throw new ServiceError('conflict', 'in_use', $why);
        }
        $conn->prepare("DELETE FROM purchase_order_statuses WHERE id = ?")->execute([$id]);
        try { $conn->prepare("DELETE FROM tenant_config_hidden WHERE entity_type = 'po_status' AND entity_id = ?")->execute([$id]); } catch (Throwable $e) { /* no hide layer */ }
    }

    /**
     * Hides a SHARED status from one company, or shows it again (#603, answer 2a). Nothing
     * else changes: POs of that company already in it keep it (statusesFor's $keep), and the
     * other companies still see it. Refused while that company's approvals depend on it - the
     * same rule as switching it off (statusNeededBy).
     */
    public static function hideStatus(PDO $conn, int $id, int $tenantId, bool $hidden): void
    {
        if (!self::statusCompaniesReady($conn)) throw new ServiceError('validation', 'not_ready', 'Run System -> Database Verification first.');
        $st = $conn->prepare("SELECT stage, tenant_id FROM purchase_order_statuses WHERE id = ?");
        $st->execute([$id]);
        $s = $st->fetch(PDO::FETCH_ASSOC);
        if (!$s) throw new ServiceError('not_found', 'not_found', 'That status no longer exists.');
        if ($s['tenant_id'] !== null) throw new ServiceError('validation', 'invalid_field', 'Only a shared status is hidden from a company - a company\'s own one is switched off or deleted.');
        $t = $conn->prepare("SELECT 1 FROM tenants WHERE id = ?");
        $t->execute([$tenantId]);
        if (!$t->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'Choose a company from the list.');
        if ($hidden) {
            $why = self::statusNeededBy($conn, $id, (string)$s['stage'], $tenantId);
            if ($why !== null) throw new ServiceError('conflict', 'in_use', $why);
            $conn->prepare("INSERT IGNORE INTO tenant_config_hidden (tenant_id, entity_type, entity_id) VALUES (?, 'po_status', ?)")->execute([$tenantId, $id]);
        } else {
            $conn->prepare("DELETE FROM tenant_config_hidden WHERE tenant_id = ? AND entity_type = 'po_status' AND entity_id = ?")->execute([$tenantId, $id]);
        }
    }

    /** A new PO's status: the default, else the company's first (#603: a company may hide the default). */
    private static function defaultStatusId(PDO $conn, ?int $tenantId = null): ?int
    {
        $list = self::statusesFor($conn, $tenantId);
        foreach ($list as $s) if ($s['is_default']) return $s['id'];
        return $list ? $list[0]['id'] : null;
    }

    // ---------------------------------------------------------------- visibility

    /**
     * SQL + args limiting `po` to the companies this reader can reach (NULL = the Default
     * company): the analyst's own, narrowed to $narrow when given - an API key's list
     * (ActorContext::companyScope). readerCompanySql() is the one rule REST, MCP and the
     * screens share. TRAP: $narrow only ever NARROWS; it is cut back to the analyst's own
     * companies there, so no caller can hand this more.
     */
    private static function scopeSql(PDO $conn, int $analystId, ?array $narrow = null): array
    {
        return readerCompanySql($conn, ['analyst_id' => $analystId, 'company_scope' => $narrow], 'po.tenant_id');
    }

    /** May this reader see this PO? Module access and company (narrowed by $narrow), nothing else. */
    public static function canSee(PDO $conn, int $analystId, int $poId, ?array $narrow = null): bool
    {
        if ($poId <= 0 || !analystCanAccessModule($conn, $analystId, 'purchase-orders')) return false;
        [$sql, $args] = self::scopeSql($conn, $analystId, $narrow);
        $st = $conn->prepare("SELECT 1 FROM purchase_orders po WHERE po.id = ?" . $sql);
        $st->execute(array_merge([$poId], $args));
        return (bool)$st->fetchColumn();
    }

    private static function mustSee(PDO $conn, ActorContext $ctx, int $poId): void
    {
        if (self::isWorkflow($ctx)) {
            // The workflow engine has already checked the PO is in the run's company
            // (assertRecordInRunCompany) - here it only has to exist.
            $st = $conn->prepare("SELECT 1 FROM purchase_orders WHERE id = ?");
            $st->execute([$poId]);
            if ($st->fetchColumn()) return;
        } elseif (self::canSee($conn, $ctx->actorId, $poId, $ctx->companyScope)) {
            return;
        }
        throw new ServiceError('not_found', 'not_found', 'Purchase order not found.');
    }

    /**
     * A workflow action (7.0.0 slice 7): the engine acts as nobody (actor 0, source
     * 'workflow') after checking the record is in the run's company.
     *
     * TRAP: only the engine builds this context (WorkflowEngine::taskActionContext()) -
     * never a REST key or a session. Every other rule still applies to it: a PO waiting
     * for approval, or locked after approval, refuses a status change exactly as on screen.
     */
    private static function isWorkflow(ActorContext $ctx): bool
    {
        return $ctx->source === 'workflow' && $ctx->actorId === 0;
    }

    // ---------------------------------------------------------------- reading

    /** The SELECT behind the list, a PO's page, the REST API and the AI tools. */
    private static function baseSelect(PDO $conn): string
    {
        // 7.0.0 stage 2: Requested by and Category, once Database Verification has added them.
        $s2 = self::stage2Ready($conn);
        return "SELECT po.*,"
            . ($s2 ? " pcat.name AS category_name, COALESCE(NULLIF(rq.preferred_name, ''), rq.display_name, rq.email) AS requested_by_name," : "")
            . (PurchaseOrderTax::ready($conn) ? " ptr.tax_rate_name," : "")   // 7.0.0 stage 3
            . (PurchaseOrderBudgets::ready($conn) ? " pb.code AS budget_code, pb.name AS budget_name," : "")
            . " s.name AS status_name, s.stage AS status_stage, s.colour AS status_colour,
                       sp.legal_name AS supplier_legal_name, sp.trading_name AS supplier_trading_name,
                       " . self::supplierCustomerNumberCol($conn) . " AS supplier_customer_number,
                       ct.name AS customer_name, COALESCE(NULLIF(cu.preferred_name, ''), cu.display_name, cu.email) AS customer_person,
                       cc.code AS cost_centre_code, cc.name AS cost_centre_name,
                       c.title AS contract_title,
                       a.full_name AS registered_by_name
                  FROM purchase_orders po
                  LEFT JOIN purchase_order_statuses s ON s.id = po.status_id
                  LEFT JOIN suppliers sp ON sp.id = po.supplier_id
                  LEFT JOIN tenants ct ON ct.id = po.customer_tenant_id
                  LEFT JOIN users cu ON cu.id = po.customer_user_id
                  LEFT JOIN cost_centres cc ON cc.id = po.cost_centre_id
                  LEFT JOIN contracts c ON c.id = po.contract_id
                  LEFT JOIN analysts a ON a.id = po.registered_by_analyst_id"
            . ($s2 ? " LEFT JOIN purchase_order_categories pcat ON pcat.id = po.category_id LEFT JOIN users rq ON rq.id = po.requested_by_user_id" : "")
            . (PurchaseOrderTax::ready($conn) ? " LEFT JOIN (SELECT id AS tr_id, name AS tax_rate_name FROM purchase_order_tax_rates) ptr ON ptr.tr_id = po.tax_rate_id" : "")
            . (PurchaseOrderBudgets::ready($conn) ? " LEFT JOIN purchase_order_budgets pb ON pb.id = po.budget_id" : "");
    }

    /**
     * #601: the supplier's customer number for us - read from the supplier, never stored on
     * the PO, so changing it on the supplier changes every PO. NULL before Database Verification.
     */
    private static function supplierCustomerNumberCol(PDO $conn): string
    {
        require_once __DIR__ . '/../tenancy.php';
        return tenancyColumnExists($conn, 'suppliers', 'customer_number') ? 'sp.customer_number' : 'NULL';
    }

    /** One row as the screens and APIs see it. */
    private static function shape(array $r, int $overdueDays): array
    {
        $party = $r['party_type'] === 'supplier'
            ? ($r['supplier_trading_name'] ?: $r['supplier_legal_name'])
            : ($r['party_type'] === 'customer' ? trim(($r['customer_name'] ?? '') . ($r['customer_person'] ? ' - ' . $r['customer_person'] : '')) : $r['party_name']);
        $since = $r['status_changed_datetime'] ?: $r['created_datetime'];
        $waiting = in_array($r['status_stage'], self::WAITING_STAGES, true);
        $days = $waiting && $since ? self::workingDaysSince($since) : null;
        return [
            'id'              => (int)$r['id'],
            'number'          => $r['number'] ?: ('PO #' . (int)$r['id']),
            'has_number'      => (string)$r['number'] !== '',
            'direction'       => $r['direction'],
            'party_type'      => $r['party_type'],
            'party'           => (string)$party,
            'supplier_id'     => $r['supplier_id'] !== null ? (int)$r['supplier_id'] : null,
            // #601: only for a supplier PO - the number this supplier knows us by.
            'supplier_customer_number' => $r['party_type'] === 'supplier' && ($r['supplier_customer_number'] ?? '') !== '' ? (string)$r['supplier_customer_number'] : null,
            'customer_tenant_id' => $r['customer_tenant_id'] !== null ? (int)$r['customer_tenant_id'] : null,
            'customer_user_id' => $r['customer_user_id'] !== null ? (int)$r['customer_user_id'] : null,
            'party_name'      => $r['party_name'],
            'their_reference' => $r['their_reference'],
            'po_date'         => $r['po_date'],
            'title'           => $r['title'],
            'notes'           => $r['notes'],
            'currency'        => $r['currency'],
            'total'           => $r['total'] !== null ? (float)$r['total'] : null,
            'status_id'       => $r['status_id'] !== null ? (int)$r['status_id'] : null,
            'status'          => $r['status_name'],
            'stage'           => $r['status_stage'],
            'status_colour'   => $r['status_colour'],
            'waiting_days'    => $days,
            'overdue'         => $days !== null && $days > $overdueDays,
            'cost_centre_id'  => $r['cost_centre_id'] !== null ? (int)$r['cost_centre_id'] : null,
            'cost_centre'     => $r['cost_centre_code'] !== null ? trim($r['cost_centre_code'] . ' ' . $r['cost_centre_name']) : null,
            'contract_id'     => $r['contract_id'] !== null ? (int)$r['contract_id'] : null,
            'contract'        => $r['contract_title'],
            'tenant_id'       => $r['tenant_id'] !== null ? (int)$r['tenant_id'] : null,
            'registered_by'   => $r['registered_by_name'],
            'requested_by_user_id' => isset($r['requested_by_user_id']) ? (int)$r['requested_by_user_id'] : null,
            'requested_by'    => $r['requested_by_name'] ?? null,
            'category_id'     => isset($r['category_id']) ? (int)$r['category_id'] : null,
            'category'        => $r['category_name'] ?? null,
            'expected_delivery_date' => $r['expected_delivery_date'] ?? null,
            // 7.0.0 stage 3: tax - NULLs when none was applied (total is then what was typed).
            'tax_rate_id'     => isset($r['tax_rate_id']) ? (int)$r['tax_rate_id'] : null,
            'tax_rate'        => $r['tax_rate_name'] ?? null,
            'tax_percent'     => isset($r['tax_percent']) ? (float)$r['tax_percent'] : null,
            'total_net'       => isset($r['total_net']) ? (float)$r['total_net'] : null,
            'total_tax'       => isset($r['total_tax']) ? (float)$r['total_tax'] : null,
            'prices_include_tax' => isset($r['prices_include_tax']) ? (bool)$r['prices_include_tax'] : null,
            'actual_cost'     => isset($r['actual_cost']) ? (float)$r['actual_cost'] : null,   // 7.0.0 stage 3 (#533): gross
            'actual_net'      => isset($r['actual_net']) ? (float)$r['actual_net'] : null,
            'delivered_date'  => $r['delivered_date'] ?? null,
            'budget_id'       => isset($r['budget_id']) ? (int)$r['budget_id'] : null,   // 7.0.0 stage 3
            'budget'          => isset($r['budget_id']) ? trim(($r['budget_code'] ?? '') . ' ' . ($r['budget_name'] ?? '')) : null,
            'created'         => $r['created_datetime'],
            'updated'         => $r['updated_datetime'],
        ];
    }

    /** Mon-Fri days since a UTC datetime - what "overdue" is measured in. */
    public static function workingDaysSince(string $utc): int
    {
        try {
            $from = new DateTimeImmutable(substr($utc, 0, 10), new DateTimeZone('UTC'));
            $to = new DateTimeImmutable('today', new DateTimeZone('UTC'));
        } catch (Throwable $e) {
            return 0;
        }
        $n = 0;
        for ($d = $from->modify('+1 day'); $d <= $to && $n < 400; $d = $d->modify('+1 day')) {
            if ((int)$d->format('N') <= 5) $n++;
        }
        return $n;
    }

    /**
     * The list, with filters: q (number, their number, party, title, notes, line text),
     * status_id, stage, tile (a dashboard tile), direction, supplier_id, cost_centre_id,
     * contract_id, from, to (po_date), overdue (1), limit, offset.
     *
     * Tile and overdue are computed from the shaped row, so they cannot be applied in
     * the SQL WHERE. Fetch and filter the complete result BEFORE slicing it: filtering
     * one SQL page afterwards makes older matches unreachable and can return an empty
     * list even when the dashboard tile counts matches across the whole install. The
     * existing ROWS_CAP still bounds the filtered path.
     */
    public static function list(PDO $conn, ActorContext $ctx, array $f = []): array
    {
        return self::listWithMeta($conn, $ctx, $f)['rows'];
    }

    /**
     * The list plus whether a filtered fetch found rows beyond ROWS_CAP. The
     * ordinary list() shape stays unchanged for its many callers; capped here
     * describes the fetch-all safety bound, not the requested limit/offset window.
     * has_more is known for the filtered path and null for an unprobed SQL window.
     *
     * @return array{rows: list<array>, capped: bool, has_more: bool|null}
     */
    public static function listWithMeta(PDO $conn, ActorContext $ctx, array $f = []): array
    {
        // PR #621: a tile of '0' or an array is a filter (that matches nothing), never "no tile" -
        // empty() would read the string '0' as no filter and show every PO.
        $hasTile = array_key_exists('tile', $f) && $f['tile'] !== null && $f['tile'] !== '';
        if (empty($f['overdue']) && !$hasTile) {
            // The SQL window has not looked beyond itself; the REST adapter
            // probes one row when it needs to distinguish full from capped.
            return ['rows' => self::listPage($conn, $ctx, $f), 'capped' => false, 'has_more' => null];
        }

        $limit  = max(1, min(500, (int)($f['limit'] ?? 200)));
        $offset = max(0, (int)($f['offset'] ?? 0));
        [$rows, $capped] = self::allRows($conn, $ctx, $f);
        return [
            'rows' => array_slice($rows, $offset, $limit),
            'capped' => $capped,
            // This path already holds the complete filtered result (up to the
            // safety cap), so it need not be fetched again for a boundary probe.
            'has_more' => count($rows) > $offset + $limit,
        ];
    }

    /** Apply the filters which need a shaped row, after the raw SQL pages are complete. */
    private static function filterListRows(PDO $conn, ActorContext $ctx, array $rows, array $f): array
    {
        if (!empty($f['overdue'])) {
            $rows = array_values(array_filter($rows, function ($r) { return $r['overdue']; }));
        }
        if (!array_key_exists('tile', $f) || $f['tile'] === null || $f['tile'] === '') return $rows;
        $tile = is_scalar($f['tile']) ? (string)$f['tile'] : '';   // An array is invalid, never "no filter".
        if ($tile === 'mine') {
            // Waiting on me is asked of the approval engine, never stored on the PO.
            $mine = self::waitingOn($conn, $ctx->actorId);
            $rows = array_values(array_filter($rows, function ($r) use ($mine) { return in_array($r['id'], $mine, true); }));
        } else {
            $fin = self::settings($conn)['finished_at'];
            $rows = array_values(array_filter($rows, function ($r) use ($tile, $fin) { return self::inTile($r, $tile, $fin); }));
        }
        return $rows;
    }

    /** One raw SQL page. Post-filters are deliberately handled by list()/allRows(). */
    private static function listPage(PDO $conn, ActorContext $ctx, array $f = []): array
    {
        self::need($conn);
        [$scope, $args] = self::scopeSql($conn, $ctx->actorId, $ctx->companyScope);
        $where = '1=1' . $scope;
        if (($q = trim((string)($f['q'] ?? ''))) !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $where .= " AND (po.number LIKE ? OR po.their_reference LIKE ? OR po.title LIKE ? OR po.notes LIKE ? OR po.party_name LIKE ?
                          OR sp.legal_name LIKE ? OR sp.trading_name LIKE ? OR ct.name LIKE ?
                          OR EXISTS (SELECT 1 FROM purchase_order_lines l WHERE l.purchase_order_id = po.id AND l.description LIKE ?)"
                    // #603: and by the other organisations on it
                    . (PurchaseOrderParties::ready($conn) ? " OR EXISTS (SELECT 1 FROM purchase_order_parties pp LEFT JOIN suppliers ps ON ps.id = pp.supplier_id
                                     WHERE pp.purchase_order_id = po.id AND (pp.name LIKE ? OR ps.legal_name LIKE ? OR ps.trading_name LIKE ?))" : "") . ")";
            array_push($args, $like, $like, $like, $like, $like, $like, $like, $like, $like);
            if (PurchaseOrderParties::ready($conn)) array_push($args, $like, $like, $like);
        }
        // 7.1: cost_centre_id 'none' = the POs with no cost centre, so they can be found and fixed.
        if (($f['cost_centre_id'] ?? null) === 'none') { $where .= ' AND po.cost_centre_id IS NULL'; unset($f['cost_centre_id']); }
        // GH #614: cc_children - a cost centre AND the ones under it (a site with its departments), as the
        // list and the Dashboard ask. Without it (the REST API, reports) cost_centre_id means that one alone.
        if (!empty($f['cc_children']) && (int)($f['cost_centre_id'] ?? 0) > 0) {
            $ids = self::costCentreTree($conn, (int)$f['cost_centre_id']);
            $where .= ' AND po.cost_centre_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            array_push($args, ...$ids);
            unset($f['cost_centre_id']);
        }
        foreach (['status_id' => 'po.status_id', 'supplier_id' => 'po.supplier_id', 'cost_centre_id' => 'po.cost_centre_id', 'contract_id' => 'po.contract_id'] as $k => $col) {
            if (!empty($f[$k])) { $where .= " AND $col = ?"; $args[] = (int)$f[$k]; }
        }
        if (!empty($f['stage']) && in_array($f['stage'], self::STAGES, true)) { $where .= " AND s.stage = ?"; $args[] = $f['stage']; }
        if (!empty($f['direction']) && in_array($f['direction'], self::DIRECTIONS, true)) { $where .= " AND po.direction = ?"; $args[] = $f['direction']; }
        // 7.0.0 stage 4: one supplier's POs - the assistant's duplicate check and supplier history.
        if (!empty($f['supplier_id'])) { $where .= " AND po.supplier_id = ?"; $args[] = (int)$f['supplier_id']; }
        // 7.0.0: one organisation's POs (the list's From / to links) - a customer company, or a one-off by its name.
        if (!empty($f['customer_tenant_id'])) { $where .= " AND po.party_type = 'customer' AND po.customer_tenant_id = ?"; $args[] = (int)$f['customer_tenant_id']; }
        if (isset($f['party_name']) && trim((string)$f['party_name']) !== '') { $where .= " AND po.party_type = 'other' AND po.party_name = ?"; $args[] = trim((string)$f['party_name']); }
        // #637 (discussion): From / To on whichever date was chosen - the PO date unless date_field
        // names another. TRAP: the column comes from this fixed list, never from the request, because
        // it goes into the SQL as it is; a column Database Verification has not added yet falls back
        // to the PO date. A From or To that is not a date is ignored rather than matching nothing.
        $dateCols = ['po_date' => 'po.po_date', 'created' => 'DATE(po.created_datetime)'];
        if (self::deliveryReady($conn)) $dateCols['expected'] = 'po.expected_delivery_date';
        if (self::deliveryCostReady($conn)) $dateCols['delivered'] = 'po.delivered_date';
        $dateCol = $dateCols[(string)($f['date_field'] ?? 'po_date')] ?? 'po.po_date';
        $isDay = function ($v) { return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', substr($v, 0, 10)) ? substr($v, 0, 10) : null; };
        if (($from = $isDay($f['from'] ?? null)) !== null) { $where .= " AND $dateCol >= ?"; $args[] = $from; }
        if (($to = $isDay($f['to'] ?? null)) !== null) { $where .= " AND $dateCol <= ?"; $args[] = $to; }
        $limit = max(1, min(500, (int)($f['limit'] ?? 200)));
        $offset = max(0, (int)($f['offset'] ?? 0));
        $st = $conn->prepare(self::baseSelect($conn) . " WHERE $where ORDER BY po.created_datetime DESC, po.id DESC LIMIT $limit OFFSET $offset");
        $st->execute($args);
        $days = self::settings($conn)['overdue_days'];
        return array_map(function ($r) use ($days) { return self::shape($r, $days); }, $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * The dashboard tiles @acelr22 asked for. Supervisor and manager approval are told apart
     * by STATUS, because both are the approval stage: the tiles list each approval-stage
     * status on its own ("Awaiting supervisor approval", "Awaiting manager approval" - or
     * whatever the team calls theirs).
     */
    public static function dashboard(PDO $conn, ActorContext $ctx, array $f = []): array
    {
        [$rows, $capped] = self::allRows($conn, $ctx, self::costCentreFilter($f));   // every PO, not just the latest 500 (GH #614: of one cost centre, when chosen)
        $settings = self::settings($conn);
        // #603: whose tile choice and statuses - the company this person is working in (its own
        // choice, else the install's); in the all-companies view, the install's.
        $tid = null;
        if (isMultiTenant($conn) && !isActiveTenantAll($conn)) $tid = getActiveTenantId($conn, $ctx->actorId);
        $hidden = $settings['dashboard_hidden'];
        if ($tid) { $own = self::companyDashboardTiles($conn); if (array_key_exists($tid, $own)) $hidden = $own[$tid]; }
        $statuses = $tid ? self::statusesFor($conn, $tid) : self::statuses($conn, true);
        $inUse = array_unique(array_column($statuses, 'stage'));
        $finishedAt = $settings['finished_at'];
        $tiles = [];
        foreach (self::DASHBOARD_TILES as $k) {
            if (in_array($k, $hidden, true)) continue;
            if ($k === 'mine') {
                if (!self::stage2Ready($conn) || !approvalsReady($conn)) continue;
                // 7.0.0 stage 2: the POs whose current step this person may decide, first.
                $mine = self::waitingOn($conn, $ctx->actorId);
                $tiles[] = ['key' => 'mine', 'count' => count(array_filter($rows, function ($r) use ($mine) { return in_array($r['id'], $mine, true); }))];
            } elseif ($k === 'approval') {
                // One tile per In approval status: supervisor and manager approval told apart.
                foreach ($statuses as $s) {
                    if ($s['stage'] !== 'approval') continue;
                    $tiles[] = ['key' => 'status:' . $s['id'], 'label' => $s['name'], 'count' => count(array_filter($rows, function ($r) use ($s) { return $r['status_id'] === $s['id']; }))];
                }
            } else {
                // #603: open = waiting, approved or on its way (Settings -> General says whether
                // Delivered is finished); ordered / delivered / completed tell the rest apart.
                $n = count(array_filter($rows, function ($r) use ($k, $finishedAt) { return self::inTile($r, $k, $finishedAt); }));
                // A tile for a meaning with no status in use, and nothing in it, says nothing - hide it.
                if ($n === 0 && isset(self::TILE_STAGES[$k]) && !array_intersect(self::TILE_STAGES[$k], $inUse)) continue;
                $tiles[] = ['key' => $k, 'count' => $n];
            }
        }
        return ['tiles' => $tiles, 'overdue_days' => $settings['overdue_days'], 'capped' => $capped];
    }

    /**
     * Is a PO in this stage still OPEN (discussion #603)? Rejected, Completed and Archived never
     * are. Delivered is finished by default (what the dashboard has always counted), or still
     * open until someone marks it Completed - the "finished when" setting (Settings -> General).
     * TRAP: every "open" count asks this - the dashboard figure and the AI tools disagreed
     * about Delivered until #603 made them one rule.
     *
     * @param string $finishedAt  settings()['finished_at']: 'delivered' or 'closed'
     */
    public static function isOpenStage(?string $stage, string $finishedAt): bool
    {
        if (in_array($stage, ['rejected', 'closed', 'archived'], true)) return false;
        return !($stage === 'delivered' && $finishedAt !== 'closed');
    }

    private static function inTile(array $r, string $tile, string $finishedAt = 'delivered'): bool
    {
        if (preg_match('/\Astatus:(\d+)\z/', $tile, $m)) return $r['status_id'] === (int)$m[1];
        switch ($tile) {
            case 'open':      return self::isOpenStage($r['stage'], $finishedAt);   // #603
            case 'delivered': return $r['stage'] === 'delivered';
            case 'closed':    return $r['stage'] === 'closed';
            case 'received': return $r['direction'] === 'received';
            case 'new':      return in_array($r['stage'], ['new', 'documents'], true);
            case 'approval': return $r['stage'] === 'approval';
            case 'returned': return $r['stage'] === 'returned';
            case 'overdue':  return $r['overdue'];
            case 'approved': return $r['stage'] === 'approved';
            case 'ordered':  return in_array($r['stage'], self::DELIVERY_STAGES, true);   // #603: and partially delivered
        }
        return false;   // An unknown or malformed key must not silently disable the filter.
    }

    /**
     * One PO as the list shows it (no lines, links or documents), or NULL when it does not
     * exist or this analyst may not see it - one answer for both, deliberately. For the
     * record preview and anything else that only has an analyst id, not an ActorContext.
     */
    public static function summary(PDO $conn, int $analystId, int $id): ?array
    {
        if (!self::canSee($conn, $analystId, $id)) return null;
        $st = $conn->prepare(self::baseSelect($conn) . " WHERE po.id = ?");
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? self::shape($r, self::settings($conn)['overdue_days']) : null;
    }

    /** One PO with its lines, links, documents and history. */
    public static function get(PDO $conn, ActorContext $ctx, int $id): array
    {
        self::need($conn);
        self::mustSee($conn, $ctx, $id);
        $st = $conn->prepare(self::baseSelect($conn) . " WHERE po.id = ?");
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new ServiceError('not_found', 'not_found', 'Purchase order not found.');
        $po = self::shape($r, self::settings($conn)['overdue_days']);
        $po['lines'] = self::lines($conn, $id);
        $po['links'] = self::links($conn, $ctx, $id);
        $po['documents'] = self::documents($conn, $id, $r['files_folder_id'] !== null ? (int)$r['files_folder_id'] : null, $r['original_item_id'] !== null ? (int)$r['original_item_id'] : null);
        $po['numbering_values'] = NumberingEngine::valuesFor($conn, self::numberingProfile(), $id);
        $po['budget_check'] = PurchaseOrderBudgets::checkPo($conn, $id);   // 7.0.0 stage 3: what is left, with and without it
        // #603 part 1: the supplier's contacts (with the PO's main contact) and the other organisations.
        $po['main_contact_id'] = isset($r['main_contact_id']) && $r['main_contact_id'] !== null ? (int)$r['main_contact_id'] : null;
        $po['contacts'] = $r['party_type'] === 'supplier' && $r['supplier_id'] ? PurchaseOrderParties::contacts($conn, (int)$r['supplier_id'], $po['main_contact_id']) : [];
        $po['parties'] = PurchaseOrderParties::forPo($conn, $id);
        // GH #614: whom it is billed to - its cost centre's billing details, or the nearest parent's.
        require_once __DIR__ . '/cost_centres.php';
        $po['bill_to'] = CostCentresService::billTo($conn, $po['cost_centre_id'] ?? null);
        return $po;
    }

    public static function lines(PDO $conn, int $id): array
    {
        $tax = PurchaseOrderTax::ready($conn);
        $s5 = self::linesReady($conn);
        $st = $conn->prepare("SELECT id, line_no, description, quantity, unit_price, line_total"
            . ($tax ? ", tax_rate_id, tax_percent, line_net, line_tax" : "") . ($s5 ? ", received_qty" : "") . " FROM purchase_order_lines WHERE purchase_order_id = ? ORDER BY line_no, id");
        $st->execute([$id]);
        // 7.0.0 stage 3: what was made from each line - assets, and quantities booked into stock.
        $made = [];
        if ($s5) {
            $m = $conn->prepare("SELECT line_id, entity_type, COUNT(*) AS n, COALESCE(SUM(quantity), 0) AS q FROM purchase_order_links WHERE purchase_order_id = ? AND line_id IS NOT NULL GROUP BY line_id, entity_type");
            $m->execute([$id]);
            foreach ($m->fetchAll(PDO::FETCH_ASSOC) as $r) $made[(int)$r['line_id']][$r['entity_type']] = $r['entity_type'] === 'asset' ? (int)$r['n'] : (float)$r['q'];
        }
        return array_map(function ($l) use ($made) {
            return ['id' => (int)$l['id'], 'line_no' => (int)$l['line_no'], 'description' => $l['description'], 'quantity' => (float)$l['quantity'],
                    'received_qty' => isset($l['received_qty']) ? (float)$l['received_qty'] : null,
                    'assets_made' => $made[(int)$l['id']]['asset'] ?? 0, 'stock_booked' => $made[(int)$l['id']]['consumable_delivery'] ?? 0,
                    'unit_price' => (float)$l['unit_price'], 'line_total' => (float)$l['line_total'],
                    // 7.0.0 stage 3 - NULLs when the line has no tax
                    'tax_rate_id' => isset($l['tax_rate_id']) ? (int)$l['tax_rate_id'] : null,
                    'tax_percent' => isset($l['tax_percent']) ? (float)$l['tax_percent'] : null,
                    'line_net' => isset($l['line_net']) ? (float)$l['line_net'] : null,
                    'line_tax' => isset($l['line_tax']) ? (float)$l['line_tax'] : null];
        }, $st->fetchAll(PDO::FETCH_ASSOC));
    }

    // ---------------------------------------------------------------- writing

    /**
     * Registers (id null) or changes a PO. Returns its id. Every field is checked here.
     *
     * @param array $in  direction, party_type, supplier_id | customer_tenant_id (+ customer_user_id) |
     *                   party_name, their_reference, po_date, title, notes, currency, total,
     *                   status_id, cost_centre_id, contract_id, lines [{description, quantity, unit_price, tax_rate_id}],
     *                   numbering [list_id => value_id], tax_rate_id (7.0.0 stage 3, line items off)
     *
     * 7.0.0 stage 3: with a tax rate, `total` (and a line's unit price) is the amount AS TYPED -
     * net, or gross when the PO's prices include tax (prices_include_tax, stamped from
     * Settings -> Tax rates) - and the stored `total` becomes the gross. See purchase_order_tax.php.
     */
    public static function save(PDO $conn, ActorContext $ctx, array $in, ?int $id = null): int
    {
        self::need($conn);
        $before = null;
        if ($id) {
            self::mustSee($conn, $ctx, $id);
            $st = $conn->prepare("SELECT * FROM purchase_orders WHERE id = ?");
            $st->execute([$id]);
            $before = $st->fetch(PDO::FETCH_ASSOC);
        }
        $cur = $before ?: [];
        $get = function (string $k, $default = null) use ($in, $cur) { return array_key_exists($k, $in) ? $in[$k] : ($cur[$k] ?? $default); };

        $tenantId = $before ? ($before['tenant_id'] !== null ? (int)$before['tenant_id'] : getDefaultTenantId($conn)) : getActiveTenantId($conn, $ctx->actorId);
        if (!$before && isMultiTenant($conn)) {
            // 7.0.0 (REST): a caller may name the company; it must be one this reader reaches -
            // for an API key, one in the key's own list as well as its analyst's.
            $reach = readerCompanyScope($conn, $ctx->actorId, $ctx->companyScope);
            $want = (int)$get('company_id', 0);
            if ($want) {
                $chk = $conn->prepare("SELECT 1 FROM tenants WHERE id = ?");
                $chk->execute([$want]);
                if (!$chk->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'That company is not one you can add purchase orders to.');
                $tenantId = $want;
            }
            if ($reach !== null && !in_array((int)$tenantId, $reach, true)) {
                if ($want || !$reach) throw new ServiceError('validation', 'invalid_field', 'That company is not one you can add purchase orders to.');
                $tenantId = $reach[0];   // the active company is outside the key's list: its first company
            }
        }

        $title = trim((string)$get('title', ''));
        if ($title === '' || mb_strlen($title) > 255) throw new ServiceError('validation', 'invalid_field', 'A purchase order needs a title of up to 255 characters.');
        $direction = (string)$get('direction', 'received');
        if (!in_array($direction, self::DIRECTIONS, true)) throw new ServiceError('validation', 'invalid_field', 'Choose received or issued.');

        $partyType = (string)$get('party_type', 'supplier');
        if (!in_array($partyType, self::PARTY_TYPES, true)) throw new ServiceError('validation', 'invalid_field', 'Choose who the other party is.');
        $supplierId = $customerTenant = $customerUser = null;
        $partyName = null;
        if ($partyType === 'supplier') {
            $supplierId = (int)$get('supplier_id', 0);
            $chk = $conn->prepare("SELECT 1 FROM suppliers WHERE id = ?");
            $chk->execute([$supplierId]);
            if (!$supplierId || !$chk->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'Choose the supplier.');
        } elseif ($partyType === 'customer') {
            $customerTenant = (int)$get('customer_tenant_id', 0);
            if (!$customerTenant || !analystCanAccessTenant($conn, $ctx->actorId, $customerTenant)) throw new ServiceError('validation', 'invalid_field', 'Choose the customer company.');
            $cu = (int)$get('customer_user_id', 0);
            if ($cu) {
                $chk = $conn->prepare("SELECT 1 FROM users WHERE id = ? AND tenant_id = ?");
                $chk->execute([$cu, $customerTenant]);
                if (!$chk->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'That person is not in the customer company.');
                $customerUser = $cu;
            }
        } else {
            $partyName = trim((string)$get('party_name', ''));
            if ($partyName === '' || mb_strlen($partyName) > 255) throw new ServiceError('validation', 'invalid_field', 'Type the organisation\'s name.');
        }

        $ref = trim((string)$get('their_reference', ''));
        if (mb_strlen($ref) > 100) throw new ServiceError('validation', 'invalid_field', 'Their PO number is up to 100 characters.');
        $date = (string)$get('po_date', '');
        if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', substr($date, 0, 10))) throw new ServiceError('validation', 'invalid_field', 'The date is not a date.');
        $date = $date !== '' ? substr($date, 0, 10) : null;
        $notes = (string)$get('notes', '');
        $currency = Money::normalise($get('currency', '')) ?: self::settings($conn)['default_currency'];

        $statusId = $get('status_id');
        $statusId = $statusId ? (int)$statusId : self::defaultStatusId($conn, $tenantId !== null ? (int)$tenantId : null);
        if ($statusId) {
            $chk = $conn->prepare("SELECT 1 FROM purchase_order_statuses WHERE id = ?");
            $chk->execute([$statusId]);
            if (!$chk->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'Choose a status from the list.');
            // #603: a status the PO's company uses - its own or a shared one it has not hidden.
            // The one it already has is always allowed, so hiding a status strands nothing.
            $had = $before && $before['status_id'] !== null ? (int)$before['status_id'] : null;
            if ($statusId !== $had && !in_array($statusId, array_column(self::statusesFor($conn, $tenantId !== null ? (int)$tenantId : null, false), 'id'), true)) {
                throw new ServiceError('validation', 'invalid_field', 'That status is not used in this purchase order\'s company. Choose one from the list.');
            }
        }
        $costCentre = costCentreCheck($conn, $tenantId, $get('cost_centre_id'), $before ? ($before['cost_centre_id'] !== null ? (int)$before['cost_centre_id'] : null) : null);
        $contractId = (int)$get('contract_id', 0) ?: null;
        if ($contractId) {
            require_once __DIR__ . '/../contract_party.php';
            if (!contractCanView($conn, $ctx->actorId, $contractId)) throw new ServiceError('validation', 'invalid_field', 'Choose a contract you can see.');
        }

        // Lines: kept when sent; the total adds up from them when line items are on.
        $settings = self::settings($conn);
        $lines = null;
        if (array_key_exists('lines', $in) && is_array($in['lines'])) {
            $lines = [];
            foreach (array_values($in['lines']) as $i => $l) {
                $desc = trim((string)($l['description'] ?? ''));
                if ($desc === '') continue;
                if (mb_strlen($desc) > 500) throw new ServiceError('validation', 'invalid_field', 'A line description is up to 500 characters.');
                $qty = round((float)($l['quantity'] ?? 1), 2);
                $price = round((float)($l['unit_price'] ?? 0), 2);
                if ($qty < 0 || $price < 0) throw new ServiceError('validation', 'invalid_field', 'Quantities and prices cannot be negative.');
                $lines[] = ['line_no' => $i + 1, 'description' => $desc, 'quantity' => $qty, 'unit_price' => $price, 'line_total' => round($qty * $price, 2),
                            'tax_rate_id' => (int)($l['tax_rate_id'] ?? 0) ?: null,
                            'id' => (int)($l['id'] ?? 0) ?: null];   // 7.0.0 stage 3: kept, so what was made from it stays attached
            }
        }
        $total = $get('total');
        $total = ($total === null || $total === '') ? null : round((float)$total, 2);
        if ($settings['lines_enabled'] && $lines) $total = round(array_sum(array_column($lines, 'line_total')), 2);
        if ($total !== null && $total < 0) throw new ServiceError('validation', 'invalid_field', 'The total cannot be negative.');

        // 7.0.0 stage 3: tax. Worked out here, once, and stored - see purchase_order_tax.php.
        $taxRow = self::taxFor($conn, $settings, $in, $before, $total, $lines, $id, $tenantId !== null ? (int)$tenantId : getDefaultTenantId($conn));
        if (array_key_exists('total', $taxRow)) $total = $taxRow['total'];
        unset($taxRow['total']);
        // 7.0.0 stage 3: the budget - issued POs only, same company and currency (or picked for it).
        if (PurchaseOrderBudgets::ready($conn)) {
            $taxRow['budget_id'] = PurchaseOrderBudgets::forPoSave($conn, $in, $before, $tenantId !== null ? (int)$tenantId : null, $direction, $currency, $date, $costCentre);
        }
        // 7.0.0 stage 3 (#533): Ordered / Delivered, and the actual cost.
        $newStage = null; $oldStage = null;
        if (self::deliveryCostReady($conn)) {
            $newStage = $statusId ? self::stageOf($conn, $statusId) : null;
            $oldStage = $before && $before['status_id'] !== null ? self::stageOf($conn, (int)$before['status_id']) : null;
            // Delivered stamps the day (what budgets count as spent); going back to anything but
            // Delivered, Completed or Archived takes it off again - a mistake undone.
            // TRAP (#603): Completed stamps it too when the PO skipped Delivered - a finished PO
            // is spent. Without the stamp it would fall out of its budget altogether (Completed
            // is neither committed nor, undated, spent).
            $delivered = $before['delivered_date'] ?? null;
            if (in_array($newStage, ['delivered', 'closed'], true) && !$delivered) $delivered = gmdate('Y-m-d');
            elseif (!in_array($newStage, ['delivered', 'closed', 'archived'], true)) $delivered = null;
            $taxRow['delivered_date'] = $delivered;
            // The actual cost, typed like the PO's amounts (net, or including tax) and kept both
            // ways, split by the PO's own net/total ratio (mixed line rates included).
            if (array_key_exists('actual_cost', $in)) {
                $raw = str_replace([',', ' '], '', trim((string)$in['actual_cost']));
                if ($raw === '') { $taxRow['actual_cost'] = null; $taxRow['actual_net'] = null; }
                else {
                    if (!is_numeric($raw) || (float)$raw < 0) throw new ServiceError('validation', 'invalid_field', 'The actual cost is a number, zero or more.');
                    $x = round((float)$raw, 2);
                    $gross = $total; $net = array_key_exists('total_net', $taxRow) ? $taxRow['total_net'] : ($before['total_net'] ?? null);
                    $ratio = ($net !== null && $gross !== null && (float)$gross > 0) ? (float)$net / (float)$gross : 1.0;
                    $incl = array_key_exists('prices_include_tax', $taxRow) ? (bool)$taxRow['prices_include_tax']
                          : (($before['prices_include_tax'] ?? null) !== null ? (bool)$before['prices_include_tax'] : $settings['amounts_entered'] === 'gross');
                    if ($ratio == 1.0) { $taxRow['actual_cost'] = $x; $taxRow['actual_net'] = $x; }
                    elseif ($incl) { $taxRow['actual_cost'] = $x; $taxRow['actual_net'] = round($x * $ratio, 2); }
                    else { $taxRow['actual_net'] = $x; $taxRow['actual_cost'] = round($x / $ratio, 2); }
                }
            }
            // Block (Settings -> Budgets): marking it Ordered may not take its budget over.
            if ($newStage === 'ordered' && $oldStage !== 'ordered' && !empty($taxRow['budget_id']) && $direction === 'issued') {
                $counts = $settings['budget_counts'] === 'gross' ? $total : ($taxRow['total_net'] ?? ($before['total_net'] ?? $total));
                PurchaseOrderBudgets::enforceAmount($conn, (int)$taxRow['budget_id'], $id, (float)$counts, $currency);
            }
        }

        // 7.0.0 stage 2: who asked for it (a person - a manager step uses their manager) and its category.
        $stage2 = [];
        if (self::stage2Ready($conn)) {
            $rq = (int)$get('requested_by_user_id', 0) ?: null;
            if ($rq) {
                $chk = $conn->prepare("SELECT 1 FROM users WHERE id = ?");
                $chk->execute([$rq]);
                if (!$chk->fetchColumn() || !analystCanAccessUser($conn, $ctx->actorId, $rq)) throw new ServiceError('validation', 'invalid_field', 'Choose who asked for it from People.');
            }
            $cat = (int)$get('category_id', 0) ?: null;
            if ($cat) {
                $chk = $conn->prepare("SELECT 1 FROM purchase_order_categories WHERE id = ?");
                $chk->execute([$cat]);
                if (!$chk->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'Choose a category from the list.');
            }
            $stage2 = ['requested_by_user_id' => $rq, 'category_id' => $cat];
            if (self::deliveryReady($conn)) {
                $ed = (string)$get('expected_delivery_date', '');
                if ($ed !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', substr($ed, 0, 10))) throw new ServiceError('validation', 'invalid_field', 'The expected delivery date is not a date.');
                $stage2['expected_delivery_date'] = $ed !== '' ? substr($ed, 0, 10) : null;
            }
        }

        $row = ['direction' => $direction, 'party_type' => $partyType, 'supplier_id' => $supplierId, 'customer_tenant_id' => $customerTenant,
                'customer_user_id' => $customerUser, 'party_name' => $partyName, 'their_reference' => $ref !== '' ? $ref : null,
                'po_date' => $date, 'title' => $title, 'notes' => $notes !== '' ? $notes : null, 'currency' => $currency,
                'total' => $total, 'status_id' => $statusId, 'cost_centre_id' => $costCentre, 'contract_id' => $contractId] + $stage2 + $taxRow;
        // #603: the main contact is one of the supplier's contacts - another supplier, no main contact.
        if ($before && PurchaseOrderParties::ready($conn) && (string)($before['supplier_id'] ?? '') !== (string)$supplierId) $row['main_contact_id'] = null;

        // TRAP (7.0.0 stage 2): while a PO waits on an approver, what its approval was decided
        // on cannot change - lowering the total after an "over 5,000" step was skipped would
        // get round the chain - and nor can its status, which follows the approval. Return it
        // for corrections, or withdraw it, first. (wiki Purchase-Orders-Design, stage 2.)
        if ($before && self::stage2Ready($conn) && approvalsReady($conn)) {
            $open = approvalLatest($conn, 'purchase_order', $id);
            // 7.0.0 slice 6 (a setting, Ed): once fully approved, the same fields stay locked -
            // a changed approved purchase is a new decision - unless the team chose "allow
            // changes, with a warning". The status is not locked then: Archived still works.
            if ($open && $open['status'] === 'approved' && self::settings($conn)['after_approval'] === 'lock') {
                foreach (['total', 'tax_rate_id', 'currency', 'category_id', 'cost_centre_id', 'requested_by_user_id', 'direction', 'party_type', 'supplier_id', 'customer_tenant_id', 'party_name'] as $k) {
                    if (!array_key_exists($k, $row)) continue;
                    $o = $before[$k] ?? null; $n = $row[$k];
                    $same = $k === 'total' ? (($o === null) === ($n === null) && (float)$o === (float)$n) : ((string)$o === (string)$n);
                    if (!$same) throw new ServiceError('validation', 'approved_locked', 'It has been approved. Reopen it (on its Approval card) to change that, then send it for approval again.');
                }
            }
            if ($open && $open['status'] === 'pending') {
                foreach (['total', 'tax_rate_id', 'currency', 'category_id', 'cost_centre_id', 'requested_by_user_id', 'direction', 'party_type', 'supplier_id', 'customer_tenant_id', 'party_name', 'status_id'] as $k) {
                    if (!array_key_exists($k, $row)) continue;
                    $o = $before[$k] ?? null; $n = $row[$k];
                    $same = $k === 'total' ? (($o === null) === ($n === null) && (float)$o === (float)$n) : ((string)$o === (string)$n);
                    if (!$same) throw new ServiceError('validation', 'in_approval', 'It is waiting for approval. Withdraw it (or have it returned for corrections) to change that.');
                }
            }
        }

        $conn->beginTransaction();
        try {
            if ($id) {
                $set = implode(', ', array_map(function ($k) { return "$k = ?"; }, array_keys($row)));
                $extra = ($before && (int)$before['status_id'] !== (int)$statusId) ? ', status_changed_datetime = UTC_TIMESTAMP()' : '';
                $conn->prepare("UPDATE purchase_orders SET $set$extra WHERE id = ?")->execute(array_merge(array_values($row), [$id]));
            } else {
                $row['tenant_id'] = $tenantId;
                $row['registered_by_analyst_id'] = $ctx->actorId ?: null;
                $cols = array_keys($row);
                $conn->prepare("INSERT INTO purchase_orders (" . implode(', ', $cols) . ", status_changed_datetime) VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ", UTC_TIMESTAMP())")
                     ->execute(array_values($row));
                $id = (int)$conn->lastInsertId();
            }
            if ($lines !== null && self::linesReady($conn)) {
                // 7.0.0 stage 3: lines are UPDATED in place by id, so the assets and stock made
                // from a line - and how many arrived - stay attached to it. A line sent without an
                // id is new; one not sent any more is deleted (what was made from it stays linked
                // to the PO, just not to a line).
                $keep = $conn->prepare("SELECT id FROM purchase_order_lines WHERE purchase_order_id = ?");
                $keep->execute([$id]);
                $existing = array_map('intval', $keep->fetchAll(PDO::FETCH_COLUMN));
                $sent = array_values(array_filter(array_map(function ($l) { return $l['id']; }, $lines), function ($x) use ($existing) { return $x && in_array($x, $existing, true); }));
                $gone = array_diff($existing, $sent);
                if ($gone) {
                    $in2 = implode(',', array_map('intval', $gone));
                    $conn->exec("UPDATE purchase_order_links SET line_id = NULL WHERE line_id IN ($in2)");
                    $conn->exec("DELETE FROM purchase_order_lines WHERE id IN ($in2)");
                }
                $upd = $conn->prepare("UPDATE purchase_order_lines SET line_no = ?, description = ?, quantity = ?, unit_price = ?, line_total = ?, tax_rate_id = ?, tax_percent = ?, line_net = ?, line_tax = ? WHERE id = ? AND purchase_order_id = ?");
                $ins = $conn->prepare("INSERT INTO purchase_order_lines (purchase_order_id, line_no, description, quantity, unit_price, line_total, tax_rate_id, tax_percent, line_net, line_tax) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                foreach ($lines as $l) {
                    $rate = $l['tax_percent'] !== null ? $l['tax_rate_id'] : null;
                    if ($l['id'] && in_array($l['id'], $sent, true)) $upd->execute([$l['line_no'], $l['description'], $l['quantity'], $l['unit_price'], $l['line_total'], $rate, $l['tax_percent'], $l['line_net'], $l['line_tax'], $l['id'], $id]);
                    else $ins->execute([$id, $l['line_no'], $l['description'], $l['quantity'], $l['unit_price'], $l['line_total'], $rate, $l['tax_percent'], $l['line_net'], $l['line_tax']]);
                }
            } elseif ($lines !== null) {
                $conn->prepare("DELETE FROM purchase_order_lines WHERE purchase_order_id = ?")->execute([$id]);
                if (PurchaseOrderTax::ready($conn)) {
                    $ins = $conn->prepare("INSERT INTO purchase_order_lines (purchase_order_id, line_no, description, quantity, unit_price, line_total, tax_rate_id, tax_percent, line_net, line_tax) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    foreach ($lines as $l) $ins->execute([$id, $l['line_no'], $l['description'], $l['quantity'], $l['unit_price'], $l['line_total'],
                                                          $l['tax_percent'] !== null ? $l['tax_rate_id'] : null, $l['tax_percent'], $l['line_net'], $l['line_tax']]);
                } else {
                    $ins = $conn->prepare("INSERT INTO purchase_order_lines (purchase_order_id, line_no, description, quantity, unit_price, line_total) VALUES (?, ?, ?, ?, ?, ?)");
                    foreach ($lines as $l) $ins->execute([$id, $l['line_no'], $l['description'], $l['quantity'], $l['unit_price'], $l['line_total']]);
                }
            }
            if (isset($in['numbering']) && is_array($in['numbering'])) {
                NumberingEngine::setValues($conn, self::numberingProfile(), $id, $in['numbering']);
            }
            $conn->commit();
        } catch (Throwable $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
        $number = NumberingEngine::issueIfReady($conn, self::numberingProfile(), $id);

        // History: what changed, in words a person reads.
        if ($before) {
            foreach ($row as $k => $v) {
                // The net, tax and percent follow the total and the rate, which history shows.
                if (in_array($k, ['total_net', 'total_tax', 'tax_percent', 'prices_include_tax', 'actual_net'], true)) continue;
                $old = $before[$k];
                if ((string)$old === (string)$v || ($k === 'total' && $old !== null && $v !== null && (float)$old === (float)$v)) continue;
                self::audit($conn, $id, $ctx, $k, self::auditValue($conn, $k, $old), self::auditValue($conn, $k, $v));
            }
            if ($lines !== null) self::audit($conn, $id, $ctx, 'lines', null, count($lines) . ' line(s)');
        } else {
            self::audit($conn, $id, $ctx, 'registered', null, $title);
        }
        if ($number) self::audit($conn, $id, $ctx, 'number', null, $number);
        if (!$before) self::fireWorkflow($conn, 'purchase_order.registered', $id);   // 7.0.0 stage 2
        // 7.0.0 stage 3: an issued PO's life after approval, for workflows (a ticket to
        // receive the goods, a thank-you to the requester...).
        if ($newStage !== $oldStage && in_array($newStage, ['ordered', 'delivered'], true)) self::fireWorkflow($conn, 'purchase_order.' . $newStage, $id);
        self::syncCalendar($conn);   // expected deliveries, when that setting is on
        return $id;
    }

    /**
     * The tax columns for a save (7.0.0 stage 3), or [] to leave them as they are.
     *
     *  - line items on and lines sent: each line split at its own rate; the PO's total is the
     *    sum of the gross amounts, its net and tax the sums too (header rate NULL);
     *  - line items off: the total split at the PO's rate - when the total or the rate is sent
     *    (or it is a new PO);
     *  - no rate anywhere: every tax column NULL and the total is what was typed, as before
     *    stage 3.
     * $lines is filled in by reference with each line's net, tax and percent.
     * The returned 'total' (when present) replaces the PO's total: the gross.
     */
    private static function taxFor(PDO $conn, array $settings, array $in, ?array $before, ?float $total, ?array &$lines, ?int $id, ?int $tenantId = null): array
    {
        if (!PurchaseOrderTax::ready($conn)) {
            if ($lines !== null) foreach ($lines as &$l0) { $l0['tax_percent'] = $l0['line_net'] = $l0['line_tax'] = null; }
            return [];
        }
        $map = PurchaseOrderTax::percentMap($conn);
        $incl = ($before && $before['prices_include_tax'] !== null) ? (bool)$before['prices_include_tax'] : $settings['amounts_entered'] === 'gross';
        $none = ['tax_rate_id' => null, 'tax_percent' => null, 'total_net' => null, 'total_tax' => null];

        if ($settings['lines_enabled'] && $lines !== null) {
            // A retired rate may stay on a line that already had it.
            $kept = [];
            if ($id) {
                $st = $conn->prepare("SELECT DISTINCT tax_rate_id FROM purchase_order_lines WHERE purchase_order_id = ? AND tax_rate_id IS NOT NULL");
                $st->execute([$id]);
                $kept = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            }
            $any = false; $net = $tax = $gross = 0.0;
            foreach ($lines as &$l) {
                $p = PurchaseOrderTax::checkRate($map, $l['tax_rate_id'], in_array((int)$l['tax_rate_id'], $kept, true) ? $l['tax_rate_id'] : null, $tenantId);
                $s = PurchaseOrderTax::split($l['line_total'], $p, $incl);
                $l['tax_percent'] = $p;
                $l['line_net'] = $p !== null ? $s['net'] : null;
                $l['line_tax'] = $p !== null ? $s['tax'] : null;
                if ($p !== null) $any = true;
                $net += $s['net']; $tax += $s['tax']; $gross += $s['gross'];
            }
            unset($l);
            if (!$any) return $none + (count($lines) ? ['total' => round($gross, 2)] : []);
            return ['tax_rate_id' => null, 'tax_percent' => null, 'total_net' => round($net, 2), 'total_tax' => round($tax, 2),
                    'prices_include_tax' => (int)$incl, 'total' => round($gross, 2)];
        }
        if ($lines !== null) foreach ($lines as &$l1) { $l1['tax_percent'] = $l1['line_net'] = $l1['line_tax'] = null; }
        unset($l1);
        if ($settings['lines_enabled']) return [];   // line items on, lines not sent: nothing changes

        if ($before && !array_key_exists('total', $in) && !array_key_exists('tax_rate_id', $in)) return [];
        $rateId = array_key_exists('tax_rate_id', $in) ? $in['tax_rate_id'] : ($before['tax_rate_id'] ?? null);
        // Not sent: the amount as it was typed, so changing only the rate never re-taxes a gross.
        if ($before && !array_key_exists('total', $in) && $before['total'] !== null) {
            $total = ($before['total_net'] !== null && !$incl) ? (float)$before['total_net'] : (float)$before['total'];
        }
        $p = PurchaseOrderTax::checkRate($map, $rateId, $before['tax_rate_id'] ?? null, $tenantId);
        // No rate: no tax, and the total is the amount as typed (a net-typed PO drops its tax).
        if ($p === null || $total === null) return $none + ($total !== null ? ['total' => round($total, 2)] : []);
        $s = PurchaseOrderTax::split($total, $p, $incl);
        return ['tax_rate_id' => (int)$rateId, 'tax_percent' => $p, 'total_net' => $s['net'], 'total_tax' => $s['tax'],
                'prices_include_tax' => (int)$incl, 'total' => $s['gross']];
    }

    /** A value as history shows it: a status or cost centre by name, not by id. */
    private static function auditValue(PDO $conn, string $field, $v): ?string
    {
        if ($v === null || $v === '') return null;
        $lookup = ['status_id' => "SELECT name FROM purchase_order_statuses WHERE id = ?",
                   'supplier_id' => "SELECT COALESCE(NULLIF(trading_name, ''), legal_name) FROM suppliers WHERE id = ?",
                   'customer_tenant_id' => "SELECT name FROM tenants WHERE id = ?",
                   'cost_centre_id' => "SELECT CONCAT(code, ' ', name) FROM cost_centres WHERE id = ?",
                   'contract_id' => "SELECT title FROM contracts WHERE id = ?",
                   'category_id' => "SELECT name FROM purchase_order_categories WHERE id = ?",
                   'budget_id' => "SELECT TRIM(CONCAT(COALESCE(code, ''), ' ', name)) FROM purchase_order_budgets WHERE id = ?",
                   'tax_rate_id' => "SELECT CONCAT(name, ' (', TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM percent)), '%)') FROM purchase_order_tax_rates WHERE id = ?",
                   'requested_by_user_id' => "SELECT COALESCE(NULLIF(preferred_name, ''), display_name, email) FROM users WHERE id = ?"];
        if (isset($lookup[$field])) {
            $st = $conn->prepare($lookup[$field]);
            $st->execute([$v]);
            $n = $st->fetchColumn();
            if ($n !== false) return mb_substr((string)$n, 0, 1000);
        }
        return mb_substr((string)$v, 0, 1000);
    }

    public static function delete(PDO $conn, ActorContext $ctx, int $id): void
    {
        self::need($conn);
        self::mustSee($conn, $ctx, $id);
        $st = $conn->prepare("SELECT files_folder_id FROM purchase_orders WHERE id = ?");
        $st->execute([$id]);
        $folder = $st->fetchColumn();
        $conn->prepare("DELETE FROM purchase_orders WHERE id = ?")->execute([$id]);
        approvalDeleteFor($conn, 'purchase_order', $id);   // 7.0.0 stage 2: generic tables, no foreign key to POs
        if ($folder) {
            // The documents go to the Files recycle bin with the folder, not straight to oblivion.
            $conn->prepare("UPDATE files_folders SET deleted_by = ?, deleted_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$ctx->actorId ?: null, (int)$folder]);
        }
    }

    // ---------------------------------------------------------------- approvals (7.0.0 stage 2)
    //
    // The engine is includes/approvals.php (generic, keyed by subject); the rules are
    // includes/approval_rules.php, shared with catalogue requests. Decided by Ed on
    // 19 Dec 2026 - wiki Purchase-Orders-Design, "Stage 2 - how approvals are built".
    // POs are the subject 'purchase_order': the four approval*() methods below are what
    // the engine asks of them.

    // ---------------------------------------------------------------- to the supplier (7.0.0 stage 3 slice 4)
    //
    // An ISSUED PO goes to its supplier as a PDF: drawn in the browser by the same PDF writer
    // as the signed approval record (assets/js/purchase-orders.js, supplierPdf()), from the
    // PO's own data, with your logo and terms (Settings -> General); sent here, by the mailbox
    // Settings names, filed in the PO's folder, and the PO moved to Ordered - which is where a
    // budget set to Block refuses it (wiki Purchase-Orders-Design, "Stage 3").
    //
    // TRAP: when POs have approval chains, a PO is only sent once FULLY APPROVED - the whole
    // point of approving an issued PO is that nothing leaves before then (stage 3 decision).
    // With no chains set up, a team that does not approve can still send.

    /** A company's name, or '' (the approval condition "Company"). */
    private static function companyName(PDO $conn, $tenantId): string
    {
        $tid = $tenantId ? (int)$tenantId : getDefaultTenantId($conn);
        $st = $conn->prepare("SELECT name FROM tenants WHERE id = ?");
        $st->execute([$tid]);
        return (string)($st->fetchColumn() ?: '');
    }

    /** Who an issued PO is from: its company's name, logo (else the organisation's) and tax ID. */
    public static function companyFrom(PDO $conn, $tenantId): array
    {
        require_once __DIR__ . '/../branding.php';
        require_once __DIR__ . '/../system_name.php';
        $tid = $tenantId ? (int)$tenantId : getDefaultTenantId($conn);
        $st = $conn->prepare("SELECT name, logo_path, tax_id FROM tenants WHERE id = ?");
        $st->execute([$tid]);
        $t = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $logo = null;
        $rel = (string)($t['logo_path'] ?? '');
        if ($rel !== '' && strpos($rel, '..') === false && file_exists(__DIR__ . '/../../' . $rel)) $logo = (defined('BASE_URL') ? BASE_URL : '/') . $rel;
        if (!$logo) $logo = brandingCustomLogoUrl($conn);
        // A single-company install's one company is often still called "Default" - the
        // organisation's own name reads better there.
        $name = (string)($t['name'] ?? '');
        if ($name === '' || (!isMultiTenant($conn) && function_exists('systemName'))) $name = function_exists('systemName') ? systemName() : $name;
        return ['name' => $name, 'logo' => $logo, 'tax_id' => ($t['tax_id'] ?? '') !== '' ? $t['tax_id'] : null];
    }

    /**
     * The mailbox and terms a company's POs are sent with (several companies, Ed 19 Dec 2026):
     * its own when set (purchase_order_company_settings), else the install's (Settings -> General).
     */
    public static function sendSettingsFor(PDO $conn, $tenantId): array
    {
        $s = self::settings($conn);
        $out = ['mailbox_id' => $s['send_mailbox_id'], 'terms' => $s['send_terms']];
        $tid = $tenantId ? (int)$tenantId : getDefaultTenantId($conn);
        try {
            $st = $conn->prepare("SELECT send_mailbox_id, send_terms FROM purchase_order_company_settings WHERE tenant_id = ?");
            $st->execute([$tid]);
            if ($r = $st->fetch(PDO::FETCH_ASSOC)) {
                if ($r['send_mailbox_id'] !== null) $out['mailbox_id'] = (int)$r['send_mailbox_id'];
                if ($r['send_terms'] !== null && $r['send_terms'] !== '') $out['terms'] = (string)$r['send_terms'];
            }
        } catch (Throwable $e) { /* before Database Verification: the install's */ }
        return $out;
    }

    /** Every company's own sending mailbox and terms, for Settings -> General. */
    public static function companySendSettings(PDO $conn): array
    {
        $own = [];
        try {
            foreach ($conn->query("SELECT tenant_id, send_mailbox_id, send_terms FROM purchase_order_company_settings")->fetchAll(PDO::FETCH_ASSOC) as $r) $own[(int)$r['tenant_id']] = $r;
        } catch (Throwable $e) { return []; }
        $out = [];
        $tiles = self::companyDashboardTiles($conn);   // #603
        foreach ($conn->query("SELECT id, name FROM tenants WHERE is_active = 1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $r = $own[(int)$t['id']] ?? null;
            $out[] = ['tenant_id' => (int)$t['id'], 'name' => $t['name'],
                      'send_mailbox_id' => $r && $r['send_mailbox_id'] !== null ? (int)$r['send_mailbox_id'] : null,
                      'send_terms' => $r ? (string)($r['send_terms'] ?? '') : '',
                      'dashboard_hidden' => $tiles[(int)$t['id']] ?? null];   // null = the install's choice
        }
        return $out;
    }

    /** Saves the companies' own mailbox and terms - blank = the install's. */
    public static function saveCompanySendSettings(PDO $conn, array $rows): void
    {
        $up = $conn->prepare("INSERT INTO purchase_order_company_settings (tenant_id, send_mailbox_id, send_terms) VALUES (?, ?, ?)
                              ON DUPLICATE KEY UPDATE send_mailbox_id = VALUES(send_mailbox_id), send_terms = VALUES(send_terms)");
        foreach ($rows as $r) {
            $tid = (int)($r['tenant_id'] ?? 0);
            $chk = $conn->prepare("SELECT 1 FROM tenants WHERE id = ?");
            $chk->execute([$tid]);
            if (!$chk->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'Choose companies from the list.');
            $mb = (int)($r['send_mailbox_id'] ?? 0) ?: null;
            if ($mb) {
                $m = $conn->prepare("SELECT 1 FROM target_mailboxes WHERE id = ? AND is_active = 1");
                $m->execute([$mb]);
                if (!$m->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'Choose a mailbox from the list.');
            }
            $terms = str_replace("\r\n", "\n", trim((string)($r['send_terms'] ?? '')));
            if (mb_strlen($terms) > 4000) throw new ServiceError('validation', 'invalid_field', 'The terms are up to 4,000 characters.');
            $up->execute([$tid, $mb, $terms !== '' ? $terms : null]);
        }
    }

    /** What the Send button needs to know: can it be sent, from where, to whom, with what. */
    public static function supplierSendInfo(PDO $conn, int $id): array
    {
        $po = self::summaryRow($conn, $id);
        $s = self::settings($conn);
        $blocked = null;
        if (!$po || $po['direction'] !== 'issued') $blocked = 'Only an issued purchase order is sent to a supplier.';
        elseif (!$po['has_number']) $blocked = 'It needs its number first - fill in the values its number is built from.';
        elseif (self::stage2Ready($conn) && approvalsReady($conn)) {
            $chains = approvalChains($conn, 'purchase_order', true);
            $a = approvalLatest($conn, 'purchase_order', $id);
            if ($chains && (!$a || $a['status'] !== 'approved')) $blocked = 'It needs to be fully approved before it is sent.';
        }
        $send = self::sendSettingsFor($conn, $po ? $po['tenant_id'] : null);   // the company's own, else the install's
        $mailbox = null;
        if ($send['mailbox_id']) {
            $mb = $conn->prepare("SELECT name FROM target_mailboxes WHERE id = ? AND is_active = 1");
            $mb->execute([$send['mailbox_id']]);
            $mailbox = $mb->fetchColumn() ?: null;
        }
        $to = []; $supplier = null; $attention = null;
        if ($po && $po['party_type'] === 'supplier' && $po['supplier_id']) {
            $st = $conn->prepare("SELECT legal_name, trading_name, address_line_1, address_line_2, city, county, postcode, country FROM suppliers WHERE id = ?");
            $st->execute([(int)$po['supplier_id']]);
            if ($r = $st->fetch(PDO::FETCH_ASSOC)) {
                $supplier = ['name' => $r['legal_name'], 'address' => array_values(array_filter([$r['address_line_1'], $r['address_line_2'], $r['city'], $r['county'], $r['postcode'], $r['country']], function ($x) { return trim((string)$x) !== ''; }))];
            }
            // #603: the PO's main contact first - the address Send fills in - and named on the PDF.
            $main = PurchaseOrderParties::ready($conn) ? (int)$conn->query("SELECT COALESCE(main_contact_id, 0) FROM purchase_orders WHERE id = " . (int)$id)->fetchColumn() : 0;
            $c = $conn->prepare("SELECT id, TRIM(CONCAT(first_name, ' ', surname)) AS name, email FROM contacts WHERE supplier_id = ? AND (is_active = 1 OR id = ?) AND email IS NOT NULL AND email <> ''
                                  ORDER BY id = ? DESC, first_name, surname");
            $c->execute([(int)$po['supplier_id'], $main, $main]);
            foreach ($c->fetchAll(PDO::FETCH_ASSOC) as $x) {
                if ((int)$x['id'] === $main) $attention = $x['name'];
                $to[] = ['name' => $x['name'], 'email' => $x['email']];
            }
        } elseif ($po) {
            $supplier = ['name' => $po['party'], 'address' => []];
        }
        $last = $conn->prepare("SELECT new_value, created_datetime FROM purchase_order_audit WHERE purchase_order_id = ? AND field_name = 'sent_to_supplier' ORDER BY id DESC LIMIT 1");
        $last->execute([$id]);
        $sent = $last->fetch(PDO::FETCH_ASSOC) ?: null;
        // TRAP (Ed, 19 Dec 2026 - several companies): the PO is FROM ITS OWN COMPANY - its name,
        // its logo (else the organisation's) and its tax ID - never the install's name.
        $from = self::companyFrom($conn, $po ? $po['tenant_id'] : null);
        return ['blocked' => $blocked, 'mailbox' => $mailbox, 'to' => $to, 'supplier' => $supplier,
                'attention' => $attention,                                                            // #603: the main contact
                'copy' => $po && PurchaseOrderParties::ready($conn) ? PurchaseOrderParties::copyTo($conn, $id) : [],   // #603: the other organisations' contacts
                'org' => $from['name'], 'tax_id' => $from['tax_id'], 'logo' => $s['send_logo'] ? $from['logo'] : null,
                'terms' => $send['terms'], 'sent' => $sent ? ['to' => $sent['new_value'], 'when' => $sent['created_datetime']] : null];
    }

    /**
     * Sends the issued PO's PDF (made by the browser from the PO's own data) to $to, from the
     * mailbox Settings names; moves it to Ordered first (a budget on Block may refuse that),
     * files the PDF in its folder and records who it went to. Returns ['to', 'item_id'].
     */
    public static function sendToSupplier(PDO $conn, ActorContext $ctx, int $id, string $bytes, string $to, string $message = ''): array
    {
        self::mustRegister($conn, $ctx, $id);
        $info = self::supplierSendInfo($conn, $id);
        if ($info['blocked']) throw new ServiceError('validation', 'not_sendable', $info['blocked']);
        $s = self::settings($conn);
        if (!$info['mailbox']) throw new ServiceError('validation', 'no_mailbox', 'Choose the mailbox purchase orders are sent from in Settings -> General first.');
        $addresses = array_values(array_unique(array_filter(array_map('trim', preg_split('/[;,]/', $to)))));
        // #603: up to 10 - the supplier's, plus the other organisations' contacts copied in.
        if (!$addresses || count($addresses) > 10) throw new ServiceError('validation', 'invalid_field', 'Type the email address to send it to (up to 10, separated by ;).');
        foreach ($addresses as $a) if (!filter_var($a, FILTER_VALIDATE_EMAIL)) throw new ServiceError('validation', 'invalid_field', "\"$a\" is not an email address.");
        if (strncmp($bytes, '%PDF-', 5) !== 0 || strlen($bytes) > 10 * 1024 * 1024) throw new ServiceError('validation', 'not_pdf', 'That is not a PDF.');
        if (mb_strlen($message) > 4000) throw new ServiceError('validation', 'invalid_field', 'The message is up to 4,000 characters.');
        $po = self::summaryRow($conn, $id);

        // 1. Ordered - before anything leaves, so a budget on Block stops it here.
        $before = (int)$conn->query("SELECT COALESCE(status_id, 0) FROM purchase_orders WHERE id = " . (int)$id)->fetchColumn();
        $moved = false;
        if (!in_array($po['stage'], ['ordered', 'part_delivered', 'delivered', 'closed', 'archived'], true)) {   // #603: never backwards
            $ord = self::statusIdFor($conn, 'ordered', $po['tenant_id'] !== null ? (int)$po['tenant_id'] : null);   // #603: the company's own
            if ($ord) { self::save($conn, $ctx, ['status_id' => $ord], $id); $moved = true; }
        }

        // 2. Send.
        require_once __DIR__ . '/../mailbox_send.php';
        require_once __DIR__ . '/../mailbox_graph.php';
        require_once __DIR__ . '/../i18n.php';
        $mb = $conn->prepare('SELECT * FROM target_mailboxes WHERE id = ? AND is_active = 1');
        $mb->execute([self::sendSettingsFor($conn, $po['tenant_id'])['mailbox_id']]);
        $row = $mb->fetch(PDO::FETCH_ASSOC);
        $mailbox = $row ? decryptMailboxRow($row) : null;
        $fileName = 'Purchase order ' . $po['number'] . '.pdf';
        $err = (!$mailbox || !mailboxCanSend($mailbox)) ? 'The mailbox cannot send mail - check it in System -> Mailboxes.' : null;
        if (!$err) {
            $e = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
            $html = '<p>' . $e(t('purchase-orders.send.email_intro', ['number' => $po['number'], 'org' => $info['org']])) . '</p>'
                  . '<p><strong>' . $e($po['title']) . '</strong></p>'
                  . (trim($message) !== '' ? '<p>' . nl2br($e(trim($message))) . '</p>' : '');
            $subject = t('purchase-orders.send.email_subject', ['number' => $po['number'], 'org' => $info['org']]);
            $err = mailboxSendSimple($conn, $mailbox, implode(';', $addresses), $subject, $html, 'po_to_supplier', null,
                [['@odata.type' => '#microsoft.graph.fileAttachment', 'name' => $fileName, 'contentType' => 'application/pdf', 'contentBytes' => base64_encode($bytes)]]);
        }
        if ($err !== null) {
            // Nothing left: put the status back as it was. The failure is already in the send log.
            if ($moved) { try { self::save($conn, $ctx, ['status_id' => $before ?: null], $id); } catch (Throwable $x) { error_log('PO send: status not put back: ' . $x->getMessage()); } }
            throw new ServiceError('validation', 'send_failed', 'It was not sent: ' . $err);
        }

        // 3. File what was sent, and say so.
        $itemId = null;
        $tmp = tempnam(sys_get_temp_dir(), 'posup');
        file_put_contents($tmp, $bytes);
        try {
            require_once __DIR__ . '/files_save.php';
            $folder = self::ensureFolder($conn, $ctx, $id);
            $res = filesStoreLocalFile($conn, $ctx->actorId, $folder, $tmp, $fileName, 'rename');
            $itemId = (int)$res['item_id'];
        } catch (Throwable $x) {
            error_log('PO send: sent, but the PDF was not filed: ' . $x->getMessage());   // sent is sent - the history still says so
        } finally {
            @unlink($tmp);
        }
        self::audit($conn, $id, $ctx, 'sent_to_supplier', null, implode(', ', $addresses));
        return ['to' => $addresses, 'item_id' => $itemId];
    }

    // ---------------------------------------------------------------- lines into assets and stock (7.0.0 stage 3 slice 5)
    //
    // An issued PO's line can be turned into ASSETS (one per unit, each linked back to the PO
    // and its line, carrying the supplier, the PO number, the cost and the cost centre) or
    // BOOKED INTO CONSUMABLE STOCK (a delivery naming the PO, through ConsumablesService - the
    // same code as Assets -> Consumables). With Settings -> General "Received quantity per
    // line" on, each line also records how many arrived.
    //
    // TRAP: an asset needs a unique hostname, and inventory agents match a machine by its
    // SERIAL first. A placeholder hostname plus the real serial means the agent finds this
    // asset later; with neither it would report a second one. The dialog asks for serials.

    /** Are the stage 3 line columns there (received quantity, links per line)? */
    public static function linesReady(PDO $conn): bool
    {
        static $known = null;
        if ($known !== null) return $known;
        try {
            $conn->query("SELECT received_qty, tax_rate_id FROM purchase_order_lines LIMIT 0");
            $conn->query("SELECT line_id, quantity FROM purchase_order_links LIMIT 0");
            return $known = true;
        } catch (Throwable $e) { return $known = false; }
    }

    /** The PO and one of its lines, for making things from it - an issued PO someone may register. */
    private static function lineFor(PDO $conn, ActorContext $ctx, int $id, int $lineId): array
    {
        self::mustRegister($conn, $ctx, $id);
        if (!self::linesReady($conn)) throw new ServiceError('validation', 'not_ready', 'Run System -> Database Verification first.');
        if (!analystCanAccessModule($conn, $ctx->actorId, 'assets')) throw new ServiceError('forbidden', 'forbidden', 'You need the Assets module for that.');
        $po = self::summaryRow($conn, $id);
        if ($po['direction'] !== 'issued') throw new ServiceError('validation', 'invalid_field', 'Only the lines of an issued purchase order become assets or stock.');
        $st = $conn->prepare("SELECT * FROM purchase_order_lines WHERE id = ? AND purchase_order_id = ?");
        $st->execute([$lineId, $id]);
        $line = $st->fetch(PDO::FETCH_ASSOC);
        if (!$line) throw new ServiceError('not_found', 'not_found', 'That line is not on this purchase order.');
        return [$po, $line];
    }

    /** What one unit of a line cost, as typed (net or including tax), and which that is. */
    private static function unitCost(array $po, array $line): array
    {
        return [(float)$line['unit_price'], $po['prices_include_tax'] ? 'gross' : 'net'];
    }

    /**
     * Makes assets from a line: one per item in $units [{hostname, serial}], of $typeId in
     * $statusId. Stops at the first refusal (a hostname in use) and says how many were made.
     * Returns the new asset ids.
     */
    public static function assetsFromLine(PDO $conn, ActorContext $ctx, int $id, int $lineId, array $units, ?int $typeId, ?int $statusId): array
    {
        [$po, $line] = self::lineFor($conn, $ctx, $id, $lineId);
        $units = array_values(array_filter($units, function ($u) { return is_array($u) && trim((string)($u['hostname'] ?? '')) !== ''; }));
        if (!$units) throw new ServiceError('validation', 'missing_field', 'Give each asset a hostname (a placeholder is fine - the serial number is what an inventory agent matches).');
        if (count($units) > 200) throw new ServiceError('validation', 'invalid_field', 'At most 200 assets at a time.');
        $names = array_map(function ($u) { return mb_strtolower(trim((string)$u['hostname'])); }, $units);
        if (count(array_unique($names)) !== count($names)) throw new ServiceError('validation', 'invalid_field', 'Two of the assets have the same hostname.');
        require_once __DIR__ . '/assets.php';
        [$cost, $basis] = self::unitCost($po, $line);
        $tenantId = $po['tenant_id'];
        $made = [];
        foreach ($units as $u) {
            $in = ['hostname' => trim((string)$u['hostname']), 'order_number' => $po['number'], 'purchase_cost' => $cost, 'purchase_cost_basis' => $basis,
                   'purchase_date' => $po['delivered_date'] ?: ($po['po_date'] ?: null)];
            if (trim((string)($u['serial'] ?? '')) !== '') $in['service_tag'] = trim((string)$u['serial']);
            if ($typeId) $in['asset_type_id'] = $typeId;
            if ($statusId) $in['asset_status_id'] = $statusId;
            if ($po['party_type'] === 'supplier' && $po['supplier_id']) $in['supplier_id'] = $po['supplier_id'];
            if ($po['cost_centre_id']) $in['cost_centre_id'] = $po['cost_centre_id'];
            try {
                $aid = AssetsService::createAsset($conn, $ctx, $in, 'From purchase order ' . $po['number'], $tenantId);
            } catch (ServiceError $e) {
                if ($made) self::audit($conn, $id, $ctx, 'assets_made', null, count($made) . ' - ' . $line['description']);
                throw new ServiceError($e->kind, $e->errorCode, ($made ? count($made) . ' made, then: ' : '') . '"' . $in['hostname'] . '" - ' . $e->getMessage());
            }
            $conn->prepare("INSERT IGNORE INTO purchase_order_links (purchase_order_id, entity_type, entity_id, linked_by, line_id) VALUES (?, 'asset', ?, ?, ?)")
                 ->execute([$id, $aid, $ctx->actorId ?: null, $lineId]);
            $made[] = $aid;
        }
        self::audit($conn, $id, $ctx, 'assets_made', null, count($made) . ' - ' . $line['description']);
        return $made;
    }

    /** Books $quantity of a line into consumable stock as $itemId - a delivery naming the PO. */
    public static function stockFromLine(PDO $conn, ActorContext $ctx, int $id, int $lineId, int $itemId, $quantity): array
    {
        [$po, $line] = self::lineFor($conn, $ctx, $id, $lineId);
        require_once __DIR__ . '/consumables.php';
        $it = $conn->prepare("SELECT tenant_id FROM consumable_items WHERE id = ?");
        $it->execute([$itemId]);
        $itemTenant = $it->fetchColumn();
        $poTenant = $po['tenant_id'] ?: getDefaultTenantId($conn);
        if ($itemTenant === false || ((int)$itemTenant ?: getDefaultTenantId($conn)) !== (int)$poTenant) throw new ServiceError('validation', 'invalid_field', 'Choose a consumable of the purchase order\'s own company.');
        [$cost] = self::unitCost($po, $line);
        $r = ConsumablesService::receiveDelivery($conn, $ctx, [
            'supplier_id' => $po['party_type'] === 'supplier' ? $po['supplier_id'] : null,
            'order_ref' => $po['number'], 'received_date' => gmdate('Y-m-d'),
            'note' => 'From purchase order ' . $po['number'] . ': ' . $line['description'],
            'lines' => [['item_id' => $itemId, 'quantity' => $quantity, 'unit_cost' => $cost]],
        ]);
        $conn->prepare("INSERT IGNORE INTO purchase_order_links (purchase_order_id, entity_type, entity_id, linked_by, line_id, quantity) VALUES (?, 'consumable_delivery', ?, ?, ?, ?)")
             ->execute([$id, (int)$r['delivery_id'], $ctx->actorId ?: null, $lineId, (int)$quantity]);
        self::audit($conn, $id, $ctx, 'stock_booked', null, (int)$quantity . ' - ' . $line['description']);
        return $r;
    }

    /**
     * How many of each line arrived (Settings -> General, "Received quantity per line").
     * $received = [line_id => quantity]; with $markDelivered, a PO whose every line has fully
     * arrived moves to Delivered.
     */
    public static function receiveLines(PDO $conn, ActorContext $ctx, int $id, array $received, bool $markDelivered = false): array
    {
        self::mustRegister($conn, $ctx, $id);
        if (!self::linesReady($conn) || !self::settings($conn)['received_qty']) throw new ServiceError('validation', 'not_ready', 'Switch on "Received quantity per line" in Settings -> General first.');
        $lines = [];
        foreach (self::lines($conn, $id) as $l) $lines[$l['id']] = $l;
        $upd = $conn->prepare("UPDATE purchase_order_lines SET received_qty = ? WHERE id = ? AND purchase_order_id = ?");
        foreach ($received as $lineId => $q) {
            $lineId = (int)$lineId;
            if (!isset($lines[$lineId])) throw new ServiceError('validation', 'invalid_field', 'That line is not on this purchase order.');
            $q = ($q === '' || $q === null) ? null : round((float)$q, 2);
            if ($q !== null && ($q < 0 || $q > $lines[$lineId]['quantity'])) throw new ServiceError('validation', 'invalid_field', 'Received is between 0 and the quantity ordered (' . $lines[$lineId]['quantity'] . ') for "' . $lines[$lineId]['description'] . '".');
            $old = $lines[$lineId]['received_qty'];
            if ($old === $q || ($old !== null && $q !== null && abs($old - $q) < 0.001)) continue;
            $upd->execute([$q, $lineId, $id]);
            self::audit($conn, $id, $ctx, 'received', $old !== null ? (string)$old : null, ($q !== null ? (string)$q : '0') . ' of ' . $lines[$lineId]['quantity'] . ' - ' . $lines[$lineId]['description']);
            $lines[$lineId]['received_qty'] = $q;
        }
        $all = $lines && !array_filter($lines, function ($l) { return ($l['received_qty'] ?? 0) + 0.001 < $l['quantity']; });
        $some = !$all && array_filter($lines, function ($l) { return ($l['received_qty'] ?? 0) > 0.001; });
        if (($all || $some) && $markDelivered) {
            $po = self::summaryRow($conn, $id);
            // All of it: Delivered. Some of it (#603): Partially delivered - but only forward, from
            // Ordered, and only when the team has a status with that meaning in use.
            $to = $all && !in_array($po['stage'], ['delivered', 'closed', 'archived'], true) ? 'delivered'
                : (!$all && $po['stage'] === 'ordered' ? 'part_delivered' : null);
            if ($to) {
                $sid = self::statusIdFor($conn, $to, $po['tenant_id'] !== null ? (int)$po['tenant_id'] : null);   // #603: the company's own
                if ($sid) self::save($conn, $ctx, ['status_id' => $sid], $id);
            }
        }
        return ['all_received' => $all, 'lines' => self::lines($conn, $id)];
    }

    /** The asset types and statuses (for a PO's company) the Assets dialog offers. */
    public static function assetChoices(PDO $conn, ?int $tenantId): array
    {
        $types = $conn->query("SELECT id, name FROM asset_types WHERE is_active = 1 ORDER BY display_order, name")->fetchAll(PDO::FETCH_ASSOC);
        $st = $conn->prepare("SELECT id, name FROM asset_status_types WHERE is_active = 1 AND is_retired = 0 AND (tenant_id IS NULL OR tenant_id = ?) ORDER BY display_order, name");
        try { $st->execute([$tenantId]); $statuses = $st->fetchAll(PDO::FETCH_ASSOC); }
        catch (Throwable $e) { $statuses = $conn->query("SELECT id, name FROM asset_status_types WHERE is_active = 1 ORDER BY display_order, name")->fetchAll(PDO::FETCH_ASSOC); }
        $cast = function ($r) { return ['id' => (int)$r['id'], 'name' => $r['name']]; };
        return ['types' => array_map($cast, $types), 'statuses' => array_map($cast, $statuses)];
    }

    /** Are the stage 3 actual cost and delivered columns there? */
    public static function deliveryCostReady(PDO $conn): bool
    {
        static $known = null;
        if ($known !== null) return $known;
        try { $conn->query("SELECT actual_cost, actual_net, delivered_date FROM purchase_orders LIMIT 0"); return $known = true; }
        catch (Throwable $e) { return $known = false; }
    }

    /** What a status means (its stage), or null. */
    private static function stageOf(PDO $conn, int $statusId): ?string
    {
        $st = $conn->prepare("SELECT stage FROM purchase_order_statuses WHERE id = ?");
        $st->execute([$statusId]);
        $s = $st->fetchColumn();
        return $s === false ? null : (string)$s;
    }

    /** Is the expected delivery column there (7.0.0)? */
    public static function deliveryReady(PDO $conn): bool
    {
        static $known = null;
        if ($known !== null) return $known;
        try { $conn->query("SELECT expected_delivery_date FROM purchase_orders LIMIT 0"); return $known = true; }
        catch (Throwable $e) { return $known = false; }
    }

    /** Rewrite the expected deliveries on the Calendar (includes/po_delivery_calendar.php) - never fails a save. */
    public static function syncCalendar(PDO $conn): void
    {
        try {
            require_once __DIR__ . '/../po_delivery_calendar.php';
            syncPurchaseOrderCalendar($conn);
        } catch (Throwable $e) {
            error_log('purchase order calendar sync: ' . $e->getMessage());
        }
    }

    /** Are the stage 2 columns there (Requested by, Category)? */
    public static function stage2Ready(PDO $conn): bool
    {
        static $known = null;
        if ($known !== null) return $known;
        try {
            $conn->query("SELECT requested_by_user_id, category_id FROM purchase_orders LIMIT 0");
            $conn->query("SELECT id FROM purchase_order_categories LIMIT 0");
            return $known = true;
        } catch (Throwable $e) {
            return $known = false;
        }
    }

    /** The categories (Settings -> Categories), in order. */
    public static function categories(PDO $conn, bool $activeOnly = false): array
    {
        if (!self::stage2Ready($conn)) return [];
        $rows = $conn->query("SELECT c.id, c.name, c.display_order, c.is_active,
                                     (SELECT COUNT(*) FROM purchase_orders po WHERE po.category_id = c.id) AS in_use
                                FROM purchase_order_categories c" . ($activeOnly ? " WHERE c.is_active = 1" : "") . "
                               ORDER BY c.display_order, c.name")->fetchAll(PDO::FETCH_ASSOC);
        return array_map(function ($r) {
            return ['id' => (int)$r['id'], 'name' => $r['name'], 'display_order' => (int)$r['display_order'],
                    'is_active' => (bool)$r['is_active'], 'in_use' => (int)$r['in_use']];
        }, $rows);
    }

    public static function saveCategory(PDO $conn, array $in, ?int $id = null): int
    {
        if (!self::stage2Ready($conn)) throw new ServiceError('validation', 'not_ready', 'Run System -> Database Verification first.');
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80) throw new ServiceError('validation', 'invalid_field', 'A category needs a name of up to 80 characters.');
        $active = array_key_exists('is_active', $in) ? (int)!empty($in['is_active']) : 1;
        if ($id) {
            $conn->prepare("UPDATE purchase_order_categories SET name = ?, is_active = ? WHERE id = ?")->execute([$name, $active, $id]);
            return $id;
        }
        $order = (int)$conn->query("SELECT COALESCE(MAX(display_order), 0) + 10 FROM purchase_order_categories")->fetchColumn();
        $conn->prepare("INSERT INTO purchase_order_categories (name, display_order, is_active) VALUES (?, ?, ?)")->execute([$name, $order, $active]);
        return (int)$conn->lastInsertId();
    }

    /** Delete a category no PO uses; one in use is retired instead (untick In use). */
    public static function deleteCategory(PDO $conn, int $id): void
    {
        $st = $conn->prepare("SELECT COUNT(*) FROM purchase_orders WHERE category_id = ?");
        $st->execute([$id]);
        if ((int)$st->fetchColumn() > 0) throw new ServiceError('validation', 'in_use', 'Purchase orders use this category. Untick In use to retire it instead.');
        $conn->prepare("DELETE FROM purchase_order_categories WHERE id = ?")->execute([$id]);
    }

    public static function moveCategory(PDO $conn, int $id, int $dir): void
    {
        $ids = array_column(self::categories($conn), 'id');
        $i = array_search($id, $ids, true);
        $j = $i === false ? false : $i + ($dir < 0 ? -1 : 1);
        if ($i === false || $j < 0 || $j >= count($ids)) return;
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        $st = $conn->prepare("UPDATE purchase_order_categories SET display_order = ? WHERE id = ?");
        foreach ($ids as $k => $cid) $st->execute([($k + 1) * 10, $cid]);
    }

    /** Ids of the POs whose current step this analyst may decide now (approvalWaitingFor). */
    public static function waitingOn(PDO $conn, int $analystId): array
    {
        if (!self::stage2Ready($conn) || !approvalsReady($conn)) return [];
        return array_values(array_map(function ($w) { return (int)$w['subject_id']; },
            array_filter(approvalWaitingFor($conn, $analystId), function ($w) { return $w['subject_type'] === 'purchase_order'; })));
    }

    /** The fields a step's "Only when" (and a chain's "Use this chain when") can look at. */
    public static function approvalFieldLabels(): array
    {
        return ['Total', 'Category', 'Cost centre', 'Direction', 'Supplier', 'Company'];   // Company: 7.0.0 stage 3 (Ed - several companies)
    }

    /** Engine: what it needs to know about a PO. Null when it has gone. */
    public static function approvalContext(PDO $conn, int $id): ?array
    {
        $st = $conn->prepare("SELECT * FROM purchase_orders WHERE id = ?");
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        return [
            'title'              => (string)$r['title'],
            'number'             => $r['number'] ?: ('PO #' . (int)$r['id']),
            'url'                => 'purchase-orders/view.php?id=' . (int)$r['id'],
            'tenant_id'          => $r['tenant_id'] !== null ? (int)$r['tenant_id'] : null,
            'requester_user_id'  => isset($r['requested_by_user_id']) ? (int)$r['requested_by_user_id'] : 0,
            'cost_centre_id'     => $r['cost_centre_id'] !== null ? (int)$r['cost_centre_id'] : null,
            // Whoever registered it does not approve it either (it is "their" PO).
            'sender_analyst_ids' => array_values(array_filter([(int)$r['registered_by_analyst_id']])),
            'state'              => $r['status_id'] !== null ? (string)(int)$r['status_id'] : null,
        ];
    }

    /** Engine: field => value for conditions, by lower-cased label (plus the currency). */
    public static function approvalFields(PDO $conn, int $id): array
    {
        $po = self::summaryRow($conn, $id);
        if (!$po) return [[], []];
        $answers = [
            'total'       => $po['total'] !== null ? (string)$po['total'] : '',
            'currency'    => (string)$po['currency'],
            'category'    => (string)($po['category'] ?? ''),
            'cost centre' => (string)($po['cost_centre'] ?? ''),
            'direction'   => (string)$po['direction'],
            'supplier'    => (string)$po['party'],
            'company'     => self::companyName($conn, $po['tenant_id']),
        ];
        $labels = [];
        foreach (array_merge(self::approvalFieldLabels(), ['Currency']) as $l) $labels[mb_strtolower($l)] = $l;
        return [$answers, $labels];
    }

    /** One PO shaped, with no reader's scope - for the engine, which checks access itself. */
    public static function summaryRow(PDO $conn, int $id): ?array
    {
        $st = $conn->prepare(self::baseSelect($conn) . " WHERE po.id = ?");
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? self::shape($r, self::settings($conn)['overdue_days']) : null;
    }

    /** Engine: may this analyst see it? */
    public static function approvalCanSee(PDO $conn, int $analystId, int $id): bool
    {
        return self::canSee($conn, $analystId, $id);
    }

    /**
     * Engine: the approval moved - keep the PO's status in step, and say so in its history.
     * In approval = the step's own status if it has one ("Awaiting supervisor approval"),
     * else the first status meaning In approval; returned, rejected and approved likewise;
     * withdrawn = back to the status it had when it was sent.
     */
    public static function approvalChanged(PDO $conn, int $id, array $a, string $event): void
    {
        $stage = ['started' => 'approval', 'step_passed' => 'approval', 'resubmitted' => 'approval',
                  'returned' => 'returned', 'rejected' => 'rejected', 'approved' => 'approved'][$event] ?? null;
        $target = null;
        // #603: the PO's company's statuses - a step's status that company hides falls back to
        // its own first status with that meaning, like a step's status taken out of use.
        $tq = $conn->prepare("SELECT tenant_id FROM purchase_orders WHERE id = ?");
        $tq->execute([$id]);
        $tid = $tq->fetchColumn();
        $tid = $tid !== false && $tid !== null ? (int)$tid : null;
        if ($event === 'withdrawn' || $event === 'reopened') {
            $target = (int)($a['before_state'] ?? 0) ?: self::defaultStatusId($conn, $tid);
        } elseif ($stage === 'approval') {
            $steps = json_decode((string)$a['steps'], true) ?: [];
            $want = (int)($steps[(int)$a['step_no'] - 1]['status_id'] ?? 0);
            foreach ($want ? self::statusesFor($conn, $tid) : [] as $s) {
                if ($s['id'] === $want && $s['stage'] === 'approval') { $target = $want; break; }
            }
        }
        if ($target === null && $stage !== null) $target = self::statusIdFor($conn, $stage, $tid);
        $cur = $conn->prepare("SELECT status_id FROM purchase_orders WHERE id = ?");
        $cur->execute([$id]);
        $old = $cur->fetchColumn();
        // Who did it: the latest event that names someone (a person deciding in the portal leaves it blank).
        // Who did it: the latest event that names someone (skipped / fallback events name nobody).
        // A person deciding on the portal is not staff: the history names them in the text instead.
        $who = $conn->prepare("SELECT e.analyst_id, e.user_id, COALESCE(NULLIF(u.display_name, ''), u.email) AS person
                                 FROM approval_events e LEFT JOIN users u ON u.id = e.user_id
                                WHERE e.approval_id = ? AND (e.analyst_id IS NOT NULL OR e.user_id IS NOT NULL) ORDER BY e.id DESC LIMIT 1");
        $who->execute([(int)$a['id']]);
        $w = $who->fetch(PDO::FETCH_ASSOC) ?: [];
        $actor = new ActorContext((int)($w['analyst_id'] ?? 0), null, 'ui', 'en', '');
        $byPerson = !empty($w['user_id']) ? ' (' . $w['person'] . ', portal)' : '';
        if ($target && (int)$old !== $target) {
            $conn->prepare("UPDATE purchase_orders SET status_id = ?, status_changed_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$target, $id]);
            self::audit($conn, $id, $actor, 'status_id', self::auditValue($conn, 'status_id', $old), self::auditValue($conn, 'status_id', $target));
        }
        $words = ['started' => 'Sent for approval', 'step_passed' => 'Step approved', 'resubmitted' => 'Sent back into approval',
                  'returned' => 'Returned for corrections', 'rejected' => 'Rejected', 'approved' => 'Fully approved', 'withdrawn' => 'Withdrawn from approval', 'reopened' => 'Reopened after approval, to change it'];
        self::audit($conn, $id, $actor, 'approval', null, ($words[$event] ?? $event) . ($a['chain_name'] && $event === 'started' ? ' (' . $a['chain_name'] . ')' : '') . $byPerson);
    }

    /**
     * A PO's approval for its page, with what this reader may do: send, decide, resubmit,
     * withdraw, override. Null-safe before Database Verification.
     */
    public static function approval(PDO $conn, ActorContext $ctx, int $id): array
    {
        self::need($conn);
        self::mustSee($conn, $ctx, $id);
        if (!approvalsReady($conn) || !self::stage2Ready($conn)) return ['ready' => false];
        $view = approvalView($conn, 'purchase_order', $id);
        $a = approvalLatest($conn, 'purchase_order', $id);
        $register = analystHasCapability($conn, $ctx->actorId, Cap::PURCHASE_ORDERS_REGISTER);
        $admin = analystIsAdmin($conn, $ctx->actorId);   // the actor's own record, not the web session - same answer for the screen, REST and AI
        $open = approvalIsOpen($a);
        return [
            'ready'        => true,
            'approval'     => $view,
            'chains'       => array_map(function ($c) { return ['id' => $c['id'], 'name' => $c['name']]; }, approvalChains($conn, 'purchase_order', true)),
            // Not on an approved one: Reopen is how an approved PO is changed (slice 6).
            'can_send'     => $register && !$open && !($a && $a['status'] === 'approved'),
            'can_decide'   => $a && approvalMayDecide($conn, $a, $ctx->actorId),
            'can_resubmit' => $register && $a && $a['status'] === 'returned',
            'can_withdraw' => $register && $open,
            'can_remind'   => $register && $a && $a['status'] === 'pending'
                              && (empty($a['reminded_datetime']) || strtotime($a['reminded_datetime'] . ' UTC') <= time() - 86400),
            'can_override' => $admin && $a && $a['status'] === 'pending',
            'can_reopen'   => $register && $a && $a['status'] === 'approved',
            // slice 6: the signed record, the PDF copy, and what changed since it was approved
            'record'       => $a && !empty($a['record_item_id']) ? [
                'item_id' => (int)$a['record_item_id'], 'sha256' => $a['record_sha256'],
                'pdf_item_id' => $a['pdf_item_id'] ? (int)$a['pdf_item_id'] : null,
                'data' => json_decode((string)$a['record_data'], true)] : null,
            'can_save_pdf' => $register && $a && !empty($a['record_item_id']) && empty($a['pdf_item_id']),
            'changed'      => $a && $a['status'] === 'approved' ? self::changedSinceApproval($conn, $a) : [],
        ];
    }

    public static function sendForApproval(PDO $conn, ActorContext $ctx, int $id, ?int $chainId = null): array
    {
        self::mustRegister($conn, $ctx, $id);
        PurchaseOrderBudgets::enforce($conn, $id);   // 7.0.0 stage 3: Settings -> Budgets may say a budget may not go over
        try {
            $a = approvalStart($conn, 'purchase_order', $id, $ctx->actorId, $chainId ?: null);
            self::afterApprovalChange($conn, $id);
            return $a;
        } catch (InvalidArgumentException | RuntimeException $e) {
            throw new ServiceError('validation', 'approval', $e->getMessage());
        }
    }

    public static function decideApproval(PDO $conn, ActorContext $ctx, int $id, string $decision, string $typedName, string $comment, string $ip): array
    {
        self::need($conn);
        self::mustSee($conn, $ctx, $id);
        $a = approvalLatest($conn, 'purchase_order', $id);
        if (!$a) throw new ServiceError('validation', 'approval', 'It is not in approval.');
        try {
            $r = approvalDecide($conn, (int)$a['id'], ['analyst_id' => $ctx->actorId], $decision, $typedName, $comment, $ip);
            if ($r['result'] !== 'recorded') self::afterApprovalChange($conn, $id);   // a vote that decided nothing tells nobody
            return $r;
        } catch (InvalidArgumentException $e) {
            throw new ServiceError('validation', 'approval', $e->getMessage());
        }
    }

    public static function resubmitApproval(PDO $conn, ActorContext $ctx, int $id, string $note = ''): array
    {
        self::mustRegister($conn, $ctx, $id);
        $a = approvalLatest($conn, 'purchase_order', $id);
        if (!$a) throw new ServiceError('validation', 'approval', 'It is not in approval.');
        PurchaseOrderBudgets::enforce($conn, $id);   // 7.0.0 stage 3: corrected, it still may not take its budget over
        try {
            $r = approvalResubmit($conn, (int)$a['id'], $ctx->actorId, self::settings($conn)['approval_restart'], $note);
            self::afterApprovalChange($conn, $id);
            return $r;
        } catch (InvalidArgumentException $e) {
            throw new ServiceError('validation', 'approval', $e->getMessage());
        }
    }

    public static function withdrawApproval(PDO $conn, ActorContext $ctx, int $id, string $reason): array
    {
        self::mustRegister($conn, $ctx, $id);
        $a = approvalLatest($conn, 'purchase_order', $id);
        if (!$a) throw new ServiceError('validation', 'approval', 'It is not in approval.');
        try {
            return approvalWithdraw($conn, (int)$a['id'], $ctx->actorId, $reason);
        } catch (InvalidArgumentException $e) {
            throw new ServiceError('validation', 'approval', $e->getMessage());
        }
    }

    /** An administrator decides a stuck or urgent step without the votes (screen only). */
    public static function overrideApproval(PDO $conn, ActorContext $ctx, int $id, string $decision, string $typedName, string $reason, string $ip): array
    {
        self::need($conn);
        self::mustSee($conn, $ctx, $id);
        // TRAP: never sessionIsAdmin() in a service - it reads the web login, so REST and the AI
        // tools would get a different answer for the same person. Ask about the actor.
        if (!analystIsAdmin($conn, $ctx->actorId)) throw new ServiceError('forbidden', 'forbidden', 'Only an administrator can override an approval.');
        $a = approvalLatest($conn, 'purchase_order', $id);
        if (!$a) throw new ServiceError('validation', 'approval', 'It is not in approval.');
        try {
            $r = approvalOverride($conn, (int)$a['id'], $ctx->actorId, $decision, $typedName, $reason, $ip);
            self::afterApprovalChange($conn, $id);
            return $r;
        } catch (InvalidArgumentException $e) {
            throw new ServiceError('validation', 'approval', $e->getMessage());
        }
    }

    /**
     * The portal's Approvals page (7.0.0 stage 2): the POs whose current step this PERSON
     * (users.id - a manager or a cost centre owner, not staff) may decide now, with what
     * they need to decide it. Asked of the engine every time; nothing here is stored.
     *
     * TRAP: a person sees only what their step needs - no IP addresses of earlier sign-offs,
     * no links to staff records, and the documents only when Settings -> Approvals says so
     * (po_portal_documents, off by default - Ed, 19 Dec 2026) and only while the PO waits
     * on them: portalDocumentVersion() is the one door, asked at every download.
     */
    public static function portalApprovals(PDO $conn, int $userId): array
    {
        if ($userId <= 0 || !self::stage2Ready($conn) || !approvalsReady($conn)) return [];
        $out = [];
        foreach (approvalWaitingFor($conn, 0, $userId) as $w) {
            if ($w['subject_type'] !== 'purchase_order') continue;
            $po = self::summaryRow($conn, $w['subject_id']);
            if (!$po) continue;
            $view = approvalView($conn, 'purchase_order', $w['subject_id']);
            $files = self::portalDocumentList($conn, $w['subject_id']);
            $nDocs = count($files);
            if (!self::settings($conn)['portal_documents']) $files = [];   // the setting is off: a count only
            $out[] = [
                'id' => $po['id'], 'number' => $po['number'], 'title' => $po['title'], 'direction' => $po['direction'],
                'party' => $po['party'], 'their_reference' => $po['their_reference'], 'po_date' => $po['po_date'],
                'currency' => $po['currency'], 'total' => $po['total'], 'category' => $po['category'], 'cost_centre' => $po['cost_centre'],
                'requested_by' => $po['requested_by'], 'notes' => $po['notes'], 'lines' => self::lines($conn, $po['id']),
                'documents' => $nDocs, 'files' => $files, 'step' => $w['step'], 'since' => $w['since'],
                'steps' => $view ? $view['steps'] : [],
                'signoffs' => $view ? array_map(function ($x) {
                    return ['when' => $x['decided_datetime'], 'step' => $x['step_name'], 'decision' => $x['decision'],
                            'who' => $x['analyst_name'] ?: $x['user_name'], 'comment' => $x['comment']];
                }, $view['signoffs']) : [],
            ];
        }
        return $out;
    }

    /**
     * Should this person see the portal's Approvals tab for POs? Yes when a PO is waiting
     * on them now, or they have signed one before (so the decided ones stay findable).
     */
    public static function userIsApprover(PDO $conn, int $userId): bool
    {
        if ($userId <= 0 || !self::stage2Ready($conn) || !approvalsReady($conn)) return false;
        $st = $conn->prepare("SELECT 1 FROM approval_signoffs s JOIN approvals a ON a.id = s.approval_id
                               WHERE s.user_id = ? AND a.subject_type = 'purchase_order' LIMIT 1");
        $st->execute([$userId]);
        return (bool)$st->fetchColumn() || (bool)self::portalApprovals($conn, $userId);
    }

    /** The PO folder's current files: id, name, whether it is the original. */
    private static function portalDocumentList(PDO $conn, int $poId): array
    {
        try {
            $st = $conn->prepare("SELECT i.id, i.name, (po.original_item_id = i.id) AS original FROM files_items i
                                    JOIN purchase_orders po ON po.files_folder_id = i.folder_id
                                   WHERE po.id = ? AND i.deleted_datetime IS NULL ORDER BY (po.original_item_id = i.id) DESC, i.name");
            $st->execute([$poId]);
            return array_map(function ($r) { return ['id' => (int)$r['id'], 'name' => $r['name'], 'original' => (bool)$r['original']]; }, $st->fetchAll(PDO::FETCH_ASSOC));
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * The one door for a portal person to a PO's document (Ed, 19 Dec 2026: a setting).
     * Only with Settings -> Approvals -> "People approving on the portal can download the
     * documents" on, only while the PO's CURRENT step waits on this person, and only a
     * file in that PO's own folder. Anything else is "not found" - one answer for all.
     */
    public static function portalDocumentVersion(PDO $conn, int $userId, int $poId, int $itemId): array
    {
        $no = new ServiceError('not_found', 'not_found', 'Document not found.');
        if ($userId <= 0 || !self::stage2Ready($conn) || !approvalsReady($conn) || !self::settings($conn)['portal_documents']) throw $no;
        $a = approvalLatest($conn, 'purchase_order', $poId);
        if (!$a || !approvalMayDecide($conn, $a, 0, $userId)) throw $no;
        $st = $conn->prepare("SELECT i.id AS item_id, i.name, i.folder_id, v.* FROM files_items i
                                JOIN purchase_orders po ON po.files_folder_id = i.folder_id
                                JOIN files_versions v ON v.id = i.current_version_id
                               WHERE po.id = ? AND i.id = ? AND i.deleted_datetime IS NULL");
        $st->execute([$poId, $itemId]);
        $v = $st->fetch(PDO::FETCH_ASSOC);
        if (!$v) throw $no;
        return $v;
    }

    /** A person (portal) decides the PO step waiting on them. The engine checks they may, now. */
    public static function decideApprovalAsPerson(PDO $conn, int $userId, int $id, string $decision, string $typedName, string $comment, string $ip): array
    {
        if ($userId <= 0 || !self::stage2Ready($conn) || !approvalsReady($conn)) throw new ServiceError('validation', 'approval', 'It is not waiting on you.');
        $a = approvalLatest($conn, 'purchase_order', $id);
        if (!$a || !approvalMayDecide($conn, $a, 0, $userId)) throw new ServiceError('validation', 'approval', 'It is not waiting on you.');
        try {
            $r = approvalDecide($conn, (int)$a['id'], ['user_id' => $userId], $decision, $typedName, $comment, $ip);
            if ($r['result'] !== 'recorded') self::afterApprovalChange($conn, $id);
            return $r;
        } catch (InvalidArgumentException $e) {
            throw new ServiceError('validation', 'approval', $e->getMessage());
        }
    }

    /**
     * Tell people about a PO's approval, AFTER the change is committed (7.0.0 stage 2).
     *
     *   waiting at a step  -> whoever may decide it now: staff in the bell
     *                         (purchase_order.awaiting, each person's own switch), people on
     *                         the portal bell, and email when Forms -> Settings -> Approvals
     *                         names a mailbox (the same mailbox catalogue approvals use);
     *   approved / returned / rejected -> who sent it and who registered it
     *                         (purchase_order.decided), never the person who just decided.
     *
     * Best-effort by design: the decision is already saved, so a failure here is logged and
     * never undoes it. Lives in the service so the screens, the portal and the REST API all
     * tell people the same way (wiki Service-Layer-Architecture, "side effects in the service").
     *
     * @param bool $reminder  a Remind: only the current step's deciders, worded as a reminder
     * @return int how many were told
     */
    public static function tellApproval(PDO $conn, int $id, bool $reminder = false): int
    {
        try {
            if (!approvalsReady($conn)) return 0;
            require_once __DIR__ . '/notifications.php';
            $a = approvalLatest($conn, 'purchase_order', $id);
            $po = self::summaryRow($conn, $id);
            if (!$a || !$po) return 0;
            $steps = approvalSteps($a);
            $no = (int)$a['step_no'];
            $stepText = approvalStepLabel($steps[$no - 1] ?? [], $no, count($steps));
            $title = $po['number'] . ' - ' . $po['title'];
            $told = 0;

            if ($a['status'] === 'pending') {
                $pr = approvalProgress($conn, $a);
                $step = ['position' => $no, 'count' => count($steps), 'name' => trim((string)($steps[$no - 1]['name'] ?? ''))];
                $languages = NotificationsService::languages($conn, $pr['waiting_on']);
                foreach (array_unique($pr['waiting_on']) as $aid) {
                    if (!NotificationsService::typeEnabled($conn, $aid, 'purchase_order.awaiting')) continue;
                    $body = NotificationsService::stepText($languages[$aid] ?? 'en', $step, $reminder);
                    if (NotificationsService::notify($conn, ['analyst_id' => $aid, 'event_type' => 'purchase_order.awaiting', 'entity_type' => 'purchase_order',
                        'entity_id' => $id, 'entity_ref' => $po['number'], 'title' => $title, 'body' => $body, 'actor_id' => null, 'actor_name' => null])) $told++;
                }
                foreach (array_unique($pr['waiting_on_users']) as $uid) {
                    $body = NotificationsService::stepText(NotificationsService::portalLanguage($conn, $uid), $step, $reminder);
                    if (NotificationsService::notify($conn, ['portal_user_id' => $uid, 'event_type' => 'purchase_order.awaiting', 'entity_type' => 'purchase_order',
                        'entity_id' => $id, 'entity_ref' => $po['number'], 'title' => $title, 'body' => $body, 'actor_name' => null])) $told++;
                }
                $told += self::emailApprovers($conn, $po, $pr['waiting_on'], $pr['waiting_on_users'], $stepText, $reminder);
                return $told;
            }
            if (!in_array($a['status'], ['approved', 'returned', 'rejected'], true) || $reminder) return 0;
            // Who decided it is told nothing - they know. The latest event names them.
            $by = $conn->prepare("SELECT analyst_id, reason FROM approval_events WHERE approval_id = ? ORDER BY id DESC LIMIT 1");
            $by->execute([(int)$a['id']]);
            $last = $by->fetch(PDO::FETCH_ASSOC) ?: [];
            $reg = $conn->prepare("SELECT registered_by_analyst_id FROM purchase_orders WHERE id = ?");
            $reg->execute([$id]);
            $to = array_unique(array_filter([(int)$a['sent_by_analyst_id'], (int)$reg->fetchColumn()]));
            $languages = NotificationsService::languages($conn, $to);
            foreach ($to as $aid) {
                if ((int)($last['analyst_id'] ?? 0) === $aid) continue;
                if (!NotificationsService::typeEnabled($conn, $aid, 'purchase_order.decided')) continue;
                $body = I18n::tFor($languages[$aid] ?? 'en', 'common.bell.' . $a['status']);
                if (!empty($last['reason'])) $body .= ': ' . mb_substr((string)$last['reason'], 0, 300);
                if (NotificationsService::notify($conn, ['analyst_id' => $aid, 'event_type' => 'purchase_order.decided', 'entity_type' => 'purchase_order',
                    'entity_id' => $id, 'entity_ref' => $po['number'], 'title' => $title, 'body' => $body, 'actor_id' => null, 'actor_name' => null])) $told++;
            }
            return $told;
        } catch (Throwable $e) {
            error_log('purchase order approval notice: ' . $e->getMessage());   // never undoes the decision
            return 0;
        }
    }

    /** Email the deciders, when an approvals mailbox is set (Forms -> Settings -> Approvals). */
    private static function emailApprovers(PDO $conn, array $po, array $staff, array $people, string $stepText, bool $reminder): int
    {
        require_once __DIR__ . '/../catalogue_approval_people.php';
        $mailboxId = cataloguePeopleAvailable($conn) ? catalogueApprovalOptions($conn)['mailbox_id'] : 0;
        if ($mailboxId <= 0 || (!$staff && !$people)) return 0;
        try {
            require_once __DIR__ . '/../mailbox_send.php';
            require_once __DIR__ . '/../mailbox_graph.php';
            require_once __DIR__ . '/../public_url.php';
            require_once __DIR__ . '/../i18n.php';
            $mb = $conn->prepare('SELECT * FROM target_mailboxes WHERE id = ? AND is_active = 1');
            $mb->execute([$mailboxId]);
            $row = $mb->fetch(PDO::FETCH_ASSOC);
            $mailbox = $row ? decryptMailboxRow($row) : null;
            if (!$mailbox || !mailboxCanSend($mailbox)) return 0;
            $root = rtrim(publicBaseUrl($conn), '/');
            $to = [];
            if ($staff) {
                foreach ($conn->query('SELECT full_name, email FROM analysts WHERE id IN (' . implode(',', array_map('intval', $staff)) . ')')->fetchAll(PDO::FETCH_ASSOC) as $x)
                    $to[] = [$x['email'], $x['full_name'], $root . '/purchase-orders/view.php?id=' . (int)$po['id']];
            }
            if ($people) {
                foreach ($conn->query('SELECT COALESCE(NULLIF(display_name, \'\'), username) AS n, email FROM users WHERE id IN (' . implode(',', array_map('intval', $people)) . ')')->fetchAll(PDO::FETCH_ASSOC) as $x)
                    $to[] = [$x['email'], $x['n'], $root . '/self-service/approvals.php'];
            }
            $e = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
            $sent = 0;
            foreach ($to as [$email, $name, $link]) {
                if (!filter_var((string)$email, FILTER_VALIDATE_EMAIL)) continue;
                $subject = t($reminder ? 'purchase-orders.approval_mail.subject_reminder' : 'purchase-orders.approval_mail.subject', ['number' => $po['number']]);
                $html = '<p>' . $e(t('purchase-orders.approval_mail.hello', ['name' => $name])) . '</p>'
                      . '<p>' . $e(t($reminder ? 'purchase-orders.approval_mail.intro_reminder' : 'purchase-orders.approval_mail.intro', ['number' => $po['number']])) . '</p>'
                      . '<p><strong>' . $e($po['title']) . '</strong><br>' . $e($po['party']) . ($po['total'] !== null ? ' - ' . $e(Money::format($po['total'], $po['currency'])) : '') . '</p>'
                      . '<p>' . $e($stepText) . '</p>'
                      . '<p><a href="' . $e($link) . '">' . $e(t('purchase-orders.approval_mail.open')) . '</a></p>';
                if (mailboxSendSimple($conn, $mailbox, (string)$email, $subject, $html, 'po_approval') === null) $sent++;
            }
            return $sent;
        } catch (Throwable $e) {
            error_log('purchase order approval email: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Remind whoever the current step waits on - at most once a day per PO, so a button
     * pressed twice does not nag (approvals.reminded_datetime).
     */
    public static function remindApproval(PDO $conn, ActorContext $ctx, int $id): int
    {
        self::mustRegister($conn, $ctx, $id);
        $a = approvalLatest($conn, 'purchase_order', $id);
        if (!$a || $a['status'] !== 'pending') throw new ServiceError('validation', 'approval', 'It is not waiting for a decision.');
        if (!empty($a['reminded_datetime']) && strtotime($a['reminded_datetime'] . ' UTC') > time() - 86400) {
            throw new ServiceError('validation', 'approval', 'A reminder was sent in the last day.');
        }
        $conn->prepare("UPDATE approvals SET reminded_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([(int)$a['id']]);
        approvalEvent($conn, (int)$a['id'], 'reminded', null, null, $ctx->actorId);
        return self::tellApproval($conn, $id, true);
    }

    /**
     * After any approval change is committed (7.0.0 stage 2): tell people, and - when the
     * approval has just finished - write its signed record (slice 6). One place, so the
     * screens, the portal and the REST API all do the same.
     */
    public static function afterApprovalChange(PDO $conn, int $id): void
    {
        self::tellApproval($conn, $id);
        self::syncCalendar($conn);   // a rejected PO's delivery leaves the calendar
        // Workflow triggers: what just happened, read from the approval's own latest event.
        try {
            $a = approvalLatest($conn, 'purchase_order', $id);
            if ($a) {
                $ev = $conn->prepare("SELECT action, reason FROM approval_events WHERE approval_id = ? AND action IN ('started', 'resubmitted', 'approved', 'returned', 'rejected') ORDER BY id DESC LIMIT 1");
                $ev->execute([(int)$a['id']]);
                $e = $ev->fetch(PDO::FETCH_ASSOC) ?: [];
                $map = ['started' => 'sent_for_approval', 'resubmitted' => 'sent_for_approval', 'approved' => 'approved', 'returned' => 'returned', 'rejected' => 'rejected'];
                $want = ['pending' => ['sent_for_approval'], 'approved' => ['approved'], 'returned' => ['returned'], 'rejected' => ['rejected']][$a['status']] ?? [];
                $what = $map[$e['action'] ?? ''] ?? null;
                if ($what && in_array($what, $want, true)) {
                    $steps = approvalSteps($a);
                    self::fireWorkflow($conn, 'purchase_order.' . $what, $id, ['approval' => [
                        'chain' => (string)$a['chain_name'],
                        'step' => approvalStepLabel($steps[(int)$a['step_no'] - 1] ?? [], (int)$a['step_no'], count($steps)),
                        'comment' => (string)($e['reason'] ?? ''),
                    ]]);
                }
            }
        } catch (Throwable $e) {
            error_log('purchase order workflow: ' . $e->getMessage());
        }
        try {
            $a = approvalLatest($conn, 'purchase_order', $id);
            if (!$a || !empty($a['record_item_id'])) return;
            if ($a['status'] === 'approved' || ($a['status'] === 'rejected' && self::settings($conn)['record_on_reject'])) {
                self::writeApprovalRecord($conn, $a);
            }
        } catch (Throwable $e) {
            // The decision stands; a record that could not be written is logged and shown as missing.
            error_log('purchase order signed record: ' . $e->getMessage());
        }
    }

    /**
     * The signed record (slice 6, decided with Ed on 19 Dec 2026): written by the SERVER the
     * moment an approval finishes, whatever finished it (screen, portal, REST, AI), so it
     * never waits for a browser. The data is kept on the approval (record_data, never
     * changed) and written as a page into the PO's Files folder - a new file ('rename'),
     * never a version of another, in a module-managed folder nobody can change in Files -
     * with its SHA-256 beside it. The PDF is made from the same data in the browser
     * (pdf-writer.js, every language), and may be saved back as a copy.
     *
     * TRAP: every value in the page is escaped and the page has no script. It is a stored
     * web page someone may open years later - it must never run anything.
     */
    public static function writeApprovalRecord(PDO $conn, array $a): void
    {
        $id = (int)$a['subject_id'];
        $po = self::summaryRow($conn, $id);
        if (!$po) return;
        $view = approvalView($conn, 'purchase_order', $id);
        $reg = $conn->prepare("SELECT registered_by_analyst_id FROM purchase_orders WHERE id = ?");
        $reg->execute([$id]);
        $registrantId = (int)$reg->fetchColumn();
        $actor = (int)$a['sent_by_analyst_id'] ?: $registrantId;
        $data = [
            'kind' => 'purchase_order', 'outcome' => $a['status'],
            'number' => $po['number'], 'title' => $po['title'], 'direction' => $po['direction'], 'party' => $po['party'],
            'their_reference' => $po['their_reference'], 'po_date' => $po['po_date'], 'currency' => $po['currency'], 'total' => $po['total'],
            'category' => $po['category'], 'cost_centre' => $po['cost_centre'], 'requested_by' => $po['requested_by'], 'registered_by' => $po['registered_by'],
            'chain' => $a['chain_name'], 'started_utc' => $a['started_datetime'], 'finished_utc' => $a['finished_datetime'] ?: gmdate('Y-m-d H:i:s'),
            'steps' => $view ? array_map(function ($s) { return ['no' => $s['no'], 'name' => $s['name'], 'state' => $s['state'], 'skip_detail' => $s['skip_detail']]; }, $view['steps']) : [],
            'signoffs' => $view ? array_map(function ($x) {
                return ['step_no' => (int)$x['step_no'], 'step' => (string)$x['step_name'], 'round' => (int)$x['round'], 'decision' => $x['decision'],
                        'who' => $x['analyst_name'] ?: ($x['user_name'] ? $x['user_name'] . ' (portal)' : ((int)$x['is_override'] ? 'Administrator override' : '')),
                        'typed_name' => $x['typed_name'], 'when_utc' => $x['decided_datetime'], 'ip' => $x['ip_address'],
                        'comment' => $x['comment'], 'override' => (bool)(int)$x['is_override']];
            }, $view['signoffs']) : [],
            'written_utc' => gmdate('Y-m-d H:i:s'),
        ];
        // TRAP: this is an immutable record. Freeze the wording as well as the
        // values. A later translation or a different viewer must not change its
        // HTML when the record is reproduced from record_data.
        // TRAP: the language is the REGISTRANT's saved interface language (English
        // if they have none), never the language of whoever's request finished the
        // approval - that could be any approver, a portal user, the REST API or the
        // AI, so the same kind of record would come out in a different language each
        // time (PR #663 review, 2026-12-30). The page's own language is switched only
        // for the export and always put back.
        require_once __DIR__ . '/../i18n.php';
        $locale = self::recordLocale($conn, $registrantId);
        if ($locale !== 'en') {
            $data['locale'] = $locale;
            $was = I18n::getLocale();
            I18n::setLocale($locale);
            try {
                $data['labels'] = I18n::exportForJs(['purchase-orders'])['purchase-orders']['record_html'];
            } finally {
                I18n::setLocale($was);
            }
        }
        $html = self::approvalRecordHtml($data);
        $sha = hash('sha256', $html);
        $tmp = tempnam(sys_get_temp_dir(), 'porec');
        file_put_contents($tmp, $html);
        try {
            require_once __DIR__ . '/files_save.php';
            $ctx = new ActorContext($actor, null, 'app', 'en', '');
            $folder = self::ensureFolder($conn, $ctx, $id);
            $name = ($a['status'] === 'approved' ? 'Signed approval - ' : 'Rejected - ') . $po['number'] . '.html';
            $res = filesStoreLocalFile($conn, $actor, $folder, $tmp, $name, 'rename');
        } finally {
            @unlink($tmp);
        }
        if (empty($res['item_id'])) throw new RuntimeException('the record could not be stored');
        $snap = $a['status'] === 'approved' ? json_encode(self::approvalFields($conn, $id)[0], JSON_UNESCAPED_UNICODE) : null;
        // Only the first writer wins - two finishing requests can never record twice.
        $u = $conn->prepare("UPDATE approvals SET record_data = ?, record_item_id = ?, record_sha256 = ?, subject_snapshot = ? WHERE id = ? AND record_item_id IS NULL");
        $u->execute([json_encode($data, JSON_UNESCAPED_UNICODE), (int)$res['item_id'], $sha, $snap, (int)$a['id']]);
        self::audit($conn, $id, new ActorContext($actor, null, 'app', 'en', ''), 'approval_record', null, (string)$res['name']);
    }

    /** The record as a page: plain, printable, every value escaped, no script. Times are UTC. */
    /**
     * The language a signed-approval record is written in: the PO registrant's
     * saved interface language, English when they have none or it is not one we
     * support (see the TRAP in writeApprovalRecord()).
     */
    public static function recordLocale(PDO $conn, int $registrantId): string
    {
        if ($registrantId <= 0) return 'en';
        require_once __DIR__ . '/../i18n.php';
        require_once __DIR__ . '/notifications.php';
        $locale = (string)(NotificationsService::languages($conn, [$registrantId])[$registrantId] ?? 'en');
        return array_key_exists($locale, I18n::getSupportedLocales()) ? $locale : 'en';
    }

    public static function approvalRecordHtml(array $d): string
    {
        $e = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
        // Earlier records have no labels. Their original spelling, punctuation
        // and spacing are part of the recorded file's fingerprint.
        $label = static fn(string $key, string $original) => $d['labels'][$key] ?? $original;
        $row = function ($k, $v) use ($e) { return $v === null || $v === '' ? '' : '<tr><th>' . $e($k) . '</th><td>' . $e($v) . '</td></tr>'; };
        $outcome = $d['outcome'] === 'approved' ? $label('approved', 'Approved') : $label('rejected', 'Rejected');
        $h = '<!DOCTYPE html><html lang="' . $e($d['locale'] ?? 'en') . '"><head><meta charset="utf-8"><title>' . $e(($d['outcome'] === 'approved' ? $label('signed', 'Signed approval') . ' - ' : $label('rejected', 'Rejected') . ' - ') . $d['number']) . '</title>'
           . '<style>body{font-family:Arial,Helvetica,sans-serif;color:#222;max-width:820px;margin:24px auto;padding:0 16px}h1{font-size:20px}'
           . 'table{border-collapse:collapse;width:100%;margin:12px 0}th,td{text-align:left;padding:6px 8px;border-bottom:1px solid #ddd;vertical-align:top;font-size:13px}'
           . 'th{color:#555;width:30%}.so th{width:auto;background:#f3f3f3}.foot{color:#666;font-size:12px;margin-top:24px}</style></head><body>'
           . '<h1>' . $e($outcome . ': ' . $label('purchase_order', 'purchase order') . ' ' . $d['number']) . '</h1>'
           . '<table>' . $row($label('title', 'Title'), $d['title']) . $row($label('direction', 'Direction'), $d['direction']) . $row($label('from_to', 'From / to'), $d['party'])
           . $row($label('their_reference', 'Their reference'), $d['their_reference']) . $row($label('po_date', 'PO date'), $d['po_date'])
           . $row($label('total', 'Total'), $d['total'] !== null ? number_format((float)$d['total'], 2) . ' ' . $d['currency'] : '')
           . $row($label('category', 'Category'), $d['category']) . $row($label('cost_centre', 'Cost centre'), $d['cost_centre']) . $row($label('requested_by', 'Requested by'), $d['requested_by'])
           . $row($label('registered_by', 'Registered by'), $d['registered_by']) . $row($label('approval_chain', 'Approval chain'), $d['chain'])
           . $row($label('sent_for_approval_utc', 'Sent for approval (UTC)'), $d['started_utc']) . $row($outcome . ' (UTC)', $d['finished_utc']) . '</table>'
           . '<h2>' . $e($label('steps', 'Steps')) . '</h2><table>';
        foreach ($d['steps'] as $s) {
            $step = $label('step', 'Step') . ' ' . $s['no'] . ($s['name'] !== '' ? ': ' . $s['name'] : '');
            $state = $label('state_' . $s['state'], $s['state']);
            $h .= $row($step, $state . ($s['skip_detail'] ? ' - ' . $s['skip_detail'] : ''));
        }
        $columns = [
            $label('when_utc', 'When (UTC)'), $label('step', 'Step'), $label('decision', 'Decision'),
            $label('by', 'By'), $label('signed_as', 'Signed as'), $label('ip_address', 'IP address'), $label('note', 'Note'),
        ];
        $h .= '</table><h2>' . $e($label('sign_offs', 'Sign-offs')) . '</h2><table class="so"><tr><th>'
            . implode('</th><th>', array_map($e, $columns)) . '</th></tr>';
        foreach ($d['signoffs'] as $x) {
            $h .= '<tr><td>' . $e($x['when_utc']) . '</td><td>' . $e($label('step', 'Step') . ' ' . $x['step_no'] . ($x['step'] !== '' ? ': ' . $x['step'] : '') . ' (' . $label('round', 'round') . ' ' . $x['round'] . ')')
                . '</td><td>' . $e($label($x['decision'], ucfirst($x['decision'])) . ($x['override'] ? ' (' . $label('override', 'override') . ')' : '')) . '</td><td>' . $e($x['who']) . '</td><td>' . $e($x['typed_name'])
                . '</td><td>' . $e($x['ip']) . '</td><td>' . $e($x['comment']) . '</td></tr>';
        }
        if (isset($d['labels']['footer'])) {
            $footer = $e(str_replace('{time}', (string)$d['written_utc'], $d['labels']['footer']));
            $h .= '</table><p class="foot">' . $footer . '</p></body></html>';
        } else {
            $h .= '</table><p class="foot">Written by FreeITSM at ' . $e($d['written_utc']) . ' UTC, when the approval ended. Each sign-off is a recorded sign-off '
                . '(the name typed, the date and time and the IP address), not a legally qualified electronic signature. This page is kept, unchanged, in the '
                . 'purchase order\'s documents; its SHA-256 fingerprint is shown on the purchase order.</p></body></html>';
        }
        return $h;
    }

    /** What has changed since the approval, by field: [[label, approved, now], ...] (the "warn" setting). */
    public static function changedSinceApproval(PDO $conn, array $a): array
    {
        $snap = json_decode((string)($a['subject_snapshot'] ?? ''), true);
        if (!is_array($snap)) return [];
        [$now, $labels] = self::approvalFields($conn, (int)$a['subject_id']);
        $out = [];
        foreach ($snap as $k => $v) {
            $n = $now[$k] ?? '';
            $same = $k === 'total' ? ((string)$v === '' ? (string)$n === '' : (float)$v === (float)$n) : (string)$v === (string)$n;
            if (!$same) $out[] = [$labels[$k] ?? $k, (string)$v, (string)$n];
        }
        return $out;
    }

    /**
     * Fire a purchase_order.* workflow trigger (7.0.0 stage 2), after the change is saved.
     * Best-effort: a workflow that fails never undoes the change - the engine records its
     * own failed runs (Workflows -> History, and Watchtower).
     */
    private static function fireWorkflow(PDO $conn, string $event, int $id, array $extra = []): void
    {
        try {
            $po = self::summaryRow($conn, $id);
            if (!$po) return;
            $email = null;
            if (!empty($po['requested_by_user_id'])) {
                $st = $conn->prepare("SELECT email FROM users WHERE id = ?");
                $st->execute([(int)$po['requested_by_user_id']]);
                $email = $st->fetchColumn() ?: null;
            }
            $payload = [
                'purchase_order' => [
                    'id' => $po['id'], 'number' => $po['number'], 'title' => $po['title'], 'direction' => $po['direction'], 'party' => $po['party'],
                    'their_reference' => $po['their_reference'], 'total' => $po['total'], 'currency' => $po['currency'], 'status' => $po['status'],
                    'category' => $po['category'], 'cost_centre' => $po['cost_centre'], 'registered_by' => $po['registered_by'],
                    'requested_by' => ['id' => $po['requested_by_user_id'], 'name' => $po['requested_by'], 'email' => $email],
                    'url' => 'purchase-orders/view.php?id=' . $po['id'],
                ],
                'tenant_id' => $po['tenant_id'],
            ] + $extra;
            require_once dirname(__DIR__, 2) . '/workflow/includes/engine.php';
            WorkflowEngine::dispatch($event, $payload);
        } catch (Throwable $e) {
            error_log('purchase order workflow ' . $event . ' #' . $id . ': ' . $e->getMessage());
        }
    }

    /**
     * The Watchtower card (7.0.0 stage 2): what is waiting on this analyst, what is overdue,
     * which approvals are stuck (nobody can decide them - an administrator must), and this
     * month's spend - one figure per currency, rejected POs left out. Only POs this analyst
     * may see, as everywhere else.
     */
    public static function watchtowerSummary(PDO $conn, int $analystId): array
    {
        $ctx = new ActorContext($analystId, null, 'ui', 'en', '');
        $rows = self::list($conn, $ctx, ['limit' => 500]);
        $stuck = 0;
        if (self::stage2Ready($conn) && approvalsReady($conn)) {
            $ids = array_column($rows, 'id');
            if ($ids) {
                $st = $conn->query("SELECT * FROM approvals WHERE subject_type = 'purchase_order' AND status = 'pending' AND subject_id IN (" . implode(',', array_map('intval', $ids)) . ")");
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) if (approvalProgress($conn, $a)['stuck']) $stuck++;
            }
        }
        $month = date('Y-m');
        $thisMonth = array_values(array_filter($rows, function ($r) use ($month) { return substr((string)($r['po_date'] ?: $r['created']), 0, 7) === $month; }));
        return [
            'allowed'    => true,
            'total'      => count($rows),
            'waiting_me' => count(self::waitingOn($conn, $analystId)),
            'overdue'    => count(array_filter($rows, function ($r) { return $r['overdue']; })),
            'stuck'      => $stuck,
            'spend'      => array_map(function ($t) { return ['currency' => $t['currency'], 'total' => $t['total'], 'text' => Money::format($t['total'], $t['currency'])]; }, self::totals($thisMonth)),
        ];
    }

    /** Reopen an approved PO, with a reason, so it can be changed and sent again (slice 6). */
    public static function reopenApproval(PDO $conn, ActorContext $ctx, int $id, string $reason): array
    {
        self::mustRegister($conn, $ctx, $id);
        $a = approvalLatest($conn, 'purchase_order', $id);
        if (!$a) throw new ServiceError('validation', 'approval', 'It has not been approved.');
        try {
            return approvalReopen($conn, (int)$a['id'], $ctx->actorId, $reason);
        } catch (InvalidArgumentException $e) {
            throw new ServiceError('validation', 'approval', $e->getMessage());
        }
    }

    /**
     * Keep the PDF copy of the signed record that the browser made from the record's own
     * data (slice 6). Register only: the server cannot read a PDF's text to check it, so
     * this is no more trust than adding any document to the PO - the HTML record, written
     * by the server with its fingerprint, stays the authoritative one. Once only.
     */
    public static function saveApprovalPdf(PDO $conn, ActorContext $ctx, int $id, string $bytes): int
    {
        self::mustRegister($conn, $ctx, $id);
        $a = approvalLatest($conn, 'purchase_order', $id);
        if (!$a || empty($a['record_item_id'])) throw new ServiceError('validation', 'approval', 'There is no signed record yet.');
        if (!empty($a['pdf_item_id'])) return (int)$a['pdf_item_id'];
        if (strncmp($bytes, '%PDF-', 5) !== 0 || strlen($bytes) > 10 * 1024 * 1024) throw new ServiceError('validation', 'not_pdf', 'That is not a PDF.');
        $po = self::summaryRow($conn, $id);
        $tmp = tempnam(sys_get_temp_dir(), 'popdf');
        file_put_contents($tmp, $bytes);
        try {
            require_once __DIR__ . '/files_save.php';
            $folder = self::ensureFolder($conn, $ctx, $id);
            $res = filesStoreLocalFile($conn, $ctx->actorId, $folder, $tmp, ($a['status'] === 'rejected' ? 'Rejected - ' : 'Signed approval - ') . $po['number'] . '.pdf', 'rename');
        } finally {
            @unlink($tmp);
        }
        $u = $conn->prepare("UPDATE approvals SET pdf_item_id = ? WHERE id = ? AND pdf_item_id IS NULL");
        $u->execute([(int)$res['item_id'], (int)$a['id']]);
        if ($u->rowCount()) self::audit($conn, $id, $ctx, 'approval_pdf', null, (string)$res['name']);
        return (int)$res['item_id'];
    }

    public static function mustRegister(PDO $conn, ActorContext $ctx, int $id): void
    {
        self::need($conn);
        self::mustSee($conn, $ctx, $id);
        if (!analystHasCapability($conn, $ctx->actorId, Cap::PURCHASE_ORDERS_REGISTER)) {
            throw new ServiceError('forbidden', 'forbidden', 'You need "Register and edit purchase orders" for that.');
        }
    }

    // ---------------------------------------------------------------- history

    public static function audit(PDO $conn, int $poId, ActorContext $ctx, string $field, ?string $old, ?string $new): void
    {
        try {
            $conn->prepare("INSERT INTO purchase_order_audit (purchase_order_id, analyst_id, field_name, old_value, new_value, source) VALUES (?, ?, ?, ?, ?, ?)")
                 ->execute([$poId, $ctx->actorId ?: null, $field, $old !== null ? mb_substr($old, 0, 1000) : null, $new !== null ? mb_substr($new, 0, 1000) : null, in_array($ctx->source, ['ui', 'api', 'ai'], true) ? $ctx->source : 'app']);
        } catch (Throwable $e) {
            error_log('purchase order audit: ' . $e->getMessage());   // history must never stop a save
        }
    }

    public static function history(PDO $conn, ActorContext $ctx, int $id): array
    {
        self::mustSee($conn, $ctx, $id);
        $st = $conn->prepare("SELECT h.field_name, h.old_value, h.new_value, h.source, h.created_datetime, a.full_name
                                FROM purchase_order_audit h LEFT JOIN analysts a ON a.id = h.analyst_id
                               WHERE h.purchase_order_id = ? ORDER BY h.created_datetime DESC, h.id DESC");
        $st->execute([$id]);
        return array_map(function ($h) {
            return ['field' => $h['field_name'], 'old' => $h['old_value'], 'new' => $h['new_value'], 'by' => $h['full_name'], 'source' => $h['source'], 'when' => $h['created_datetime']];
        }, $st->fetchAll(PDO::FETCH_ASSOC));
    }

    // ---------------------------------------------------------------- links

    /** The PO's links that this person may see - each side's own module and company rules. */
    public static function links(PDO $conn, ActorContext $ctx, int $id): array
    {
        $st = $conn->prepare("SELECT id, entity_type, entity_id FROM purchase_order_links WHERE purchase_order_id = ? ORDER BY entity_type, id");
        $st->execute([$id]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $label = self::linkLabel($conn, $ctx->actorId, $l['entity_type'], (int)$l['entity_id']);
            if ($label === null) continue;   // not theirs to see: left out, not named
            $out[] = ['id' => (int)$l['id'], 'type' => $l['entity_type'], 'entity_id' => (int)$l['entity_id'], 'label' => $label,
                      'url' => function_exists('entityLink') && $l['entity_type'] !== 'software_licence' ? entityLink($l['entity_type'], (int)$l['entity_id']) : ($l['entity_type'] === 'software_licence' ? 'software/licences/' : null)];
        }
        return $out;
    }

    /** The label of a linked record, or null when this person may not see it (or it is gone). */
    /** A linked record's label for a workflow (no analyst to ask): it exists, its module is on. */
    private static function systemLinkLabel(PDO $conn, string $type, int $entityId): ?string
    {
        $def = self::LINK_TYPES[$type] ?? null;
        if (!$def || (function_exists('moduleIsEnabled') && !moduleIsEnabled($conn, $def['module']))) return null;
        try {
            $st = $conn->prepare("SELECT {$def['label']} FROM {$def['table']} WHERE id = ?");
            $st->execute([$entityId]);
            $v = $st->fetchColumn();
        } catch (Throwable $e) {
            return null;
        }
        return $v === false ? null : (string)$v;
    }

    public static function linkLabel(PDO $conn, int $analystId, string $type, int $entityId): ?string
    {
        $def = self::LINK_TYPES[$type] ?? null;
        if (!$def || !analystCanAccessModule($conn, $analystId, $def['module'])) return null;
        if ($type === 'ticket' && !analystCanAccessTicket($conn, $analystId, $entityId)) return null;
        $sql = "SELECT {$def['label']} FROM {$def['table']} WHERE id = ?";
        $args = [$entityId];
        if ($def['tenant'] && $type !== 'ticket') {
            [$tSql, $tArgs] = allAccessibleTenantsFilter($conn, $analystId, $def['table'] . '.' . $def['tenant']);
            $sql .= $tSql;
            $args = array_merge($args, $tArgs);
        }
        try {
            $st = $conn->prepare($sql);
            $st->execute($args);
            $v = $st->fetchColumn();
        } catch (Throwable $e) {
            return null;
        }
        return $v === false ? null : (string)$v;
    }

    /**
     * The install's supplier this name means, or null: exact (ignoring case), then without "Ltd", "Limited", "Inc"...
     * Used by Fill from a document (the assistant) and by the form's nudge when a one-off
     * organisation's name is already a supplier (action supplier_match).
     * 'exact' says the document named it as the install does (its legal or trading name) - the form then
     * shows no "read as" note, even though it labels the supplier by its trading name.
     */
    public static function matchSupplier(PDO $conn, string $name): ?array
    {
        $norm = function (string $s): string {
            $s = mb_strtolower(trim($s));
            $s = preg_replace('/[.,&]/u', ' ', $s);
            $s = preg_replace('/\b(ltd|limited|plc|llc|inc|incorporated|gmbh|ag|bv|sa|sas|srl|co|company|corp|corporation|uk|the)\b/u', ' ', $s);
            return trim(preg_replace('/\s+/u', ' ', $s));
        };
        $want = $norm($name);
        if ($want === '') return null;
        $best = null;
        foreach ($conn->query("SELECT id, legal_name, trading_name FROM suppliers WHERE COALESCE(is_active, 1) = 1")->fetchAll(PDO::FETCH_ASSOC) as $s) {
            foreach ([$s['legal_name'], $s['trading_name']] as $n) {
                if (!$n) continue;
                if (strcasecmp(trim($n), trim($name)) === 0) return ['id' => (int)$s['id'], 'name' => $s['trading_name'] ?: $s['legal_name'], 'exact' => true];
                if ($norm($n) === $want) $best = $best ?: ['id' => (int)$s['id'], 'name' => $s['trading_name'] ?: $s['legal_name'], 'exact' => false];
            }
        }
        return $best;
    }

    /**
     * The records a PO could be linked to, for the search on its Linked records card: what
     * people type (a ticket number or subject, CHG-12 or a change title, a project number or
     * name, an asset tag, hostname, serial, make or model, a licence's software) - newest first, at most
     * $limit, the ones already on this PO left out. An empty $q gives the latest ones.
     *
     * TRAP: every type goes through the same visibility as linking itself - the module, and
     * the ticket scope (departments and companies) or the companies the person can reach - so
     * the list never offers a record that linkLabel() would then refuse, or one they could not see.
     *
     * @return array<int, array{id:int, label:string, sub:string}>
     */
    public static function linkSearch(PDO $conn, ActorContext $ctx, int $poId, string $type, string $q, int $limit = 10): array
    {
        self::mustSee($conn, $ctx, $poId);
        $def = self::LINK_TYPES[$type] ?? null;
        if (!$def || $type === 'consumable_delivery' || !analystCanAccessModule($conn, $ctx->actorId, $def['module'])) return [];
        $q = trim($q);
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $limit = max(1, min(25, $limit));
        $aid = $ctx->actorId;
        $tenant = function (string $col) use ($conn, $aid) { return allAccessibleTenantsFilter($conn, $aid, $col); };
        switch ($type) {
            case 'ticket':
                // Every company they can reach (as analystCanAccessTicket() does), not only the active one.
                [$scope, $args] = ticketScopeFilterForCompanies($conn, $aid, getAccessibleTenantIds($conn, $aid), 't');
                $sql = "SELECT t.id, CONCAT(t.ticket_number, ' - ', COALESCE(t.subject, '')) AS label, COALESCE(s.name, '') AS sub
                          FROM tickets t LEFT JOIN ticket_statuses s ON s.id = t.status_id
                         WHERE t.deleted_datetime IS NULL" . ($q !== '' ? " AND (t.ticket_number LIKE ? OR t.subject LIKE ?)" : '') . $scope . "
                         ORDER BY t.updated_datetime DESC";
                $args = array_merge($q !== '' ? [$like, $like] : [], $args);
                break;
            case 'change':
                [$scope, $args] = $tenant('c.tenant_id');
                $sql = "SELECT c.id, CONCAT('CHG-', c.id, ' - ', c.title) AS label, COALESCE(s.name, '') AS sub
                          FROM changes c LEFT JOIN change_statuses s ON s.id = c.status_id
                         WHERE 1=1" . ($q !== '' ? " AND (CONCAT('CHG-', c.id) LIKE ? OR c.title LIKE ?)" : '') . $scope . " ORDER BY c.id DESC";
                $args = array_merge($q !== '' ? [$like, $like] : [], $args);
                break;
            case 'project':
                [$scope, $args] = $tenant('p.tenant_id');
                $sql = "SELECT p.id, TRIM(CONCAT(COALESCE(p.number, ''), ' ', p.name)) AS label, COALESCE(p.status, '') AS sub
                          FROM projects p WHERE 1=1" . ($q !== '' ? " AND (p.number LIKE ? OR p.name LIKE ?)" : '') . $scope . " ORDER BY p.id DESC";
                $args = array_merge($q !== '' ? [$like, $like] : [], $args);
                break;
            case 'asset':
                [$scope, $args] = $tenant('a.tenant_id');
                $sql = "SELECT a.id, COALESCE(NULLIF(a.asset_tag, ''), a.hostname) AS label,
                               TRIM(CONCAT_WS(' - ', NULLIF(a.hostname, COALESCE(NULLIF(a.asset_tag, ''), a.hostname)), NULLIF(TRIM(CONCAT(COALESCE(a.manufacturer, ''), ' ', COALESCE(a.model, ''))), ''), NULLIF(a.service_tag, ''))) AS sub
                          FROM assets a WHERE 1=1" . ($q !== '' ? " AND (a.asset_tag LIKE ? OR a.hostname LIKE ? OR a.service_tag LIKE ? OR a.model LIKE ? OR a.manufacturer LIKE ?)" : '') . $scope . " ORDER BY a.id DESC";
                $args = array_merge($q !== '' ? [$like, $like, $like, $like, $like] : [], $args);
                break;
            case 'software_licence':
                $sql = "SELECT l.id, app.display_name AS label, TRIM(CONCAT_WS(' - ', NULLIF(l.licence_type, ''), CONCAT(l.quantity, ' x'), l.renewal_date)) AS sub
                          FROM software_licences l JOIN software_inventory_apps app ON app.id = l.app_id
                         WHERE 1=1" . ($q !== '' ? " AND app.display_name LIKE ?" : '') . " ORDER BY l.id DESC";
                $args = $q !== '' ? [$like] : [];
                break;
            default:
                return [];
        }
        // Not the ones already on this PO.
        $have = $conn->prepare("SELECT entity_id FROM purchase_order_links WHERE purchase_order_id = ? AND entity_type = ?");
        $have->execute([$poId, $type]);
        $skip = array_map('intval', $have->fetchAll(PDO::FETCH_COLUMN));
        try {
            $st = $conn->prepare($sql . " LIMIT " . ($limit + count($skip)));
            $st->execute($args);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('purchase order link search (' . $type . '): ' . $e->getMessage());   // a part-migrated install: nothing to offer
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            if (in_array((int)$r['id'], $skip, true)) continue;
            $out[] = ['id' => (int)$r['id'], 'label' => (string)$r['label'], 'sub' => (string)$r['sub']];
            if (count($out) >= $limit) break;
        }
        return $out;
    }

    /**
     * Links a PO to a record, found by its id or by what people type (a ticket number, an
     * asset tag, a project number). The person must be able to see both sides.
     *
     * @param ?int $entityId  the record picked from linkSearch() - used as it is, so a pick can
     *                        never be re-read as something else (an asset tag "57" is not asset 57)
     */
    public static function addLink(PDO $conn, ActorContext $ctx, int $id, string $type, string $ref, ?int $entityId = null): array
    {
        self::mustSee($conn, $ctx, $id);
        $def = self::LINK_TYPES[$type] ?? null;
        if (!$def) throw new ServiceError('validation', 'invalid_field', 'Choose what to link to.');
        $ref = trim($ref);
        if ($entityId) $ref = '';
        $entityId = (int)$entityId;
        if (!$entityId && preg_match('/^(?:CHG-|PRJ-)?0*(\d+)$/i', $ref, $m)) $entityId = (int)$m[1];
        if ($def['find'] && $ref !== '') {
            try {
                $st = $conn->prepare("SELECT id FROM {$def['table']} WHERE {$def['find']} = ? LIMIT 1");
                $st->execute([$ref]);
                $found = $st->fetchColumn();
                if ($found !== false) $entityId = (int)$found;
            } catch (Throwable $e) { /* that column is not on this install */ }
        }
        // A workflow links only what exists in a switched-on module; the engine checked the company.
        $label = !$entityId ? null : (self::isWorkflow($ctx) ? self::systemLinkLabel($conn, $type, $entityId) : self::linkLabel($conn, $ctx->actorId, $type, $entityId));
        if ($label === null) throw new ServiceError('validation', 'not_found', 'Nothing you can see matches that.');
        $conn->prepare("INSERT IGNORE INTO purchase_order_links (purchase_order_id, entity_type, entity_id, linked_by) VALUES (?, ?, ?, ?)")
             ->execute([$id, $type, $entityId, $ctx->actorId ?: null]);
        self::audit($conn, $id, $ctx, 'link_added', null, $type . ': ' . $label);
        return self::links($conn, $ctx, $id);
    }

    public static function removeLink(PDO $conn, ActorContext $ctx, int $id, int $linkId): array
    {
        self::mustSee($conn, $ctx, $id);
        $st = $conn->prepare("SELECT entity_type, entity_id FROM purchase_order_links WHERE id = ? AND purchase_order_id = ?");
        $st->execute([$linkId, $id]);
        $l = $st->fetch(PDO::FETCH_ASSOC);
        if ($l) {
            $conn->prepare("DELETE FROM purchase_order_links WHERE id = ?")->execute([$linkId]);
            self::audit($conn, $id, $ctx, 'link_removed', $l['entity_type'] . ' #' . $l['entity_id'], null);
        }
        return self::links($conn, $ctx, $id);
    }

    /**
     * The POs on a record that this person may see - a ticket's, an asset's, a change's...
     * through purchase_order_links; a contract's and a supplier's through the PO's own
     * contract_id / supplier_id (7.0.0: the panels on those pages). Anything else: none.
     */
    public static function linkedTo(PDO $conn, int $analystId, string $type, int $entityId): array
    {
        if ($entityId <= 0 || !self::ready($conn) || !analystCanAccessModule($conn, $analystId, 'purchase-orders')) return [];
        [$scope, $args] = self::scopeSql($conn, $analystId);
        if ($type === 'contract' || $type === 'supplier') {
            // TRAP: the column is chosen from these two literals only - never from $type itself.
            $col = $type === 'contract' ? 'po.contract_id' : 'po.supplier_id';
            // #603: a supplier is also on the POs it is INVOLVED in (a reseller, the manufacturer...).
            $involved = $type === 'supplier' && PurchaseOrderParties::ready($conn);
            $where = $involved ? "($col = ? OR po.id IN (SELECT purchase_order_id FROM purchase_order_parties WHERE supplier_id = ?))" : "$col = ?";
            $st = $conn->prepare(self::baseSelect($conn) . " WHERE $where" . $scope . " ORDER BY po.po_date DESC, po.id DESC");
            $st->execute(array_merge($involved ? [$entityId, $entityId] : [$entityId], $args));
            $days = self::settings($conn)['overdue_days'];
            $rows = array_map(function ($r) use ($days) { return self::shape($r, $days); }, $st->fetchAll(PDO::FETCH_ASSOC));
            if ($involved) {
                // Not its own PO: say as what ("Manufacturer") - the panel shows it under the PO.
                $as = $conn->prepare("SELECT p.purchase_order_id, GROUP_CONCAT(DISTINCT COALESCE(r.name, '') ORDER BY r.display_order SEPARATOR ', ') AS roles
                                        FROM purchase_order_parties p LEFT JOIN purchase_order_org_roles r ON r.id = p.role_id
                                       WHERE p.supplier_id = ? GROUP BY p.purchase_order_id");
                $as->execute([$entityId]);
                $roles = $as->fetchAll(PDO::FETCH_KEY_PAIR);
                foreach ($rows as &$row) {
                    if ($row['party_type'] !== 'supplier' || $row['supplier_id'] !== $entityId) $row['involved_as'] = (string)($roles[$row['id']] ?? '');
                }
                unset($row);
            }
            return $rows;
        }
        if (!isset(self::LINK_TYPES[$type])) return [];
        $st = $conn->prepare(self::baseSelect($conn) . " JOIN purchase_order_links pl ON pl.purchase_order_id = po.id
                               WHERE pl.entity_type = ? AND pl.entity_id = ?" . $scope . " ORDER BY po.created_datetime DESC");
        $st->execute(array_merge([$type, $entityId], $args));
        $days = self::settings($conn)['overdue_days'];
        return array_map(function ($r) use ($days) { return self::shape($r, $days); }, $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * What a set of POs adds up to, per currency and (optionally) per year of the PO date -
     * for "spent so far against the contract" and a supplier's spend by year. Rejected POs
     * are left out: they were never spent. Amounts in different currencies are never added
     * together.
     *
     * @param array $pos  rows from list() / linkedTo()
     * @return array  [{year: ?string, currency, total, count}], newest year first
     */
    public static function totals(array $pos, bool $byYear = false): array
    {
        $out = [];
        foreach ($pos as $p) {
            if ($p['stage'] === 'rejected' || $p['total'] === null) continue;
            $year = $byYear ? substr((string)($p['po_date'] ?: $p['created']), 0, 4) : null;
            $key = $year . '|' . $p['currency'];
            if (!isset($out[$key])) $out[$key] = ['year' => $year, 'currency' => (string)$p['currency'], 'total' => 0.0, 'count' => 0];
            $out[$key]['total'] += (float)$p['total'];
            $out[$key]['count']++;
        }
        $out = array_values($out);
        usort($out, function ($a, $b) { return strcmp((string)$b['year'], (string)$a['year']) ?: strcmp($a['currency'], $b['currency']); });
        return $out;
    }

    // ---------------------------------------------------------------- documents (Files)

    /**
     * The PO's documents folder, made on first use: Purchase orders / 2026 / PO-2026-0042.
     * Every folder is module-managed (FilesAcl::withManaged()) and inherits nothing.
     */
    public static function ensureFolder(PDO $conn, ActorContext $ctx, int $id): int
    {
        $st = $conn->prepare("SELECT files_folder_id, number, created_datetime FROM purchase_orders WHERE id = ?");
        $st->execute([$id]);
        $po = $st->fetch(PDO::FETCH_ASSOC);
        if (!$po) throw new ServiceError('not_found', 'not_found', 'Purchase order not found.');
        if ($po['files_folder_id']) {
            $chk = $conn->prepare("SELECT 1 FROM files_folders WHERE id = ? AND deleted_datetime IS NULL");
            $chk->execute([(int)$po['files_folder_id']]);
            if ($chk->fetchColumn()) return (int)$po['files_folder_id'];
        }
        $top = self::managedFolder($conn, $ctx, null, 'Purchase orders', null);
        $year = self::managedFolder($conn, $ctx, $top, substr((string)$po['created_datetime'], 0, 4), null);
        $name = (string)$po['number'] !== '' ? (string)$po['number'] : ('PO ' . $id);
        $folder = self::managedFolder($conn, $ctx, $year, $name, $id);
        $conn->prepare("UPDATE purchase_orders SET files_folder_id = ? WHERE id = ?")->execute([$folder, $id]);
        return $folder;
    }

    private static function managedFolder(PDO $conn, ActorContext $ctx, ?int $parent, string $name, ?int $recordId): int
    {
        $sql = "SELECT id FROM files_folders WHERE managed_module = 'purchase-orders' AND deleted_datetime IS NULL AND name = ? AND "
             . ($parent === null ? "parent_id IS NULL" : "parent_id = ?") . " AND " . ($recordId === null ? "managed_record_id IS NULL" : "managed_record_id = ?") . " LIMIT 1";
        $args = [$name];
        if ($parent !== null) $args[] = $parent;
        if ($recordId !== null) $args[] = $recordId;
        $st = $conn->prepare($sql);
        $st->execute($args);
        $found = $st->fetchColumn();
        if ($found !== false) return (int)$found;
        $conn->prepare("INSERT INTO files_folders (parent_id, name, inherit_permissions, created_by, created_datetime, managed_module, managed_record_id)
                        VALUES (?, ?, 0, ?, UTC_TIMESTAMP(), 'purchase-orders', ?)")
             ->execute([$parent, $name, $ctx->actorId ?: null, $recordId]);
        if (class_exists('FilesAcl')) FilesAcl::reset();
        return (int)$conn->lastInsertId();
    }

    /** The documents in a PO's folder, newest first, the original marked. */
    private static function documents(PDO $conn, int $id, ?int $folderId, ?int $originalId): array
    {
        if (!$folderId) return [];
        $st = $conn->prepare("SELECT i.id, i.name, i.size_bytes, i.mime_type, v.version_no, v.uploaded_datetime, v.sha256, a.full_name AS uploaded_by,
                                     (SELECT COUNT(*) FROM files_versions vv WHERE vv.item_id = i.id) AS versions
                                FROM files_items i
                                LEFT JOIN files_versions v ON v.id = i.current_version_id
                                LEFT JOIN analysts a ON a.id = v.uploaded_by
                               WHERE i.folder_id = ? AND i.deleted_datetime IS NULL ORDER BY (i.id = ?) DESC, v.uploaded_datetime DESC");
        $st->execute([$folderId, (int)$originalId]);
        return array_map(function ($d) use ($originalId) {
            return ['id' => (int)$d['id'], 'name' => $d['name'], 'size' => (int)$d['size_bytes'], 'mime' => $d['mime_type'],
                    'version' => (int)$d['version_no'], 'versions' => (int)$d['versions'], 'uploaded' => $d['uploaded_datetime'],
                    'uploaded_by' => $d['uploaded_by'], 'sha256' => $d['sha256'], 'original' => (int)$d['id'] === (int)$originalId];
        }, $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Adds a document. The first one becomes THE ORIGINAL unless the person says otherwise;
     * a file with the original's name is stored beside it under a new name - the original
     * is never replaced, and never gets a new version.
     */
    public static function addDocument(PDO $conn, ActorContext $ctx, int $id, string $localPath, string $name, bool $markOriginal): array
    {
        self::need($conn);
        self::mustSee($conn, $ctx, $id);
        require_once __DIR__ . '/files_save.php';
        $folder = self::ensureFolder($conn, $ctx, $id);
        $st = $conn->prepare("SELECT original_item_id FROM purchase_orders WHERE id = ?");
        $st->execute([$id]);
        $original = (int)$st->fetchColumn();
        $res = filesStoreLocalFile($conn, $ctx->actorId, $folder, $localPath, $name, 'rename');
        if (empty($res['item_id'])) throw new ServiceError('validation', 'upload_failed', 'The file could not be stored.');
        if ($original && (int)$res['item_id'] === $original) {
            // TRAP: never let a same-name upload become a new version of the original. 'rename'
            // keeps both, but if the store chose the original anyway, refuse loudly.
            throw new ServiceError('conflict', 'original_locked', 'The original cannot be replaced.');
        }
        if (!$original && $markOriginal) {
            $conn->prepare("UPDATE purchase_orders SET original_item_id = ? WHERE id = ? AND original_item_id IS NULL")->execute([(int)$res['item_id'], $id]);
            self::audit($conn, $id, $ctx, 'original', null, (string)$res['name']);
        } else {
            self::audit($conn, $id, $ctx, 'document_added', null, (string)$res['name']);
        }
        return self::get($conn, $ctx, $id)['documents'];
    }

    /** The file version to send, after checking the person may see the PO and the file is its own. */
    public static function documentVersion(PDO $conn, ActorContext $ctx, int $id, int $itemId): array
    {
        self::mustSee($conn, $ctx, $id);
        $st = $conn->prepare("SELECT i.id, i.name, v.* FROM files_items i
                                JOIN purchase_orders po ON po.files_folder_id = i.folder_id
                                JOIN files_versions v ON v.id = i.current_version_id
                               WHERE po.id = ? AND i.id = ? AND i.deleted_datetime IS NULL");
        $st->execute([$id, $itemId]);
        $v = $st->fetch(PDO::FETCH_ASSOC);
        if (!$v) throw new ServiceError('not_found', 'not_found', 'Document not found.');
        return $v;
    }

    /**
     * The Files resolver (includes/files/managed.php): who may open the managed folders.
     * The module's own top and year folders: anyone with the module (so they can browse to
     * a PO's papers in Files). A PO's folder: whoever may see that PO. Never more than
     * DOWNLOAD - adding papers goes through the PO page, which protects the original.
     *
     * @param array $folders  [folderId => poId|null]
     */
    public static function filesLevels(PDO $conn, int $analystId, array $folders): array
    {
        if (!analystCanAccessModule($conn, $analystId, 'purchase-orders')) return [];
        $poIds = array_values(array_filter($folders));
        $visible = [];
        if ($poIds) {
            [$scope, $args] = self::scopeSql($conn, $analystId);
            $st = $conn->prepare("SELECT po.id FROM purchase_orders po WHERE po.id IN (" . implode(',', array_fill(0, count($poIds), '?')) . ")" . $scope);
            $st->execute(array_merge($poIds, $args));
            $visible = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
        }
        $out = [];
        foreach ($folders as $fid => $poId) {
            if ($poId === null) $out[$fid] = 1;                     // VIEW: browse the module's tree
            elseif (isset($visible[$poId])) $out[$fid] = 2;         // DOWNLOAD
        }
        return $out;
    }

    // ---------------------------------------------------------------- spend (AI, reports)

    /**
     * Totals the POs this person may see, grouped by supplier, cost_centre, contract, month
     * or status - for the AI tool purchase_order_spend and, later, Report Packs.
     * Separate totals per currency: amounts in different currencies are never added together.
     */
    /**
     * One organisation at a glance, for the summary above the list when its name is clicked:
     * how many POs, how many are open and waiting, the value issued to them and received from
     * them this year and last, by month for the last 12 months, and the POs by status.
     *
     * Built from the scoped list(), so it counts only the POs this reader can see. Two rules from
     * spend() and totals(): rejected POs are never counted as value, and currencies are never
     * added together - the money figures come one block per currency.
     *
     * @param array $party  one of ['supplier_id' => int], ['customer_tenant_id' => int], ['party_name' => string]
     * @return array{name:string, kind:string, link:?string, capped:bool, count:int, open:int, waiting:int, years:array{0:int,1:int}, months:string[], money:array, statuses:array}
     */
    public static function partySummary(PDO $conn, ActorContext $ctx, array $party): array
    {
        $f = array_intersect_key($party, array_flip(['supplier_id', 'customer_tenant_id', 'party_name']));
        if (!$f) throw new ServiceError('validation', 'invalid_field', 'Say which organisation.');
        if (!analystCanAccessModule($conn, $ctx->actorId, 'purchase-orders')) throw new ServiceError('forbidden', 'forbidden', 'You need the Purchase orders module for that.');
        [$rows, $capped] = self::allRows($conn, $ctx, $f);
        $kind = isset($f['supplier_id']) ? 'supplier' : (isset($f['customer_tenant_id']) ? 'customer' : 'other');
        $name = $rows ? (string)$rows[0]['party'] : '';
        if ($name === '' && $kind === 'supplier') {
            $st = $conn->prepare("SELECT COALESCE(NULLIF(trading_name, ''), legal_name) FROM suppliers WHERE id = ?");
            $st->execute([(int)$f['supplier_id']]);
            $name = (string)$st->fetchColumn();
        }
        if ($name === '' && $kind === 'other') $name = trim((string)$f['party_name']);
        // A link to the organisation's own page in People - only for someone who can open People.
        $link = null;
        if ($kind !== 'other' && analystCanAccessModule($conn, $ctx->actorId, 'people')) {
            $link = $kind === 'supplier' ? entityLink('supplier', (int)$f['supplier_id']) : entityLink('company', (int)$f['customer_tenant_id']);
        }

        return ['name' => $name, 'kind' => $kind, 'link' => $link, 'capped' => $capped] + self::summarise($conn, $rows);
    }

    /**
     * Every purchase order at a glance - the Dashboard page (7.0.0). The same figures as one
     * organisation's panel (partySummary), over every PO this reader can see, plus the busiest
     * organisations of the last 12 months in each currency.
     */
    public static function overview(PDO $conn, ActorContext $ctx, array $f = []): array
    {
        if (!analystCanAccessModule($conn, $ctx->actorId, 'purchase-orders')) throw new ServiceError('forbidden', 'forbidden', 'You need the Purchase orders module for that.');
        $cf = self::costCentreFilter($f);
        [$rows, $capped] = self::allRows($conn, $ctx, $cf);
        // GH #614: narrowed to a cost centre, the panel is headed with it
        $name = ''; $kind = 'all';
        require_once __DIR__ . '/../i18n.php';
        if (($cf['cost_centre_id'] ?? null) === 'none') { $kind = 'cost_centre'; $name = t('purchase-orders.list.no_cost_centre'); }
        elseif (!empty($cf['cost_centre_id'])) {
            // TRAP: by id AND within the reader's companies, as the rows above are - a cost
            // centre is one company's, so its code and name are only for those who may see it.
            // Another company's id reads exactly like an unknown one (an empty heading).
            [$ccSql, $ccArgs] = readerCompanySql($conn, ['analyst_id' => $ctx->actorId, 'company_scope' => $ctx->companyScope], 'cc.tenant_id');
            $st = $conn->prepare("SELECT CONCAT(cc.code, ' ', cc.name) FROM cost_centres cc WHERE cc.id = ?" . $ccSql);
            $st->execute(array_merge([(int)$cf['cost_centre_id']], $ccArgs));
            $kind = 'cost_centre'; $name = (string)$st->fetchColumn();
        }
        return ['name' => $name, 'kind' => $kind, 'link' => null, 'capped' => $capped] + self::summarise($conn, $rows, true);
    }

    /**
     * GH #614: the Dashboard's cost centre filter, as list() takes it - a cost centre's id, or
     * 'none' for the POs with no cost centre; anything else means every PO.
     */
    private static function costCentreFilter(array $f): array
    {
        $v = $f['cost_centre_id'] ?? '';
        if ($v === 'none') return ['cost_centre_id' => 'none'];
        return (int)$v > 0 ? ['cost_centre_id' => (int)$v, 'cc_children' => 1] : [];   // a site includes its departments
    }

    /**
     * A cost centre and every cost centre below it (GH #614: a site and its departments). The
     * hierarchy never crosses companies and the service refuses loops; the walk stops anyway.
     *
     * @return int[]
     */
    public static function costCentreTree(PDO $conn, int $id): array
    {
        $children = [];
        foreach ($conn->query("SELECT id, parent_id FROM cost_centres WHERE parent_id IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $children[(int)$r['parent_id']][] = (int)$r['id'];
        }
        $out = []; $todo = [$id];
        while ($todo && count($out) < 5000) {
            $c = array_shift($todo);
            if (isset($out[$c])) continue;
            $out[$c] = true;
            foreach ($children[$c] ?? [] as $k) $todo[] = $k;
        }
        return array_keys($out);
    }

    /**
     * The POs by cost centre (GH #614: "the total number and value of POs per location; outstanding,
     * approved and completed for each site") - one row per cost centre in use, and one for the POs
     * with none, over every PO this reader can see. Value is per currency and never adds a
     * rejected PO (spend()'s rule), the same as the rest of the Dashboard.
     *
     * @return array{rows: list<array>, capped: bool}
     */
    public static function byCostCentre(PDO $conn, ActorContext $ctx): array
    {
        if (!analystCanAccessModule($conn, $ctx->actorId, 'purchase-orders')) throw new ServiceError('forbidden', 'forbidden', 'You need the Purchase orders module for that.');
        [$rows, $capped] = self::allRows($conn, $ctx, []);
        $set = self::settings($conn);
        $finishedAt = $set['finished_at'];
        // #637 (discussion): beside the all-time value, this financial year's - the figure the
        // Dashboard's card shows - so the table and the card can be read side by side.
        $fy = PurchaseOrderBudgets::yearOf(gmdate('Y-m-d'), (int)$set['budget_year_month'], (int)$set['budget_year_day']);
        [$fyStart, $fyEnd] = PurchaseOrderBudgets::yearBounds($fy, (int)$set['budget_year_month'], (int)$set['budget_year_day']);
        $out = [];
        foreach ($rows as $r) {
            $k = $r['cost_centre_id'] ?? 'none';
            if (!isset($out[$k])) $out[$k] = ['cost_centre_id' => $k === 'none' ? null : (int)$k, 'name' => $k === 'none' ? null : (string)$r['cost_centre'],
                                              'count' => 0, 'open' => 0, 'waiting' => 0, 'approved' => 0, 'completed' => 0, 'value' => [], 'value_year' => []];
            $o = &$out[$k];
            $o['count']++;
            if (self::isOpenStage($r['stage'], $finishedAt)) $o['open']++;
            if (in_array($r['stage'], self::WAITING_STAGES, true)) $o['waiting']++;
            if ($r['stage'] === 'approved') $o['approved']++;
            if ($r['stage'] === 'closed') $o['completed']++;
            if ($r['stage'] !== 'rejected' && $r['total'] !== null) {
                $cur = (string)$r['currency'];
                $o['value'][$cur] = round(($o['value'][$cur] ?? 0) + (float)$r['total'], 2);
                $day = $r['po_date'] ?: substr((string)$r['created'], 0, 10);   // summarise()'s date rule
                if ($day >= $fyStart && $day <= $fyEnd) $o['value_year'][$cur] = round(($o['value_year'][$cur] ?? 0) + (float)$r['total'], 2);
            }
            unset($o);
        }
        // Busiest first; "no cost centre" last, so the ones to sort out sit at the bottom.
        uasort($out, function ($a, $b) {
            if (($a['cost_centre_id'] === null) !== ($b['cost_centre_id'] === null)) return $a['cost_centre_id'] === null ? 1 : -1;
            return $b['count'] <=> $a['count'] ?: strcmp((string)$a['name'], (string)$b['name']);
        });
        $pairs = function (array $by) { return array_map(function ($c, $v) { return ['currency' => $c, 'total' => $v]; }, array_keys($by), $by); };
        return ['rows' => array_values(array_map(function ($o) use ($pairs) {
            $o['value'] = $pairs($o['value']);
            $o['value_year'] = $pairs($o['value_year']);
            return $o;
        }, $out)), 'capped' => $capped, 'fy' => ['start' => $fyStart, 'end' => $fyEnd]];
    }

    /**
     * All the rows list() gives for $f, a raw SQL page at a time. Post-filters run only
     * after every page is present; applying them per page would also stop the loop early
     * whenever a filtered page happened to contain fewer than 500 matches. ROWS_CAP stays.
     * The optional cap is a test seam; production callers use ROWS_CAP.
     */
    private const ROWS_CAP = 20000;
    private static function allRows(PDO $conn, ActorContext $ctx, array $f, int $rowCap = self::ROWS_CAP): array
    {
        $cap = max(1, $rowCap);
        $rows = [];
        $capped = true;
        for ($offset = 0; $offset < $cap; $offset += 500) {
            $limit = min(500, $cap - $offset);
            $page = self::listPage($conn, $ctx, array_merge($f, ['limit' => $limit, 'offset' => $offset]));
            $rows = array_merge($rows, $page);
            if (count($page) < $limit) { $capped = false; break; }
        }
        if ($capped) {
            // A full final page is not proof of another row: probe once so an
            // exactly-at-the-cap result is not reported as truncated.
            $probe = self::listPage($conn, $ctx, array_merge($f, ['limit' => 1, 'offset' => $cap]));
            $capped = count($probe) > 0;
        }
        return [self::filterListRows($conn, $ctx, $rows, $f), $capped];
    }

    /**
     * The figures behind the organisation panel and the Dashboard: counts, value issued and
     * received this year and last, the last 12 months, the statuses - and, with $top, the
     * busiest organisations of the last 12 months in each currency.
     */
    private static function summarise(PDO $conn, array $rows, bool $top = false): array
    {
        // #637 (discussion): "this year" is the financial year - the one budgets use, set in
        // Settings -> Budgets (1 January unless changed) - so a budget and the Dashboard never
        // disagree about where a year starts. Named, like a budget year, by the year it starts in.
        $set = self::settings($conn);
        [$fm, $fd] = [(int)$set['budget_year_month'], (int)$set['budget_year_day']];
        $thisYear = PurchaseOrderBudgets::yearOf(gmdate('Y-m-d'), $fm, $fd);
        [$fyStart, $fyEnd] = PurchaseOrderBudgets::yearBounds($thisYear, $fm, $fd);
        [$pyStart, $pyEnd] = PurchaseOrderBudgets::yearBounds($thisYear - 1, $fm, $fd);
        $latest = null;   // the newest dated PO with a value - so an empty chart can say how old it is
        $months = [];
        // TRAP: plain month arithmetic - strtotime("-2 months") is local time and gmdate() UTC, so across the clock change
        // "1 October, midnight" is 30 September in UTC: one month came out twice and October vanished (caught by the test).
        [$cy, $cm] = [(int)gmdate('Y'), (int)gmdate('n')];
        for ($i = 11; $i >= 0; $i--) { $k = $cy * 12 + ($cm - 1) - $i; $months[] = sprintf('%04d-%02d', intdiv($k, 12), $k % 12 + 1); }
        $money = []; $statuses = []; $open = 0; $waiting = 0; $orgs = []; $customerIds = [];
        $finishedAt = $set['finished_at'];
        foreach ($rows as $r) {
            if (self::isOpenStage($r['stage'], $finishedAt)) $open++;   // #603: one rule for "open"
            if (in_array($r['stage'], self::WAITING_STAGES, true)) $waiting++;
            $sk = (string)($r['status'] ?? '');
            if (!isset($statuses[$sk])) $statuses[$sk] = ['status' => $sk, 'stage' => $r['stage'], 'colour' => $r['status_colour'], 'count' => 0];
            $statuses[$sk]['count']++;
            if ($r['stage'] === 'rejected' || $r['total'] === null) continue;   // never value (spend()'s rule)
            $cur = (string)$r['currency'];
            if (!isset($money[$cur])) $money[$cur] = ['currency' => $cur, 'issued' => [0.0, 0.0], 'received' => [0.0, 0.0], 'months' => array_fill_keys($months, ['issued' => 0.0, 'received' => 0.0])];
            $day = $r['po_date'] ?: substr((string)$r['created'], 0, 10);
            $dir = $r['direction'] === 'issued' ? 'issued' : 'received';
            if ($day >= $fyStart && $day <= $fyEnd) $money[$cur][$dir][0] += (float)$r['total'];
            if ($day >= $pyStart && $day <= $pyEnd) $money[$cur][$dir][1] += (float)$r['total'];
            if ($latest === null || $day > $latest) $latest = $day;
            $money[$cur]['has'][$dir] = true;   // #637: a direction with POs keeps its card, even at 0 this year
            $ym = substr($day, 0, 7);
            if (!isset($money[$cur]['months'][$ym])) continue;
            $money[$cur]['months'][$ym][$dir] += (float)$r['total'];
            if (!$top) continue;
            // The organisation, keyed the way the list filters it (its record's id, or a one-off's name).
            if ($r['party_type'] === 'supplier' && $r['supplier_id']) $party = ['supplier_id' => $r['supplier_id']];
            elseif ($r['party_type'] === 'customer' && $r['customer_tenant_id']) { $party = ['customer_tenant_id' => $r['customer_tenant_id']]; $customerIds[$r['customer_tenant_id']] = true; }
            elseif ($r['party_type'] === 'other' && trim((string)$r['party_name']) !== '') $party = ['party_name' => trim((string)$r['party_name'])];
            else continue;
            $ok = $cur . '|' . json_encode($party);
            if (!isset($orgs[$ok])) $orgs[$ok] = ['currency' => $cur, 'party' => $party, 'name' => (string)$r['party'], 'count' => 0, 'issued' => 0.0, 'received' => 0.0];
            $orgs[$ok]['count']++;
            $orgs[$ok][$dir] += (float)$r['total'];
        }
        // A customer's name, not "Company - the person on this PO".
        if ($customerIds) {
            $ids = array_map('intval', array_keys($customerIds));
            $st = $conn->prepare('SELECT id, name FROM tenants WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $st->execute($ids);
            $names = $st->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach ($orgs as &$o) if (isset($o['party']['customer_tenant_id'], $names[$o['party']['customer_tenant_id']])) $o['name'] = (string)$names[$o['party']['customer_tenant_id']];
            unset($o);
        }
        // The busiest currency first; each block's figures rounded, its months as a list.
        $money = array_values(array_map(function ($m) use ($orgs, $top) {
            foreach (['issued', 'received'] as $d) $m[$d] = [round($m[$d][0], 2), round($m[$d][1], 2)];
            $m['months'] = array_map(function ($ym, $v) { return ['month' => $ym, 'issued' => round($v['issued'], 2), 'received' => round($v['received'], 2)]; }, array_keys($m['months']), $m['months']);
            if ($top) {
                $mine = array_values(array_filter($orgs, function ($o) use ($m) { return $o['currency'] === $m['currency']; }));
                usort($mine, function ($a, $b) { return ($b['issued'] + $b['received']) <=> ($a['issued'] + $a['received']); });
                $m['top'] = array_map(function ($o) { return ['name' => $o['name'], 'party' => $o['party'], 'count' => $o['count'],
                    'issued' => round($o['issued'], 2), 'received' => round($o['received'], 2)]; }, array_slice($mine, 0, 8));
            }
            return $m;
        }, $money));
        usort($money, function ($a, $b) { return ($b['issued'][0] + $b['received'][0] + $b['issued'][1] + $b['received'][1]) <=> ($a['issued'][0] + $a['received'][0] + $a['issued'][1] + $a['received'][1]); });
        $statuses = array_values($statuses);
        usort($statuses, function ($a, $b) { return $b['count'] <=> $a['count']; });
        return ['count' => count($rows), 'open' => $open, 'waiting' => $waiting,
                'years' => [$thisYear, $thisYear - 1], 'months' => $months, 'money' => $money, 'statuses' => $statuses,
                // #637: the financial year's dates, so the card can say exactly what it counts
                'fy' => ['start' => $fyStart, 'end' => $fyEnd, 'prev_start' => $pyStart, 'prev_end' => $pyEnd], 'latest' => $latest];
    }

    public static function spend(PDO $conn, ActorContext $ctx, string $by, array $f = []): array
    {
        $rows = self::list($conn, $ctx, $f + ['limit' => 500]);
        $groups = [];
        foreach ($rows as $r) {
            // Rejected POs were never spent (the same rule as totals()).
            if ($r['stage'] === 'rejected') continue;
            switch ($by) {
                case 'cost_centre': $k = $r['cost_centre'] ?: '(none)'; break;
                case 'contract':    $k = $r['contract'] ?: '(none)'; break;
                case 'month':       $k = $r['po_date'] ? substr($r['po_date'], 0, 7) : substr((string)$r['created'], 0, 7); break;
                case 'status':      $k = $r['status'] ?: '(none)'; break;
                default:            $k = $r['party'] ?: '(none)';
            }
            $key = $k . '|' . $r['currency'];
            if (!isset($groups[$key])) $groups[$key] = ['group' => $k, 'currency' => $r['currency'], 'count' => 0, 'total' => 0.0];
            $groups[$key]['count']++;
            $groups[$key]['total'] += (float)$r['total'];
        }
        $out = array_values($groups);
        usort($out, function ($a, $b) { return $b['total'] <=> $a['total']; });
        return $out;
    }
}

// #603 part 1: the other organisations on a PO and its contacts. Required AFTER the class, as
// that file uses PurchaseOrdersService and requires this file in turn.
require_once __DIR__ . '/purchase_order_parties.php';
