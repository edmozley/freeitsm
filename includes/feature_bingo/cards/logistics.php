<?php
/**
 * Feature Bingo cards - Logistics (#554). See includes/feature_bingo.php for the format.
 * Added 22 Dec 2026 with the Logistics Dashboard (stage 1 shipped without cards).
 */

return [
    [
        'id'       => 'logistics.courier_service',
        'module'   => 'logistics',
        'tier'     => 'essential',
        'category' => 'getting-started',
        'title'    => 'A courier service with its tracking page',
        'what'     => 'A courier (a supplier) and one of its services in Logistics -> Settings, with the address of its public tracking page so a tracking reference opens straight onto it.',
        'why'      => 'Without it nobody can follow a parcel from FreeITSM - the reference has to be copied into the courier\'s site by hand every time.',
        'done'     => 'At least one courier service in use has a tracking page address.',
        'link'     => 'logistics/settings/',
        'check'    => ['rows', 'logistics_services', "is_active = 1 AND tracking_url LIKE 'http%'"],
    ],
    [
        'id'       => 'logistics.first_shipment',
        'module'   => 'logistics',
        'tier'     => 'recommended',
        'category' => 'organisation',
        'title'    => 'Shipments with their assets',
        'what'     => 'A shipment with the assets inside it - a laptop to a new starter, a device back from a leaver, stock between offices.',
        'why'      => 'An asset in the post is the one most often lost track of. In a shipment it is locked while under way, and on receipt it moves to its new Location or is assigned to its new holder by itself.',
        'done'     => 'At least one shipment has an asset in it.',
        'link'     => 'logistics/',
        'check'    => ['rows', 'logistics_shipment_assets'],
    ],
    [
        'id'       => 'logistics.acknowledgement',
        'module'   => 'logistics',
        'tier'     => 'extra',
        'category' => 'governance',
        'title'    => 'Receipt acknowledged',
        'what'     => 'A purpose with Acknowledgement ticked, so a shipment cannot close until the person has confirmed they received it - and the Dashboard\'s Waiting for acknowledgement tile to chase them.',
        'why'      => 'A courier\'s "delivered" says a parcel reached a door, not that the right person has the laptop. Acknowledgement is the proof, with a date.',
        'done'     => 'At least one purpose in use needs acknowledgement.',
        'link'     => 'logistics/settings/?tab=purposes',
        'check'    => ['rows', 'logistics_purposes', 'is_active = 1 AND needs_ack = 1'],
    ],
];
