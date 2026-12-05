<?php
/**
 * System -> Translations (GH #329).
 *
 *   GET  ?action=coverage&locale=de     how complete the language is, per part of FreeITSM
 *   GET  ?action=download&locale=de     a zip of the strings it is missing, with a guide
 *   GET  ?action=export&locale=de       a zip of the uploaded strings, as chunk pairs for the project
 *   POST (multipart) action=upload, locale, files[]   .tsv files or a .zip - checked, stored, listed
 *   POST { action: 'remove', locale, namespace? }       take uploaded strings away
 *
 * System administrators only. Every rule is in includes/lang_overrides.php.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/admin_api_guard.php';   // System admins only
require_once '../../includes/functions.php';
require_once '../../includes/service_context.php';
require_once '../../includes/lang_overrides.php';

try {
    $conn  = connectToDatabase();
    $actor = ActorContext::fromSession($conn);
    $q = fn(string $k) => is_scalar($_GET[$k] ?? null) ? (string)$_GET[$k] : '';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrfRequireWriteMethod();
        header('Content-Type: application/json');
        if (str_starts_with((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data')) {
            if (($_POST['action'] ?? '') !== 'upload') throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
            $files = [];
            $total = 0;
            $f = $_FILES['files'] ?? null;
            if ($f && is_array($f['name'])) {
                foreach ($f['name'] as $i => $name) {
                    if (($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) continue;
                    $total += (int)$f['size'][$i];
                    if ($total > 20_000_000) throw new ServiceError('validation', 'invalid_field', 'That is more than 20 MB - upload fewer files at a time.');
                    $files[(string)$name] = (string)file_get_contents($f['tmp_name'][$i]);
                }
            }
            $results = langOverridesUpload($conn, $actor, (string)($_POST['locale'] ?? ''), $files);
            echo json_encode(['success' => true, 'results' => $results, 'coverage' => langOverridesCoverage($conn, (string)$_POST['locale'])], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        if (($in['action'] ?? '') !== 'remove') throw new ServiceError('validation', 'invalid_field', 'Unknown action.');
        $ns = isset($in['namespace']) && $in['namespace'] !== '' ? (string)$in['namespace'] : null;
        $n = langOverridesRemove($conn, $actor, (string)($in['locale'] ?? ''), $ns);
        echo json_encode(['success' => true, 'removed' => $n, 'coverage' => langOverridesCoverage($conn, (string)$in['locale'])]);
        exit;
    }

    switch ($q('action')) {
        case 'coverage':
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'ready' => langOverridesReady($conn), 'coverage' => langOverridesCoverage($conn, $q('locale'))]);
            break;
        case 'download':
        case 'export':
            $locale = langOverridesCheckLocale($q('locale'));
            $zip = $q('action') === 'download' ? langOverridesDownloadZip($conn, $locale) : langOverridesExportZip($conn, $locale);
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="freeitsm-' . $locale . '-' . ($q('action') === 'download' ? 'to-translate' : 'uploaded') . '.zip"');
            header('Content-Length: ' . filesize($zip));
            readfile($zip);
            @unlink($zip);
            break;
        default:
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Unknown action.']);
    }
} catch (ServiceError $e) {
    if (!headers_sent()) header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]);
} catch (Throwable $e) {
    error_log('translations: ' . $e->getMessage());
    if (!headers_sent()) header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Something went wrong - nothing has been changed.']);
}
