<?php
/**
 * The app launcher's Links tab (GH #591) - the other tools a team uses every day (password
 * manager, tenant admin portals, remote access, network monitoring) beside FreeITSM's own
 * modules, so FreeITSM is the one place to start from.
 *
 *   - Optional by having nothing set: until an administrator adds a link under
 *     System -> Links, the waffle menu has no Links tab and nothing changes.
 *   - Kept apart from the modules: their own tab, never mixed into the module grid.
 *   - Icons from a fixed built-in set drawn like the module icons (outline, on a coloured
 *     tile), a colour from a fixed palette that works in light and dark - or, with no icon,
 *     the tool's first letter. Deliberately NOT uploaded logos (every one a different shape,
 *     and an uploaded SVG is a script risk) and NOT fetched favicons (FreeITSM does not call
 *     out to third parties on its own).
 *   - http and https addresses only - never javascript:, data: or a relative path; opened in
 *     a new tab with rel="noopener noreferrer".
 *   - Per company (tenant_id; NULL = the Default company) and, optionally, per role: a link
 *     with roles listed shows only to analysts holding one of them (directly or through a
 *     team), and always to administrators, who manage them.
 *
 * Tables: app_links, app_link_roles. Page: system/links/. Endpoint: api/system/app_links.php.
 */

require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/service_context.php';   // ServiceError

