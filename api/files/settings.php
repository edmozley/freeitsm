<?php
/**
 * Files -> Settings.
 *
 *   GET  ?tab=storage   Cap::FILES_STORAGE  where files are stored (a folder or
 *        S3-compatible storage), size limit, usage, and any move in progress.
 *        Never the S3 secret: only whether one is set.
 *   POST {tab: storage, driver, storage_root, max_upload_mb, s3: {...}}
 *   POST {tab: storage_test, s3: {...}}        write/read/delete a test file
 *   POST {tab: storage_migration, action: retry_failed|remove_old}
 *   GET  ?tab=versions  Cap::FILES_VERSIONS  the same-name choices offered, the highlighted
 *        one, and how many versions are kept (GH #303)
 *   POST {tab: versions, choices: [...], default, keep}
 *   GET  ?tab=sharing   Cap::FILES_SHARING  how Attach from Files works: link | copy | both (GH #303)
 *   POST {tab: sharing, mode, save_folder?: id|0, save_ticket_folder?: bool}  (Save to Files defaults)
 *   GET  ?tab=recycle   Cap::FILES_RECYCLE  how long deleted things stay in the
 *        recycle bin, and how much is in it now
 *   POST {tab: recycle, days}                  0 = keep for ever
 *   GET  ?tab=folders   Cap::FILES_FOLDERS  EVERY folder that exists, including
 *        ones the caller cannot open - names, paths and how many entries each has,
 *        never their files. This is "admins can see a folder exists" (Ed's
 *        rule): the way back into an orphaned folder is Take ownership, which is
 *        permissions.php and is audited.
 *
 * Changing WHERE files are stored moves them: the files are copied in the
 * background by the storage_migrate job (never inside this request) and read
 * from the old location until each copy is verified. The rules are in
 * includes/services/files_storage.php.
 */
require_once __DIR__ . '/../../includes/files/api_bootstrap.php';
require_once __DIR__ . '/../../includes/services/files_storage.php';
require_once __DIR__ . '/../../includes/services/files_versions.php';
require_once __DIR__ . '/../../includes/services/files_attach.php';
require_once __DIR__ . '/../../includes/services/files_recycle.php';

