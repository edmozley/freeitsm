<?php
/**
 * Logistics - settings manifest (#554, wiki Asset-Logistics-Design).
 *
 * THE single declaration of this module's settings tabs and everyday permissions. The tab
 * bar, the tick-boxes on System -> Roles and their descriptions are all derived from this
 * file. See includes/capabilities.php.
 *
 * NO 'setting_keys' on any tab (the Purchase orders pattern): every setting is saved through
 * api/logistics/settings.php, which validates it and checks the SAME capability as the tab.
 */

require_once __DIR__ . '/../../includes/capabilities.php';

return [
    'module' => 'logistics',
    'label'  => 'Logistics',

    'umbrella' => [
        'cap'       => capKey(Cap::LOGISTICS_MANAGE),
        'grant'     => 'Manage everything in Logistics',
        'sensitive' => true,   // includes changing an asset while it is in transit
    ],

    'tabs' => [
        [
            'id'        => 'services',
            'cap'       => capKey(Cap::LOGISTICS_SERVICES),
            'label_key' => 'logistics.settings.tab_services',
            'grant'     => 'Maintain the couriers\' services and their tracking page addresses',
        ],
        [
            'id'        => 'purposes',
            'cap'       => capKey(Cap::LOGISTICS_PURPOSES),
            'label_key' => 'logistics.settings.tab_purposes',
            'grant'     => 'Maintain the list of shipment purposes, and which need the person to acknowledge receipt',
        ],
        [
            'id'        => 'states',
            'cap'       => capKey(Cap::LOGISTICS_STATES),
            'label_key' => 'logistics.settings.tab_states',
            'grant'     => 'Maintain the shipment states and what each does to the assets in a shipment',
        ],
    ],

    'actions' => [
        ['cap' => capKey(Cap::LOGISTICS_SHIP),     'grant' => 'Create and edit shipments, add assets to them and move them through their states'],
        ['cap' => capKey(Cap::LOGISTICS_OVERRIDE), 'grant' => 'Change an asset while it is in transit in a shipment (recorded on the shipment)', 'sensitive' => true],
    ],
];