// Loaded with require_once only - top-level constants cannot sit inside a function_exists() guard.

    /** The built-in icons, key => the inner SVG of a 24x24 outline drawing (Feather style, like the modules'). */
    const APP_LINK_ICONS = [
        'lock'      => '<rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
        'key'       => '<path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.78 7.78 5.5 5.5 0 0 1 7.78-7.78zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4"/>',
        'shield'    => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
        'cloud'     => '<path d="M18 10h-1.26A8 8 0 1 0 9 20h9a5 5 0 0 0 0-10z"/>',
        'server'    => '<rect x="2" y="2" width="20" height="8" rx="2" ry="2"/><rect x="2" y="14" width="20" height="8" rx="2" ry="2"/><line x1="6" y1="6" x2="6.01" y2="6"/><line x1="6" y1="18" x2="6.01" y2="18"/>',
        'database'  => '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/>',
        'monitor'   => '<rect x="2" y="3" width="20" height="14" rx="2" ry="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/>',
        'remote'    => '<path d="M2 16.1A5 5 0 0 1 5.9 20M2 12.05A9 9 0 0 1 9.95 20M2 8V6a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-6"/><line x1="2" y1="20" x2="2.01" y2="20"/>',
        'pulse'     => '<polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>',
        'wifi'      => '<path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M1.42 9a16 16 0 0 1 21.16 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/>',
        'globe'     => '<circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/>',
        'link'      => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
        'mail'      => '<path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/>',
        'chat'      => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        'phone'     => '<path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/>',
        'users'     => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'headset'   => '<path d="M3 18v-6a9 9 0 0 1 18 0v6"/><path d="M21 19a2 2 0 0 1-2 2h-1a2 2 0 0 1-2-2v-3a2 2 0 0 1 2-2h3zM3 19a2 2 0 0 0 2 2h1a2 2 0 0 0 2-2v-3a2 2 0 0 0-2-2H3z"/>',
        'terminal'  => '<polyline points="4 17 10 11 4 5"/><line x1="12" y1="19" x2="20" y2="19"/>',
        'code'      => '<polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/>',
        'sliders'   => '<line x1="4" y1="21" x2="4" y2="14"/><line x1="4" y1="10" x2="4" y2="3"/><line x1="12" y1="21" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="3"/><line x1="20" y1="21" x2="20" y2="16"/><line x1="20" y1="12" x2="20" y2="3"/><line x1="1" y1="14" x2="7" y2="14"/><line x1="9" y1="8" x2="15" y2="8"/><line x1="17" y1="16" x2="23" y2="16"/>',
        'tool'      => '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>',
        'drive'     => '<line x1="22" y1="12" x2="2" y2="12"/><path d="M5.45 5.11L2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/><line x1="6" y1="16" x2="6.01" y2="16"/><line x1="10" y1="16" x2="10.01" y2="16"/>',
        'printer'   => '<polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/>',
        'box'       => '<path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/>',
        'book'      => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>',
        'document'  => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/>',
        'calendar'  => '<rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>',
        'chart'     => '<line x1="12" y1="20" x2="12" y2="10"/><line x1="18" y1="20" x2="18" y2="4"/><line x1="6" y1="20" x2="6" y2="16"/>',
        'card'      => '<rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/>',
        'cart'      => '<circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>',
        'home'      => '<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>',
    ];

    /**
     * The tile colours, key => the module whose DEFAULT gradient it borrows (includes/module-colors.php).
     * The defaults, not the install's own module colours, so a link keeps its colour when a module is
     * recoloured - and these pairs already carry white icons in light and dark.
     */
    const APP_LINK_COLOURS = [
        'blue' => 'tickets', 'green' => 'assets', 'purple' => 'knowledge', 'teal' => 'changes', 'red' => 'problems',
        'orange' => 'calendar', 'cyan' => 'morning-checks', 'indigo' => 'software', 'amber' => 'contracts',
        'plum' => 'people', 'navy' => 'files', 'slate' => 'watchtower',
    ];

    /** Are the tables there (Database Verification)? */
    function appLinksReady(PDO $conn): bool
    {
        static $ready = null;
        if ($ready === null) {
            try { $conn->query("SELECT 1 FROM app_links LIMIT 0"); $conn->query("SELECT 1 FROM app_link_roles LIMIT 0"); $ready = true; }
            catch (Throwable $e) { $ready = false; }
        }
        return $ready;
    }

    /**
     * Discussion #599: groups, descriptions, audiences and portal targets (Database Verification adds
     * them). Until then every link is an ungrouped analyst link, exactly as before.
     */
    function appLinksGroupsReady(PDO $conn): bool
    {
        static $ready = null;
        if ($ready === null) {
            try {
                $conn->query("SELECT group_id, description, audience FROM app_links LIMIT 0");
                $conn->query("SELECT 1 FROM app_link_groups LIMIT 0");
                $conn->query("SELECT 1 FROM app_link_targets LIMIT 0");
                $ready = true;
            } catch (Throwable $e) { $ready = false; }
        }
        return $ready;
    }

    /** Who a link is for (discussion #599): the app launcher, the self-service portal, or both. */
    const APP_LINK_AUDIENCES = ['analysts', 'portal', 'both'];

    /** A colour key's gradient pair, e.g. ['#0078d4', '#106ebe']; slate for anything unknown. */
    function appLinkGradient(string $colour): array
    {
        // TRAP: global FIRST, then require_once. The other way round, a first load inside this function
        // defines the array in the function's own scope, the global line then hides it behind the empty
        // global - and every colour silently became slate on System -> Links (the waffle worked only
        // because its page had loaded the file already).
        global $defaultModuleColors;
        require_once __DIR__ . '/module-colors.php';
        $module = APP_LINK_COLOURS[$colour] ?? APP_LINK_COLOURS['slate'];
        return $defaultModuleColors[$module] ?? ['#1e293b', '#0f172a'];
    }

    /**
     * Is this a web address a link may open? http or https with a host - never javascript:,
     * data:, a relative path or anything a browser would run.
     */
    function appLinkUrlOk(string $url): bool
    {
        if ($url === '' || strlen($url) > 500 || preg_match('/[\s<>"\']/', $url)) return false;
        $p = parse_url($url);
        return is_array($p) && in_array(strtolower((string)($p['scheme'] ?? '')), ['http', 'https'], true) && !empty($p['host']);
    }

    /** The company a link list is for: the active one; the Default company is stored as NULL as well. */
    function appLinkTenantSql(PDO $conn, int $tenantId, string $alias = 'l'): array
    {
        if ($tenantId === getDefaultTenantId($conn)) return ["($alias.tenant_id IS NULL OR $alias.tenant_id = ?)", [$tenantId]];
        return ["$alias.tenant_id = ?", [$tenantId]];
    }

    /**
     * Every link of one company, in order, each with its role ids - for System -> Links.
     *
     * @return array<int, array{id:int, name:string, url:string, icon:?string, colour:string, position:int, roles:int[]}>
     */
    function appLinksForCompany(PDO $conn, int $tenantId): array
    {
        if (!appLinksReady($conn)) return [];
        [$w, $a] = appLinkTenantSql($conn, $tenantId);
        $more = appLinksGroupsReady($conn) ? ', l.group_id, l.description, l.audience' : '';
        $st = $conn->prepare("SELECT l.id, l.name, l.url, l.icon, l.colour, l.position$more FROM app_links l WHERE $w ORDER BY l.position, l.id");
        $st->execute($a);
        $links = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$links) return [];
        $ids = array_map(fn($l) => (int)$l['id'], $links);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $rs = $conn->prepare("SELECT link_id, role_id FROM app_link_roles WHERE link_id IN ($in)");
        $rs->execute($ids);
        $roles = [];
        foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $r) $roles[(int)$r['link_id']][] = (int)$r['role_id'];
        $targets = [];
        if ($more !== '') {
            $ts = $conn->prepare("SELECT link_id, target_type, target_value FROM app_link_targets WHERE link_id IN ($in) ORDER BY id");
            $ts->execute($ids);
            foreach ($ts->fetchAll(PDO::FETCH_ASSOC) as $t) {
                $key = $t['target_type'] === 'location' ? 'locations' : 'departments';
                $targets[(int)$t['link_id']][$key][] = $t['target_type'] === 'location' ? (int)$t['target_value'] : (string)$t['target_value'];
            }
        }
        return array_map(fn($l) => ['id' => (int)$l['id'], 'name' => (string)$l['name'], 'url' => (string)$l['url'],
            'icon' => $l['icon'] !== null && isset(APP_LINK_ICONS[$l['icon']]) ? (string)$l['icon'] : null,
            'colour' => isset(APP_LINK_COLOURS[$l['colour']]) ? (string)$l['colour'] : 'slate',
            'position' => (int)$l['position'], 'roles' => $roles[(int)$l['id']] ?? [],
            // Discussion #599 (blank until Database Verification): group, description, audience, portal targets.
            'group_id' => isset($l['group_id']) && $l['group_id'] !== null ? (int)$l['group_id'] : null,
            'description' => (string)($l['description'] ?? ''),
            'audience' => in_array($l['audience'] ?? '', APP_LINK_AUDIENCES, true) ? (string)$l['audience'] : 'analysts',
            'locations' => $targets[(int)$l['id']]['locations'] ?? [],
            'departments' => $targets[(int)$l['id']]['departments'] ?? []], $links);
    }

    /**
     * One company's groups, in order (discussion #599) - [{id, name, position}]. Empty before
     * Database Verification, or when none have been made.
     */
    function appLinkGroupsForCompany(PDO $conn, int $tenantId): array
    {
        if (!appLinksGroupsReady($conn)) return [];
        [$w, $a] = appLinkTenantSql($conn, $tenantId, 'g');
        $st = $conn->prepare("SELECT g.id, g.name, g.position FROM app_link_groups g WHERE $w ORDER BY g.position, g.id");
        $st->execute($a);
        return array_map(fn($g) => ['id' => (int)$g['id'], 'name' => (string)$g['name'], 'position' => (int)$g['position']], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Add or rename a group of this company. Returns its id. */
    function appLinkGroupSave(PDO $conn, int $analystId, int $tenantId, array $in): int
    {
        if (!appLinksGroupsReady($conn)) throw new ServiceError('validation', 'invalid_field', 'Run Database Verification first.');
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) throw new ServiceError('validation', 'invalid_field', 'Give the group a name of up to 100 characters.');
        [$w, $a] = appLinkTenantSql($conn, $tenantId, 'g');
        $id = (int)($in['id'] ?? 0);
        if ($id > 0) {
            $chk = $conn->prepare("SELECT COUNT(*) FROM app_link_groups g WHERE g.id = ? AND $w");
            $chk->execute(array_merge([$id], $a));
            if (!(int)$chk->fetchColumn()) throw new ServiceError('not_found', 'not_found', 'Group not found.');
            $conn->prepare("UPDATE app_link_groups SET name = ?, updated_datetime = UTC_TIMESTAMP() WHERE id = ?")->execute([$name, $id]);
            return $id;
        }
        $pos = $conn->prepare("SELECT COALESCE(MAX(g.position), 0) + 1 FROM app_link_groups g WHERE $w");
        $pos->execute($a);
        $conn->prepare("INSERT INTO app_link_groups (tenant_id, name, position, created_by) VALUES (?, ?, ?, ?)")
             ->execute([$tenantId === getDefaultTenantId($conn) ? null : $tenantId, $name, (int)$pos->fetchColumn(), $analystId > 0 ? $analystId : null]);
        return (int)$conn->lastInsertId();
    }

    /** Delete a group of this company. Its links are kept, ungrouped - deleting a heading never deletes links. */
    function appLinkGroupDelete(PDO $conn, int $tenantId, int $id): void
    {
        [$w, $a] = appLinkTenantSql($conn, $tenantId, 'g');
        $st = $conn->prepare("DELETE g FROM app_link_groups g WHERE g.id = ? AND $w");
        $st->execute(array_merge([$id], $a));
        if (!$st->rowCount()) throw new ServiceError('not_found', 'not_found', 'Group not found.');
        $conn->prepare("UPDATE app_links SET group_id = NULL WHERE group_id = ?")->execute([$id]);
    }

    /** Put this company's groups in the order given. */
    function appLinkGroupOrder(PDO $conn, int $tenantId, array $ids): void
    {
        [$w, $a] = appLinkTenantSql($conn, $tenantId, 'g');
        $st = $conn->prepare("UPDATE app_link_groups g SET g.position = ? WHERE g.id = ? AND $w");
        $pos = 1;
        foreach ($ids as $id) $st->execute(array_merge([$pos++, (int)$id], $a));
    }

    /**
     * The departments recorded on this company's people, for choosing a portal link's audience
     * (discussion #599) - never typed, so "HR" and "Human Resources" show as the two values they are.
     *
     * @return string[]
     */
    function appLinkDepartmentsInUse(PDO $conn, int $tenantId): array
    {
        try {
            $def = getDefaultTenantId($conn);
            $st = $conn->prepare("SELECT DISTINCT TRIM(department) AS d FROM users
                                   WHERE department IS NOT NULL AND TRIM(department) <> '' AND " . ($tenantId === $def ? "(tenant_id IS NULL OR tenant_id = ?)" : "tenant_id = ?") . "
                                   ORDER BY d");
            $st->execute([$tenantId]);
            return array_values(array_unique(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN))));
        } catch (Throwable $e) {
            return [];
        }
    }

    /** A location and every location above it (System -> Locations is a tree) - [id, parent, grandparent...]. */
    function appLinkLocationChain(PDO $conn, ?int $locationId): array
    {
        $out = [];
        $st = $conn->prepare("SELECT parent_id FROM asset_locations WHERE id = ?");
        while ($locationId && !in_array($locationId, $out, true) && count($out) < 20) {
            $out[] = $locationId;
            $st->execute([$locationId]);
            $p = $st->fetchColumn();
            $locationId = $p === false || $p === null ? null : (int)$p;
        }
        return $out;
    }

    /**
     * The links one portal user sees (discussion #599), grouped as on the launcher: portal and
     * "both" links of their company, minus any aimed at locations or departments they are not in.
     * A link aimed at a location reaches everyone at it or anywhere below it (a building and its
     * rooms). Both types listed: both must match. Never throws - the portal must never break.
     *
     * @return array{links: array, groups: array}
     */
    function appLinksForPortalUser(PDO $conn, int $userId): array
    {
        try {
            if ($userId <= 0 || !appLinksReady($conn) || !appLinksGroupsReady($conn)) return ['links' => [], 'groups' => []];
            $st = $conn->prepare("SELECT tenant_id, location_id, department FROM users WHERE id = ?");
            $st->execute([$userId]);
            $u = $st->fetch(PDO::FETCH_ASSOC);
            if (!$u) return ['links' => [], 'groups' => []];
            $tenantId = $u['tenant_id'] !== null ? (int)$u['tenant_id'] : getDefaultTenantId($conn);
            $chain = appLinkLocationChain($conn, $u['location_id'] !== null ? (int)$u['location_id'] : null);
            $dept = mb_strtolower(trim((string)($u['department'] ?? '')));
            $links = array_values(array_filter(appLinksForCompany($conn, $tenantId), function ($l) use ($chain, $dept) {
                if ($l['audience'] === 'analysts') return false;
                if ($l['locations'] && !array_intersect($l['locations'], $chain)) return false;
                if ($l['departments'] && !in_array($dept, array_map(fn($d) => mb_strtolower(trim($d)), $l['departments']), true)) return false;
                return true;
            }));
            return ['links' => $links, 'groups' => $links ? appLinkGroupsForCompany($conn, $tenantId) : []];
        } catch (Throwable $e) {
            error_log('app_links (portal): ' . $e->getMessage());
            return ['links' => [], 'groups' => []];
        }
    }

    /**
     * The links one analyst sees in the waffle menu: their active company's, minus any limited to
     * roles they hold none of (administrators see every one). Empty - and no tab - when there are none.
     */
    function appLinksForAnalyst(PDO $conn, int $analystId): array
    {
        try {
            if ($analystId <= 0 || !appLinksReady($conn)) return [];
            // Discussion #599: a portal-only link is not an analyst's.
            $links = array_values(array_filter(appLinksForCompany($conn, getActiveTenantId($conn, $analystId)), fn($l) => $l['audience'] !== 'portal'));
            if (!$links) return [];
            $admin = analystIsAdmin($conn, $analystId);
            $held = null;
            return array_values(array_filter($links, function ($l) use ($conn, $analystId, $admin, &$held) {
                if (!$l['roles'] || $admin) return true;
                if ($held === null) {
                    $st = $conn->prepare("SELECT role_id FROM rbac_analyst_roles WHERE analyst_id = ?
                                          UNION SELECT tr.role_id FROM rbac_team_roles tr JOIN analyst_teams at ON at.team_id = tr.team_id
                                          JOIN teams t ON t.id = tr.team_id AND COALESCE(t.is_active, 1) = 1 WHERE at.analyst_id = ?");
                    $st->execute([$analystId, $analystId]);
                    $held = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
                }
                return (bool)array_intersect($l['roles'], $held);
            }));
        } catch (Throwable $e) {
            error_log('app_links: ' . $e->getMessage());
            return [];   // the launcher must never break a page
        }
    }

    /**
     * Add or change a link. Returns its id.
     *
     * @param array $in  id?, name, url, icon (a key of APP_LINK_ICONS or ''), colour (a key of APP_LINK_COLOURS), roles: int[]
     */
    function appLinkSave(PDO $conn, int $analystId, int $tenantId, array $in): int
    {
        if (!appLinksReady($conn)) throw new ServiceError('validation', 'invalid_field', 'Run Database Verification first.');
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) throw new ServiceError('validation', 'invalid_field', 'Give the link a name of up to 100 characters.');
        $url = trim((string)($in['url'] ?? ''));
        if (!appLinkUrlOk($url)) throw new ServiceError('validation', 'invalid_field', 'The address must start with http:// or https://.');
        $icon = (string)($in['icon'] ?? '');
        if ($icon !== '' && !isset(APP_LINK_ICONS[$icon])) throw new ServiceError('validation', 'invalid_field', 'Unknown icon.');
        $colour = (string)($in['colour'] ?? 'slate');
        if (!isset(APP_LINK_COLOURS[$colour])) throw new ServiceError('validation', 'invalid_field', 'Unknown colour.');
        $roles = array_values(array_unique(array_filter(array_map('intval', (array)($in['roles'] ?? [])), fn($i) => $i > 0)));
        if ($roles) {
            $st = $conn->prepare("SELECT id FROM rbac_roles WHERE id IN (" . implode(',', array_fill(0, count($roles), '?')) . ")");
            $st->execute($roles);
            $roles = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        }
        $stored = $tenantId === getDefaultTenantId($conn) ? null : $tenantId;

        // Discussion #599: group, description, audience and portal targets - each checked against
        // this company; before Database Verification they are not saved and the link is as before.
        $grouped = appLinksGroupsReady($conn);
        $groupId = null; $description = ''; $audience = 'analysts'; $locations = []; $departments = [];
        if ($grouped) {
            $groupId = (int)($in['group_id'] ?? 0) ?: null;
            if ($groupId !== null) {
                [$gw, $ga] = appLinkTenantSql($conn, $tenantId, 'g');
                $gs = $conn->prepare("SELECT COUNT(*) FROM app_link_groups g WHERE g.id = ? AND $gw");
                $gs->execute(array_merge([$groupId], $ga));
                if (!(int)$gs->fetchColumn()) throw new ServiceError('validation', 'invalid_field', 'Unknown group.');
            }
            $description = trim((string)($in['description'] ?? ''));
            if (mb_strlen($description) > 255) throw new ServiceError('validation', 'invalid_field', 'A description can be at most 255 characters.');
            $audience = (string)($in['audience'] ?? 'analysts');
            if (!in_array($audience, APP_LINK_AUDIENCES, true)) throw new ServiceError('validation', 'invalid_field', 'Unknown audience.');
            if ($audience !== 'analysts') {
                // Locations: this company's own or shared ones. Departments: as recorded on its people.
                $want = array_values(array_unique(array_filter(array_map('intval', (array)($in['locations'] ?? [])), fn($i) => $i > 0)));
                if ($want) {
                    require_once __DIR__ . '/record_locations.php';
                    $allowed = array_column(recordLocationOptions($conn, $tenantId), 'id');
                    if (array_diff($want, $allowed)) throw new ServiceError('validation', 'invalid_field', 'Unknown location.');
                    $locations = $want;
                }
                $deps = array_values(array_unique(array_filter(array_map(fn($d) => trim((string)$d), (array)($in['departments'] ?? [])), fn($d) => $d !== '')));
                if ($deps) {
                    $inUse = array_map('mb_strtolower', appLinkDepartmentsInUse($conn, $tenantId));
                    foreach ($deps as $d) {
                        if (mb_strlen($d) > 150 || !in_array(mb_strtolower($d), $inUse, true)) throw new ServiceError('validation', 'invalid_field', 'Unknown department: ' . $d);
                    }
                    $departments = $deps;
                }
            }
        }

        $id = (int)($in['id'] ?? 0);
        if ($id > 0) {
            [$w, $a] = appLinkTenantSql($conn, $tenantId);
            $set = $grouped ? ', group_id = ?, description = ?, audience = ?' : '';
            $vals = $grouped ? [$name, $url, $icon ?: null, $colour, $groupId, $description !== '' ? $description : null, $audience, $id] : [$name, $url, $icon ?: null, $colour, $id];
            $st = $conn->prepare("UPDATE app_links l SET name = ?, url = ?, icon = ?, colour = ?$set, updated_datetime = UTC_TIMESTAMP() WHERE l.id = ? AND $w");
            $st->execute(array_merge($vals, $a));
            $chk = $conn->prepare("SELECT COUNT(*) FROM app_links l WHERE l.id = ? AND $w");
            $chk->execute(array_merge([$id], $a));
            if (!(int)$chk->fetchColumn()) throw new ServiceError('not_found', 'not_found', 'Link not found.');
        } else {
            [$w, $a] = appLinkTenantSql($conn, $tenantId);
            $pos = $conn->prepare("SELECT COALESCE(MAX(l.position), 0) + 1 FROM app_links l WHERE $w");
            $pos->execute($a);
            if ($grouped) {
                $conn->prepare("INSERT INTO app_links (tenant_id, name, url, icon, colour, position, group_id, description, audience, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                     ->execute([$stored, $name, $url, $icon ?: null, $colour, (int)$pos->fetchColumn(), $groupId, $description !== '' ? $description : null, $audience, $analystId > 0 ? $analystId : null]);
            } else {
                $conn->prepare("INSERT INTO app_links (tenant_id, name, url, icon, colour, position, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
                     ->execute([$stored, $name, $url, $icon ?: null, $colour, (int)$pos->fetchColumn(), $analystId > 0 ? $analystId : null]);
            }
            $id = (int)$conn->lastInsertId();
        }
        $conn->prepare("DELETE FROM app_link_roles WHERE link_id = ?")->execute([$id]);
        $ins = $conn->prepare("INSERT INTO app_link_roles (link_id, role_id) VALUES (?, ?)");
        foreach ($roles as $r) $ins->execute([$id, $r]);
        if ($grouped) {
            $conn->prepare("DELETE FROM app_link_targets WHERE link_id = ?")->execute([$id]);
            $tg = $conn->prepare("INSERT INTO app_link_targets (link_id, target_type, target_value) VALUES (?, ?, ?)");
            foreach ($locations as $l) $tg->execute([$id, 'location', (string)$l]);
            foreach ($departments as $d) $tg->execute([$id, 'department', $d]);
        }
        return $id;
    }

    /** Delete a link of this company (its roles go with it). */
    function appLinkDelete(PDO $conn, int $tenantId, int $id): void
    {
        [$w, $a] = appLinkTenantSql($conn, $tenantId);
        $st = $conn->prepare("DELETE l FROM app_links l WHERE l.id = ? AND $w");
        $st->execute(array_merge([$id], $a));
        if (!$st->rowCount()) throw new ServiceError('not_found', 'not_found', 'Link not found.');
    }

    /** Put this company's links in the order given (ids not listed keep their place after them). */
    function appLinkOrder(PDO $conn, int $tenantId, array $ids): void
    {
        [$w, $a] = appLinkTenantSql($conn, $tenantId);
        $st = $conn->prepare("UPDATE app_links l SET l.position = ? WHERE l.id = ? AND $w");
        $pos = 1;
        foreach ($ids as $id) $st->execute(array_merge([$pos++, (int)$id], $a));
    }
