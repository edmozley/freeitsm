<?php
/**
 * API: an at-a-glance preview of a linked record (discussion #91).
 * GET ?type=ticket&id=42
 *
 * ⚠️ NOT gated on one module. Many kinds of record are reachable from here
 * (RECORD_PREVIEW_MODULES) and each needs a different one - a document none of its
 * own - so the gate lives in recordPreview() — which
 * checks the module AND the record. Naming a single module here would either
 * refuse somebody legitimately previewing a task from a ticket, or wave through
 * a type that module has nothing to do with.
 *
 * 🔴 An unreachable record and a non-existent one return the same thing. Telling
 * them apart would let somebody confirm a record exists by watching which error
 * they got, which is the fact the check exists to withhold.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';
require_once '../../includes/i18n.php';
require_once '../../includes/timezone.php';
require_once '../../includes/record_preview.php';
I18n::initFromSession();
Tz::init();   // a document preview shows when it was uploaded, in the reader's time zone

header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

try {
    // ⚠️ is_string / is_scalar FIRST. ?type[]=ticket hands PHP an array, and
    // casting one to string emits "Array to string conversion" — a warning that
    // is printed BEFORE the JSON and carries the server's absolute file path
    // with it. The request was already refused; the leak was the whole problem.
    $rawType = $_GET['type'] ?? '';
    $rawId   = $_GET['id']   ?? 0;
    $type = is_string($rawType) ? $rawType : '';
    $id   = is_scalar($rawId)   ? (int)$rawId : 0;

    $conn    = connectToDatabase();
    // GH #651: detail=1 adds the longer sections a side panel has room for (same gate).
    $preview = !empty($_GET['detail'])
        ? recordPreviewDetail($conn, (int)$_SESSION['analyst_id'], $type, $id)
        : recordPreview($conn, (int)$_SESSION['analyst_id'], $type, $id);

    if ($preview === null) {
        // Deliberately not a 403 and not a 404 — one answer, phrased as a fact
        // about what can be shown rather than about what exists.
        echo json_encode(['success' => false, 'error' => t('common.preview.unavailable')]);
        exit;
    }

    echo json_encode(['success' => true, 'preview' => $preview]);
} catch (Throwable $e) {
    // The same answer as a record that cannot be shown: never the exception's text,
    // which the popover would put on screen (it can carry SQL and file paths).
    error_log('[record_preview] ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => t('common.preview.unavailable')]);
}
