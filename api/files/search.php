<?php
/**
 * GET ?q= - find folders and files by name, anywhere this person can see.
 * Names only (not file contents). Plain text matches anywhere in the name; with
 * * or ? it is a Windows-style wildcard over the whole name (*.png, report*,
 * invoice-202?-*), as in the folder filter box (nameMatcher() in files-desktop.js). Results are limited to folders the caller
 * holds View on - the search is the same permission check as browsing, run over
 * every folder at once. Every search is audited with what was asked.
 *
 * The search itself is filesFindByName() (includes/files/search.php), shared with the
 * AI tool find_file.
 */
require_once __DIR__ . '/../../includes/files/api_bootstrap.php';
require_once __DIR__ . '/../../includes/files/search.php';

filesApiRun(function () use ($conn, $analystId) {
    $q = trim((string)($_GET['q'] ?? ''));
    $found = filesFindByName($conn, $analystId, $q);
    // Not audited when nothing was searched (too short, or no folder to search) - as before.
    if (($q !== '' && (mb_strlen($q) >= 2 || strpbrk($q, '*?') !== false)) && FilesAcl::levels($conn, $analystId)) {
        filesAudit($conn, $analystId, 'search', ['path' => '(Search)'], ['q' => mb_substr($q, 0, 200), 'found' => count($found['folders']) + count($found['items'])]);
    }
    filesApiOk($found);
});
