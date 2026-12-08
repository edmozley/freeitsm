<?php
/**
 * Files - find folders and files by NAME, anywhere this person can see. Names only, never a
 * file's contents. Shared by the Files search box (api/files/search.php) and the AI tool
 * find_file (MCP expansion Wave 3), so the two find exactly the same things.
 *
 * Plain text matches anywhere in the name; with * or ? it is a Windows-style wildcard over the
 * whole name (*.png, report*, invoice-202?-*), as in the folder filter box (nameMatcher() in
 * files-desktop.js). Results are limited to folders the person holds View on
 * (FilesAcl::levels()) - the same permission check as browsing, run over every folder at once.
 * The caller audits the search (filesAudit 'search').
 */
require_once __DIR__ . '/acl.php';

/**
 * @param int $folderCap  most folders returned
 * @param int $itemCap    most files returned
 * @return array{folders: array, items: array} folders: id, name, path, level, parent;
 *               items: id, name, folder_id, size, modified, path, level
 */
function filesFindByName(PDO $conn, int $analystId, string $q, int $folderCap = 100, int $itemCap = 200): array
{
    $q = trim($q);
    $wild = strpbrk($q, '*?') !== false;
    if (mb_strlen($q) < 2 && !$wild) return ['folders' => [], 'items' => []];
    $levels = FilesAcl::levels($conn, $analystId);
    if (!$levels) return ['folders' => [], 'items' => []];

    // LIKE's own % and _ are escaped first, so only * and ? act as wildcards.
    $esc  = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
    $like = $wild ? str_replace(['*', '?'], ['%', '_'], $esc) : '%' . $esc . '%';
    $re   = $wild ? '/^' . str_replace(['\*', '\?'], ['.*', '.'], preg_quote($q, '/')) . '$/iu' : null;
    $tree = FilesAcl::tree($conn);

    $folders = [];
    foreach ($tree as $id => $f) {
        if (isset($levels[$id]) && ($wild ? preg_match($re, $f['name']) : mb_stripos($f['name'], $q) !== false)) {
            $folders[] = ['id' => $id, 'name' => $f['name'], 'path' => FilesAcl::path($conn, $id), 'level' => $levels[$id],
                          'parent' => ($f['parent_id'] !== null && isset($levels[$f['parent_id']])) ? $f['parent_id'] : 0];
            if (count($folders) >= $folderCap) break;
        }
    }

    $in = implode(',', array_map('intval', array_keys($levels)));
    $st = $conn->prepare("SELECT id, folder_id, name, size_bytes, COALESCE(updated_datetime, created_datetime) AS modified
                            FROM files_items
                           WHERE deleted_datetime IS NULL AND folder_id IN ($in) AND name LIKE ?
                        ORDER BY name LIMIT " . max(1, (int)$itemCap));
    $st->execute([$like]);
    $items = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $items[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'folder_id' => (int)$r['folder_id'],
                    'size' => (int)$r['size_bytes'], 'modified' => $r['modified'],
                    'path' => FilesAcl::path($conn, (int)$r['folder_id']), 'level' => $levels[(int)$r['folder_id']]];
    }
    return ['folders' => $folders, 'items' => $items];
}
