<?php
/**
 * Purchase orders - settings manifest (7.0.0, discussion #559).
 *
 * THE single declaration of this module's settings tabs and everyday permissions. The tab
 * bar, the tick-boxes on System -> Roles and their descriptions are all derived from this
 * file. See includes/capabilities.php.
 *
 * ⚠️ NO 'setting_keys' ON ANY TAB, deliberately (the Domains pattern): every setting is
 * saved through api/purchase-orders/settings.php, which validates the value and checks the
 * SAME capability as the tab. Declaring the keys here too would let the generic settings
 * endpoint write them unvalidated.
 */

require_once __DIR__ . '/../../includes/capabilities.php';

return [
    'module' => 'purchase-orders',
    'label'  => 'Purchase orders',

    'umbrella' => [
        'cap'       => capKey(Cap::PURCHASE_ORDERS_MANAGE),
        'grant'     => 'Manage everything in Purchase orders',
        'sensitive' => true,   // includes deleting POs
    ],

    'tabs' => [
        [
            'id'        => 'general',
            'cap'       => capKey(Cap::PURCHASE_ORDERS_GENERAL),
            'label_key' => 'purchase-orders.settings.tab_general',
            'grant'     => 'Choose whether POs have line items, the default currency and the codes for received and issued',
        ],
        [
            'id'        => 'numbering',
            'cap'       => capKey(Cap::PURCHASE_ORDERS_NUMBERING),
            'label_key' => 'purchase-orders.settings.tab_numbering',
            'grant'     => 'Design how purchase orders are numbered',
        ],
        [
            'id'        => 'statuses',
            'cap'       => capKey(Cap::PURCHASE_ORDERS_STATUSES),
            'label_key' => 'purchase-orders.settings.tab_statuses',
            'grant'     => 'Maintain the list of purchase order statuses',
        ],
        // 7.0.0 stage 2
        [
            'id'        => 'approvals',
            'cap'       => capKey(Cap::PURCHASE_ORDERS_APPROVALS),
            'label_key' => 'purchase-orders.settings.tab_approvals',
            'grant'     => 'Build the approval chains that decide who signs off purchase orders',
            'sensitive' => true,
        ],
        [
            'id'        => 'categories',
            'cap'       => capKey(Cap::PURCHASE_ORDERS_CATEGORIES),
            'label_key' => 'purchase-orders.settings.tab_categories',
            'grant'     => 'Maintain the list of purchase order categories',
        ],
        // #603: what another organisation does on a PO
        [
            'id'        => 'org-roles',
            'cap'       => capKey(Cap::PURCHASE_ORDERS_ORG_ROLES),
            'label_key' => 'purchase-orders.settings.tab_org_roles',
            'grant'     => 'Maintain the roles other organisations can have on a purchase order',
        ],
        // 7.0.0 stage 3
        [
            'id'        => 'tax',
            'cap'       => capKey(Cap::PURCHASE_ORDERS_TAX),
            'label_key' => 'purchase-orders.settings.tab_tax',
            'grant'     => 'Maintain the tax rates and choose whether amounts are typed net or including tax',
        ],
        [
            'id'        => 'budgets',
            'cap'       => capKey(Cap::PURCHASE_ORDERS_BUDGET_SETTINGS),
            'label_key' => 'purchase-orders.settings.tab_budgets',
            'grant'     => 'Choose when the budget year starts, what happens when a PO would take a budget over, and how budgets are numbered',
        ],
        // 7.0.0 stage 4: the PO assistant. The four AI keys are declared so the shared AI panel
        // (api/system/ai/*) saves them under THIS tab's permission; the assistant's own two
        // settings still go through api/purchase-orders/settings.php, which checks the same cap.
        [
            'id'           => 'ai',
            'cap'          => capKey(Cap::PURCHASE_ORDERS_AI),
            'label_key'    => 'purchase-orders.settings.tab_ai',
            'grant'        => 'Configure the purchase order assistant\'s AI provider, including its API key, and what it may read',
            'sensitive'    => true,
            'setting_keys' => ['purchase_orders_ai_provider', 'purchase_orders_ai_model', 'purchase_orders_ai_api_key', 'purchase_orders_ai_verify_ssl'],
        ],
    ],

    'actions' => [
        ['cap' => capKey(Cap::PURCHASE_ORDERS_REGISTER), 'grant' => 'Register and edit purchase orders, their documents and links'],
        // 7.0.0 stage 3
        ['cap' => capKey(Cap::PURCHASE_ORDERS_BUDGETS),  'grant' => 'Add and change budgets - what each may spend', 'sensitive' => true],
        ['cap' => capKey(Cap::PURCHASE_ORDERS_DELETE),   'grant' => 'Delete purchase orders for good, with their documents', 'sensitive' => true],
    ],
];
