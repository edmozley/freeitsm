<?php
/**
 * Feature Bingo cards - Purchase orders (7.0.0, discussion #559). See includes/feature_bingo.php
 * for the format.
 *
 * Demo rows never count (is_demo = 0): a card lights for something the operator set up,
 * not for sample data they imported to look around.
 */

$real = 'is_demo = 0';

return [
    [
        'id'       => 'purchase-orders.first_po',
        'module'   => 'purchase-orders',
        'tier'     => 'essential',
        'category' => 'getting-started',
        'title'    => 'Your first purchase order registered',
        'what'     => 'A purchase order you received or issued, registered against a supplier, a customer or a one-off organisation. FreeITSM gives it its own number when it is saved.',
        'why'      => 'POs that live in email and shared folders are found by whoever remembers where. Registered, every one has a number, a status and a history anyone with access can see.',
        'done'     => 'At least one purchase order is registered (demo data not counted).',
        'link'     => 'purchase-orders/',
        'check'    => ['rows', 'purchase_orders', $real],
    ],
    [
        'id'       => 'purchase-orders.original_kept',
        'module'   => 'purchase-orders',
        'tier'     => 'recommended',
        'category' => 'governance',
        'title'    => 'The original PO document kept',
        'what'     => 'The PO\'s original PDF added to it and marked as the original: it is locked, so it can be added to but never replaced, and every version and download is recorded in Files.',
        'why'      => 'Months later an auditor asks for the PO as it arrived. The original is there, unchanged, with a record of everyone who opened it.',
        'done'     => 'At least one purchase order has its original document (demo data not counted).',
        'link'     => 'purchase-orders/',
        'check'    => ['rows', 'purchase_orders', "original_item_id IS NOT NULL AND $real"],
    ],
    [
        'id'       => 'purchase-orders.linked',
        'module'   => 'purchase-orders',
        'tier'     => 'recommended',
        'category' => 'organisation',
        'title'    => 'A PO linked to what it bought',
        'what'     => 'A PO linked to the ticket that asked for the purchase, the asset it bought, or a change, project or licence. The PO shows on each of them, so a new starter\'s ticket says where their laptop\'s order is.',
        'why'      => '"Has the laptop been ordered?" is answered on the ticket itself, without opening another module or asking anyone.',
        'done'     => 'At least one purchase order is linked to another record (demo data not counted).',
        'link'     => 'purchase-orders/',
        'check'    => ['sql', "SELECT COUNT(*) FROM purchase_order_links l JOIN purchase_orders p ON p.id = l.purchase_order_id WHERE p.is_demo = 0", 1],
    ],
    [
        'id'       => 'purchase-orders.under_contract',
        'module'   => 'purchase-orders',
        'tier'     => 'extra',
        'category' => 'insight',
        'title'    => 'Spend against a contract',
        'what'     => 'A PO that names the contract it is bought under. The contract then lists its POs and what has been spent so far against the contract value.',
        'why'      => 'You see how much of a contract is used before the money runs out, not after.',
        'done'     => 'At least one purchase order names its contract (demo data not counted).',
        'link'     => 'purchase-orders/',
        'check'    => ['rows', 'purchase_orders', "contract_id IS NOT NULL AND $real"],
    ],
    [
        'id'       => 'purchase-orders.line_items',
        'module'   => 'purchase-orders',
        'tier'     => 'extra',
        'category' => 'organisation',
        'title'    => 'Line items on purchase orders',
        'what'     => 'Purchase orders -> Settings -> Use line items: each PO gets a table of what was ordered - description, quantity and unit price - and its total adds itself up.',
        'why'      => 'When you need to know what was bought, not just how much was spent, the lines are on the record rather than only in the PDF.',
        'done'     => 'Line items are switched on in Purchase orders -> Settings.',
        'link'     => 'purchase-orders/settings/',
        'check'    => ['setting', 'po_lines_enabled', 'eq', '1'],
    ],
    [
        'id'       => 'purchase-orders.secretary',
        'module'   => 'purchase-orders',
        'tier'     => 'extra',
        'category' => 'security',
        'title'    => 'Someone who only registers POs',
        'what'     => 'A role that gives Register and edit purchase orders, so the person who does the paperwork can register POs without seeing tickets, contracts or anything else.',
        'why'      => 'The person who handles the POs gets exactly the access the job needs, and nothing that comes with a full service desk account.',
        'done'     => 'A role gives the Register and edit purchase orders permission.',
        'link'     => 'system/roles/',
        'check'    => ['sql', "SELECT COUNT(*) FROM rbac_role_capabilities WHERE capability_key = 'purchase_orders.register' AND is_demo = 0", 1],
    ],
];
