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
        $st = $conn->prepare("SELECT l.id, l.name, l.url, l.icon, l.colour, l.position FROM app_links l WHERE $w ORDER BY l.position, l.id");
        $st->execute($a);
        $links = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$links) return [];
        $ids = array_map(fn($l) => (int)$l['id'], $links);
        $rs = $conn->prepare("SELECT link_id, role_id FROM app_link_roles WHERE link_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
        $rs->execute($ids);
        $roles = [];
        foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $r) $roles[(int)$r['link_id']][] = (int)$r['role_id'];
        return array_map(fn($l) => ['id' => (int)$l['id'], 'name' => (string)$l['name'], 'url' => (string)$l['url'],
            'icon' => $l['icon'] !== null && isset(APP_LINK_ICONS[$l['icon']]) ? (string)$l['icon'] : null,
            'colour' => isset(APP_LINK_COLOURS[$l['colour']]) ? (string)$l['colour'] : 'slate',
            'position' => (int)$l['position'], 'roles' => $roles[(int)$l['id']] ?? []], $links);
    }

    /**
     * The links one analyst sees in the waffle menu: their active company's, minus any limited to
     * roles they hold none of (administrators see every one). Empty - and no tab - when there are none.
     */
    function appLinksForAnalyst(PDO $conn, int $analystId): array
    {
        try {
            if ($analystId <= 0 || !appLinksReady($conn)) return [];
            $links = appLinksForCompany($conn, getActiveTenantId($conn, $analystId));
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
        $id = (int)($in['id'] ?? 0);
        if ($id > 0) {
            [$w, $a] = appLinkTenantSql($conn, $tenantId);
            $st = $conn->prepare("UPDATE app_links l SET name = ?, url = ?, icon = ?, colour = ?, updated_datetime = UTC_TIMESTAMP() WHERE l.id = ? AND $w");
            $st->execute(array_merge([$name, $url, $icon ?: null, $colour, $id], $a));
            $chk = $conn->prepare("SELECT COUNT(*) FROM app_links l WHERE l.id = ? AND $w");
            $chk->execute(array_merge([$id], $a));
            if (!(int)$chk->fetchColumn()) throw new ServiceError('not_found', 'not_found', 'Link not found.');
        } else {
            [$w, $a] = appLinkTenantSql($conn, $tenantId);
            $pos = $conn->prepare("SELECT COALESCE(MAX(l.position), 0) + 1 FROM app_links l WHERE $w");
            $pos->execute($a);
            $conn->prepare("INSERT INTO app_links (tenant_id, name, url, icon, colour, position, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
                 ->execute([$stored, $name, $url, $icon ?: null, $colour, (int)$pos->fetchColumn(), $analystId > 0 ? $analystId : null]);
            $id = (int)$conn->lastInsertId();
        }
        $conn->prepare("DELETE FROM app_link_roles WHERE link_id = ?")->execute([$id]);
        $ins = $conn->prepare("INSERT INTO app_link_roles (link_id, role_id) VALUES (?, ?)");
        foreach ($roles as $r) $ins->execute([$id, $r]);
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
