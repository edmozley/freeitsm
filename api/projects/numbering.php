<?php
/**
 * Projects -> Settings -> Numbering (6.4.0), behind Cap::PROJECTS_NUMBERING for every write.
 *
 * GET                                              the format, the lists and their values,
 *                                                  an example number, and can_write
 * POST {action:'save', enabled, parts, separator, scope, reset, year}
 * POST {action:'list_save', id?, name}            a list (Department, Plan...)
 * POST {action:'list_delete', id}                 only when no format or project uses it
 * POST {action:'value_save', id?, list_id, code, label, is_active}
 * POST {action:'value_delete', id}                only when no project uses it - else switch it off
 * POST {action:'number_existing'}                 numbers every project that can be numbered,
 *                                                  oldest first (Ed, 9 Dec 2026)
 *
 * The rules themselves live in includes/projects/numbering.php.
 *
 * @wiki Project-Numbering-Developer-Guide
 */
require_once __DIR__ . '/../../includes/projects/api_bootstrap.php';
require_once __DIR__ . '/../../includes/projects/settings.php';
require_once __DIR__ . '/../../includes/projects/numbering.php';

/** Everything the Numbering tab draws. $analystId decides whose project names the waiting list may show. */
function projectNumberingScreen(PDO $conn, bool $canWrite, int $analystId): array
{
    $cfg = projectNumberingConfig($conn, true);
    $raw = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'project_number_enabled'")->fetchColumn();
    return [
        'ready'      => projectNumberingReady($conn),
        'enabled'    => $raw === '1',
        'parts'      => $cfg['parts'],
        'separator'  => $cfg['separator'],
        'separators' => array_keys(PROJECT_NUMBER_SEPARATORS),
        'scope'      => $cfg['scope'],
        'reset'      => $cfg['reset'],
        'year'       => $cfg['year'],
        'lists'      => projectNumberLists($conn),
        'example'    => projectNumberExample($conn, $cfg),
        'issued'     => projectNumberingReady($conn) ? (int)$conn->query("SELECT COUNT(*) FROM projects WHERE number IS NOT NULL")->fetchColumn() : 0,
        'can_write'  => $canWrite,
        // "Number existing projects": counts for every project, names only of those this
        // person may see (projectNumberingBacklog()).
        'backlog'    => (function () use ($conn, $raw, $analystId) {
            if ($raw !== '1') return null;
            $b = projectNumberingBacklog($conn, $analystId);
            return ['unnumbered' => $b['unnumbered'], 'eligible' => count($b['eligible']), 'waiting' => $b['waiting'],
                    'waiting_list' => $b['waiting_list'], 'waiting_hidden' => $b['waiting_hidden']];
        })(),
    ];
}

