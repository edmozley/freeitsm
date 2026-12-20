<?php
/**
 * Saved task boards (GH #441 stage 2, agreed with @pappas81: "different boards ARE
 * filtered views").
 *
 * A board is a name, the statuses that are its columns, and its filter (my / all
 * tasks, a tag, a project) over the ONE pool of tasks - so statuses, reports,
 * workflows and the REST API mean what they always did. Seen by its owner, a team
 * or everyone, like a saved table view (includes/table_views.php); like one, it
 * holds no data, so it needs no company - a board naming a tag or project the
 * reader cannot see simply shows nothing for it.
 *
 * GH #584 (@Dr4inder): the screen calls these "saved views", and a view also keeps
 * the sidebar's View group - board or list, columns by, hide done, card order and
 * subtasks on cards - so Save saves exactly what the View group shows. A view saved
 * before that has no `view` key and leaves those settings as they are (null below).
 */

const TASK_BOARD_VISIBILITIES = ['private', 'team', 'public'];

function taskBoardsReady(PDO $conn): bool
{
    static $r = [];
    $k = spl_object_id($conn);
    if (!isset($r[$k])) {
        try { $conn->query("SELECT 1 FROM task_boards LIMIT 0"); $r[$k] = true; } catch (Throwable $e) { $r[$k] = false; }
    }
    return $r[$k];
}

/** The teams an analyst is in. */
function taskBoardTeams(PDO $conn, int $analystId): array
{
    $s = $conn->prepare("SELECT team_id FROM analyst_teams WHERE analyst_id = ?");
    $s->execute([$analystId]);
    return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
}

/** Cleans a board's config to what it may hold - never stored as sent. */
function taskBoardCleanConfig(array $c): array
{
    $statuses = array_values(array_unique(array_filter(array_map('intval', (array)($c['statuses'] ?? [])), fn($i) => $i > 0)));
    $project = (string)($c['project'] ?? '');
    if ($project !== '' && $project !== 'none') $project = (string)max(0, (int)$project);
    return [
        'statuses' => $statuses,
        'filter'   => ($c['filter'] ?? '') === 'all' ? 'all' : 'my',
        'tag'      => (string)max(0, (int)($c['tag'] ?? 0)) === '0' ? '' : (string)(int)$c['tag'],
        'project'  => $project === '0' ? '' : $project,
        // GH #589: starters & leavers tasks - all (''), hidden, or only them
        'jml'      => in_array($c['jml'] ?? '', ['hide', 'only'], true) ? $c['jml'] : '',
        'view'     => taskBoardCleanView($c['view'] ?? null),
    ];
}

/**
 * GH #584: the View group's settings a saved view keeps, each from its fixed list -
 * or null when the view has none (saved before GH #584), which the board reads as
 * "leave them as they are".
 */
function taskBoardCleanView($v): ?array
{
    if (!is_array($v)) return null;
    return [
        'mode'      => ($v['mode'] ?? '') === 'list' ? 'list' : 'board',
        'group'     => ($v['group'] ?? '') === 'analyst' ? 'analyst' : 'status',
        'hide_done' => !empty($v['hide_done']),
        'sort'      => ($v['sort'] ?? '') === 'due' ? 'due' : 'manual',
        'subtasks'  => in_array($v['subtasks'] ?? '', ['all', 'open', 'none'], true) ? $v['subtasks'] : 'all',
    ];
}

/** The boards an analyst may use: their own, their teams', everyone's. Newest name order. */
function taskBoardsFor(PDO $conn, int $analystId): array
{
    if (!taskBoardsReady($conn)) return [];
    $teams = taskBoardTeams($conn, $analystId);
    $teamSql = $teams ? " OR (b.visibility = 'team' AND b.team_id IN (" . implode(',', $teams) . "))" : '';
    $s = $conn->prepare("SELECT b.id, b.name, b.owner_id, b.visibility, b.team_id, b.config, a.full_name AS owner_name, t.name AS team_name
                           FROM task_boards b
                      LEFT JOIN analysts a ON a.id = b.owner_id
                      LEFT JOIN teams t ON t.id = b.team_id
                          WHERE (b.owner_id = ? OR b.visibility = 'public'$teamSql)
                          ORDER BY b.name, b.id");
    $s->execute([$analystId]);
    $out = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'visibility' => $r['visibility'],
                  'team_id' => $r['team_id'] !== null ? (int)$r['team_id'] : null, 'team_name' => $r['team_name'],
                  'owner_name' => $r['owner_name'], 'mine' => (int)$r['owner_id'] === $analystId,
                  'config' => taskBoardCleanConfig(json_decode((string)$r['config'], true) ?: [])];
    }
    return $out;
}

/** May this analyst change or delete the board? Its owner, or an administrator. */
function taskBoardCanEdit(PDO $conn, int $analystId, int $boardId): bool
{
    $s = $conn->prepare("SELECT owner_id FROM task_boards WHERE id = ?");
    $s->execute([$boardId]);
    $owner = $s->fetchColumn();
    if ($owner === false) return false;
    if ((int)$owner === $analystId) return true;
    $a = $conn->prepare("SELECT is_admin FROM analysts WHERE id = ?");
    $a->execute([$analystId]);
    return (bool)$a->fetchColumn();
}

/**
 * Saves a board (new when no id). Returns its id.
 *
 * @param array $in  name, visibility (private / team / public), team_id (for team - one of the analyst's own teams), config
 */
function taskBoardSave(PDO $conn, int $analystId, array $in): int
{
    $name = trim(mb_substr((string)($in['name'] ?? ''), 0, 100));
    if ($name === '') throw new InvalidArgumentException('Give the view a name.');
    $vis = in_array($in['visibility'] ?? '', TASK_BOARD_VISIBILITIES, true) ? $in['visibility'] : 'private';
    $teamId = null;
    if ($vis === 'team') {
        $teamId = (int)($in['team_id'] ?? 0);
        if (!in_array($teamId, taskBoardTeams($conn, $analystId), true)) throw new InvalidArgumentException('Choose one of your own teams.');
    }
    $config = taskBoardCleanConfig(is_array($in['config'] ?? null) ? $in['config'] : []);
    if (!$config['statuses']) throw new InvalidArgumentException('Choose at least one column.');
    $id = (int)($in['id'] ?? 0);
    if ($id > 0) {
        if (!taskBoardCanEdit($conn, $analystId, $id)) throw new InvalidArgumentException('Only the view\'s owner can change it.');
        $conn->prepare("UPDATE task_boards SET name = ?, visibility = ?, team_id = ?, config = ?, updated_datetime = UTC_TIMESTAMP() WHERE id = ?")
             ->execute([$name, $vis, $teamId, json_encode($config), $id]);
        return $id;
    }
    $conn->prepare("INSERT INTO task_boards (name, owner_id, visibility, team_id, config, created_datetime, updated_datetime) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")
         ->execute([$name, $analystId, $vis, $teamId, json_encode($config)]);
    return (int)$conn->lastInsertId();
}

function taskBoardDelete(PDO $conn, int $analystId, int $boardId): void
{
    if (!taskBoardCanEdit($conn, $analystId, $boardId)) throw new InvalidArgumentException('Only the view\'s owner can delete it.');
    $conn->prepare("DELETE FROM task_boards WHERE id = ?")->execute([$boardId]);
}