filesApiRun(function () use ($conn, $analystId) {
    $isGet = $_SERVER['REQUEST_METHOD'] === 'GET';
    $in  = $isGet ? [] : filesApiBody();
    $tab = $isGet ? (string)($_GET['tab'] ?? '') : (string)($in['tab'] ?? '');

    if (in_array($tab, ['storage', 'storage_test', 'storage_migration'], true)) {
        requireCapabilityJson(Cap::FILES_STORAGE, $conn);
        if ($tab === 'storage' && $isGet) filesApiOk(FilesStorageService::describe($conn, $analystId));
        if ($isGet) filesApiFail('Unknown settings tab.');
        try {
            if ($tab === 'storage_test') {
                $s = (array)($in['s3'] ?? []);
                $stored = settingGetDecrypted($conn, 'files_s3_secret');
                if (FilesStorageService::secretUnchanged((string)($s['secret'] ?? ''), $stored)) $s['secret'] = $stored;
                filesApiOk(FilesStorageService::test($s));
            }
            if ($tab === 'storage_migration') {
                FilesStorageService::migrationAction($conn, $analystId, (string)($in['action'] ?? ''));
                filesApiOk();
            }
            FilesStorageService::save($conn, $analystId, $in);
            filesApiOk();
        } catch (InvalidArgumentException $e) {
            filesApiFail($e->getMessage());
        }
    }

    if ($tab === 'versions') {
        requireCapabilityJson(Cap::FILES_VERSIONS, $conn);
        if ($isGet) filesApiOk(FilesVersionsService::settings($conn) + ['keep_choices' => FILES_KEEP_VERSIONS_CHOICES]);
        try {
            FilesVersionsService::saveSettings($conn, $analystId, $in);
            filesApiOk(FilesVersionsService::settings($conn));
        } catch (InvalidArgumentException $e) {
            filesApiFail($e->getMessage());
        }
    }

    if ($tab === 'sharing') {
        requireCapabilityJson(Cap::FILES_SHARING, $conn);
        require_once __DIR__ . '/../../includes/services/files_save.php';
        // The default-folder list is the folders THIS person can save into: the tab must not
        // reveal folder names the Folders tab keeps to its own permission.
        if ($isGet) filesApiOk(['mode' => FilesAttach::mode($conn)] + FilesSave::targets($conn, $analystId));
        try {
            FilesAttach::saveMode($conn, $analystId, (string)($in['mode'] ?? ''));
            if (array_key_exists('save_folder', $in)) {
                $fid = (int)$in['save_folder'];
                if ($fid > 0 && !in_array($fid, array_column(FilesSave::targets($conn, $analystId)['folders'], 'id'), true)) {
                    throw new InvalidArgumentException('Choose a folder you can save into.');
                }
                FilesSave::saveDefaults($conn, $analystId, $fid, !empty($in['save_ticket_folder']));
            }
            filesApiOk(['mode' => FilesAttach::mode($conn)]);
        } catch (InvalidArgumentException $e) {
            filesApiFail($e->getMessage());
        }
    }

    if ($tab === 'recycle') {
        requireCapabilityJson(Cap::FILES_RECYCLE, $conn);
        // ?days=N also counts what saving N would let the next run delete (the page asks first).
        if ($isGet) filesApiOk(FilesRecycleService::describe($conn, isset($_GET['days']) ? max(0, (int)$_GET['days']) : null));
        try {
            FilesRecycleService::saveRetention($conn, $analystId, (int)($in['days'] ?? -1));
        } catch (InvalidArgumentException $e) {
            filesApiFail($e->getMessage());
        }
        filesApiOk(FilesRecycleService::describe($conn));
    }

    // GH #424: thumbnails - the switch, the backlog, and clearing it in batches.
    if (in_array($tab, ['thumbnails', 'thumbnails_pictures', 'thumbnails_pdfs', 'thumbnails_retry'], true)) {
        requireCapabilityJson(Cap::FILES_THUMBNAILS, $conn);
        require_once __DIR__ . '/../../includes/files/thumbnails.php';
        // PDFs are drawn by THIS person's browser, so only those in folders they could upload
        // to - the same rule as anywhere else a browser sends a thumbnail. Never a folder
        // that was not shared with them: Files' promise holds for administrators too.
        $uploadable = array_keys(array_filter(FilesAcl::levels($conn, $analystId), fn($l) => $l >= FilesAcl::UPLOAD));
        $describe = fn() => [
            'ready_table' => FilesThumbs::ready($conn),
            'enabled'     => FilesThumbs::enabled($conn),
            'gd'          => FilesThumbs::gd(),
            'webp'        => function_exists('imagewebp'),
            'backlog'     => FilesThumbs::backlog($conn, $uploadable),
        ];
        if ($tab === 'thumbnails' && $isGet) filesApiOk($describe());
        if ($isGet) filesApiFail('Unknown settings tab.');
        if (!FilesThumbs::ready($conn)) filesApiFail('Run Database Verification first (System -> Database Verification).');
        if ($tab === 'thumbnails') {
            $on = !empty($in['enabled']);
            filesSaveSetting($conn, 'thumbnails_enabled', $on ? '1' : '0');
            filesAudit($conn, $analystId, 'settings', [], ['thumbnails' => $on ? 'on' : 'off']);
            filesApiOk($describe());
        }
        if ($tab === 'thumbnails_retry') {
            $n = (int)$conn->exec("DELETE FROM files_thumbnails WHERE status = 'failed'");
            filesApiOk(['retried' => $n] + $describe());
        }
        if (!FilesThumbs::gd()) filesApiFail('This server cannot make thumbnails: the GD extension is not installed in PHP.');
        if ($tab === 'thumbnails_pictures') {
            // As many as fit in about four seconds, so each request comes back quickly.
            @set_time_limit(60);
            $until = microtime(true) + 4;
            $made = [];
            while (microtime(true) < $until) {
                $batch = FilesThumbs::nextBatch($conn, 'image', [], 5);
                if (!$batch) break;
                foreach ($batch as $b) {
                    $status = FilesThumbs::makeForVersion($conn, ['sha256' => $b['sha256'], 'storage_path' => $b['storage_path']]);
                    if ($status === 'unavailable') filesApiFail(filesStoreUnavailableMessage());
                    $made[] = $status;
                    if (microtime(true) >= $until) break;
                }
            }
            filesApiOk(['made' => $made] + $describe());
        }
        if ($tab === 'thumbnails_pdfs') {
            // The next PDFs for this browser to draw; ones it already failed on are skipped.
            $skip = array_flip(array_map('intval', (array)($in['skip'] ?? [])));
            $items = [];
            foreach (FilesThumbs::nextBatch($conn, 'pdf', $uploadable, 40) as $b) {
                if (!isset($skip[$b['item_id']])) $items[] = $b['item_id'];
                if (count($items) >= 10) break;
            }
            filesApiOk(['items' => $items]);
        }
    }

    if ($tab === 'folders' && $isGet) {
        requireCapabilityJson(Cap::FILES_FOLDERS, $conn);
        $tree   = FilesAcl::tree($conn);
        $mine   = FilesAcl::levels($conn, $analystId);
        $counts = $conn->query("SELECT folder_id, COUNT(*) FROM files_permissions GROUP BY folder_id")->fetchAll(PDO::FETCH_KEY_PAIR);
        $files  = $conn->query("SELECT folder_id, COUNT(*) FROM files_items WHERE deleted_datetime IS NULL GROUP BY folder_id")->fetchAll(PDO::FETCH_KEY_PAIR);
        $out = [];
        foreach ($tree as $id => $f) {
            $out[] = [
                'id'       => $id,
                'path'     => FilesAcl::path($conn, $id),
                'inherit'  => (bool)$f['inherit'],
                'top'      => $f['parent_id'] === null,
                'entries'  => (int)($counts[$id] ?? 0),
                'files'    => (int)($files[$id] ?? 0),
                'my_level' => $mine[$id] ?? 0,
            ];
        }
        usort($out, fn($a, $b) => strnatcasecmp($a['path'], $b['path']));
        filesApiOk(['folders' => $out]);
    }

    filesApiFail('Unknown settings tab.');
});
