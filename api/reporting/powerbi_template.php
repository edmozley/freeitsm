<?php
/**
 * API Endpoint: download the FreeITSM Power BI template (database/powerbi/FreeITSM.pbit).
 *
 * Reporting -> Help -> "Power BI template" links here. The template holds no data - only the
 * report pages, the model and the measures - and reads the reporting views of whichever
 * database the person points it at (wiki Power-BI-Template). It still goes only to analysts
 * with the Reporting module: it says which views exist and how FreeITSM is reported on, and
 * there is no reason to hand that to anyone who asks.
 *
 * The file lives under database/, which Apache, nginx and IIS all refuse to serve, so this
 * endpoint is the only way to it. It ships with the release, so an install always hands out
 * the template that matches its own reporting views.
 *
 * Built by: php scripts/gen_powerbi_template.php, then saved as .pbit in Power BI Desktop
 * (Power-BI-Template-Developer-Guide).
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';

if (!isset($_SESSION['analyst_id'])) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
requireModuleAccessJson('reporting');

$file = __DIR__ . '/../../database/powerbi/FreeITSM.pbit';
if (!is_file($file)) {
    // A release always ships it; missing means a broken upload, and that should be seen.
    error_log('powerbi_template: database/powerbi/FreeITSM.pbit is missing');
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'The Power BI template is missing from this installation. Upload the release again, or download it from the FreeITSM wiki.']);
    exit;
}

header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="FreeITSM.pbit"');
header('Content-Length: ' . filesize($file));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=0');
readfile($file);
