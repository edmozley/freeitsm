<?php
/**
 * API Endpoint: retired (GH #430).
 *
 * The inbox used to write each ticket change's audit line from the BROWSER, here, as a
 * second request after its own save - so a change could be saved with no audit line
 * (a closed tab, a lost connection), and the API and workflows recorded the same change
 * differently. TicketsService::updateTicket() now writes every audit line itself, in the
 * same transaction as the change (wiki: Complete-History-Design, step 3).
 *
 * TRAP: kept as an endpoint that writes NOTHING, not deleted. A browser still running the
 * old inbox.js after an upgrade (no hard refresh yet) calls it after every save; answering
 * success keeps that browser quiet, and writing nothing keeps the trail from getting a
 * second copy of each line. Nothing in this version calls it.
 */
session_start(['read_and_close' => true]);
require_once '../../config.php';
require_once '../../includes/functions.php';

csrfRequireWriteMethod();
header('Content-Type: application/json');

if (!isset($_SESSION['analyst_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

echo json_encode(['success' => true, 'retired' => true]);
