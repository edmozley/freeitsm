<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/** Re-rendering a saved PO must not depend on which language opens it. No database or email. */
$root = dirname(__DIR__);
require_once $root . '/includes/i18n.php';
require_once $root . '/includes/services/purchase_orders.php';

$d = [
    'outcome' => 'approved', 'number' => 'ZZ-1', 'title' => 'ZZ <script>', 'direction' => 'outgoing',
    'party' => 'ZZ', 'their_reference' => '', 'po_date' => '2026-01-01', 'total' => '123.45', 'currency' => 'EUR',
    'category' => null, 'cost_centre' => '', 'requested_by' => 'ZZ', 'registered_by' => 'ZZ', 'chain' => 'ZZ',
    'started_utc' => '2026-01-01 10:00', 'finished_utc' => '2026-01-01 10:01', 'written_utc' => '2026-01-01 10:02',
    'steps' => [['no' => 1, 'name' => 'ZZ', 'state' => 'passed', 'skip_detail' => null]],
    'signoffs' => [['when_utc' => '2026-01-01 10:01', 'step_no' => 1, 'step' => 'ZZ', 'round' => 1,
        'decision' => 'approved', 'who' => 'ZZ', 'typed_name' => 'ZZ', 'ip' => '192.0.2.1', 'comment' => 'ZZ', 'override' => false]],
];
$legacy = PurchaseOrdersService::approvalRecordHtml($d);
if (hash('sha256', $legacy) !== 'e71fded93dffef3d092c9878f66854ba0a8b01f8a35b09df9fe24605dfab3bf1') throw new RuntimeException('An old record changed');
$d['locale'] = 'de';
$d['labels'] = ['approved' => 'ZZ approved', 'step' => 'ZZ step', 'sign_offs' => 'ZZ <sign-offs>',
    'footer' => 'ZZ {time} <script>'];
$translated = PurchaseOrdersService::approvalRecordHtml($d);
foreach (['lang="de"', 'ZZ approved', 'ZZ step 1', 'ZZ &lt;sign-offs&gt;', 'ZZ 2026-01-01 10:02 &lt;script&gt;'] as $text) {
    if (!str_contains($translated, $text)) throw new RuntimeException('Missing translated text ' . $text);
}
if (str_contains($translated, '<script>')) throw new RuntimeException('Unsafe markup in the stored record');
I18n::setLocale('fr');
if (PurchaseOrdersService::approvalRecordHtml($d) !== $translated) throw new RuntimeException('The reader changed the record');
if (empty(t('change-management.evidence.no_round')) || t('change-management.evidence.no_round') === 'change-management.evidence.no_round') {
    throw new RuntimeException('Missing change evidence labels');
}
echo "Legacy bytes, snapshot language and escaping passed.\n";