projectApiRun(function () use ($conn, $analystId) {
    $canWrite = analystHasCapability($conn, $analystId, Cap::PROJECTS_NUMBERING);
    if (!projectNumberingReady($conn)) {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') projectApiOk(['ready' => false, 'can_write' => $canWrite]);
        projectApiFail('Run System -> Database Verification first: project numbering needs its tables.');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') projectApiOk(projectNumberingScreen($conn, $canWrite, $analystId));
    if (!$canWrite) projectApiFail('You do not have permission to change project numbering.', 403);

    $in = projectApiBody();
    $action = (string)($in['action'] ?? '');

    if ($action === 'save') {
        $reset = ($in['reset'] ?? 'yearly') === 'never' ? 'never' : 'yearly';
        $year  = ($in['year'] ?? 'issued') === 'start' ? 'start' : 'issued';
        $sep   = (string)($in['separator'] ?? '-');
        if (!array_key_exists($sep, PROJECT_NUMBER_SEPARATORS)) projectApiFail('Choose a separator from the list.');
        $enabled = !empty($in['enabled']);
        $parts = $in['parts'] ?? [];
        try {
            $clean = $parts || $enabled ? projectNumberingValidate($conn, $parts, $reset) : [];
        } catch (InvalidArgumentException $e) {
            projectApiFail($e->getMessage());
        }
        // The counter's scope: ticked lists, kept to those in the format; every one = 'all'.
        $inFormat = projectNumberFormatLists($clean);
        $scopeIn = is_array($in['scope'] ?? null) ? array_values(array_unique(array_map('intval', $in['scope']))) : null;
        $scope = $scopeIn === null ? 'all' : array_values(array_filter($inFormat, fn($id) => in_array($id, $scopeIn, true)));
        $scopeStored = ($scope === 'all' || count($scope) === count($inFormat)) ? 'all' : json_encode($scope);

        projectSettingWrite($conn, 'project_number_enabled', $enabled ? '1' : '0');
        projectSettingWrite($conn, 'project_number_format', $clean ? json_encode($clean, JSON_UNESCAPED_UNICODE) : '');
        projectSettingWrite($conn, 'project_number_separator', $sep);
        projectSettingWrite($conn, 'project_number_scope', $scopeStored);
        projectSettingWrite($conn, 'project_number_reset', $reset);
        projectSettingWrite($conn, 'project_number_year', $year);
        projectApiOk(projectNumberingScreen($conn, true, $analystId));
    }

    if ($action === 'list_save') {
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 60) projectApiFail('Give the list a name of up to 60 characters.');
        $id = (int)($in['id'] ?? 0);
        $dup = $conn->prepare("SELECT id FROM project_number_lists WHERE name = ? AND id <> ?");
        $dup->execute([$name, $id]);
        if ($dup->fetchColumn()) projectApiFail('There is already a list with that name.');
        if ($id > 0) {
            $conn->prepare("UPDATE project_number_lists SET name = ? WHERE id = ?")->execute([$name, $id]);
        } else {
            $pos = (int)$conn->query("SELECT COALESCE(MAX(display_order), 0) + 1 FROM project_number_lists")->fetchColumn();
            $conn->prepare("INSERT INTO project_number_lists (name, display_order) VALUES (?, ?)")->execute([$name, $pos]);
        }
        projectApiOk(projectNumberingScreen($conn, true, $analystId));
    }

    if ($action === 'list_delete') {
        $id = (int)($in['id'] ?? 0);
        if (in_array($id, projectNumberFormatLists(projectNumberingConfig($conn, true)['parts']), true)) {
            projectApiFail('This list is part of the number. Take it out of the format first.');
        }
        $used = $conn->prepare("SELECT COUNT(*) FROM project_number_values WHERE list_id = ?");
        $used->execute([$id]);
        if ((int)$used->fetchColumn() > 0) projectApiFail('Projects use values from this list, so it cannot be deleted.');
        $conn->prepare("DELETE FROM project_number_lists WHERE id = ?")->execute([$id]);
        projectApiOk(projectNumberingScreen($conn, true, $analystId));
    }

    if ($action === 'value_save') {
        $listId = (int)($in['list_id'] ?? 0);
        $ok = $conn->prepare("SELECT 1 FROM project_number_lists WHERE id = ?");
        $ok->execute([$listId]);
        if (!$ok->fetchColumn()) projectApiFail('That list no longer exists.');
        $code = trim((string)($in['code'] ?? ''));
        // The code goes into the number: letters and digits, with dots, hyphens and underscores.
        if ($code === '' || mb_strlen($code) > 20 || !preg_match('/^[\p{L}\p{N}._-]+$/u', $code)) {
            projectApiFail('A code is 1 to 20 letters or numbers (dots, hyphens and underscores allowed) - it goes into the number.');
        }
        $label = mb_substr(trim((string)($in['label'] ?? '')), 0, 100) ?: null;
        $active = !array_key_exists('is_active', $in) || !empty($in['is_active']) ? 1 : 0;
        $id = (int)($in['id'] ?? 0);
        $dup = $conn->prepare("SELECT id FROM project_number_list_values WHERE list_id = ? AND code = ? AND id <> ?");
        $dup->execute([$listId, $code, $id]);
        if ($dup->fetchColumn()) projectApiFail('This list already has that code.');
        if ($id > 0) {
            // A code in use stays as it is: projects waiting for their number expect it.
            $cur = $conn->prepare("SELECT v.code, (SELECT COUNT(*) FROM project_number_values pv WHERE pv.value_id = v.id) AS used
                                     FROM project_number_list_values v WHERE v.id = ? AND v.list_id = ?");
            $cur->execute([$id, $listId]);
            $row = $cur->fetch(PDO::FETCH_ASSOC);
            if (!$row) projectApiFail('That value no longer exists.');
            if ((int)$row['used'] > 0 && $row['code'] !== $code) projectApiFail('Projects use this value, so its code cannot change. Switch it off and add a new one.');
            $conn->prepare("UPDATE project_number_list_values SET code = ?, label = ?, is_active = ? WHERE id = ?")->execute([$code, $label, $active, $id]);
        } else {
            $pos = $conn->prepare("SELECT COALESCE(MAX(display_order), 0) + 1 FROM project_number_list_values WHERE list_id = ?");
            $pos->execute([$listId]);
            $conn->prepare("INSERT INTO project_number_list_values (list_id, code, label, display_order, is_active) VALUES (?, ?, ?, ?, ?)")
                 ->execute([$listId, $code, $label, (int)$pos->fetchColumn(), $active]);
        }
        projectApiOk(projectNumberingScreen($conn, true, $analystId));
    }

    if ($action === 'value_delete') {
        $id = (int)($in['id'] ?? 0);
        $used = $conn->prepare("SELECT COUNT(*) FROM project_number_values WHERE value_id = ?");
        $used->execute([$id]);
        if ((int)$used->fetchColumn() > 0) projectApiFail('Projects use this value, so it cannot be deleted. Switch it off instead.');
        $conn->prepare("DELETE FROM project_number_list_values WHERE id = ?")->execute([$id]);
        projectApiOk(projectNumberingScreen($conn, true, $analystId));
    }

    if ($action === 'number_existing') {
        // Never renumbers: only projects with no number, and every value the format needs.
        $res = projectNumberExisting($conn);
        foreach ($res['numbered'] as $pid => $number) {
            ProjectsService::audit($conn, (int)$pid, $analystId, 'number', null, $number);
            if (function_exists('searchIndexRecordSafe')) searchIndexRecordSafe($conn, SEARCH_SOURCE_PROJECT, (int)$pid);
        }
        if ($res['numbered']) ProjectsService::syncCalendar($conn);   // calendar entries carry the code
        projectApiOk(projectNumberingScreen($conn, true, $analystId) + ['numbered' => count($res['numbered']), 'still_waiting' => $res['waiting']]);
    }

    projectApiFail('Unknown action.');
});
