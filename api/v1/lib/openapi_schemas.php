<?php
/**
 * FreeITSM REST API v1 — typed component schemas + per-endpoint response bindings
 * for the OpenAPI generator. Derived from the resource serializers and verified
 * against live responses (api/v1/dev/openapi_verify.php). Consumed by lib/openapi.php.
 */
return array (
  'schemas' => 
  array (
    // Major incidents - apiSerializeMajorIncident() in resources/major_incidents.php.
    'MajorIncident' => [
      'type' => 'object',
      'description' => 'A major incident: one live problem big enough to need a manager, roles and a timeline, on a ticket. The list gives the short form; GET /major-incidents/{id} and every write give the full one (meeting_link, roles, criteria_met, timeline...).',
      'properties' => [
        'id' => ['type' => 'integer'],
        'reference' => ['type' => 'string', 'description' => 'MI-0007'],
        'status' => ['type' => 'string', 'enum' => ['active', 'resolved', 'stood_down']],
        'summary' => ['type' => 'string', 'nullable' => true],
        'meeting_link' => ['type' => 'string', 'nullable' => true],
        'ticket' => ['type' => 'object', 'nullable' => true, 'properties' => ['id' => ['type' => 'integer'], 'number' => ['type' => 'string', 'nullable' => true], 'subject' => ['type' => 'string', 'nullable' => true],
          'status' => ['type' => 'string', 'nullable' => true], 'priority' => ['type' => 'string', 'nullable' => true]]],
        'manager' => ['type' => 'string', 'nullable' => true],
        'declared_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
        'declared_by' => ['type' => 'string', 'nullable' => true],
        'ended_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
        'ended_by' => ['type' => 'string', 'nullable' => true],
        'stood_down_reason' => ['type' => 'string', 'nullable' => true],
        'criteria_met' => ['type' => 'array', 'items' => ['type' => 'string']],
        'roles' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
          'id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'is_manager' => ['type' => 'boolean'], 'is_required' => ['type' => 'boolean'],
          'holder' => ['type' => 'object', 'nullable' => true, 'properties' => ['analyst_id' => ['type' => 'integer'], 'name' => ['type' => 'string', 'nullable' => true]]]]]],
        'timeline' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
          'event' => ['type' => 'string', 'description' => 'declared, role_set, role_cleared, summary, bridge, update, resolved or stood_down'],
          'detail' => ['type' => 'string', 'nullable' => true], 'by' => ['type' => 'string', 'nullable' => true], 'at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true]]]],
      ],
    ],
    'MajorIncidentRole' => [
      'type' => 'object',
      'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'description' => ['type' => 'string', 'nullable' => true],
        'is_manager' => ['type' => 'boolean'], 'is_required' => ['type' => 'boolean'], 'is_active' => ['type' => 'boolean']],
    ],
    'MajorIncidentCriterion' => [
      'type' => 'object',
      'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'description' => ['type' => 'string', 'nullable' => true], 'is_active' => ['type' => 'boolean']],
    ],
    // News (wiki News-Design) - apiSerializeNewsStory() / apiSerializeNewsTemplate() in resources/news.php.
    'NewsStory' => [
      'type' => 'object',
      'description' => 'A news story: a title, a summary, a topic and a list of blocks. audience, blocks, template_id, can_edit and can_publish come on GET /news/stories/{id} and on every write.',
      'properties' => [
        'id' => ['type' => 'integer'],
        'title' => ['type' => 'string'],
        'summary' => ['type' => 'string', 'nullable' => true],
        'state' => ['type' => 'string', 'enum' => ['draft', 'scheduled', 'live', 'expired', 'withdrawn'], 'description' => 'Worked out from status, publish_at and expire_at against UTC now'],
        'topic' => ['type' => 'object', 'nullable' => true, 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string', 'nullable' => true], 'colour' => ['type' => 'string', 'nullable' => true]]],
        'is_pinned' => ['type' => 'boolean'],
        'is_everyone' => ['type' => 'boolean'],
        'company_count' => ['type' => 'integer'],
        'group_count' => ['type' => 'integer'],
        'confirm_required' => ['type' => 'boolean', 'description' => 'Readers are asked to confirm they have read it'],
        'confirm_by' => ['type' => 'string', 'format' => 'date', 'nullable' => true],
        'publish_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true, 'description' => 'UTC. In the future = scheduled'],
        'expire_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true, 'description' => 'UTC. When it comes down'],
        'published_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
        'reads' => ['type' => 'integer'],
        'confirmed' => ['type' => 'integer'],
        'author' => ['type' => 'string', 'nullable' => true],
        'created_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
        'updated_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
        'audience' => ['type' => 'object', 'properties' => [
          'companies' => ['type' => 'array', 'items' => ['type' => 'integer']],
          'groups' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'People groups (directory groups)'],
          'people' => ['type' => 'integer', 'description' => 'How many active portal people it is for']]],
        'blocks' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/NewsBlock']],
        'template_id' => ['type' => 'integer', 'nullable' => true],
        'can_edit' => ['type' => 'boolean'],
        'can_publish' => ['type' => 'boolean'],
      ],
    ],
    'NewsBlock' => [
      'type' => 'object',
      'description' => 'One block of a story. content depends on type; pictures are image ids from POST /news/stories/{id}/images.',
      'properties' => [
        'type' => ['type' => 'string', 'enum' => ['headline', 'text', 'facts', 'steps', 'quote', 'cta', 'event', 'people', 'gallery', 'items']],
        'content' => ['type' => 'object', 'additionalProperties' => true],
      ],
    ],
    'NewsReads' => [
      'type' => 'object',
      'properties' => [
        'audience' => ['type' => 'integer'], 'reads' => ['type' => 'integer'], 'confirmed' => ['type' => 'integer'],
        'confirm_required' => ['type' => 'boolean'], 'waiting_count' => ['type' => 'integer'],
        'read' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
          'user_id' => ['type' => 'integer'], 'name' => ['type' => 'string', 'nullable' => true], 'email' => ['type' => 'string', 'nullable' => true],
          'read_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true], 'confirmed_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true]]]],
        'waiting' => ['type' => 'array', 'description' => 'People it is for who have not confirmed yet (only when confirm_required)', 'items' => ['type' => 'object', 'properties' => [
          'user_id' => ['type' => 'integer'], 'name' => ['type' => 'string', 'nullable' => true], 'email' => ['type' => 'string', 'nullable' => true]]]],
      ],
    ],
    // Discussion #545: a requester's or analyst's profile photo (resources/profile_photos.php).
    'ProfilePhoto' => [
      'type' => 'object',
      'properties' => [
        'owner_type' => ['type' => 'string', 'enum' => ['user', 'analyst']],
        'owner_id'   => ['type' => 'integer'],
        'has_photo'  => ['type' => 'boolean'],
        'source'     => ['type' => 'string', 'nullable' => true, 'enum' => ['manual', 'self', 'api', 'entra', 'ldap', null], 'description' => 'Who set it: an analyst by hand, the analyst themself, the REST API, Microsoft 365 or Active Directory / LDAP'],
        'updated_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
        'content'    => ['type' => 'object', 'nullable' => true, 'description' => 'The paths of the two sizes, when there is a photo',
                         'properties' => ['96' => ['type' => 'string'], '32' => ['type' => 'string']]],
      ],
    ],
    'NewsImage' => [
      'type' => 'object',
      'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'story_id' => ['type' => 'integer']],
    ],
    'NewsTopic' => [
      'type' => 'object',
      'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'colour' => ['type' => 'string'], 'display_order' => ['type' => 'integer'], 'is_active' => ['type' => 'boolean']],
    ],
    'NewsTemplate' => [
      'type' => 'object',
      'description' => 'A shape to start a story from. blocks come on GET /news/templates/{id}.',
      'properties' => [
        'id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'description' => ['type' => 'string', 'nullable' => true],
        'builtin_key' => ['type' => 'string', 'nullable' => true, 'description' => 'Set on the templates that ship'],
        'block_types' => ['type' => 'array', 'items' => ['type' => 'string']],
        'options' => ['type' => 'object', 'properties' => ['pinned' => ['type' => 'boolean'], 'confirm' => ['type' => 'boolean'], 'expire' => ['type' => 'string', 'description' => "'' or event (comes down the day after its event)"]]],
        'is_active' => ['type' => 'boolean'], 'display_order' => ['type' => 'integer'],
        'blocks' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/NewsBlock']],
      ],
    ],
    // #554: /shipments - apiSerializeShipment() in resources/logistics.php.
    'Shipment' => [
      'type' => 'object',
      'description' => 'A Logistics shipment: one consignment with one tracking reference. assets, links and history come on GET /shipments/{id} and on every write.',
      'properties' => [
        'id' => ['type' => 'integer'],
        'reference' => ['type' => 'string', 'description' => 'SHP-00012'],
        'direction' => ['type' => 'string', 'enum' => ['in', 'out', 'transfer']],
        'title' => ['type' => 'string', 'nullable' => true, 'description' => 'What is in it'],
        'purpose' => ['type' => 'object', 'nullable' => true, 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string', 'nullable' => true], 'needs_acknowledgement' => ['type' => 'boolean']]],
        'state' => ['type' => 'object', 'nullable' => true, 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string', 'nullable' => true], 'meaning' => ['type' => 'string'], 'colour' => ['type' => 'string', 'nullable' => true]]],
        'handover' => ['type' => 'string', 'nullable' => true, 'description' => 'door_pickup, courier_dropoff, office or handover'],
        'from' => ['type' => 'object', 'properties' => ['type' => ['type' => 'string', 'nullable' => true, 'description' => 'location, person or address'], 'id' => ['type' => 'integer', 'nullable' => true], 'label' => ['type' => 'string', 'nullable' => true]]],
        'to' => ['type' => 'object', 'properties' => ['type' => ['type' => 'string', 'nullable' => true, 'description' => 'location, person or address'], 'id' => ['type' => 'integer', 'nullable' => true], 'label' => ['type' => 'string', 'nullable' => true]]],
        'courier' => ['type' => 'object', 'nullable' => true, 'properties' => ['service_id' => ['type' => 'integer', 'nullable' => true], 'service' => ['type' => 'string', 'nullable' => true], 'supplier_id' => ['type' => 'integer', 'nullable' => true], 'supplier' => ['type' => 'string', 'nullable' => true]]],
        'tracking_ref' => ['type' => 'string', 'nullable' => true],
        'tracking_url' => ['type' => 'string', 'nullable' => true, 'description' => "The courier's public tracking page for this reference"],
        'dispatched_date' => ['type' => 'string', 'format' => 'date', 'nullable' => true],
        'expected_date' => ['type' => 'string', 'format' => 'date', 'nullable' => true],
        'delivered_date' => ['type' => 'string', 'format' => 'date', 'nullable' => true],
        'received_date' => ['type' => 'string', 'format' => 'date', 'nullable' => true],
        'acknowledged_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
        'notes' => ['type' => 'string', 'nullable' => true],
        'asset_count' => ['type' => 'integer'],
        'company_id' => ['type' => 'integer', 'nullable' => true],
        'created_by' => ['type' => 'string', 'nullable' => true],
        'created_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
        'updated_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
        'closed_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
        'assets' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
          'id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'asset_tag' => ['type' => 'string', 'nullable' => true],
          'service_tag' => ['type' => 'string', 'nullable' => true], 'model' => ['type' => 'string', 'nullable' => true],
          'location' => ['type' => 'string', 'nullable' => true], 'status' => ['type' => 'string', 'nullable' => true]]]],
        'links' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
          'id' => ['type' => 'integer'], 'type' => ['type' => 'string', 'enum' => ['ticket', 'purchase_order', 'jml_case']],
          'entity_id' => ['type' => 'integer'], 'label' => ['type' => 'string']]]],
        'history' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
          'field' => ['type' => 'string'], 'old_value' => ['type' => 'string', 'nullable' => true], 'new_value' => ['type' => 'string', 'nullable' => true],
          'by' => ['type' => 'string', 'nullable' => true], 'at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true]]]],
      ],
    ],
    'ShipmentTrack' => [
      'type' => 'object',
      'description' => 'Quick Track: the shipments with a tracking reference, and each courier service\'s tracking page for it.',
      'properties' => [
        'shipments' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Shipment']],
        'tracking_pages' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['service_id' => ['type' => 'integer'], 'service' => ['type' => 'string'], 'url' => ['type' => 'string']]]],
      ],
    ],
    'ShipmentState' => [
      'type' => 'object',
      'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'meaning' => ['type' => 'string', 'enum' => ['draft', 'ready', 'in_transit', 'delivered', 'received', 'exception', 'closed', 'cancelled']],
        'colour' => ['type' => 'string', 'nullable' => true], 'is_default' => ['type' => 'boolean'], 'is_active' => ['type' => 'boolean'], 'display_order' => ['type' => 'integer']],
    ],
    'ShipmentPurpose' => [
      'type' => 'object',
      'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'direction' => ['type' => 'string', 'enum' => ['in', 'out', 'transfer']],
        'needs_acknowledgement' => ['type' => 'boolean'], 'is_active' => ['type' => 'boolean'], 'display_order' => ['type' => 'integer']],
    ],
    'CourierService' => [
      'type' => 'object',
      'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'supplier_id' => ['type' => 'integer'], 'supplier' => ['type' => 'string', 'nullable' => true],
        'tracking_url' => ['type' => 'string', 'nullable' => true, 'description' => 'The tracking page address; {ref} marks where the reference goes'],
        'is_default' => ['type' => 'boolean'], 'is_active' => ['type' => 'boolean']],
    ],
    // 7.0.0 (discussion #559): /purchase-orders - apiSerializePurchaseOrder() in resources/purchase_orders.php.
    'PurchaseOrder' => [
      'type' => 'object',
      'description' => 'A purchase order, received or issued. lines, links and documents come on GET /purchase-orders/{id}, POST and PATCH only.',
      'properties' => [
        'id' => ['type' => 'integer'],
        'number' => ['type' => 'string', 'nullable' => true, 'description' => 'The internal number, null until one is issued.'],
        'direction' => ['type' => 'string', 'enum' => ['received', 'issued']],
        'party_type' => ['type' => 'string', 'enum' => ['supplier', 'customer', 'other']],
        'party' => ['type' => 'string', 'description' => 'The other party as shown: the supplier, the customer company (and person) or the one-off organisation.'],
        'supplier' => ['type' => 'object', 'nullable' => true, 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string', 'nullable' => true]]],
        'customer_company_id' => ['type' => 'integer', 'nullable' => true],
        'customer_user_id' => ['type' => 'integer', 'nullable' => true],
        'party_name' => ['type' => 'string', 'nullable' => true],
        'supplier_customer_number' => ['type' => 'string', 'nullable' => true, 'readOnly' => true, 'description' => 'The number the supplier knows you by, set on the supplier (#601)'],
        'their_reference' => ['type' => 'string', 'nullable' => true],
        'po_date' => ['type' => 'string', 'format' => 'date', 'nullable' => true],
        'title' => ['type' => 'string'],
        'notes' => ['type' => 'string', 'nullable' => true],
        'currency' => ['type' => 'string', 'nullable' => true],
        'total' => ['type' => 'number', 'nullable' => true],
        'status' => ['type' => 'object', 'nullable' => true, 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'stage' => ['type' => 'string']]],
        'waiting_working_days' => ['type' => 'integer', 'nullable' => true, 'description' => 'Working days in the current status, while it is a waiting one.'],
        'requested_by' => ['type' => 'object', 'nullable' => true, 'description' => 'The person who asked for it (7.0.0); a manager approval step goes to their manager.', 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string', 'nullable' => true]]],
        'category' => ['type' => 'object', 'nullable' => true, 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string', 'nullable' => true]]],
        'expected_delivery_date' => ['type' => 'string', 'format' => 'date', 'nullable' => true],
        // 7.0.0 stage 3
        'tax_rate' => ['type' => 'object', 'nullable' => true, 'description' => 'The tax rate on the total (null with line items - each line has its own - or with no tax).', 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string', 'nullable' => true]]],
        'tax_percent' => ['type' => 'number', 'nullable' => true, 'description' => 'The percent the PO was saved with - copied, so a rate changed later never changes it.'],
        'total_net' => ['type' => 'number', 'nullable' => true, 'description' => 'Before tax; null when no tax applies (total is then what was typed).'],
        'total_tax' => ['type' => 'number', 'nullable' => true],
        'prices_include_tax' => ['type' => 'boolean', 'nullable' => true, 'description' => 'Whether its amounts were typed including tax; total and unit prices sent in PATCH are read the same way.'],
        'budget' => ['type' => 'object', 'nullable' => true, 'description' => 'The budget an issued PO counts against.', 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string', 'nullable' => true]]],
        'actual_cost' => ['type' => 'number', 'nullable' => true, 'description' => 'What it finally cost, including tax.'],
        'actual_net' => ['type' => 'number', 'nullable' => true],
        'delivered_date' => ['type' => 'string', 'format' => 'date', 'nullable' => true, 'description' => 'Stamped when it reached a Delivered status.'],
        'overdue' => ['type' => 'boolean'],
        'cost_centre' => ['type' => 'object', 'nullable' => true, 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string', 'nullable' => true]]],
        'contract' => ['type' => 'object', 'nullable' => true, 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string', 'nullable' => true]]],
        'company_id' => ['type' => 'integer', 'nullable' => true],
        'registered_by' => ['type' => 'string', 'nullable' => true],
        'created_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
        'updated_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
        'lines' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
          'id' => ['type' => 'integer', 'description' => 'Send it back in PATCH lines to keep the line (and what was made from it); a line sent without an id is new.'],
          'line_no' => ['type' => 'integer'], 'description' => ['type' => 'string'], 'quantity' => ['type' => 'number'],
          'unit_price' => ['type' => 'number'], 'line_total' => ['type' => 'number'],
          'tax_rate_id' => ['type' => 'integer', 'nullable' => true], 'tax_percent' => ['type' => 'number', 'nullable' => true],
          'line_net' => ['type' => 'number', 'nullable' => true], 'line_tax' => ['type' => 'number', 'nullable' => true],
          'received_qty' => ['type' => 'number', 'nullable' => true], 'assets_made' => ['type' => 'integer'], 'stock_booked' => ['type' => 'number']]]],
        'links' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
          'id' => ['type' => 'integer'], 'type' => ['type' => 'string'], 'entity_id' => ['type' => 'integer'], 'label' => ['type' => 'string', 'nullable' => true]]]],
        'documents' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
          'id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'size' => ['type' => 'integer'], 'mime' => ['type' => 'string', 'nullable' => true],
          'version' => ['type' => 'integer'], 'versions' => ['type' => 'integer'], 'uploaded_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
          'uploaded_by' => ['type' => 'string', 'nullable' => true], 'sha256' => ['type' => 'string', 'nullable' => true],
          'original' => ['type' => 'boolean', 'description' => 'The original PO document: locked, never replaced.']]]],
        // #603 part 1 - single PO only, read-only
        'main_contact' => ['type' => 'object', 'nullable' => true, 'description' => 'The supplier\'s contact for this PO (Send offers them first). Set on screen.', 'properties' => [
          'id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'email' => ['type' => 'string', 'nullable' => true]]],
        'other_organisations' => ['type' => 'array', 'description' => 'Other organisations involved - a reseller, the manufacturer, an installer. They carry no money: only the supplier is paid on a PO.', 'items' => ['type' => 'object', 'properties' => [
          'id' => ['type' => 'integer'], 'role' => ['type' => 'string', 'nullable' => true], 'supplier_id' => ['type' => 'integer', 'nullable' => true, 'description' => 'A supplier from the directory; null for a one-off.'],
          'name' => ['type' => 'string', 'nullable' => true], 'one_off' => ['type' => 'boolean'],
          'contact' => ['type' => 'object', 'nullable' => true, 'properties' => ['name' => ['type' => 'string'], 'email' => ['type' => 'string', 'nullable' => true], 'phone' => ['type' => 'string', 'nullable' => true]]]]]],
      ],
    ],
    'PurchaseOrderStatus' => [
      'type' => 'object',
      'properties' => [
        'id' => ['type' => 'integer'], 'name' => ['type' => 'string'],
        'stage' => ['type' => 'string', 'enum' => ['new', 'documents', 'approval', 'returned', 'rejected', 'approved', 'ordered', 'part_delivered', 'delivered', 'closed', 'archived']],
        'colour' => ['type' => 'string', 'nullable' => true], 'is_default' => ['type' => 'boolean'], 'is_active' => ['type' => 'boolean'],
        'company_id' => ['type' => 'integer', 'nullable' => true, 'description' => 'Discussion #603: null = shared by every company; set = that company\'s own status.'],
        'hidden_for_company_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'The companies that hide this shared status - a PO of theirs cannot be moved into it.'],
      ],
    ],
    // 7.0.0 stage 3 (#533)
    'PurchaseOrderBudget' => [
      'type' => 'object',
      'description' => 'A budget: a named pool of money for a budget year, optionally tied to a cost centre. purchase_orders comes on GET .../budgets/{id} only.',
      'properties' => [
        'id' => ['type' => 'integer'], 'code' => ['type' => 'string', 'nullable' => true], 'name' => ['type' => 'string'],
        'budget_year' => ['type' => 'integer'], 'starts_on' => ['type' => 'string', 'format' => 'date'], 'ends_on' => ['type' => 'string', 'format' => 'date'],
        'currency' => ['type' => 'string'], 'amount' => ['type' => 'number'],
        'committed' => ['type' => 'number', 'description' => 'Issued POs approved (or ordered - a setting) and not yet delivered.'],
        'spent' => ['type' => 'number', 'description' => 'Delivered POs, at their actual cost when entered.'],
        'remaining' => ['type' => 'number', 'description' => 'amount - committed - spent; may be below zero.'],
        'over' => ['type' => 'boolean'],
        'cost_centre' => ['type' => 'object', 'nullable' => true, 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string', 'nullable' => true]]],
        'owner' => ['type' => 'string', 'nullable' => true], 'is_open' => ['type' => 'boolean'], 'company_id' => ['type' => 'integer', 'nullable' => true],
        'po_count' => ['type' => 'integer'],
        'purchase_orders' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
          'id' => ['type' => 'integer'], 'number' => ['type' => 'string'], 'title' => ['type' => 'string'], 'status' => ['type' => 'string', 'nullable' => true],
          'amount' => ['type' => 'number'], 'actual_cost' => ['type' => 'number', 'nullable' => true],
          'counts_as' => ['type' => 'string', 'enum' => ['committed', 'spent', 'pending', 'not_counted']]]]],
      ],
    ],
    'PurchaseOrderHistoryEntry' => [
      'type' => 'object',
      'properties' => [
        'field' => ['type' => 'string'], 'old' => ['type' => 'string', 'nullable' => true], 'new' => ['type' => 'string', 'nullable' => true],
        'by' => ['type' => 'string', 'nullable' => true], 'source' => ['type' => 'string', 'nullable' => true],
        'at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
      ],
    ],
    // 7.0.0 stage 2: a purchase order's approval.
    'PurchaseOrderApproval' => [
      'type' => 'object',
      'description' => 'Where a purchase order\'s approval stands. status is null when it has never been sent. Sign-offs keep the name the person typed, the time and the IP address.',
      'properties' => [
        'id' => ['type' => 'integer'],
        'status' => ['type' => 'string', 'nullable' => true, 'enum' => ['pending', 'returned', 'approved', 'rejected', 'withdrawn', 'reopened']],
        'chain' => ['type' => 'string', 'nullable' => true], 'round' => ['type' => 'integer'],
        'step' => ['type' => 'object', 'nullable' => true, 'properties' => ['no' => ['type' => 'integer'], 'name' => ['type' => 'string']]],
        'steps' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
            'no' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'who' => ['type' => 'string', 'enum' => ['person', 'team', 'manager', 'cc_owner']],
            'state' => ['type' => 'string'], 'skip_detail' => ['type' => 'string', 'nullable' => true]]]],
        'waiting_on' => ['type' => 'array', 'items' => ['type' => 'string']],
        'votes' => ['type' => 'object', 'nullable' => true, 'properties' => ['approvals' => ['type' => 'integer'], 'needed' => ['type' => 'integer']]],
        'stuck' => ['type' => 'boolean'], 'stuck_reason' => ['type' => 'string', 'nullable' => true],
        'started_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
        'finished_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
        'signoffs' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
            'step_no' => ['type' => 'integer'], 'step' => ['type' => 'string', 'nullable' => true], 'round' => ['type' => 'integer'],
            'decision' => ['type' => 'string', 'enum' => ['approved', 'returned', 'rejected']], 'by' => ['type' => 'string', 'nullable' => true],
            'portal' => ['type' => 'boolean'], 'typed_name' => ['type' => 'string'], 'comment' => ['type' => 'string', 'nullable' => true],
            'ip_address' => ['type' => 'string', 'nullable' => true], 'override' => ['type' => 'boolean'],
            'at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true]]]],
        'record' => ['type' => 'object', 'nullable' => true, 'description' => 'The signed record the server wrote when the approval ended, kept in the PO\'s documents.',
            'properties' => ['file_id' => ['type' => 'integer'], 'sha256' => ['type' => 'string'], 'pdf_file_id' => ['type' => 'integer', 'nullable' => true]]],
        'changed_since_approval' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
            'field' => ['type' => 'string'], 'approved' => ['type' => 'string'], 'now' => ['type' => 'string']]]],
        'chains' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string']]]],
      ],
    ],
    'PurchaseOrderSpend' => [
      'type' => 'object',
      'properties' => [
        'group' => ['type' => 'string'], 'currency' => ['type' => 'string', 'nullable' => true],
        'count' => ['type' => 'integer'], 'total' => ['type' => 'number'],
      ],
    ],
    // GH #328: what hangs off a ticket - on GET /tickets/{id}, GET /tickets?include=related and the Full record webhook.
    // GH #390: POST /changes/{id}/move-to-company.
    'ChangeMoved' => [
      'allOf' => [
        ['$ref' => '#/components/schemas/Change'],
        ['type' => 'object', 'properties' => [
          'moved' => ['type' => 'integer', 'description' => '1 when the change moved; 0 when it was already in that company.'],
          'tasks_moved' => ['type' => 'integer', 'description' => 'Linked tasks (with their subtasks) that moved with it.'],
          'moved_task_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
        ]],
      ],
    ],
    // GH #384: POST /domains/{id}/move-to-company.
    'DomainMoved' => [
      'allOf' => [
        ['$ref' => '#/components/schemas/Domain'],
        ['type' => 'object', 'properties' => [
          'moved' => ['type' => 'integer', 'description' => 'Records moved: the domain, its internal view and subdomains. 0 when it was already in that company.'],
          'moved_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
          'cleared' => ['type' => 'array', 'description' => 'Fields emptied because the new company does not have them.', 'items' => ['type' => 'object', 'properties' => [
            'id' => ['type' => 'integer'], 'domain' => ['type' => 'string'],
            'fields' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['registrar_account_id', 'cost_centre_id', 'customer_user_id']]],
          ]]],
        ]],
      ],
    ],
    // GH #653: when the impact on a service started, when it was restored and when the technical
    // work was done - per interruption - apart from the ticket's age and effort.
    'TicketServiceInterruption' => [
      'type' => 'object',
      'description' => 'Service interruptions recorded on the ticket. impact_minutes adds the interruptions up with overlapping minutes counted once (null when none is complete); incomplete is true while one is still open or a time is not known.',
      'properties' => [
        'impact_minutes' => ['type' => 'integer', 'nullable' => true],
        'interruptions'  => ['type' => 'integer'],
        'incomplete'     => ['type' => 'boolean'],
        'intervals'      => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
          'sequence'       => ['type' => 'integer'],
          'impact_started' => ['$ref' => '#/components/schemas/TicketServiceMilestone'],
          'restored'       => ['$ref' => '#/components/schemas/TicketServiceMilestone'],
          'technical_done' => ['$ref' => '#/components/schemas/TicketServiceMilestone'],
        ]]],
      ],
    ],
    'TicketServiceMilestone' => [
      'type' => 'object',
      'nullable' => true,
      'description' => 'One milestone; null when not recorded yet.',
      'properties' => [
        'at'          => ['type' => 'string', 'format' => 'date-time'],
        'time_zone'   => ['type' => 'string', 'nullable' => true, 'description' => 'The zone it was entered in'],
        'note'        => ['type' => 'string', 'nullable' => true],
        'recorded_by' => ['type' => 'string', 'nullable' => true],
        'recorded_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
      ],
    ],
    'TicketRelated' => [
      'type' => 'object',
      'description' => 'Counts of what is on the ticket (only those whose sub-endpoint the key may read) and links to what it is linked with (only records the key may read).',
      'properties' => [
        'counts' => ['type' => 'object', 'properties' => [
          'notes' => ['type' => 'integer'], 'messages' => ['type' => 'integer'], 'attachments' => ['type' => 'integer'], 'forms' => ['type' => 'integer'],
          'checklists' => ['type' => 'integer'], 'watchers' => ['type' => 'integer'], 'participants' => ['type' => 'integer'], 'time_entries' => ['type' => 'integer'],
        ]],
        'links' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['type'], 'properties' => [
          'type' => ['type' => 'string', 'enum' => ['task', 'problem', 'change', 'project', 'asset', 'cmdb_object', 'ticket', 'external_issue']],
          'id' => ['type' => 'integer', 'description' => 'Not on external_issue'],
          'reference' => ['type' => 'string', 'nullable' => true, 'description' => 'A ticket or problem number, or an external issue key'],
          'name' => ['type' => 'string', 'nullable' => true, 'description' => 'Not on ticket links - a linked ticket may be confidential'],
          'relation' => ['type' => 'string', 'enum' => ['parent_of', 'child_of', 'duplicate_of', 'duplicated_by', 'related', 'merged_into_this'], 'description' => 'ticket links only, from this ticket\'s point of view'],
          'provider' => ['type' => 'string', 'description' => 'external_issue only, e.g. jira'],
          'url' => ['type' => 'string', 'nullable' => true, 'description' => 'external_issue only'],
          'status' => ['type' => 'string', 'nullable' => true, 'description' => 'external_issue only - its status in the tracker'],
        ]]],
      ],
    ],
    // GH #328 (the task half): what hangs off a task - on GET /tasks/{id}, GET /tasks?include=related and the Full record webhook.
    'TaskRelated' => [
      'type' => 'object',
      'description' => 'Counts of what is on the task (only those whose sub-endpoint the key may read) and links to what it is linked with (only records the key may read). The same shape as TicketRelated.',
      'properties' => [
        'counts' => ['type' => 'object', 'properties' => ['comments' => ['type' => 'integer'], 'forms' => ['type' => 'integer'], 'checklists' => ['type' => 'integer']]],
        'links' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['type', 'id'], 'properties' => [
          'type' => ['type' => 'string', 'enum' => ['ticket', 'change', 'contract', 'project', 'task']],
          'id' => ['type' => 'integer'],
          'reference' => ['type' => 'string', 'nullable' => true, 'description' => 'A ticket number'],
          'name' => ['type' => 'string', 'nullable' => true, 'description' => 'Not on ticket links - a linked ticket may be confidential'],
          'relation' => ['type' => 'string', 'enum' => ['child_of', 'parent_of', 'waits_on', 'blocks'], 'description' => 'task links only, from this task\'s point of view: its parent (child_of), its subtasks (parent_of), what it waits for (waits_on) and what waits for it (blocks)'],
        ]]],
      ],
    ],
    // GH #328: GET /tickets/{id}/attachments
    'TicketAttachment' => [
      'type' => 'object',
      'properties' => [
        'source' => ['type' => 'string', 'enum' => ['message', 'note']], 'source_id' => ['type' => 'integer'], 'id' => ['type' => 'integer'],
        'kind' => ['type' => 'string', 'enum' => ['file', 'link', 'files']], 'name' => ['type' => 'string', 'nullable' => true],
        'content_type' => ['type' => 'string', 'nullable' => true], 'size_bytes' => ['type' => 'integer', 'nullable' => true],
        'url' => ['type' => 'string', 'nullable' => true], 'created_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
      ],
    ],
    // GET /change-risk-policy (#246)
    'ChangeRiskPolicy' => [
      'type' => 'object',
      'properties' => [
        'version_id' => ['type' => 'integer', 'nullable' => true], 'version' => ['type' => 'integer', 'nullable' => true],
        'builtin' => ['type' => 'boolean'], 'name' => ['type' => 'string'],
        'likelihood' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['value' => ['type' => 'integer'], 'label' => ['type' => 'string'], 'criteria' => ['type' => 'string', 'nullable' => true]]]],
        'impact' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['value' => ['type' => 'integer'], 'label' => ['type' => 'string'], 'criteria' => ['type' => 'string', 'nullable' => true]]]],
        'results' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['label' => ['type' => 'string'], 'colour' => ['type' => 'string']]]],
        'matrix' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'integer']]],
      ],
    ],
    // GH #287: a project's document - metadata only; the bytes come from content_url (documents.download).
    'ProjectDocument' => [
      'type'=>'object',
      'properties'=>[
        'id'=>['type'=>'integer'], 'kind'=>['type'=>'string','enum'=>['file','link']],
        'title'=>['type'=>'string'], 'description'=>['type'=>'string','nullable'=>true],
        'original_name'=>['type'=>'string','nullable'=>true], 'mime_type'=>['type'=>'string','nullable'=>true],
        'size_bytes'=>['type'=>'integer','nullable'=>true], 'sha256'=>['type'=>'string','nullable'=>true],
        'external_url'=>['type'=>'string','nullable'=>true], 'client_reference'=>['type'=>'string','nullable'=>true],
        'uploaded_by'=>['type'=>'object','nullable'=>true,'properties'=>['id'=>['type'=>'integer'],'name'=>['type'=>'string','nullable'=>true]]],
        'uploaded_at'=>['type'=>'string','format'=>'date-time','nullable'=>true], 'content_url'=>['type'=>'string'],
      ],
    ],
    // GH #606: a contract's document - the same fields as a project's (one serializer, apiSerializeDocumentAt).
    'ContractDocument' => [
      'type'=>'object',
      'properties'=>[
        'id'=>['type'=>'integer'], 'kind'=>['type'=>'string','enum'=>['file','link']],
        'title'=>['type'=>'string'], 'description'=>['type'=>'string','nullable'=>true],
        'original_name'=>['type'=>'string','nullable'=>true], 'mime_type'=>['type'=>'string','nullable'=>true],
        'size_bytes'=>['type'=>'integer','nullable'=>true], 'sha256'=>['type'=>'string','nullable'=>true],
        'external_url'=>['type'=>'string','nullable'=>true], 'client_reference'=>['type'=>'string','nullable'=>true],
        'uploaded_by'=>['type'=>'object','nullable'=>true,'properties'=>['id'=>['type'=>'integer'],'name'=>['type'=>'string','nullable'=>true]]],
        'uploaded_at'=>['type'=>'string','format'=>'date-time','nullable'=>true], 'content_url'=>['type'=>'string'],
      ],
    ],
    'ChangeEvidenceAttachment' => [
      'type'=>'object',
      'properties'=>[
        'id'=>['type'=>'integer'], 'change_id'=>['type'=>'integer'],
        'file_name'=>['type'=>'string'], 'file_size'=>['type'=>'integer','nullable'=>true],
        'file_type'=>['type'=>'string','nullable'=>true], 'sha256'=>['type'=>'string','nullable'=>true],
        'uploaded_by_id'=>['type'=>'integer','nullable'=>true], 'uploaded_at'=>['type'=>'string','format'=>'date-time'],
        'client_reference'=>['type'=>'string','nullable'=>true], 'content_url'=>['type'=>'string'],
      ],
    ],
    'InventorySoftwareItem'=>[
      'type'=>'object',
      'properties'=>[
        'display_name'=>['type'=>'string', 'maxLength'=>512],
        'publisher'=>['type'=>'string', 'maxLength'=>512, 'nullable'=>true],
        'display_version'=>['type'=>'string', 'maxLength'=>100, 'nullable'=>true],
        'install_date'=>['type'=>'string', 'maxLength'=>50, 'nullable'=>true],
        'uninstall_string'=>['type'=>'string', 'maxLength'=>8192, 'nullable'=>true],
        'install_location'=>['type'=>'string', 'maxLength'=>8192, 'nullable'=>true],
        'estimated_size'=>['type'=>'string', 'maxLength'=>100, 'nullable'=>true],
        'system_component'=>['type'=>'boolean', 'default'=>false]
      ],
      'required'=>['display_name'],
      'additionalProperties'=>false
    ],
    'InventoryDiskItem'=>[
      'type'=>'object',
      'properties'=>[
        'external_id'=>['type'=>'string', 'maxLength'=>128],
        'drive'=>['type'=>'string', 'maxLength'=>10, 'nullable'=>true],
        'label'=>['type'=>'string', 'maxLength'=>100, 'nullable'=>true],
        'file_system'=>['type'=>'string', 'maxLength'=>20, 'nullable'=>true],
        'size_bytes'=>['type'=>'integer', 'format'=>'int64', 'minimum'=>0, 'nullable'=>true],
        'free_bytes'=>['type'=>'integer', 'format'=>'int64', 'minimum'=>0, 'nullable'=>true],
        'used_percent'=>['type'=>'number', 'minimum'=>0, 'maximum'=>100, 'nullable'=>true]
      ],
      'required'=>['external_id'],
      'additionalProperties'=>false
    ],
    'InventoryAdapterItem'=>[
      'type'=>'object',
      'properties'=>[
        'external_id'=>['type'=>'string', 'maxLength'=>128],
        'name'=>['type'=>'string', 'maxLength'=>255, 'nullable'=>true],
        'mac_address'=>['type'=>'string', 'maxLength'=>17, 'nullable'=>true],
        'ip_address'=>['type'=>'string', 'maxLength'=>45, 'nullable'=>true],
        'subnet_mask'=>['type'=>'string', 'maxLength'=>45, 'nullable'=>true],
        'gateway'=>['type'=>'string', 'maxLength'=>45, 'nullable'=>true],
        'dhcp_enabled'=>['type'=>'boolean', 'nullable'=>true]
      ],
      'required'=>['external_id'],
      'additionalProperties'=>false
    ],
    'InventoryConnectionItem'=>[
      'type'=>'object',
      'description'=>'Exactly one of connected_asset_id or serial.',
      'properties'=>[
        'connected_asset_id'=>['type'=>'integer', 'description'=>'The other asset\'s FreeITSM id, if your tool has already matched it. Must be in this asset\'s company.'],
        'serial'=>['type'=>'string', 'maxLength'=>100, 'description'=>'The other device\'s serial (a monitor\'s EDID serial), matched like any inventory source - never guessed between two assets.'],
        'name'=>['type'=>'string', 'maxLength'=>255],
        'model'=>['type'=>'string', 'maxLength'=>255],
        'connected'=>['type'=>'boolean', 'default'=>true, 'description'=>'false = your tool saw it is no longer connected; ends your row for it.'],
      ],
      'additionalProperties'=>false
    ],
    'AssetConnectionRow'=>[
      'type'=>'object',
      'properties'=>[
        'id'=>['type'=>'integer'],
        'source'=>['type'=>'string', 'description'=>'manual (confirmed by a person) or rest:<your source>'],
        'manual'=>['type'=>'boolean'],
        'reported_here'=>['type'=>'boolean', 'description'=>'true if recorded from this asset\'s side'],
        'connected_at'=>['type'=>'string', 'format'=>'date-time'],
        'first_observed_at'=>['type'=>'string', 'format'=>'date-time', 'nullable'=>true],
        'last_observed_at'=>['type'=>'string', 'format'=>'date-time', 'nullable'=>true, 'description'=>'When the source last saw it connected - not a current assignment'],
        'disconnected_at'=>['type'=>'string', 'format'=>'date-time', 'nullable'=>true],
        'confirmed_by'=>['type'=>'string', 'nullable'=>true],
        'disconnected_by'=>['type'=>'string', 'nullable'=>true],
        'other'=>['$ref'=>'#/components/schemas/AssetConnectionOther'],
      ],
    ],
    'AssetConnectionOther'=>[
      'type'=>'object',
      'properties'=>[
        'id'=>['type'=>'integer'], 'hostname'=>['type'=>'string', 'nullable'=>true], 'asset_type_id'=>['type'=>'integer', 'nullable'=>true],
        'service_tag'=>['type'=>'string', 'nullable'=>true], 'manufacturer'=>['type'=>'string', 'nullable'=>true], 'model'=>['type'=>'string', 'nullable'=>true],
      ],
    ],
    'AssetConnections'=>[
      'type'=>'object',
      'properties'=>[
        'current'=>['type'=>'array', 'description'=>'Connected now, one entry per other asset, each source\'s row beside the others', 'items'=>['type'=>'object', 'properties'=>[
          'other'=>['$ref'=>'#/components/schemas/AssetConnectionOther'],
          'rows'=>['type'=>'array', 'items'=>['$ref'=>'#/components/schemas/AssetConnectionRow']],
        ]]],
        'history'=>['type'=>'array', 'description'=>'Connections that have ended, newest first', 'items'=>['$ref'=>'#/components/schemas/AssetConnectionRow']],
      ],
    ],
    'AssetInventorySnapshot'=>[
      'type'=>'object',
      'properties'=>[
        'schema_version'=>['type'=>'integer', 'enum'=>[1]],
        'source'=>['type'=>'string', 'maxLength'=>48, 'pattern'=>'^[a-z0-9][a-z0-9._-]*$', 'description'=>'Your tool\'s name. Owned by the first analyst to write it in the company; built-in names (agent, intune, proxmox, vcloud, vcenter, manual, api, system, freeitsm) are refused.'],
        'source_device_ref'=>['type'=>'string', 'maxLength'=>128, 'description'=>'Your tool\'s own id for the device; linked to one asset per company.'],
        'observed_at'=>['type'=>'string', 'format'=>'date-time', 'description'=>'Original observation: RFC3339 seconds and explicit timezone, at most five minutes in future.'],
        'sections'=>[
          'type'=>'object',
          'properties'=>[
            'software'=>[
              'type'=>'object',
              'properties'=>['complete'=>['type'=>'boolean'], 'items'=>['type'=>'array', 'maxItems'=>10000, 'items'=>['$ref'=>'#/components/schemas/InventorySoftwareItem']]],
              'required'=>['complete', 'items'],
              'additionalProperties'=>false
            ],
            'disks'=>[
              'type'=>'object',
              'properties'=>['complete'=>['type'=>'boolean'], 'items'=>['type'=>'array', 'maxItems'=>10000, 'items'=>['$ref'=>'#/components/schemas/InventoryDiskItem']]],
              'required'=>['complete', 'items'],
              'additionalProperties'=>false
            ],
            'network_adapters'=>[
              'type'=>'object',
              'properties'=>['complete'=>['type'=>'boolean'], 'items'=>['type'=>'array', 'maxItems'=>10000, 'items'=>['$ref'=>'#/components/schemas/InventoryAdapterItem']]],
              'required'=>['complete', 'items'],
              'additionalProperties'=>false
            ],
            // GH #200 part C: what is physically connected to this device.
            'connections'=>[
              'type'=>'object',
              'description'=>'Assets physically connected to this one (a monitor, a dock). Complete = these and no others: a connection of yours not listed ends. Partial never ends one. A serial no asset has (or several do) is kept for review, never created.',
              'properties'=>['complete'=>['type'=>'boolean'], 'items'=>['type'=>'array', 'maxItems'=>10000, 'items'=>['$ref'=>'#/components/schemas/InventoryConnectionItem']]],
              'required'=>['complete', 'items'],
              'additionalProperties'=>false
            ]
          ],

          'additionalProperties'=>false,
          'minProperties'=>1
        ]
      ],
      'required'=>['schema_version', 'source', 'source_device_ref', 'observed_at', 'sections'],
      'additionalProperties'=>false
    ],
    'AssetInventoryResult'=>[
      'type'=>'object',
      'properties'=>[
        'asset_id'=>['type'=>'integer'],
        'source'=>['type'=>'string'],
        'source_device_ref'=>['type'=>'string'],
        'observed_at'=>['type'=>'string', 'format'=>'date-time'],
        'sections'=>[
          'type'=>'object',
          'description'=>'One entry per section sent, keyed software / disks / network_adapters.',
          'additionalProperties'=>[
            'type'=>'object',
            'properties'=>[
              'result'=>['type'=>'string', 'enum'=>['applied', 'replayed', 'stale', 'failed']],
              'added'=>['type'=>'integer'], 'updated'=>['type'=>'integer'], 'removed'=>['type'=>'integer'],
              'newer_observed_at'=>['type'=>'string', 'format'=>'date-time', 'description'=>'stale: the observation already applied'],
              'error'=>['type'=>'object', 'properties'=>['code'=>['type'=>'string'], 'message'=>['type'=>'string']]],
            ],
            'required'=>['result'],
          ],
        ],
      ],

      'additionalProperties'=>false
    ],
    'AssetInventoryProvenance'=>[
      'type'=>'object',
      'properties'=>[
        'source'=>['type'=>'string'],
        'source_device_ref'=>['type'=>'string', 'nullable'=>true, 'description'=>'Null for the inventory agent (source agent)'],
        'owner_analyst_id'=>['type'=>'integer', 'nullable'=>true],
        'sections'=>[
          'type'=>'object',
          'additionalProperties'=>[
            'type'=>'object',
            // GH #200 Part B: the last good data, and beside it what the last attempt came to.
            'properties'=>[
              'observed_at'=>['type'=>'string', 'format'=>'date-time', 'nullable'=>true, 'description'=>'When the last good data was observed; null if the section has only ever failed'],
              'imported_at'=>['type'=>'string', 'format'=>'date-time', 'nullable'=>true],
              'imported_by_id'=>['type'=>'integer', 'nullable'=>true, 'description'=>'Null for the inventory agent'],
              'last_outcome'=>['type'=>'string', 'enum'=>['succeeded', 'empty', 'skipped', 'failed']],
              'last_error'=>['type'=>'string', 'nullable'=>true],
              'last_attempt_at'=>['type'=>'string', 'format'=>'date-time', 'nullable'=>true],
            ],
            'required'=>['observed_at', 'imported_at', 'imported_by_id', 'last_outcome', 'last_error', 'last_attempt_at'],
            'additionalProperties'=>false
          ]
        ]
      ],

      'additionalProperties'=>false
    ],

    'Analyst' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'email' => 
        array (
          'type' => 'string',
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'AnalystAccess' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'is_admin' => 
        array (
          'type' => 'boolean',
        ),
        'all_modules' => 
        array (
          'type' => 'boolean',
        ),
        'modules' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'all_companies' => 
        array (
          'type' => 'boolean',
        ),
        'companies' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'integer',
          ),
        ),
        'capabilities' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'effective' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'modules' => 
            array (
              'type' => 'array',
              'items' => 
              array (
                'type' => 'string',
              ),
              'nullable' => true,
              'description' => 'null = every module',
            ),
            'companies' => 
            array (
              'type' => 'array',
              'items' => 
              array (
                'type' => 'integer',
              ),
            ),
            'capabilities' => 
            array (
              'type' => 'array',
              'items' => 
              array (
                'type' => 'string',
              ),
            ),
          ),
        ),
      ),
    ),
    'AnalystDetail' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'username' => 
        array (
          'type' => 'string',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'email' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
        'is_admin' => 
        array (
          'type' => 'boolean',
        ),
        'auth_provider_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'last_login_at' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'Asset' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'company' => 
        array (
          'type' => 'object',
          'description' => 'The company that owns this asset. null = not assigned to one.',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'hostname' => 
        array (
          'type' => 'string',
        ),
        'asset_tag' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'The number on the asset\'s label, unique within its company. Filter with ?asset_tag=; change with PATCH (5.7.0).',
        ),
        'type' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
          ),
        ),
        'status' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
          ),
        ),
        'location' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
            'path' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'hardware' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'manufacturer' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'model' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'service_tag' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'memory' => 
            array (
              'type' => 'integer',
              'nullable' => true,
            ),
            'cpu_name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'speed' => 
            array (
              'type' => 'integer',
              'nullable' => true,
            ),
            'gpu_name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'bios_version' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'tpm_version' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'bitlocker_status' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'os' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'operating_system' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'feature_release' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'build_number' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'network' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'domain' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'logged_in_user' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'lifecycle' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'purchase_date' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'purchase_cost' => 
            array (
              'type' => 'number',
              'nullable' => true,
            ),
            'purchase_cost_basis' => 
            array (
              'type' => 'string',
              'nullable' => true,
              'enum' => 
              array (
                0 => 'net',
                1 => 'gross',
                2 => NULL,
              ),
              'description' => 'GH #403: net = excluding tax, gross = including tax, null = not specified. A label on purchase_cost; setting it never changes the amount.',
            ),
            'supplier' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'name' => 
                array (
                  'type' => 'string',
                ),
              ),
            ),
            // 3.5.0: the lease dates (lease_start new; lease_expiry was not exposed before).
            'lease_start' =>
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'lease_expiry' =>
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            // GH #160: the cost centre it is charged to.
            'cost_centre' =>
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' =>
              array (
                'id' => array ('type' => 'integer'),
                'code' => array ('type' => 'string'),
                'name' => array ('type' => 'string'),
              ),
            ),
            'order_number' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'warranty_expiry' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'assigned_users_count' => 
        array (
          'type' => 'integer',
        ),
        'first_seen' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'last_seen' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'last_boot_at' =>
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'retired_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
          'description' => 'When the asset moved into a status ticked Retired - it has left the estate. Null when it has not.',
        ),
        'retired_reason' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        // Custom asset fields. Keyed by the field's stable key; the value's type
        // follows the field's own type (string / number / boolean / date, or an
        // integer id for a link field). A field the asset does not carry is
        // ABSENT rather than null, so "not recorded" stays distinguishable from
        // "recorded as no". An asset with none returns {}.
        'fields' =>
        array (
          'type' => 'object',
          'description' => 'Custom field values, keyed by field key. Absent keys mean the field is not recorded on this asset.',
          'additionalProperties' => true,
        ),
        'assigned_users' =>
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'object',
            'nullable' => true,
            'properties' => 
            array (
              'user_id' => 
              array (
                'type' => 'integer',
              ),
              'name' => 
              array (
                'type' => 'string',
                'nullable' => true,
              ),
              'email' => 
              array (
                'type' => 'string',
                'nullable' => true,
              ),
              'assigned_at' => 
              array (
                'type' => 'string',
                'nullable' => true,
              ),
              'expected_return_date' => 
              array (
                'type' => 'string',
                'nullable' => true,
              ),
              'notes' => 
              array (
                'type' => 'string',
                'nullable' => true,
              ),
            ),
          ),
        ),
      ),
    ),
    'AssetAssignedUser' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'user_id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'email' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'assigned_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'expected_return_date' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'notes' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'AssetAssignment' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'user_id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'email' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'assigned_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'expected_return_date' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'notes' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'assigned_by' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'AssetAssignmentCreated' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'asset_id' => 
        array (
          'type' => 'integer',
        ),
        'user_id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'expected_return_date' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'notes' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'AssetAssignmentDeleted' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'asset_id' => 
        array (
          'type' => 'integer',
        ),
        'user_id' => 
        array (
          'type' => 'integer',
        ),
        'unassigned' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'AssetCustodyEntry' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'action' => 
        array (
          'type' => 'string',
        ),
        'user_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'user_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'expected_return_date' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'notes' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'by' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'AssetDetail' => 
    array (
      'allOf' => 
      array (
        0 => 
        array (
          '$ref' => '#/components/schemas/Asset',
        ),
        1 => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'assigned_users' => 
            array (
              'type' => 'array',
              'items' => 
              array (
                '$ref' => '#/components/schemas/AssetAssignedUser',
              ),
            ),
            'linked_ci' =>
            array (
              'type' => 'object',
              'nullable' => true,
              'description' => 'GH #201: the configuration item this asset is linked to; {restricted: true} without cmdb_objects.read; null when not linked.',
              'properties' =>
              array (
                'id' => array ('type' => 'integer'),
                'name' => array ('type' => 'string', 'nullable' => true),
                'class' => array ('type' => 'string', 'nullable' => true),
                'restricted' => array ('type' => 'boolean'),
              ),
            ),
            'id' => 
            array (
              'type' => 'integer',
            ),
            'hostname' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'type' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'name' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'status' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'name' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'location' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'name' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'path' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'hardware' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'manufacturer' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'model' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'service_tag' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'memory' => 
                array (
                  'type' => 'integer',
                ),
                'cpu_name' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'speed' => 
                array (
                  'type' => 'integer',
                ),
                'gpu_name' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'bios_version' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'tpm_version' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'bitlocker_status' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'os' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'operating_system' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'feature_release' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'build_number' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'network' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'domain' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'logged_in_user' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'lifecycle' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'purchase_date' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'purchase_cost' => 
                array (
                  'type' => 'number',
                  'nullable' => true,
                ),
                'purchase_cost_basis' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                  'enum' => 
                  array (
                    0 => 'net',
                    1 => 'gross',
                    2 => NULL,
                  ),
                  'description' => 'GH #403: net = excluding tax, gross = including tax, null = not specified. A label on purchase_cost; setting it never changes the amount.',
                ),
                'supplier' => 
                array (
                  'type' => 'object',
                  'nullable' => true,
                  'properties' => 
                  array (
                    'id' => 
                    array (
                      'type' => 'integer',
                    ),
                    'name' => 
                    array (
                      'type' => 'string',
                      'nullable' => true,
                    ),
                  ),
                ),
                // 3.5.0: the lease dates (lease_start new; lease_expiry was not exposed before).
                'lease_start' =>
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'lease_expiry' =>
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                // GH #160: the cost centre it is charged to.
                'cost_centre' =>
                array (
                  'type' => 'object',
                  'nullable' => true,
                  'properties' =>
                  array (
                    'id' => array ('type' => 'integer'),
                    'code' => array ('type' => 'string'),
                    'name' => array ('type' => 'string'),
                  ),
                ),
                'order_number' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'warranty_expiry' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'assigned_users_count' => 
            array (
              'type' => 'integer',
            ),
            'first_seen' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'last_seen' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'last_boot_at' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
      ),
    ),
    'AssetDevice' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'device_class' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'device_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'status' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'manufacturer' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'driver_version' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'driver_date' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'AssetDisk' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'source'=>['type'=>'string'],
        'observed_at'=>['type'=>'string', 'format'=>'date-time', 'nullable'=>true],
        'imported_at'=>['type'=>'string', 'format'=>'date-time', 'nullable'=>true],
        'external_id'=>['type'=>'string', 'maxLength'=>128, 'nullable'=>true],

        'id' => 
        array (
          'type' => 'integer',
        ),
        'drive' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'label' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'file_system' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'size_bytes' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'free_bytes' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'used_percent' =>
        array (
          'type' => 'number',
          'nullable' => true,
        ),
      ),
    ),
    'AssetPhysicalDisk' =>
    array (
      'type' => 'object',
      'properties' =>
      array (
        'id' =>
        array (
          'type' => 'integer',
        ),
        'model' =>
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'serial' =>
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'size_bytes' =>
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'media_type' =>
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'interface_type' =>
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'AssetHistoryEntry' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'field' => 
        array (
          'type' => 'string',
        ),
        'old_value' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'new_value' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'analyst' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'AssetLocation' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'parent_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'path' => 
        array (
          'type' => 'string',
          'description' => 'Full breadcrumb path, e.g. "UK › London › Office 1".',
        ),
      ),
    ),
    // Organisational data (api/v1/resources/org_data.php): departments, teams, locations.
    'Department' => [
      'type' => 'object',
      'description' => 'A ticket department. Departments belong to the whole install, not to one company.',
      'properties' => [
        'id' => ['type' => 'integer'],
        'name' => ['type' => 'string'],
        'description' => ['type' => 'string', 'nullable' => true],
        'display_order' => ['type' => 'integer'],
        'is_active' => ['type' => 'boolean'],
        'default_sensitivity' => ['type' => 'string', 'enum' => ['normal', 'confidential'], 'description' => 'confidential = tickets in, or moved into, this department are confidential.'],
        'default_team_id' => ['type' => 'integer', 'nullable' => true, 'description' => 'The team a workflow puts a ticket in with "Assign ticket to its department\'s default team".'],
        'team_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'The teams that work this department.'],
        'tickets_made_confidential' => ['type' => 'integer', 'description' => 'Writes only: how many tickets already in it this save made confidential.'],
      ],
    ],
    'Team' => [
      'type' => 'object',
      'description' => 'A team, as an organisational record. What it grants (modules, companies, sign-in method, members) is not included.',
      'properties' => [
        'id' => ['type' => 'integer'],
        'name' => ['type' => 'string'],
        'description' => ['type' => 'string', 'nullable' => true],
        'display_order' => ['type' => 'integer'],
        'is_active' => ['type' => 'boolean'],
        'department_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'The departments this team works.'],
      ],
    ],
    'AssetLocationDetail' => [
      'type' => 'object',
      'description' => 'One location: a node in a tree of any depth, belonging to one company, or shared by all.',
      'properties' => [
        'id' => ['type' => 'integer'],
        'name' => ['type' => 'string'],
        'parent_id' => ['type' => 'integer', 'nullable' => true],
        'display_order' => ['type' => 'integer'],
        'is_shared' => ['type' => 'boolean', 'description' => 'Every company can pick it.'],
        'company_id' => ['type' => 'integer', 'nullable' => true, 'description' => 'The company it belongs to; null for a shared location.'],
        'path' => ['type' => 'string', 'description' => 'Full breadcrumb path, e.g. "UK › London › Office 1".'],
      ],
    ],
    'AssetNetworkAdapter' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'source'=>['type'=>'string'],
        'observed_at'=>['type'=>'string', 'format'=>'date-time', 'nullable'=>true],
        'imported_at'=>['type'=>'string', 'format'=>'date-time', 'nullable'=>true],
        'external_id'=>['type'=>'string', 'maxLength'=>128, 'nullable'=>true],

        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'mac_address' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'ip_address' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'subnet_mask' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'gateway' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'dhcp_enabled' => 
        array (
          'type' => 'boolean',
          'nullable' => true,
        ),
      ),
    ),
    'AssetSoftware' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'source'=>['type'=>'string'],
        'observed_at'=>['type'=>'string', 'format'=>'date-time', 'nullable'=>true],
        'imported_at'=>['type'=>'string', 'format'=>'date-time', 'nullable'=>true],

        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'publisher' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'version' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'install_date' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'system_component' => 
        array (
          'type' => 'boolean',
        ),
        'last_seen' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'CabMember' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'analyst_id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_required' => 
        array (
          'type' => 'boolean',
        ),
        'vote' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'enum' => 
          array (
            0 => 'Approve',
            1 => 'Reject',
            2 => 'Abstain',
          ),
        ),
        'vote_comment' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'voted_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'CalendarCategory' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'color' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
        'event_count' => 
        array (
          'type' => 'integer',
        ),
      ),
    ),
    'CalendarEvent' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'category' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/CalendarEventCategory',
            ),
          ),
          'nullable' => true,
        ),
        'start_at' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'Naive server-local datetime (no timezone).',
        ),
        'end_at' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'Naive server-local datetime (no timezone).',
        ),
        'all_day' => 
        array (
          'type' => 'boolean',
        ),
        'location' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'contract_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'source' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'null = manual; a generator name (e.g. "asset_warranty") = generated and read-only.',
        ),
        'created_by' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/CalendarEventCreatedBy',
            ),
          ),
          'nullable' => true,
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'Naive server-local datetime (no timezone).',
        ),
        'updated_at' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'Naive server-local datetime (no timezone).',
        ),
      ),
    ),
    'CalendarEventCategory' => 
    array (
      'type' => 'object',
      'description' => 'The event\'s calendar category (null if uncategorised).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'color' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'CalendarEventCreatedBy' => 
    array (
      'type' => 'object',
      'description' => 'The analyst who created the event (null for the generated-event 0 sentinel).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'CalendarEventDeleted' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'deleted' => 
        array (
          'type' => 'boolean',
          'example' => true,
        ),
      ),
    ),
    'Change' => 
    array (
      'type' => 'object',
      'description' => 'A change record (Change Management). Returned by list/create/update; GET by id returns the richer ChangeDetail.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'change_number' =>
        array (
          'type' => 'string',
          'example' => 'CHG-0001',
        ),
        'company' =>
        array (
          'type' => 'object',
          'allOf' =>
          array (
            0 =>
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'title' =>
        array (
          'type' => 'string',
        ),
        'change_type' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'status' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/StatusRef',
            ),
          ),
          'nullable' => true,
        ),
        'priority' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'impact' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'category' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/ChangeCategoryRef',
            ),
          ),
          'nullable' => true,
        ),
        'requester' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'assigned_to' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'approver' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'approval_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'cab' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'required' => 
            array (
              'type' => 'boolean',
            ),
            'approval_type' => 
            array (
              'type' => 'string',
              'nullable' => true,
              'example' => 'all',
            ),
          ),
        ),
        'risk' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            // #246: the range and the words come from the change's risk policy (risk.policy).
            'likelihood' => ['type' => 'integer', 'nullable' => true, 'minimum' => 1, 'maximum' => 10],
            'impact' => ['type' => 'integer', 'nullable' => true, 'minimum' => 1, 'maximum' => 10],
            'score' => ['type' => 'integer', 'nullable' => true],
            'level' => ['type' => 'string', 'nullable' => true,
                        'description' => "The result in its policy's words; the built-in policy's are Low, Medium, High, Very High, Critical."],
            'policy' => ['type' => 'object', 'nullable' => true, 'description' => 'The risk policy the ratings were given under; null when unrated.',
                'properties' => [
                    'version_id' => ['type' => 'integer', 'nullable' => true, 'description' => 'null = the built-in 5 x 5'],
                    'builtin' => ['type' => 'boolean'],
                    'name' => ['type' => 'string'],
                    'levels' => ['type' => 'object', 'properties' => ['likelihood' => ['type' => 'integer'], 'impact' => ['type' => 'integer']]],
                ]],
          ),
        ),
        'schedule' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'work_start_at' => 
            array (
              'type' => 'string',
              'description' => 'Local wall-clock time with no time zone, YYYY-MM-DDTHH:MM:SS - shown exactly as sent; a Z or offset is refused (GH #375).',
              'nullable' => true,
            ),
            'work_end_at' => 
            array (
              'type' => 'string',
              'description' => 'Local wall-clock time with no time zone, YYYY-MM-DDTHH:MM:SS - shown exactly as sent; a Z or offset is refused (GH #375).',
              'nullable' => true,
            ),
            'outage_start_at' => 
            array (
              'type' => 'string',
              'description' => 'Local wall-clock time with no time zone, YYYY-MM-DDTHH:MM:SS - shown exactly as sent; a Z or offset is refused (GH #375).',
              'nullable' => true,
            ),
            'outage_end_at' => 
            array (
              'type' => 'string',
              'description' => 'Local wall-clock time with no time zone, YYYY-MM-DDTHH:MM:SS - shown exactly as sent; a Z or offset is refused (GH #375).',
              'nullable' => true,
            ),
          ),
        ),
        'created_by' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'modified_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'ChangeAttachment' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'file_name' => 
        array (
          'type' => 'string',
        ),
        'file_size' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'file_type' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'uploaded_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'ChangeAuditEntry' => 
    array (
      'type' => 'object',
      'description' => 'A per-field audit row on a change (action_type is status_change, field_change, cab_vote or comment).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'action' => 
        array (
          'type' => 'string',
          'example' => 'field_change',
        ),
        'field' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'old_value' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'new_value' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'analyst' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'ChangeCab' => 
    array (
      'type' => 'object',
      'description' => 'The CAB roster for a change, returned by GET /changes/{id}/cab and POST /changes/{id}/cab (which replaces the roster then returns this same shape).',
      'properties' => 
      array (
        'cab_required' => 
        array (
          'type' => 'boolean',
        ),
        'approval_type' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'example' => 'all',
        ),
        'members' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/CabMember',
          ),
        ),
        'progress' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'required_total' => 
            array (
              'type' => 'integer',
            ),
            'required_approved' => 
            array (
              'type' => 'integer',
            ),
            'required_rejected' => 
            array (
              'type' => 'integer',
            ),
          ),
        ),
      ),
    ),
    'ChangeCabVoteResult' => 
    array (
      'type' => 'object',
      'description' => 'Returned by POST /changes/{id}/cab/vote. new_status is set only when the vote decided the round - the name of the status it moved to (a Draft-stage status on a required Reject, the first Approved-stage status once the threshold is met). counted is false for a vote by one of the change\'s own people in Enforce mode; was_current is false for a vote cast against an earlier version (null = not stated).',
      'properties' => 
      array (
        'change_id' => 
        array (
          'type' => 'integer',
        ),
        'vote' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'Approve',
            1 => 'Reject',
            2 => 'Abstain',
          ),
        ),
        'status_changed' => 
        array (
          'type' => 'boolean',
        ),
        'new_status' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'counted' => 
        array (
          'type' => 'boolean',
        ),
        'was_current' => 
        array (
          'type' => 'boolean',
          'nullable' => true,
        ),
      ),
    ),    'ChangeApproval' => 
    array (
      'type' => 'object',
      'description' => 'The current approval round of a change (#180), and current_version - the fingerprint of its material content that a vote or decision sends back as content_hash. id is null when the change has no current round.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'round_no' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'route' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'enum' => 
          array (
            0 => 'cab',
            1 => 'approver',
            2 => 'manual',
            3 => 'emergency',
            4 => 'override',
            5 => 'pre_authorised',
            6 => 'legacy',
          ),
        ),
        'state' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'enum' => 
          array (
            0 => 'open',
            1 => 'approved',
            2 => 'rejected',
            3 => 'withdrawn',
            4 => 'superseded',
          ),
        ),
        'is_independent' => 
        array (
          'type' => 'boolean',
          'nullable' => true,
        ),
        'current_version' => 
        array (
          'type' => 'string',
        ),
        'content_changed' => 
        array (
          'type' => 'boolean',
        ),
        'changed_fields' => 
        array (
          'type' => 'object',
          'description' => 'Long field => the revision id the round was given, for the fields that changed since.',
          'additionalProperties' => 
          array (
            'type' => 'integer',
          ),
        ),
        'mode' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'record',
            1 => 'enforce',
          ),
        ),
      ),
    ),
    'ChangeApprovalVote' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'analyst_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'analyst_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'vote' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'Approve',
            1 => 'Reject',
            2 => 'Abstain',
          ),
        ),
        'comment' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_required' => 
        array (
          'type' => 'boolean',
        ),
        'is_counted' => 
        array (
          'type' => 'boolean',
        ),
        'content_hash' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'was_current' => 
        array (
          'type' => 'boolean',
          'nullable' => true,
        ),
        'voted_at' => 
        array (
          'type' => 'string',
        ),
      ),
    ),
    'ChangeApprovalRound' => 
    array (
      'type' => 'object',
      'description' => 'One approval round of a change (#180).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'round_no' => 
        array (
          'type' => 'integer',
        ),
        'route' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'cab',
            1 => 'approver',
            2 => 'manual',
            3 => 'emergency',
            4 => 'override',
            5 => 'pre_authorised',
            6 => 'legacy',
          ),
        ),
        'state' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'open',
            1 => 'approved',
            2 => 'rejected',
            3 => 'withdrawn',
            4 => 'superseded',
          ),
        ),
        'is_independent' => 
        array (
          'type' => 'boolean',
          'nullable' => true,
        ),
        'content_hash' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'snapshot' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'material (the field keys), values (short fields by value, long by sha256), revisions (long field => revision id), template_version_id.',
        ),
        'opened_by_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'opened_by_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'opened_at' => 
        array (
          'type' => 'string',
        ),
        'decided_by_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'decided_by_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'decided_at' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'decision_note' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'closed_reason' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'votes' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/ChangeApprovalVote',
          ),
        ),
      ),
    ),
    'ChangeApprovalDecideResult' => 
    array (
      'type' => 'object',
      'description' => 'Returned by POST /changes/{id}/approval/decide.',
      'properties' => 
      array (
        'change_id' => 
        array (
          'type' => 'integer',
        ),
        'decision' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'approve',
            1 => 'reject',
          ),
        ),
        'status_changed' => 
        array (
          'type' => 'boolean',
        ),
        'new_status' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'ChangeRevision' => 
    array (
      'type' => 'object',
      'description' => 'One saved version of a long-text field (#180), without its content.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'field' => 
        array (
          'type' => 'string',
        ),
        'format' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'html',
            1 => 'text',
          ),
        ),
        'content_hash' => 
        array (
          'type' => 'string',
        ),
        'is_baseline' => 
        array (
          'type' => 'boolean',
        ),
        'editor_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'editor_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'source' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'ui',
            1 => 'api',
            2 => 'system',
            3 => 'upgrade',
            4 => 'deleted',
          ),
        ),
        'created_at' => 
        array (
          'type' => 'string',
        ),
        'length' => 
        array (
          'type' => 'integer',
        ),
      ),
    ),
    'ChangeRevisionDetail' => 
    array (
      'type' => 'object',
      'description' => 'One saved version of a long-text field (#180), with its full content and the id of the version before it.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'field' => 
        array (
          'type' => 'string',
        ),
        'format' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'html',
            1 => 'text',
          ),
        ),
        'content_hash' => 
        array (
          'type' => 'string',
        ),
        'is_baseline' => 
        array (
          'type' => 'boolean',
        ),
        'editor_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'editor_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'source' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'ui',
            1 => 'api',
            2 => 'system',
            3 => 'upgrade',
            4 => 'deleted',
          ),
        ),
        'created_at' => 
        array (
          'type' => 'string',
        ),
        'length' => 
        array (
          'type' => 'integer',
        ),
        'content' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'previous_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
      ),
    ),
    'ChangeCategoryRef' => 
    array (
      'type' => 'object',
      'nullable' => true,
      'description' => 'The change category — a lookup row (id set) or a legacy free-text value (id null, pre-lookup installs). Null when neither is set.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
      ),
    ),
    'ChangeComment' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'text' => 
        array (
          'type' => 'string',
        ),
        'analyst' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'ChangeCommentCreateResult' => 
    array (
      'type' => 'object',
      'description' => 'Returned by POST /changes/{id}/comments.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'change_id' => 
        array (
          'type' => 'integer',
        ),
        'text' => 
        array (
          'type' => 'string',
        ),
      ),
    ),
    'ChangeCommentDeleteResult' => 
    array (
      'type' => 'object',
      'description' => 'Returned by DELETE /changes/{id}/comments/{comment_id}.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'deleted' => 
        array (
          'type' => 'boolean',
          'example' => true,
        ),
      ),
    ),
    'ChangeDeleteResult' => 
    array (
      'type' => 'object',
      'description' => 'Returned by DELETE /changes/{id}.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'deleted' => 
        array (
          'type' => 'boolean',
          'example' => true,
        ),
      ),
    ),
    'ChangeDetail' => 
    array (
      'type' => 'object',
      'description' => 'The full change detail returned by GET /changes/{id}: every Change field plus bodies, PIR, attachments and linked problems, and the current approval round.',
      'properties' => 
      array (
        'approval' => 
        array (
          '$ref' => '#/components/schemas/ChangeApproval',
        ),
        'id' => 
        array (
          'type' => 'integer',
        ),
        'change_number' =>
        array (
          'type' => 'string',
          'example' => 'CHG-0001',
        ),
        'company' =>
        array (
          'type' => 'object',
          'allOf' =>
          array (
            0 =>
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'title' =>
        array (
          'type' => 'string',
        ),
        'change_type' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'status' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/StatusRef',
            ),
          ),
          'nullable' => true,
        ),
        'priority' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'impact' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'category' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/ChangeCategoryRef',
            ),
          ),
          'nullable' => true,
        ),
        'requester' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'assigned_to' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'approver' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'approval_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'cab' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'required' => 
            array (
              'type' => 'boolean',
            ),
            'approval_type' => 
            array (
              'type' => 'string',
              'nullable' => true,
              'example' => 'all',
            ),
          ),
        ),
        'risk' => 
        array (
          'type' => 'object',
          'description' => 'Includes evaluation, which is only present on the detail view.',
          'properties' => 
          array (
            // #246: the range and the words come from the change's risk policy (risk.policy).
            'likelihood' => ['type' => 'integer', 'nullable' => true, 'minimum' => 1, 'maximum' => 10],
            'impact' => ['type' => 'integer', 'nullable' => true, 'minimum' => 1, 'maximum' => 10],
            'score' => ['type' => 'integer', 'nullable' => true],
            'level' => ['type' => 'string', 'nullable' => true,
                        'description' => "The result in its policy's words; the built-in policy's are Low, Medium, High, Very High, Critical."],
            'policy' => ['type' => 'object', 'nullable' => true, 'description' => 'The risk policy the ratings were given under; null when unrated.',
                'properties' => [
                    'version_id' => ['type' => 'integer', 'nullable' => true, 'description' => 'null = the built-in 5 x 5'],
                    'builtin' => ['type' => 'boolean'],
                    'name' => ['type' => 'string'],
                    'levels' => ['type' => 'object', 'properties' => ['likelihood' => ['type' => 'integer'], 'impact' => ['type' => 'integer']]],
                ]],
            'evaluation' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'schedule' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'work_start_at' => 
            array (
              'type' => 'string',
              'description' => 'Local wall-clock time with no time zone, YYYY-MM-DDTHH:MM:SS - shown exactly as sent; a Z or offset is refused (GH #375).',
              'nullable' => true,
            ),
            'work_end_at' => 
            array (
              'type' => 'string',
              'description' => 'Local wall-clock time with no time zone, YYYY-MM-DDTHH:MM:SS - shown exactly as sent; a Z or offset is refused (GH #375).',
              'nullable' => true,
            ),
            'outage_start_at' => 
            array (
              'type' => 'string',
              'description' => 'Local wall-clock time with no time zone, YYYY-MM-DDTHH:MM:SS - shown exactly as sent; a Z or offset is refused (GH #375).',
              'nullable' => true,
            ),
            'outage_end_at' => 
            array (
              'type' => 'string',
              'description' => 'Local wall-clock time with no time zone, YYYY-MM-DDTHH:MM:SS - shown exactly as sent; a Z or offset is refused (GH #375).',
              'nullable' => true,
            ),
          ),
        ),
        'created_by' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'modified_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'reason_for_change' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'test_plan' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'rollback_plan' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'pir' => 
        array (
          '$ref' => '#/components/schemas/ChangePir',
        ),
        'attachments' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/ChangeAttachment',
          ),
        ),
        'linked_problems' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/ChangeLinkedProblem',
          ),
        ),
        // GH #509
        'configuration_items' => ['type' => 'array', 'description' => 'The CMDB objects this change works on. What else they could affect: GET /changes/{id}/configuration-items.', 'items' => ['type' => 'object', 'properties' => [
          'id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'class_name' => ['type' => 'string', 'nullable' => true],
        ]]],
      ),
    ),
    'ChangeLinkedProblem' => 
    array (
      'type' => 'object',
      'description' => 'A problem this change fixes (read from change_relations).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'problem_number' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'relation_type' => 
        array (
          'type' => 'string',
          'example' => 'fixes',
        ),
      ),
    ),
    'ChangePir' => 
    array (
      'type' => 'object',
      'description' => 'Post-implementation review fields.',
      'properties' => 
      array (
        'review' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'was_successful' => 
        array (
          'type' => 'boolean',
          'nullable' => true,
        ),
        'actual_start_at' => 
        array (
          'type' => 'string',
          'description' => 'Local wall-clock time with no time zone, YYYY-MM-DDTHH:MM:SS - shown exactly as sent; a Z or offset is refused (GH #375).',
          'nullable' => true,
        ),
        'actual_end_at' => 
        array (
          'type' => 'string',
          'description' => 'Local wall-clock time with no time zone, YYYY-MM-DDTHH:MM:SS - shown exactly as sent; a Z or offset is refused (GH #375).',
          'nullable' => true,
        ),
        'lessons_learned' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'follow_up' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'CmdbClass' => 
    array (
      'type' => 'object',
      'description' => 'A CI class as listed by GET /cmdb/classes (no property definitions — see GET /cmdb/classes/{id}).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'class_key' => 
        array (
          'type' => 'string',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'icon' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'Icon key from GET /cmdb-icons, or null if the class has none set.',
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
        'object_count' => 
        array (
          'type' => 'integer',
          'description' => 'Number of CMDB objects currently using this class.',
        ),
      ),
    ),
    'CmdbClassDetail' => 
    array (
      'type' => 'object',
      'description' => 'A CI class with its full typed property schema (GET /cmdb/classes/{id}).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'class_key' => 
        array (
          'type' => 'string',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'icon' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
        'properties' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/CmdbClassProperty',
          ),
        ),
      ),
    ),
    'CmdbClassProperty' => 
    array (
      'type' => 'object',
      'description' => 'A typed property definition on a CI class.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'property_key' => 
        array (
          'type' => 'string',
        ),
        'label' => 
        array (
          'type' => 'string',
        ),
        'type' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'text',
            1 => 'number',
            2 => 'date',
            3 => 'boolean',
            4 => 'dropdown',
            5 => 'object_ref',
            6 => 'person',
            7 => 'analyst',
            8 => 'team',
            9 => 'location',
            10 => 'company',
            11 => 'supplier',
            12 => 'contract',
          ),
        ),
        'is_required' => 
        array (
          'type' => 'boolean',
        ),
        'target_class' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/CmdbClassPropertyTargetClass',
            ),
          ),
          'nullable' => true,
        ),
        'options' => 
        array (
          'type' => 'array',
          'description' => 'Dropdown options; empty for every property type other than dropdown.',
          'items' => 
          array (
            '$ref' => '#/components/schemas/CmdbClassPropertyOption',
          ),
        ),
      ),
    ),
    'CmdbClassPropertyOption' => 
    array (
      'type' => 'object',
      'description' => 'One dropdown option for a property whose type is dropdown.',
      'properties' => 
      array (
        'value' => 
        array (
          'type' => 'string',
        ),
        'colour' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'Hex colour (e.g. "#22c55e"), or null for the plain-text fallback.',
        ),
      ),
    ),
    'CmdbClassPropertyTargetClass' => 
    array (
      'type' => 'object',
      'nullable' => true,
      'description' => 'Only present when the property\'s type is object_ref; the class the reference must point at.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
      ),
    ),
    'CmdbIcon' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'icon_key' => 
        array (
          'type' => 'string',
        ),
        'label' => 
        array (
          'type' => 'string',
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'CmdbImpact' => 
    array (
      'type' => 'object',
      'description' => 'Blast radius for GET /cmdb/objects/{id}/impact: descendants, property references, and incoming relationships.',
      'properties' => 
      array (
        'descendants' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/CmdbImpactDescendant',
          ),
        ),
        'referenced_by_property' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/CmdbImpactPropertyRef',
          ),
        ),
        'incoming_relationships' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/CmdbImpactRelationshipRef',
          ),
        ),
        'blast_radius' => 
        array (
          'type' => 'array',
          'description' => 'Everything ultimately affected, not just what is attached directly: each object once, at its shortest hop count, with how it was reached and (GH #199) its grade.',
          'items' => 
          array (
            '$ref' => '#/components/schemas/CmdbBlastRadiusEntry',
          ),
        ),
        'blast_radius_truncated' => 
        array (
          'type' => 'boolean',
          'description' => 'True when the walk stopped at its depth or size limit - the list is then incomplete and should be said to be.',
        ),
        'blast_radius_grades' => 
        array (
          '$ref' => '#/components/schemas/CmdbBlastRadiusGrades',
        ),
      ),
    ),
    'CmdbBlastRadiusEntry' => 
    array (
      'type' => 'object',
      'description' => 'One object in a blast radius (GET /cmdb/objects/{id}/impact).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'class_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'via_from' => 
        array (
          'type' => 'integer',
          'description' => 'The object it was reached from.',
        ),
        'via_kind' => 
        array (
          'type' => 'string',
          'description' => 'How: a child of via_from, a relationship, or an object_ref property.',
          'enum' => 
          array (
            0 => 'child',
            1 => 'relationship',
            2 => 'property',
          ),
        ),
        'via_label' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'The relationship verb or the property label; null for a child.',
        ),
        'via_arrow_label' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'The relationship wording that reads along the impact arrow, from via_from to this object (via_label reads the other way, from this object). Null for a child or a property.',
        ),
        'via_rel_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
          'description' => 'The relationship row, when via_kind is relationship.',
        ),
        'via_type_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
          'description' => 'Its relationship type.',
        ),
        'via_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'The name of via_from.',
        ),
        'depth' => 
        array (
          'type' => 'integer',
          'description' => 'Hops from the object asked about (1 = directly attached).',
        ),
        'grade' => 
        array (
          'type' => 'string',
          'description' => 'GH #199: how badly it is hit. affected unless a relationship type models redundancy or failover.',
          'enum' => 
          array (
            0 => 'affected',
            1 => 'may_be_interrupted',
            2 => 'redundancy_reduced',
            3 => 'unknown',
          ),
        ),
        'grade_via' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/CmdbBlastRadiusGradeVia',
            ),
          ),
          'nullable' => true,
          'description' => 'The path that gave the grade; null when it is plainly affected.',
        ),
        'unknown_via' => 
        array (
          'type' => 'array',
          'description' => 'Names of objects whose state the grade depends on but the model does not know.',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
      ),
    ),
    'CmdbBlastRadiusGradeVia' => 
    array (
      'type' => 'object',
      'description' => 'The path that gave a blast radius entry its grade; null when it is plainly affected.',
      'properties' => 
      array (
        'from' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'label' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'kind' => 
        array (
          'type' => 'string',
        ),
      ),
    ),
    'CmdbBlastRadiusGrades' => 
    array (
      'type' => 'object',
      'description' => 'GH #199: whether redundancy rules were used, how many entries got each grade, and what the model does not know.',
      'properties' => 
      array (
        'used' => 
        array (
          'type' => 'boolean',
          'description' => 'False = no relationship type models redundancy, so every entry is affected.',
        ),
        'counts' => 
        array (
          'type' => 'object',
          'description' => 'Entries per grade: affected, may_be_interrupted, redundancy_reduced, unknown.',
          'additionalProperties' => true,
        ),
        'limits' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'description' => 'A string code, or an object {code, names}.',
          ),
          'description' => 'What the model does not know when rules were used: the strings quorum, storage, capacity, placement_rules, truncated, and {code: assumed_available, names: [...]} for members assumed to be running.',
        ),
      ),
    ),
    'CmdbImpactDescendant' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'class_name' => 
        array (
          'type' => 'string',
        ),
        'depth' => 
        array (
          'type' => 'integer',
          'description' => 'Hops below the root object (1 = direct child).',
        ),
      ),
    ),
    'CmdbImpactPropertyRef' => 
    array (
      'type' => 'object',
      'description' => 'An object that references the queried object via one of its own object_ref properties.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'class_name' => 
        array (
          'type' => 'string',
        ),
        'property' => 
        array (
          'type' => 'string',
          'description' => 'Label of the referencing property.',
        ),
      ),
    ),
    'CmdbImpactRelationshipRef' => 
    array (
      'type' => 'object',
      'description' => 'An object with an incoming relationship pointing at the queried object (i.e. something that depends on it).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'class_name' => 
        array (
          'type' => 'string',
        ),
        'relationship' => 
        array (
          'type' => 'string',
          'description' => 'The inverse verb read from the dependent object\'s side (e.g. "is depended on by").',
        ),
      ),
    ),
    // GH #441
    'TaskLink' => [
      'type' => 'object',
      'description' => 'A link between two tasks, read from the task in the path.',
      'properties' => [
        'id' => ['type' => 'integer', 'description' => 'The link\'s id - DELETE /tasks/{id}/links/{id} or /tasks/{id}/dependencies/{id}, by via'],
        'via' => ['type' => 'string', 'enum' => ['link', 'dependency'], 'description' => 'dependency for waits_for / blocks (shared with Projects), link for the rest'],
        'kind' => ['type' => 'string', 'enum' => ['relates', 'waits_for', 'blocks', 'duplicates', 'duplicated', 'causes', 'caused_by', 'cloned_from', 'cloned_to']],
        'task' => ['type' => 'object', 'properties' => [
          'id' => ['type' => 'integer'], 'title' => ['type' => 'string'], 'status' => ['type' => 'string', 'nullable' => true], 'is_closed' => ['type' => 'boolean'],
        ]],
      ],
    ],
    // GH #509
    'CmdbLinkedChange' => [
      'type' => 'object',
      'description' => 'A change a CMDB object is linked to, scoped to the API key\'s companies.',
      'properties' => [
        'id' => ['type' => 'integer'],
        'change_number' => ['type' => 'string'],
        'title' => ['type' => 'string'],
        'status' => ['type' => 'string', 'nullable' => true],
        'is_closed' => ['type' => 'boolean'],
        'work_start_at' => ['type' => 'string', 'nullable' => true],
        'work_end_at' => ['type' => 'string', 'nullable' => true],
      ],
    ],
    'ChangeConfigurationItems' => [
      'type' => 'object',
      'description' => 'The CIs a change touches, what else they could affect (their blast radius, minus the linked CIs), and other open changes on the same CIs with an overlapping work window.',
      'properties' => [
        'ready' => ['type' => 'boolean', 'description' => 'False before Database Verification has made the link table'],
        'configuration_items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
          'id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'class_name' => ['type' => 'string', 'nullable' => true], 'retired' => ['type' => 'boolean'],
        ]]],
        'could_affect' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
          'id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'class_name' => ['type' => 'string', 'nullable' => true],
        ]]],
        'overlapping_changes' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
          'id' => ['type' => 'integer'], 'change_number' => ['type' => 'string'], 'title' => ['type' => 'string'],
          'work_start_at' => ['type' => 'string', 'nullable' => true], 'work_end_at' => ['type' => 'string', 'nullable' => true],
        ]]],
      ],
    ],
    'ChangeCiLinkResult' => [
      'type' => 'object',
      'properties' => ['change_id' => ['type' => 'integer'], 'cmdb_object_id' => ['type' => 'integer'], 'linked' => ['type' => 'boolean']],
    ],
    // GH #508
    'CmdbHistoryEntry' => [
      'type' => 'object',
      'description' => 'One change to a CMDB object. kind: created, deleted, name, parent, planned, property, relationship. Other CIs are named only within the API key\'s companies; a CI since deleted, or not visible, has a null name.',
      'properties' => [
        'id' => ['type' => 'integer'],
        'kind' => ['type' => 'string', 'enum' => ['created', 'deleted', 'name', 'parent', 'planned', 'retired', 'property', 'relationship']],
        'when' => ['type' => 'string', 'description' => 'UTC, Y-m-d H:i:s'],
        'who' => ['type' => 'string', 'nullable' => true, 'description' => 'The person, API key, workflow or discovery source that made the change'],
        'who_kind' => ['type' => 'string', 'nullable' => true],
        'source' => ['type' => 'string', 'enum' => ['app', 'api', 'discovery', 'assistant', 'workflow', 'system']],
        'field' => ['type' => 'string', 'nullable' => true, 'description' => 'The property key (property), the relationship type id (relationship), or the class name (deleted)'],
        'label' => ['type' => 'string', 'nullable' => true, 'description' => 'The property\'s current label'],
        'old' => ['type' => 'string', 'nullable' => true],
        'new' => ['type' => 'string', 'nullable' => true, 'description' => 'For relationship: added or removed. For deleted: how many descendants went with it'],
        'verb' => ['type' => 'string', 'nullable' => true, 'description' => 'relationship only: the verb as read from this CI'],
        'other_id' => ['type' => 'integer', 'nullable' => true],
        'other_name' => ['type' => 'string', 'nullable' => true],
      ],
    ],
    'CmdbLinkedTicket' =>
    array (
      'type' => 'object',
      'description' => 'A ticket linked to a CMDB object, scoped to the API key\'s companies.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'ticket_number' => 
        array (
          'type' => 'string',
        ),
        'subject' => 
        array (
          'type' => 'string',
        ),
        'status' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_closed' => 
        array (
          'type' => 'boolean',
        ),
        'linked_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'CmdbObject' => 
    array (
      'type' => 'object',
      'description' => 'A CMDB object (CI) as returned by list/create/update. See CmdbObjectDetail for the fully hydrated GET-by-id shape.',
      'properties' =>
      array (
        'id' =>
        array (
          'type' => 'integer',
        ),
        'name' =>
        array (
          'type' => 'string',
        ),
        'company' =>
        array (
          'type' => 'object',
          'description' => 'The company this configuration item belongs to. null = the Default company. A CI belongs to exactly one company: its parent, its relationships and any object_ref properties must all stay within it.',
          'allOf' =>
          array (
            0 =>
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'class' =>
        array (
          '$ref' => '#/components/schemas/CmdbObjectClassRef',
        ),
        'parent_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'is_planned' =>
        array (
          'type' => 'boolean',
          'description' => 'True for a staged/not-yet-live CI.',
        ),
        // GH #510
        'retired' => ['type' => 'boolean', 'description' => 'True when the CI has left service: kept with everything about it, but out of lists, pickers and blast radius. PATCH {"retired": true|false} retires it (and everything beneath it unless "retire_descendants": false) or returns it to service. GET /cmdb/objects leaves retired ones out unless ?include_retired=1.'],
        'retired_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'updated_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'CmdbObjectClassRef' => 
    array (
      'type' => 'object',
      'description' => 'The object\'s class, embedded on every object representation. Class is immutable after object creation.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'class_key' => 
        array (
          'type' => 'string',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
      ),
    ),
    'CmdbObjectDeleteResult' => 
    array (
      'type' => 'object',
      'description' => 'Acknowledgement for DELETE /cmdb/objects/{id}. The whole descendant subtree was removed too.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'deleted' => 
        array (
          'type' => 'boolean',
          'example' => true,
        ),
        'deleted_descendants' => 
        array (
          'type' => 'integer',
          'description' => 'Count of descendant objects deleted along with this one.',
        ),
      ),
    ),
    'CmdbObjectDetail' => 
    array (
      'type' => 'object',
      'description' => 'A fully hydrated CMDB object (GET /cmdb/objects/{id}): every class property with its typed value, parent, children, relationships in both directions, and the cached AI summary. Neighbours (parent, children, object_ref targets, relationship counterparties) are themselves company-scoped, so one outside the key\'s companies is omitted rather than named.',
      'properties' =>
      array (
        'id' =>
        array (
          'type' => 'integer',
        ),
        'name' =>
        array (
          'type' => 'string',
        ),
        'company' =>
        array (
          'type' => 'object',
          'description' => 'The company this configuration item belongs to. null = the Default company.',
          'allOf' =>
          array (
            0 =>
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'class' => 
        array (
          '$ref' => '#/components/schemas/CmdbObjectClassRef',
        ),
        'parent_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'is_planned' => 
        array (
          'type' => 'boolean',
        ),
        'retired' => ['type' => 'boolean', 'description' => 'GH #510: left service (see CmdbObject.retired).'],
        'retired_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'updated_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'ai_summary' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'Cached AI-generated summary of this CI, or null if none has been generated yet.',
        ),
        'properties' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/CmdbObjectPropertyValue',
          ),
        ),
        'parent' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/CmdbObjectRef',
            ),
          ),
          'nullable' => true,
        ),
        'children' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/CmdbObjectRef',
          ),
        ),
        'relationships' => 
        array (
          '$ref' => '#/components/schemas/CmdbObjectRelationships',
        ),
        'linked_asset' =>
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'GH #201: the asset this configuration item is linked to; {restricted: true} without assets.read; null when not linked.',
          'properties' =>
          array (
            'id' => array ('type' => 'integer'),
            'name' => array ('type' => 'string', 'nullable' => true),
            'restricted' => array ('type' => 'boolean'),
          ),
        ),
      ),
    ),
    'CmdbObjectPropertyValue' => 
    array (
      'type' => 'object',
      'description' => 'One typed property value on a hydrated object.',
      'properties' => 
      array (
        'property_key' => 
        array (
          'type' => 'string',
        ),
        'label' => 
        array (
          'type' => 'string',
        ),
        'type' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'text',
            1 => 'number',
            2 => 'date',
            3 => 'boolean',
            4 => 'dropdown',
            5 => 'object_ref',
            6 => 'person',
            7 => 'analyst',
            8 => 'team',
            9 => 'location',
            10 => 'company',
            11 => 'supplier',
            12 => 'contract',
          ),
        ),
        'is_required' => 
        array (
          'type' => 'boolean',
        ),
        'value' => 
        array (
          'description' => 'Polymorphic value, typed per the property definition (string, number, boolean, date or an object reference); null when unset.',
        ),
        'value_object' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/CmdbObjectRef',
            ),
          ),
          'nullable' => true,
          'description' => 'Only populated when type is object_ref and a value is set — the referenced object\'s id/name/class_name.',
        ),
        'value_record' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/CmdbRecordRef',
            ),
          ),
          'nullable' => true,
          'description' => 'Only populated when type is person, analyst, team, location, company, supplier or contract and a value is set - the record\'s id, type, live name and state (ok, inactive, removed - no longer exists, hidden - in a company this key cannot reach). value carries the same id.',
        ),
      ),
    ),
    'CmdbRecordRef' => 
    array (
      'type' => 'object',
      'description' => 'A CMDB property\'s reference to a FreeITSM record (GH #312). To write one, send the record\'s integer id as the property value.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'type' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'person',
            1 => 'analyst',
            2 => 'team',
            3 => 'location',
            4 => 'company',
            5 => 'supplier',
            6 => 'contract',
          ),
        ),
        'name' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'Null when state is removed or hidden.',
        ),
        'state' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'ok',
            1 => 'inactive',
            2 => 'removed',
            3 => 'hidden',
          ),
        ),
      ),
    ),
    'CmdbObjectRef' => 
    array (
      'type' => 'object',
      'description' => 'A lightweight reference to another CMDB object (parent, child, or an object_ref property\'s target).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'class_name' => 
        array (
          'type' => 'string',
        ),
      ),
      'nullable' => true,
    ),
    'CmdbObjectRelationships' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'outgoing' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/CmdbRelationshipEntry',
          ),
        ),
        'incoming' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/CmdbRelationshipEntry',
          ),
        ),
      ),
    ),
    'CmdbRelationshipCreateResult' => 
    array (
      'type' => 'object',
      'description' => 'Acknowledgement for POST /cmdb/objects/{id}/relationships.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
          'description' => 'The new relationship row id.',
        ),
        'from_object_id' => 
        array (
          'type' => 'integer',
        ),
        'to_object_id' => 
        array (
          'type' => 'integer',
        ),
        'verb' => 
        array (
          'type' => 'string',
        ),
      ),
    ),
    'CmdbRelationshipDeleteResult' => 
    array (
      'type' => 'object',
      'description' => 'Acknowledgement for DELETE /cmdb/objects/{id}/relationships/{rel_id}.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'deleted' => 
        array (
          'type' => 'boolean',
          'example' => true,
        ),
      ),
    ),
    'CmdbRelationshipEntry' => 
    array (
      'type' => 'object',
      'description' => 'One relationship edge from an object\'s point of view, in either the outgoing or incoming direction.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
          'description' => 'The relationship row id (usable with DELETE .../relationships/{rel_id}).',
        ),
        'type_id' => 
        array (
          'type' => 'integer',
        ),
        'verb' => 
        array (
          'type' => 'string',
          'description' => 'The forward verb (e.g. "depends on"), regardless of which direction this entry is.',
        ),
        'inverse_verb' => 
        array (
          'type' => 'string',
        ),
        'other_id' => 
        array (
          'type' => 'integer',
        ),
        'other_name' => 
        array (
          'type' => 'string',
        ),
        'other_class_name' => 
        array (
          'type' => 'string',
        ),
      ),
    ),
    'CmdbRelationshipType' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'verb' => 
        array (
          'type' => 'string',
        ),
        'inverse_verb' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'CmdbTicketLinkResult' => 
    array (
      'type' => 'object',
      'description' => 'Acknowledgement for POST /cmdb/objects/{id}/tickets.',
      'properties' => 
      array (
        'object_id' => 
        array (
          'type' => 'integer',
        ),
        'ticket_id' => 
        array (
          'type' => 'integer',
        ),
        'linked' => 
        array (
          'type' => 'boolean',
          'example' => true,
        ),
      ),
    ),
    'CmdbTicketUnlinkResult' => 
    array (
      'type' => 'object',
      'description' => 'Acknowledgement for DELETE /cmdb/objects/{id}/tickets/{ticket_id}.',
      'properties' => 
      array (
        'object_id' => 
        array (
          'type' => 'integer',
        ),
        'ticket_id' => 
        array (
          'type' => 'integer',
        ),
        'unlinked' => 
        array (
          'type' => 'boolean',
          'example' => true,
        ),
      ),
    ),
    'ColouredLookupItem' => 
    array (
      'type' => 'object',
      'description' => 'A coloured lookup item with a default flag, shared by change types/priorities/impacts, task priorities and problem priorities.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'colour' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_default' => 
        array (
          'type' => 'boolean',
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    // GH #279: GET /companies, GET/PATCH /companies/{id}, POST /companies
    'Company' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'is_default' => 
        array (
          'type' => 'boolean',
          'description' => 'The Default company: owns everything on a single-company install, and can never be made inactive.',
        ),
        'is_active' => ['type' => 'boolean'],
        'ticket_code' => ['type' => 'string', 'nullable' => true, 'description' => 'The prefix on this company\'s ticket numbers, when ticket numbering uses one. Unique when set.'],
        'external_ref' => ['type' => 'string', 'nullable' => true, 'description' => 'The company\'s key in your ERP or CRM. Unique when set, ignoring case. POST /companies/upsert matches on it.'],
        'tax_id' => ['type' => 'string', 'nullable' => true, 'description' => 'Tax number (VAT, AFM ...). Unique when set, ignoring case.'],
        // GH #279: custom fields (System -> Custom fields).
        'custom_fields' => ['type' => 'object', 'additionalProperties' => true, 'description' => 'Every company field: each field key with its value, or null when not answered. Written the same way.'],
      ),
    ),
    // GH #279: POST /companies/upsert - the company, and whether it was just made.
    'CompanyUpsertResult' => [
      'allOf' => [
        ['$ref' => '#/components/schemas/Company'],
        ['type' => 'object', 'properties' => [
          'created' => ['type' => 'boolean', 'description' => 'true = a new company was created (HTTP 201); false = the one with this external_ref was updated (HTTP 200).'],
        ]],
      ],
    ],
    'Contract' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
          'example' => 14,
        ),
        'contract_number' => 
        array (
          'type' => 'string',
          'example' => 'CN-2026-014',
        ),
        'title' => 
        array (
          'type' => 'string',
          'example' => 'Managed print services',
        ),
        // The company that owns the contract (3.5.0) - never null: the Default company when unset.
        'company' =>
        array (
          '$ref' => '#/components/schemas/LookupRef',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'party_type' =>
        array (
          'type' => 'string',
          'enum' =>
          array (
            0 => 'supplier',
            1 => 'customer',
          ),
          'example' => 'supplier',
        ),
        'supplier' =>
        array (
          '$ref' => '#/components/schemas/LookupRef',
        ),
        'customer' =>
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'Set when party_type is customer: the company, the person, or both.',
          'properties' =>
          array (
            'company' =>
            array (
              '$ref' => '#/components/schemas/LookupRef',
            ),
            'person' =>
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' =>
              array (
                'id' =>
                array (
                  'type' => 'integer',
                ),
                'name' =>
                array (
                  'type' => 'string',
                ),
                'email' =>
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
          ),
        ),
        'owner' =>
        array (
          '$ref' => '#/components/schemas/LookupRef',
        ),
        'status' => 
        array (
          '$ref' => '#/components/schemas/LookupRef',
        ),
        'payment_schedule' => 
        array (
          '$ref' => '#/components/schemas/LookupRef',
        ),
        'dates' => 
        array (
          '$ref' => '#/components/schemas/ContractDates',
        ),
        'value' => 
        array (
          '$ref' => '#/components/schemas/ContractValue',
        ),
        // GH #160: the linked cost centre's CODE, or the free text recorded before 3.5.0 when none is linked.
        'cost_centre' =>
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'cost_centre_id' =>
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'cost_centre_name' =>
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        // GH #311: The site it covers - one of the record's company's locations or a shared one.
        'location' => ['type' => 'object', 'nullable' => true, 'description' => 'The site it covers (System -> Locations). Written as location_id.', 'properties' => [
          'id' => ['type' => 'integer'],
          'name' => ['type' => 'string'],
          'path' => ['type' => 'string', 'description' => 'The full path, e.g. UK > London > Floor 2.'],
        ]],
        'dms_link' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'External document URL.',
        ),
        'governance' => 
        array (
          '$ref' => '#/components/schemas/ContractGovernance',
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
      'required' => 
      array (
        0 => 'id',
        1 => 'contract_number',
        2 => 'title',
        3 => 'is_active',
      ),
    ),
    'ContractDates' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'start' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'YYYY-MM-DD.',
          'example' => '2026-08-01',
        ),
        'end' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'YYYY-MM-DD.',
          'example' => '2028-07-31',
        ),
        'notice_date' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'YYYY-MM-DD.',
          'example' => '2028-05-02',
        ),
        'notice_period_days' => 
        array (
          'type' => 'integer',
          'nullable' => true,
          'example' => 90,
        ),
        'notice' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'GH #570: the term and notice period notice_date is worked out from (null before Database Verification). When date_set_by_hand is false, notice_date is the worked-out last day to give notice.',
          'properties' => 
          array (
            'term_type' => 
            array (
              'type' => 'string',
              'nullable' => true,
              'enum' => 
              array (
                0 => 'fixed',
                1 => 'auto',
                2 => 'open',
              ),
              'example' => 'auto',
            ),
            'renewal_months' => 
            array (
              'type' => 'integer',
              'nullable' => true,
              'example' => 12,
            ),
            'amount' => 
            array (
              'type' => 'integer',
              'nullable' => true,
              'example' => 6,
            ),
            'unit' => 
            array (
              'type' => 'string',
              'nullable' => true,
              'enum' => 
              array (
                0 => 'days',
                1 => 'weeks',
                2 => 'months',
              ),
              'example' => 'months',
            ),
            'end_of' => 
            array (
              'type' => 'string',
              'nullable' => true,
              'enum' => 
              array (
                0 => 'month',
                1 => 'quarter',
                2 => 'year',
              ),
              'example' => null,
            ),
            'date_set_by_hand' => 
            array (
              'type' => 'boolean',
              'example' => false,
            ),
          ),
        ),
      ),
    ),
    'ContractGovernance' => 
    array (
      'type' => 'object',
      'description' => 'GDPR / data-protection governance fields.',
      'properties' => 
      array (
        'terms_status' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'personal_data_transferred' => 
        array (
          'type' => 'boolean',
          'nullable' => true,
        ),
        'dpia_required' => 
        array (
          'type' => 'boolean',
          'nullable' => true,
        ),
        'dpia_completed_date' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'YYYY-MM-DD.',
          'example' => '2026-06-01',
        ),
        'dpia_dms_link' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'data_protection' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'GH #569. DPA and TOMs as they apply - dpa {source: supplier|contract, required: not_assessed|yes|no, status: outstanding|received|signed, signed_date, link}, toms {source, status: not_assessed|requested|received|reviewed|not_applicable, reviewed_date, link, review_due} - transfer_state (not_assessed|yes|no), transfers [{country (ISO 3166-1 alpha-2), mechanism: adequacy|scc|bcr|derogation|other, link}], open [dpa_unsigned|toms_unreviewed|toms_review_due|transfer_no_country|transfer_no_mechanism], assessed, own (the contract\'s own values). Write with dpa_own / toms_own (0/1), dpa_required, dpa_status, dpa_signed_date, dpa_link, toms_status, toms_reviewed_date, toms_link, transfer_state, transfers. Null before Database Verification.',
        ),
      ),
    ),
    'ContractTerm' => 
    array (
      'type' => 'object',
      'description' => 'One term tab with this contract\'s recorded content for it.',
      'properties' => 
      array (
        'term_tab_id' => 
        array (
          'type' => 'integer',
          'example' => 1,
        ),
        'name' => 
        array (
          'type' => 'string',
          'example' => 'Termination',
        ),
        'content' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'Null where nothing has been recorded for this tab yet.',
        ),
        'updated_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
      'required' => 
      array (
        0 => 'term_tab_id',
        1 => 'name',
      ),
    ),
    'ContractValue' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'amount' => 
        array (
          'type' => 'number',
          'nullable' => true,
          'example' => 24000,
        ),
        'currency' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'An ISO 4217 code such as GBP, EUR or IDR. Any currency in use is accepted; anything else is refused.',
          'example' => 'GBP',
        ),
      ),
    ),
    // Domains (#154)
    'Domain' => 
    array (
      'type' => 'object',
      'description' => 'A domain in the register. Auth codes are never returned - see auth_code_set.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'domain_name' => 
        array (
          'type' => 'string',
        ),
        'display_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'company' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'status' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'purpose' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'primary',
            1 => 'secondary',
            2 => 'redirect',
            3 => 'email_only',
            4 => 'defensive',
            5 => 'parked',
            6 => 'campaign',
          ),
        ),
        'scope' => 
        array (
          'type' => 'string',
          'description' => 'public, or internal: never sent outside the network, and given a health instead of a grade (GH #203)',
          'enum' => 
          array (
            0 => 'public',
            1 => 'internal',
          ),
        ),
        'health' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'An internal domain\'s health; null for a public domain. state is worked out when read: stale when no check has completed for twice the interval. known is the last completed result, kept when later checks cannot complete.',
          'properties' => 
          array (
            'state' => 
            array (
              'type' => 'string',
              'enum' => 
              array (
                0 => 'healthy',
                1 => 'expiring',
                2 => 'problem',
                3 => 'not_checked',
                4 => 'stale',
              ),
            ),
            'known' => 
            array (
              'type' => 'string',
              'nullable' => true,
              'enum' => 
              array (
                0 => 'healthy',
                1 => 'expiring',
                2 => 'problem',
              ),
            ),
            'last_completed_at' => 
            array (
              'type' => 'string',
              'format' => 'date-time',
              'nullable' => true,
            ),
            'last_healthy_at' => 
            array (
              'type' => 'string',
              'format' => 'date-time',
              'nullable' => true,
            ),
            'since_incomplete' => 
            array (
              'type' => 'boolean',
            ),
            'interval_minutes' => 
            array (
              'type' => 'integer',
            ),
          ),
        ),
        'registrar' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'registrar_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'registrar_account' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'registration_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'expiry_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'days_remaining' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'last_renewed_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'registry_updated_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'renewal_mode' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'auto',
            1 => 'manual',
            2 => 'do_not_renew',
            3 => 'unknown',
          ),
        ),
        'transfer_lock' => 
        array (
          'type' => 'boolean',
          'nullable' => true,
        ),
        'registry_lock' => 
        array (
          'type' => 'boolean',
          'nullable' => true,
        ),
        'dnssec' => 
        array (
          'type' => 'boolean',
          'nullable' => true,
        ),
        'registry_statuses' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'registrant_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'owner' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'customer' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'The person the domain is looked after for (#153): a user in the domain\'s own company.',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
            'email' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'tech_contact' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'tech_analyst' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'The technical contact when it is one of your analysts (#162). At most one of tech_contact and tech_analyst is set.',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'customer_supplier' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'The customer when it is a supplier (#162). Never set together with customer.',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'customer_contact' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'The supplier contact the domain is for (#162), usually alongside customer_supplier.',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'email' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'nameservers' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'dns_provider' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'hosting_provider' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'ssl_hosts' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'dkim_selectors' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'cost' => 
        array (
          'type' => 'number',
          'nullable' => true,
        ),
        'currency' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'billing_years' => 
        array (
          'type' => 'integer',
        ),
        'cost_centre' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'contract_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'tags' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'notes' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'monitoring_enabled' => 
        array (
          'type' => 'boolean',
        ),
        'parent_domain_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'security_grade' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'enum' => 
          array (
            0 => 'A+',
            1 => 'A',
            2 => 'B',
            3 => 'C',
            4 => 'D',
            5 => 'F',
          ),
        ),
        'security_score' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'ssl_expiry_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'ssl_issuer' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'lookup_source' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'enum' => 
          array (
            0 => 'rdap',
            1 => 'whois',
            2 => 'manual',
          ),
        ),
        'last_lookup_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'last_lookup_error' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'last_check_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'auth_code_set' => 
        array (
          'type' => 'boolean',
          'description' => 'Whether an auth code is stored. The code itself is never returned by the API.',
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'updated_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'DomainWithChanges' => 
    array (
      'type' => 'object',
      'description' => 'A domain after a registry lookup, with what the lookup changed.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'domain_name' => 
        array (
          'type' => 'string',
        ),
        'display_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'company' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'status' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'purpose' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'primary',
            1 => 'secondary',
            2 => 'redirect',
            3 => 'email_only',
            4 => 'defensive',
            5 => 'parked',
            6 => 'campaign',
          ),
        ),
        'scope' => 
        array (
          'type' => 'string',
          'description' => 'public, or internal: never sent outside the network, and given a health instead of a grade (GH #203)',
          'enum' => 
          array (
            0 => 'public',
            1 => 'internal',
          ),
        ),
        'health' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'An internal domain\'s health; null for a public domain. state is worked out when read: stale when no check has completed for twice the interval. known is the last completed result, kept when later checks cannot complete.',
          'properties' => 
          array (
            'state' => 
            array (
              'type' => 'string',
              'enum' => 
              array (
                0 => 'healthy',
                1 => 'expiring',
                2 => 'problem',
                3 => 'not_checked',
                4 => 'stale',
              ),
            ),
            'known' => 
            array (
              'type' => 'string',
              'nullable' => true,
              'enum' => 
              array (
                0 => 'healthy',
                1 => 'expiring',
                2 => 'problem',
              ),
            ),
            'last_completed_at' => 
            array (
              'type' => 'string',
              'format' => 'date-time',
              'nullable' => true,
            ),
            'last_healthy_at' => 
            array (
              'type' => 'string',
              'format' => 'date-time',
              'nullable' => true,
            ),
            'since_incomplete' => 
            array (
              'type' => 'boolean',
            ),
            'interval_minutes' => 
            array (
              'type' => 'integer',
            ),
          ),
        ),
        'registrar' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'registrar_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'registrar_account' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'registration_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'expiry_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'days_remaining' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'last_renewed_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'registry_updated_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'renewal_mode' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'auto',
            1 => 'manual',
            2 => 'do_not_renew',
            3 => 'unknown',
          ),
        ),
        'transfer_lock' => 
        array (
          'type' => 'boolean',
          'nullable' => true,
        ),
        'registry_lock' => 
        array (
          'type' => 'boolean',
          'nullable' => true,
        ),
        'dnssec' => 
        array (
          'type' => 'boolean',
          'nullable' => true,
        ),
        'registry_statuses' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'registrant_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'owner' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'customer' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'The person the domain is looked after for (#153): a user in the domain\'s own company.',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
            'email' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'tech_contact' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'tech_analyst' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'The technical contact when it is one of your analysts (#162). At most one of tech_contact and tech_analyst is set.',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'customer_supplier' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'The customer when it is a supplier (#162). Never set together with customer.',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'customer_contact' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'The supplier contact the domain is for (#162), usually alongside customer_supplier.',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'email' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'nameservers' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'dns_provider' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'hosting_provider' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'ssl_hosts' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'dkim_selectors' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'cost' => 
        array (
          'type' => 'number',
          'nullable' => true,
        ),
        'currency' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'billing_years' => 
        array (
          'type' => 'integer',
        ),
        'cost_centre' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'contract_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'tags' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'notes' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'monitoring_enabled' => 
        array (
          'type' => 'boolean',
        ),
        'parent_domain_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'security_grade' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'enum' => 
          array (
            0 => 'A+',
            1 => 'A',
            2 => 'B',
            3 => 'C',
            4 => 'D',
            5 => 'F',
          ),
        ),
        'security_score' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'ssl_expiry_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'ssl_issuer' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'lookup_source' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'enum' => 
          array (
            0 => 'rdap',
            1 => 'whois',
            2 => 'manual',
          ),
        ),
        'last_lookup_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'last_lookup_error' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'last_check_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'auth_code_set' => 
        array (
          'type' => 'boolean',
          'description' => 'Whether an auth code is stored. The code itself is never returned by the API.',
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'updated_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'changes' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/DomainChange',
          ),
        ),
      ),
    ),
    'DomainCheckResult' => 
    array (
      'type' => 'object',
      'description' => 'A domain after its checks ran: the findings, and what change detection saw move.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'domain_name' => 
        array (
          'type' => 'string',
        ),
        'display_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'company' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'status' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'purpose' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'primary',
            1 => 'secondary',
            2 => 'redirect',
            3 => 'email_only',
            4 => 'defensive',
            5 => 'parked',
            6 => 'campaign',
          ),
        ),
        'scope' => 
        array (
          'type' => 'string',
          'description' => 'public, or internal: never sent outside the network, and given a health instead of a grade (GH #203)',
          'enum' => 
          array (
            0 => 'public',
            1 => 'internal',
          ),
        ),
        'health' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'An internal domain\'s health; null for a public domain. state is worked out when read: stale when no check has completed for twice the interval. known is the last completed result, kept when later checks cannot complete.',
          'properties' => 
          array (
            'state' => 
            array (
              'type' => 'string',
              'enum' => 
              array (
                0 => 'healthy',
                1 => 'expiring',
                2 => 'problem',
                3 => 'not_checked',
                4 => 'stale',
              ),
            ),
            'known' => 
            array (
              'type' => 'string',
              'nullable' => true,
              'enum' => 
              array (
                0 => 'healthy',
                1 => 'expiring',
                2 => 'problem',
              ),
            ),
            'last_completed_at' => 
            array (
              'type' => 'string',
              'format' => 'date-time',
              'nullable' => true,
            ),
            'last_healthy_at' => 
            array (
              'type' => 'string',
              'format' => 'date-time',
              'nullable' => true,
            ),
            'since_incomplete' => 
            array (
              'type' => 'boolean',
            ),
            'interval_minutes' => 
            array (
              'type' => 'integer',
            ),
          ),
        ),
        'registrar' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'registrar_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'registrar_account' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'registration_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'expiry_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'days_remaining' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'last_renewed_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'registry_updated_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'renewal_mode' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'auto',
            1 => 'manual',
            2 => 'do_not_renew',
            3 => 'unknown',
          ),
        ),
        'transfer_lock' => 
        array (
          'type' => 'boolean',
          'nullable' => true,
        ),
        'registry_lock' => 
        array (
          'type' => 'boolean',
          'nullable' => true,
        ),
        'dnssec' => 
        array (
          'type' => 'boolean',
          'nullable' => true,
        ),
        'registry_statuses' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'registrant_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'owner' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'customer' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'The person the domain is looked after for (#153): a user in the domain\'s own company.',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
            'email' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'tech_contact' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'tech_analyst' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'The technical contact when it is one of your analysts (#162). At most one of tech_contact and tech_analyst is set.',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'customer_supplier' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'The customer when it is a supplier (#162). Never set together with customer.',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'customer_contact' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'The supplier contact the domain is for (#162), usually alongside customer_supplier.',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'email' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'nameservers' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'dns_provider' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'hosting_provider' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'ssl_hosts' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'dkim_selectors' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'cost' => 
        array (
          'type' => 'number',
          'nullable' => true,
        ),
        'currency' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'billing_years' => 
        array (
          'type' => 'integer',
        ),
        'cost_centre' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'contract_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'tags' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'notes' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'monitoring_enabled' => 
        array (
          'type' => 'boolean',
        ),
        'parent_domain_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'security_grade' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'enum' => 
          array (
            0 => 'A+',
            1 => 'A',
            2 => 'B',
            3 => 'C',
            4 => 'D',
            5 => 'F',
          ),
        ),
        'security_score' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'ssl_expiry_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'ssl_issuer' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'lookup_source' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'enum' => 
          array (
            0 => 'rdap',
            1 => 'whois',
            2 => 'manual',
          ),
        ),
        'last_lookup_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'last_lookup_error' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'last_check_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'auth_code_set' => 
        array (
          'type' => 'boolean',
          'description' => 'Whether an auth code is stored. The code itself is never returned by the API.',
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'updated_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'findings' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/DomainFinding',
          ),
        ),
        'changes' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/DomainChange',
          ),
        ),
      ),
    ),
    'DomainFinding' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'key' => 
        array (
          'type' => 'string',
        ),
        'area' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'registration',
            1 => 'dns',
            2 => 'email',
            3 => 'web',
          ),
        ),
        'level' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'pass',
            1 => 'info',
            2 => 'warn',
            3 => 'fail',
          ),
        ),
        'points' => 
        array (
          'type' => 'integer',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'advice' => 
        array (
          'type' => 'string',
        ),
        'params' => 
        array (
          'type' => 'object',
          'additionalProperties' => true,
          'description' => 'The values the title and advice were filled from.',
        ),
      ),
    ),
    'DomainChange' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'field' => 
        array (
          'type' => 'string',
        ),
        'old' => 
        array (
          'description' => 'Previous value (string, number or null)',
        ),
        'new' => 
        array (
          'description' => 'New value (string, number or null)',
        ),
      ),
    ),
    // GH #243: internal monitoring on domains.
    'DomainEndpoint' => [
      'type' => 'object',
      'properties' => [
        'id' => ['type' => 'integer'], 'domain_id' => ['type' => 'integer'],
        'host' => ['type' => 'string'], 'port' => ['type' => 'integer'], 'warn_days' => ['type' => 'integer'],
        'trust_profile_id' => ['type' => 'integer', 'nullable' => true],
        'http_path' => ['type' => 'string', 'nullable' => true, 'description' => 'The page asked for once the certificate passes; null = no HTTP check'],
        'http_expect' => ['type' => 'string', 'nullable' => true, 'description' => 'Expected status codes, e.g. "200, 204"; null = 200'],
        'status' => ['type' => 'string', 'nullable' => true, 'enum' => ['healthy', 'expiring', 'problem', null], 'description' => 'The last completed result; null when never checked'],
        'not_checked_since' => ['type' => 'boolean', 'description' => 'The latest attempt could not run; status is the last known result'],
        'detail' => ['type' => 'string', 'nullable' => true, 'description' => 'Why: healthy, expiring, expired, wrong_name, untrusted, no_answer, no_address, http_status, http_no_answer, network_refused, port_refused ...'],
        'address' => ['type' => 'string', 'nullable' => true],
        'certificate' => ['type' => 'object', 'nullable' => true, 'additionalProperties' => true, 'description' => 'subject, issuer, valid_from, valid_to, days_left, sans, hostname_match, chain_valid'],
        'last_attempt_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
        'last_completed_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
        'last_healthy_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
      ],
    ],
    'DomainExpectedRecord' => [
      'type' => 'object',
      'properties' => [
        'id' => ['type' => 'integer'], 'domain_id' => ['type' => 'integer'], 'host' => ['type' => 'string'],
        'record_type' => ['type' => 'string', 'enum' => ['A', 'AAAA', 'CNAME', 'NS', 'SOA']],
        'expected_values' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Empty when the record type only has to exist'],
      ],
    ],
    'DomainTrustProfile' => [
      'type' => 'object',
      'properties' => [
        'id' => ['type' => 'integer'], 'name' => ['type' => 'string'],
        'summary' => ['type' => 'string', 'nullable' => true, 'description' => 'Each CA\'s name and expiry - never the certificates'],
        'used_by' => ['type' => 'integer', 'nullable' => true, 'description' => 'How many endpoints use it'],
        'updated_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
      ],
    ],
    'DomainHistoryEntry' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'field' => 
        array (
          'type' => 'string',
        ),
        'old_value' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'new_value' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'source' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'app',
            1 => 'api',
            2 => 'lookup',
            3 => 'check',
            4 => 'monitor',
            5 => 'import',
          ),
        ),
        'analyst' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'DomainStatus' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'colour' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'alerts_enabled' => 
        array (
          'type' => 'boolean',
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
        'display_order' => 
        array (
          'type' => 'integer',
        ),
      ),
    ),
    'DomainRegistrarAccount' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'account_name' => 
        array (
          'type' => 'string',
        ),
        'account_reference' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'login_url' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'two_factor_holder' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'registrar' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'owner' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'company' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'domain_count' => 
        array (
          'type' => 'integer',
        ),
      ),
    ),
    'DeleteAck' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
          'description' => 'The id from the path. The router casts every path segment to an integer before the handler runs, so it is a number.',
        ),
        'deleted' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'Form' => 
    array (
      'type' => 'object',
      'description' => 'A form with its full field definitions — returned by get/create/update/version-create.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
        'version' => 
        array (
          '$ref' => '#/components/schemas/FormVersionInfo',
        ),
        'field_count' => 
        array (
          'type' => 'integer',
        ),
        'submission_count' => 
        array (
          'type' => 'integer',
        ),
        'created_by' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'modified_by' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'modified_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'catalogue_summary' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'GH #348: the catalogue card\'s one line (plain text, up to 255 characters).',
        ),
        'catalogue_price' => 
        array (
          'type' => 'number',
          'nullable' => true,
          'description' => 'The catalogue price; null = no price, 0 = Free.',
        ),
        'catalogue_currency' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'ISO 4217 code; null = the install\'s currency.',
        ),
        'catalogue_price_period' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'enum' => 
          array (
            0 => 'once',
            1 => 'month',
          ),
          'description' => 'once or month; null when there is no price.',
        ),
        'catalogue_has_image' => 
        array (
          'type' => 'boolean',
          'description' => 'Whether the card has a picture (set in the form editor; the API does not upload one).',
        ),
        'fields' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/FormField',
          ),
        ),
      ),
    ),
    'FormDeleted' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'deleted' => 
        array (
          'type' => 'boolean',
        ),
        'versions_deleted' => 
        array (
          'type' => 'integer',
          'description' => 'Count of version rows removed — 1 unless ?chain=true wiped the whole chain.',
        ),
      ),
    ),
    'FormField' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'config' => ['type' => 'object', 'nullable' => true, 'additionalProperties' => true, 'description' => 'The field type\'s own settings (options, date_mode, a table\'s columns...) - keys depend on the type'],   // 5.2.0 docs tidy
        'id' => 
        array (
          'type' => 'integer',
        ),
        'field_type' => 
        array (
          'type' => 'string',
          'description' => 'One of: text, textarea, email, number, checkbox, checkboxes, dropdown, radio.',
        ),
        'label' => 
        array (
          'type' => 'string',
        ),
        'options' => 
        array (
          'nullable' => true,
          'description' => 'Array of choice labels for dropdown / radio / checkboxes fields; null for other field types (loosely typed — falls back to the raw stored string if it is not valid JSON).',
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'is_required' => 
        array (
          'type' => 'boolean',
        ),
        'sort_order' => 
        array (
          'type' => 'integer',
        ),
      ),
    ),
    'FormSubmission' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'form' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'title' => 
            array (
              'type' => 'string',
            ),
          ),
        ),
        'submitted_by' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'submitted_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'answers' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/FormSubmissionAnswer',
          ),
        ),
      ),
    ),
    'FormSubmissionAnswer' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'field_id' => 
        array (
          'type' => 'integer',
        ),
        'label' => 
        array (
          'type' => 'string',
        ),
        'field_type' => 
        array (
          'type' => 'string',
        ),
        'value' => 
        array (
          'description' => 'Polymorphic value, typed per the field or property definition.',
        ),
      ),
    ),
    'FormSubmissionDeleted' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'deleted' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'FormSummary' => 
    array (
      'type' => 'object',
      'description' => 'A form without its field definitions — used by list endpoints (GET /forms, GET /forms/{id}/versions).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
        'version' => 
        array (
          '$ref' => '#/components/schemas/FormVersionInfo',
        ),
        'field_count' => 
        array (
          'type' => 'integer',
        ),
        'submission_count' => 
        array (
          'type' => 'integer',
        ),
        'created_by' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'modified_by' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'modified_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'catalogue_summary' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'GH #348: the catalogue card\'s one line (plain text, up to 255 characters).',
        ),
        'catalogue_price' => 
        array (
          'type' => 'number',
          'nullable' => true,
          'description' => 'The catalogue price; null = no price, 0 = Free.',
        ),
        'catalogue_currency' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'ISO 4217 code; null = the install\'s currency.',
        ),
        'catalogue_price_period' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'enum' => 
          array (
            0 => 'once',
            1 => 'month',
          ),
          'description' => 'once or month; null when there is no price.',
        ),
        'catalogue_has_image' => 
        array (
          'type' => 'boolean',
          'description' => 'Whether the card has a picture (set in the form editor; the API does not upload one).',
        ),
      ),
    ),
    'FormVersionInfo' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'number' => 
        array (
          'type' => 'integer',
        ),
        'parent_form_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'is_current' => 
        array (
          'type' => 'boolean',
          'description' => 'True when this row is the chain leaf (editable); false for frozen historical versions.',
        ),
      ),
    ),
    'IdNameRef' => 
    array (
      'type' => 'object',
      'nullable' => true,
      'description' => 'Common lookup shape: {id, name}. Null when the ticket has no value set for this field.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'KnowledgeAccess' => [
      'type' => 'object', 'required' => ['is_restricted', 'inherits', 'entries'],
      'properties' => [
        'is_restricted' => ['type' => 'boolean'], 'inherits' => ['type' => 'boolean'],
        'entries' => ['type' => 'array', 'items' => ['type' => 'object',
          'required' => ['principal_type', 'principal_id'], 'additionalProperties' => false,
          'properties' => ['principal_type' => ['type' => 'string', 'enum' => ['analyst', 'team', 'user', 'user_group']],
            'principal_id' => ['type' => 'integer', 'minimum' => 1]]]],
        'revision' => ['type' => 'string', 'readOnly' => true],
        'permission_model' => ['type' => 'string', 'enum' => ['containers', 'filing'], 'readOnly' => true],
      ],
    ],
    'KnowledgeFolder' => [
      'type' => 'object', 'required' => ['id', 'parent_id', 'name', 'tenant_id', 'revision'],
      'properties' => ['id' => ['type' => 'integer'], 'parent_id' => ['type' => 'integer', 'nullable' => true],
        'name' => ['type' => 'string'], 'tenant_id' => ['type' => 'integer', 'nullable' => true],
        'revision' => ['type' => 'string'], 'detached' => ['type' => 'boolean'], 'replayed' => ['type' => 'boolean']],
    ],
    'KnowledgeImage' => [
      'type' => 'object', 'required' => ['id', 'article_id', 'filename', 'mime_type', 'size_bytes', 'sha256', 'url'],
      'properties' => ['id' => ['type' => 'integer'], 'article_id' => ['type' => 'integer'],
        'filename' => ['type' => 'string'], 'mime_type' => ['type' => 'string'], 'size_bytes' => ['type' => 'integer'],
        'sha256' => ['type' => 'string'], 'url' => ['type' => 'string'], 'replayed' => ['type' => 'boolean']],
    ],
    // GH #416: a document on a Knowledge article - metadata only; the bytes come from content_url (documents.download).
    'KnowledgeDocument' => [
      'type' => 'object', 'required' => ['id', 'article_id', 'kind', 'title', 'show_in_help_centre', 'content_url'],
      'properties' => [
        'id' => ['type' => 'integer'], 'article_id' => ['type' => 'integer'],
        'kind' => ['type' => 'string', 'enum' => ['file', 'link', 'files'], 'description' => 'file = a file FreeITSM holds; link = an external URL; files = a file kept in Files, opened through Files.'],
        'title' => ['type' => 'string'], 'description' => ['type' => 'string', 'nullable' => true],
        'filename' => ['type' => 'string', 'nullable' => true], 'mime_type' => ['type' => 'string', 'nullable' => true],
        'size_bytes' => ['type' => 'integer', 'nullable' => true], 'sha256' => ['type' => 'string', 'nullable' => true],
        'external_url' => ['type' => 'string', 'nullable' => true],
        'show_in_help_centre' => ['type' => 'boolean', 'description' => 'Offered to customers in the Help Centre on THIS article (once it is published, customer-facing and theirs).'],
        'client_reference' => ['type' => 'string', 'nullable' => true, 'description' => 'The key\'s analyst\'s own reference that added it to this article; null otherwise.'],
        'uploaded_by' => ['type' => 'object', 'nullable' => true, 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string', 'nullable' => true]]],
        'uploaded_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
        'url' => ['type' => 'string', 'nullable' => true, 'description' => 'For the article\'s HTML: re-checks the signed-in analyst or portal user against this article on every request. Null for a link or a file in Files.'],
        'content_url' => ['type' => 'string'],
        'article_revision' => ['type' => 'string', 'description' => 'On a write: the article\'s revision after it.'],
        'replayed' => ['type' => 'boolean', 'description' => 'On POST: true when client_reference returned an earlier upload.'],
        'changed' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['title', 'description', 'show_in_help_centre']], 'description' => 'On PATCH: what changed.'],
      ],
    ],
    // GH #416 / #417: a file sent in pieces, waiting for its hand-over.
    'Upload' => [
      'type' => 'object', 'required' => ['upload_id', 'purpose', 'filename', 'size', 'received', 'complete', 'chunk_bytes', 'expires_at'],
      'properties' => [
        'upload_id' => ['type' => 'string', 'pattern' => '^u_[0-9a-f]{32}$'],
        'purpose' => ['type' => 'string', 'enum' => ['knowledge_image', 'knowledge_document']],
        'filename' => ['type' => 'string'], 'size' => ['type' => 'integer'],
        'received' => ['type' => 'integer', 'description' => 'Bytes arrived so far: the offset of the next piece.'],
        'complete' => ['type' => 'boolean'],
        'sha256' => ['type' => 'string', 'nullable' => true, 'description' => 'The assembled file\'s, once complete.'],
        'chunk_bytes' => ['type' => 'integer', 'description' => 'The largest piece this server takes.'],
        'expires_at' => ['type' => 'string', 'format' => 'date-time', 'description' => '24 hours after the last piece - or after the hand-over, once used.'],
        'used' => ['type' => 'object', 'nullable' => true, 'description' => 'What the upload became, once handed over.', 'properties' => [
          'parent_id' => ['type' => 'integer', 'description' => 'The article it was handed to.'],
          'object_id' => ['type' => 'integer', 'description' => 'The picture or document it became.'],
          'at' => ['type' => 'string', 'format' => 'date-time']]],
      ],
    ],
    'UploadLimits' => [
      'type' => 'object', 'required' => ['chunk_bytes', 'max_unfinished', 'expires_after_hours', 'purposes'],
      'properties' => [
        'chunk_bytes' => ['type' => 'integer', 'description' => '4 MiB, or less where PHP\'s post_max_size is smaller. Any piece up to this size is fine.'],
        'max_unfinished' => ['type' => 'integer', 'description' => 'Uploads one key may have that are not handed over yet, finished or not.'],
        'expires_after_hours' => ['type' => 'integer'],
        'purposes' => ['type' => 'object', 'additionalProperties' => ['type' => 'object', 'required' => ['max_bytes', 'formats'], 'properties' => [
          'max_bytes' => ['type' => 'integer'],
          'formats' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['extension', 'mime_types'], 'properties' => [
            'extension' => ['type' => 'string'], 'mime_types' => ['type' => 'array', 'items' => ['type' => 'string']]]]]]]],
      ],
    ],
    'UploadDeleted' => [
      'type' => 'object', 'required' => ['upload_id', 'deleted'],
      'properties' => ['upload_id' => ['type' => 'string'], 'deleted' => ['type' => 'boolean']],
    ],
    'KnowledgeDocumentRemoved' => [
      'type' => 'object', 'required' => ['id', 'article_id', 'removed', 'document_deleted', 'article_revision'],
      'properties' => [
        'id' => ['type' => 'integer'], 'article_id' => ['type' => 'integer'], 'removed' => ['type' => 'boolean'],
        'document_deleted' => ['type' => 'boolean', 'description' => 'True when that was its last link, so the document is deleted as in the app.'],
        'article_revision' => ['type' => 'string'],
      ],
    ],
    'KnowledgeImageConstraints' => [
      'type' => 'object', 'description' => 'GH #417: the image size limit and formats in force on this install.',
      'required' => ['max_bytes', 'default_max_bytes', 'max_base64_length', 'encoding', 'formats', 'request_max_bytes', 'within_server_limits'],
      'properties' => [
        'max_bytes' => ['type' => 'integer', 'description' => 'Largest decoded image accepted, chosen by an administrator.'],
        'default_max_bytes' => ['type' => 'integer', 'description' => 'The limit when no administrator has chosen one (10 MiB).'],
        'max_base64_length' => ['type' => 'integer', 'description' => 'Longest content_base64 accepted - base64 is about a third larger than the image.'],
        'encoding' => ['type' => 'string', 'enum' => ['base64']],
        'formats' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['extension', 'mime_types'], 'properties' => [
          'extension' => ['type' => 'string'], 'mime_types' => ['type' => 'array', 'items' => ['type' => 'string']]]]],
        'request_max_bytes' => ['type' => 'integer', 'nullable' => true, 'description' => 'PHP post_max_size in bytes; null when PHP sets none. A request above it is still read, but PHP warns on each one. A web server or proxy in front may set a lower limit this cannot see.'],
        'within_server_limits' => ['type' => 'boolean', 'description' => 'False when PHP\'s post_max_size or memory_limit is too small for an image of max_bytes.'],
      ],
    ],
    'KnowledgeArticleWrite' => [
      'type' => 'object', 'additionalProperties' => false,
      'properties' => [
        'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
        'body_html' => ['type' => 'string'], 'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
        'owner_id' => ['type' => 'integer', 'nullable' => true, 'minimum' => 1],
        'next_review_date' => ['type' => 'string', 'format' => 'date', 'nullable' => true],
        'tenant_id' => ['type' => 'integer', 'nullable' => true, 'minimum' => 1],
        'folder_id' => ['type' => 'integer', 'nullable' => true, 'minimum' => 1],
        'audience' => ['type' => 'string', 'enum' => ['internal', 'customer', 'public']],
        'classification_id' => ['type' => 'integer', 'nullable' => true, 'minimum' => 1, 'description' => 'GH #640: a classification offered in Knowledge -> Settings (or the one it already has); null = none.'],
        'is_published' => ['type' => 'boolean'], 'save_as_version' => ['type' => 'boolean'],
        'access' => ['$ref' => '#/components/schemas/KnowledgeAccess'],
        'processing' => ['type' => 'string', 'enum' => ['normal', 'suppress']],
        'client_reference' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
        'expected_revision' => ['type' => 'string', 'pattern' => '^[0-9a-f]{64}$'],
        'required_image_ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1]],
      ],
    ],
    'KnowledgeArticle' =>
    array (
      'type' => 'object',
      'description' => 'The full article as returned by get/create/update/restore — full HTML body instead of a preview.',
      'required' =>
      array (
        0 => 'id',
        1 => 'title',
        2 => 'tags',
        3 => 'author',
        4 => 'owner',
        5 => 'version',
        6 => 'view_count',
        7 => 'next_review_date',
        8 => 'company',
        9 => 'audience',
        10 => 'is_archived',
        11 => 'created_at',
        12 => 'modified_at',
        13 => 'body_html',
        14 => 'has_embedding',
      ),
      'properties' => 
      array (
        'tenant_id' => ['type' => 'integer', 'nullable' => true],
        'folder_id' => ['type' => 'integer', 'nullable' => true],
        'classification' => ['type' => 'object', 'nullable' => true, 'description' => 'GH #640: its information classification - a label, never a permission. Null when unclassified.', 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string']]],
        'is_published' => ['type' => 'boolean'],
        'revision' => ['type' => 'string', 'pattern' => '^[0-9a-f]{64}$'],
        'replayed' => ['type' => 'boolean'],
        'processing' => ['type' => 'object', 'properties' => [
            'search' => ['type' => 'string', 'enum' => ['indexed', 'unavailable', 'failed', 'not_repeated']],
            'ai' => ['type' => 'string', 'enum' => ['generated', 'not_configured', 'failed', 'suppressed', 'not_repeated']],
            'workflows' => ['type' => 'string', 'enum' => ['dispatched', 'not_applicable', 'failed', 'suppressed', 'not_repeated']],
        ]],
        'id' => 
        array (
          'type' => 'integer',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'tags' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'author' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'owner' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
          ),
        ),
        'version' => 
        array (
          'type' => 'integer',
        ),
        'view_count' => 
        array (
          'type' => 'integer',
        ),
        'next_review_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'company' => 
        array (
          'type' => 'object',
          'description' => 'The company that owns this article. null = shared with every company.',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'audience' => 
        array (
          'type' => 'string',
          'description' => 'Who may read the article. internal = analysts only; customer = also signed-in self-service users; public = also anonymous web chat visitors.',
          'enum' => 
          array (
            0 => 'internal',
            1 => 'customer',
            2 => 'public',
          ),
        ),
        'is_archived' => 
        array (
          'type' => 'boolean',
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'modified_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'body_html' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'Raw TinyMCE HTML, stored and returned verbatim.',
        ),
        'has_embedding' => 
        array (
          'type' => 'boolean',
          'description' => 'Whether a search embedding has been generated (requires the module\'s OpenAI key to be configured).',
        ),
        'archived_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
          'description' => 'Only present when is_archived is true.',
        ),
        'archived_by' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'Only present when is_archived is true.',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
          ),
        ),
      ),
    ),
    'KnowledgeArticleArchiveAck' => 
    array (
      'type' => 'object',
      'description' => 'Acknowledgement for moving an article to the recycle bin.',
      'required' => 
      array (
        0 => 'id',
        1 => 'archived',
      ),
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'archived' => 
        array (
          'type' => 'boolean',
          'example' => true,
        ),
      ),
    ),
    'KnowledgeArticlePurgeAck' => 
    array (
      'type' => 'object',
      'description' => 'Acknowledgement for permanently deleting an archived article.',
      'required' => 
      array (
        0 => 'id',
        1 => 'deleted',
      ),
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'deleted' => 
        array (
          'type' => 'boolean',
          'example' => true,
        ),
      ),
    ),
    'KnowledgeArticleSummary' =>
    array (
      'type' => 'object',
      'description' => 'A knowledge article as returned by the list/search endpoint — a preview instead of the full body.',
      'required' =>
      array (
        0 => 'id',
        1 => 'title',
        2 => 'tags',
        3 => 'author',
        4 => 'owner',
        5 => 'version',
        6 => 'view_count',
        7 => 'next_review_date',
        8 => 'company',
        9 => 'audience',
        10 => 'is_archived',
        11 => 'created_at',
        12 => 'modified_at',
        13 => 'preview',
      ),
      'properties' => 
      array (
        'tenant_id' => ['type' => 'integer', 'nullable' => true],
        'folder_id' => ['type' => 'integer', 'nullable' => true],
        'classification' => ['type' => 'object', 'nullable' => true, 'description' => 'GH #640: its information classification - a label, never a permission. Null when unclassified.', 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string']]],
        'is_published' => ['type' => 'boolean'],
        'id' => 
        array (
          'type' => 'integer',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'tags' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'author' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'owner' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'version' => 
        array (
          'type' => 'integer',
        ),
        'view_count' => 
        array (
          'type' => 'integer',
        ),
        'next_review_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'company' => 
        array (
          'type' => 'object',
          'description' => 'The company that owns this article. null = shared with every company.',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'audience' => 
        array (
          'type' => 'string',
          'description' => 'Who may read the article. internal = analysts only; customer = also signed-in self-service users; public = also anonymous web chat visitors.',
          'enum' => 
          array (
            0 => 'internal',
            1 => 'customer',
            2 => 'public',
          ),
        ),
        'is_archived' => 
        array (
          'type' => 'boolean',
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'modified_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'preview' => 
        array (
          'type' => 'string',
          'description' => 'Plain-text excerpt of the body, tags stripped, truncated to 300 characters.',
        ),
        'archived_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
          'description' => 'Only present when is_archived is true.',
        ),
        'archived_by' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'Only present when is_archived is true.',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
          ),
        ),
      ),
    ),
    'KnowledgeArticleVersion' => 
    array (
      'type' => 'object',
      'description' => 'A version-history entry as returned by the list endpoint (no body).',
      'required' => 
      array (
        0 => 'version',
        1 => 'title',
        2 => 'saved_by',
        3 => 'saved_at',
      ),
      'properties' => 
      array (
        'version' => 
        array (
          'type' => 'integer',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'saved_by' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'saved_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'KnowledgeArticleVersionDetail' => 
    array (
      'type' => 'object',
      'description' => 'A single version snapshot with its full HTML body.',
      'required' => 
      array (
        0 => 'version',
        1 => 'title',
        2 => 'body_html',
        3 => 'saved_by',
        4 => 'saved_at',
      ),
      'properties' => 
      array (
        'version' => 
        array (
          'type' => 'integer',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'body_html' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'saved_by' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
          ),
        ),
        'saved_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'KnowledgeTag' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'article_count' => 
        array (
          'type' => 'integer',
        ),
      ),
    ),
    'LookupIdNameActive' => 
    array (
      'type' => 'object',
      'description' => 'A simple tenant-overridable lookup item (GET /ticket-types, GET /origins).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'LookupRef' => 
    array (
      'type' => 'object',
      'nullable' => true,
      'description' => 'A referenced lookup row rendered as {id, name}; null when unset.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
          'example' => 1,
        ),
        'name' => 
        array (
          'type' => 'string',
          'example' => 'Acme Print Ltd',
          'nullable' => true,
        ),
      ),
      'required' => 
      array (
        0 => 'id',
        1 => 'name',
      ),
    ),
    'LookupWithDescription' => 
    array (
      'type' => 'object',
      'description' => 'A lookup item with an optional description, shared by several small reference lists (departments, asset types/statuses, change categories, contract/payment/supplier lookups).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'MorningCheck' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
        'sort_order' => 
        array (
          'type' => 'integer',
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'modified_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'MorningCheckBoard' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'date' => 
        array (
          'type' => 'string',
          'description' => 'Bare YYYY-MM-DD — defaults to server-local today.',
        ),
        'checks' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/MorningCheckBoardRow',
          ),
        ),
      ),
    ),
    'MorningCheckBoardResult' => 
    array (
      'type' => 'object',
      'nullable' => true,
      'description' => 'Null when this check has no result recorded for the board date yet.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'status' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'label' => 
            array (
              'type' => 'string',
            ),
            'colour' => 
            array (
              'type' => 'string',
            ),
          ),
        ),
        'is_orphan' => 
        array (
          'type' => 'boolean',
        ),
        'orphan_label' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'notes' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'MorningCheckBoardRow' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'sort_order' => 
        array (
          'type' => 'integer',
        ),
        'result' => 
        array (
          '$ref' => '#/components/schemas/MorningCheckBoardResult',
        ),
      ),
    ),
    'MorningCheckDeleted' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'deleted' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'MorningCheckResult' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'check' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
          ),
        ),
        'date' => 
        array (
          'type' => 'string',
          'description' => 'Bare YYYY-MM-DD (no time component).',
        ),
        'status' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'Null when the result has no resolvable status (see is_orphan).',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'label' => 
            array (
              'type' => 'string',
            ),
            'colour' => 
            array (
              'type' => 'string',
            ),
          ),
        ),
        'is_orphan' => 
        array (
          'type' => 'boolean',
          'description' => 'True when the status this result was saved against has since been deleted.',
        ),
        'orphan_label' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'The original status label snapshot, present only when is_orphan is true.',
        ),
        'notes' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'created_by' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'modified_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'MorningCheckStatus' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'label' => 
        array (
          'type' => 'string',
        ),
        'colour' => 
        array (
          'type' => 'string',
        ),
        'requires_notes' => 
        array (
          'type' => 'boolean',
        ),
        'sort_order' => 
        array (
          'type' => 'integer',
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'NamedRef' => 
    array (
      'type' => 'object',
      'nullable' => true,
      'description' => 'A lightweight id/name reference to a lookup row. Null when unset.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'NetworkBranding' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'header' => 
        array (
          '$ref' => '#/components/schemas/NetworkBrandingSlot',
        ),
        'footer' => 
        array (
          '$ref' => '#/components/schemas/NetworkBrandingSlot',
        ),
      ),
    ),
    'NetworkBrandingSlot' => 
    array (
      'type' => 'object',
      'description' => 'One header/footer band. Each slot is null = inherit the org-wide branding default.',
      'properties' => 
      array (
        'left' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'center' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'right' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'NetworkConnector' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'from' => 
        array (
          '$ref' => '#/components/schemas/NetworkConnectorEndpoint',
        ),
        'to' => 
        array (
          '$ref' => '#/components/schemas/NetworkConnectorEndpoint',
        ),
        'relationship' => 
        array (
          '$ref' => '#/components/schemas/NetworkRelationshipRef',
        ),
        'label' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'line_style' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'solid',
            1 => 'dashed',
            2 => 'dotted',
          ),
        ),
        'style' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'GH #433: colour, width, arrowStart / arrowEnd (none, arrow, open, diamond, circle), routing (straight, elbow, curved). Null = the normal look.',
          'additionalProperties' => true,
        ),
      ),
    ),
    'NetworkConnectorDeleteAck' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'deleted' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'NetworkConnectorEndpoint' => 
    array (
      'type' => 'object',
      'description' => 'One end of a connector: a node (node_id, object_id, object_name) or, since GH #433, a shape (shape_uid). The other fields are null.',
      'properties' => 
      array (
        'node_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'object_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'object_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'shape_uid' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'GH #433: the uid of the shape this end is on.',
        ),
      ),
    ),
    'NetworkDiagram' => 
    array (
      'description' => 'A fully hydrated diagram version: metadata, print/branding settings, every node and connector, and computed layout metadata.',
      'allOf' => 
      array (
        0 => 
        array (
          '$ref' => '#/components/schemas/NetworkDiagramSummary',
        ),
        1 => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'paper' => 
            array (
              '$ref' => '#/components/schemas/NetworkPaper',
            ),
            'branding' => 
            array (
              '$ref' => '#/components/schemas/NetworkBranding',
            ),
            'nodes' => 
            array (
              'type' => 'array',
              'items' => 
              array (
                '$ref' => '#/components/schemas/NetworkNode',
              ),
            ),
            'connectors' => 
            array (
              'type' => 'array',
              'items' => 
              array (
                '$ref' => '#/components/schemas/NetworkConnector',
              ),
            ),
            'shapes' => 
            array (
              'type' => 'array',
              'items' => 
              array (
                '$ref' => '#/components/schemas/NetworkShape',
              ),
            ),
            'pages' => 
            array (
              'type' => 'array',
              'items' => 
              array (
                '$ref' => '#/components/schemas/NetworkPage',
              ),
            ),
            'layers' => 
            array (
              'type' => 'array',
              'items' => 
              array (
                '$ref' => '#/components/schemas/NetworkLayer',
              ),
            ),
            'related_article_ids' => 
            array (
              'type' => 'array',
              'description' => 'GH #433: Knowledge articles related to the whole diagram (ids only).',
              'items' => 
              array (
                'type' => 'integer',
              ),
            ),
            'layout' => 
            array (
              '$ref' => '#/components/schemas/NetworkLayout',
            ),
            'id' => 
            array (
              'type' => 'integer',
            ),
            'title' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'description' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'version_label' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'parent_diagram_id' => 
            array (
              'type' => 'integer',
              'nullable' => true,
            ),
            'is_current' => 
            array (
              'type' => 'boolean',
            ),
            'created_by' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'name' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'created_at' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'updated_at' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'node_count' => 
            array (
              'type' => 'integer',
            ),
            'connector_count' => 
            array (
              'type' => 'integer',
            ),
          ),
        ),
      ),
    ),
    'NetworkDiagramAuthor' => 
    array (
      'type' => 'object',
      'nullable' => true,
      'description' => 'The analyst who created this diagram version (null if the creating key/analyst no longer exists).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
      ),
    ),
    'NetworkDiagramDeleteAck' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'deleted' => 
        array (
          'type' => 'boolean',
        ),
        'versions_deleted' => 
        array (
          'type' => 'integer',
          'description' => '1 unless ?chain=true, in which case every version in the chain.',
        ),
      ),
    ),
    'NetworkDiagramSummary' => 
    array (
      'type' => 'object',
      'description' => 'A diagram version without its contents (list / version-chain rows).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'version_label' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'parent_diagram_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
          'description' => 'Null for the root version of the chain.',
        ),
        'is_current' => 
        array (
          'type' => 'boolean',
          'description' => 'true when this version has no children — the only editable version.',
        ),
        'created_by' => 
        array (
          '$ref' => '#/components/schemas/NetworkDiagramAuthor',
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'updated_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'node_count' => 
        array (
          'type' => 'integer',
        ),
        'connector_count' => 
        array (
          'type' => 'integer',
        ),
        'paper' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'size' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'orientation' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'branding' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'header' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'left' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'center' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'right' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'footer' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'left' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'center' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'right' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
          ),
        ),
        'nodes' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'object',
            'nullable' => true,
            'properties' => 
            array (
              'id' => 
              array (
                'type' => 'integer',
              ),
              'x' => 
              array (
                'type' => 'integer',
              ),
              'y' => 
              array (
                'type' => 'integer',
              ),
              'size' => 
              array (
                'type' => 'string',
                'nullable' => true,
              ),
              'size_px' => 
              array (
                'type' => 'integer',
              ),
              'icon' => 
              array (
                'type' => 'string',
                'nullable' => true,
              ),
              'icon_override' => 
              array (
                'type' => 'string',
                'nullable' => true,
              ),
              'object' => 
              array (
                'type' => 'object',
                'nullable' => true,
                'properties' => 
                array (
                  'id' => 
                  array (
                    'type' => 'integer',
                  ),
                  'name' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                  'is_planned' => 
                  array (
                    'type' => 'boolean',
                  ),
                  'class' => 
                  array (
                    'type' => 'object',
                    'nullable' => true,
                    'properties' => 
                    array (
                      'id' => 
                      array (
                        'type' => 'integer',
                      ),
                      'name' => 
                      array (
                        'type' => 'string',
                        'nullable' => true,
                      ),
                      'icon' => 
                      array (
                        'type' => 'string',
                        'nullable' => true,
                      ),
                    ),
                  ),
                ),
              ),
            ),
          ),
        ),
        'connectors' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'object',
            'nullable' => true,
            'properties' => 
            array (
              'id' => 
              array (
                'type' => 'integer',
              ),
              'from' => 
              array (
                'type' => 'object',
                'nullable' => true,
                'properties' => 
                array (
                  'node_id' => 
                  array (
                    'type' => 'integer',
                  ),
                  'object_id' => 
                  array (
                    'type' => 'integer',
                  ),
                  'object_name' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
              ),
              'to' => 
              array (
                'type' => 'object',
                'nullable' => true,
                'properties' => 
                array (
                  'node_id' => 
                  array (
                    'type' => 'integer',
                  ),
                  'object_id' => 
                  array (
                    'type' => 'integer',
                  ),
                  'object_name' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
              ),
              'relationship' => 
              array (
                'type' => 'object',
                'nullable' => true,
                'properties' => 
                array (
                  'id' => 
                  array (
                    'type' => 'integer',
                  ),
                  'verb' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                  'inverse_verb' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
              ),
              'label' => 
              array (
                'type' => 'string',
                'nullable' => true,
              ),
              'line_style' => 
              array (
                'type' => 'string',
                'nullable' => true,
              ),
            ),
          ),
        ),
        'layout' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'bounds' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'min_x' => 
                array (
                  'type' => 'integer',
                ),
                'min_y' => 
                array (
                  'type' => 'integer',
                ),
                'max_x' => 
                array (
                  'type' => 'integer',
                ),
                'max_y' => 
                array (
                  'type' => 'integer',
                ),
              ),
            ),
            'width' => 
            array (
              'type' => 'integer',
            ),
            'height' => 
            array (
              'type' => 'integer',
            ),
            'node_sizes_px' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'small' => 
                array (
                  'type' => 'integer',
                ),
                'medium' => 
                array (
                  'type' => 'integer',
                ),
                'large' => 
                array (
                  'type' => 'integer',
                ),
                'marker' => 
                array (
                  'type' => 'integer',
                ),
              ),
            ),
          ),
        ),
      ),
    ),
    'NetworkLayer' => 
    array (
      'type' => 'object',
      'description' => 'GH #433: one layer of one page.',
      'properties' => 
      array (
        'page_key' => 
        array (
          'type' => 'integer',
        ),
        'layer_key' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'sort' => 
        array (
          'type' => 'integer',
        ),
        'visible' => 
        array (
          'type' => 'boolean',
        ),
        'locked' => 
        array (
          'type' => 'boolean',
        ),
        'is_background' => 
        array (
          'type' => 'boolean',
          'description' => 'The background layer of its page (discussion #434): at most one per page, kept at the bottom. Its picture is an icon shape on it.',
        ),
      ),
    ),
    'NetworkLayout' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'bounds' => 
        array (
          '$ref' => '#/components/schemas/NetworkLayoutBounds',
        ),
        'width' => 
        array (
          'type' => 'integer',
          'description' => '0 when the diagram has no nodes.',
        ),
        'height' => 
        array (
          'type' => 'integer',
          'description' => '0 when the diagram has no nodes.',
        ),
        'node_sizes_px' => 
        array (
          '$ref' => '#/components/schemas/NetworkNodeSizesPx',
        ),
      ),
    ),
    'NetworkLayoutBounds' => 
    array (
      'type' => 'object',
      'nullable' => true,
      'description' => 'The canvas bounding box in raw x/y units (top-left origin per node, expanded by each node\'s pixel size). Null when the diagram has no nodes.',
      'properties' => 
      array (
        'min_x' => 
        array (
          'type' => 'integer',
        ),
        'min_y' => 
        array (
          'type' => 'integer',
        ),
        'max_x' => 
        array (
          'type' => 'integer',
        ),
        'max_y' => 
        array (
          'type' => 'integer',
        ),
      ),
    ),
    'NetworkNode' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'x' => 
        array (
          'type' => 'integer',
        ),
        'y' => 
        array (
          'type' => 'integer',
        ),
        'size' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'small',
            1 => 'medium',
            2 => 'large',
            3 => 'marker',
          ),
        ),
        'size_px' => 
        array (
          'type' => 'integer',
          'description' => 'Pixel footprint for this size class (small=40, medium=56, large=80, marker=16 - a coloured dot in place of the icon).',
        ),
        'icon' => 
        array (
          'type' => 'string',
          'description' => 'What actually renders: icon_override, else the class\'s icon, else \'box\'.',
        ),
        'icon_override' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'colour_override' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'GH #433: the node\'s own colour, #rrggbb. Null = the class look.',
        ),
        'w' => 
        array (
          'type' => 'integer',
          'nullable' => true,
          'description' => 'GH #433: box width in px (20-2000). Null = automatic.',
        ),
        'h' => 
        array (
          'type' => 'integer',
          'nullable' => true,
          'description' => 'GH #433: box height in px (20-2000). Null = automatic.',
        ),
        'style' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'GH #433: the look - fill, fillColour, strokeColour, strokeWidth, opacity, shadow, rounded, font, fontSize, fontColour, bold, italic, underline, align, valign. Null = the normal look.',
          'additionalProperties' => true,
        ),
        'page_key' => 
        array (
          'type' => 'integer',
          'description' => 'GH #433: which page (see pages) the node is on.',
        ),
        'layer_key' => 
        array (
          'type' => 'integer',
          'description' => 'GH #433: which layer of that page.',
        ),
        'group_key' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'GH #433: items with the same group_key move and select together.',
        ),
        'article_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
          'description' => 'GH #433: a Knowledge article the node links to (id only).',
        ),
        'object' => 
        array (
          '$ref' => '#/components/schemas/NetworkNodeObject',
        ),
      ),
    ),
    'NetworkNodeClass' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'icon' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'The class\'s default icon key (null if the class has none set).',
        ),
      ),
    ),
    'NetworkNodeDeleteAck' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'deleted' => 
        array (
          'type' => 'boolean',
        ),
        'connectors_deleted' => 
        array (
          'type' => 'integer',
          'description' => 'How many connectors touching this node were removed with it.',
        ),
      ),
    ),
    'NetworkNodeObject' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'is_planned' => 
        array (
          'type' => 'boolean',
        ),
        'class' => 
        array (
          '$ref' => '#/components/schemas/NetworkNodeClass',
        ),
        'properties' => 
        array (
          'type' => 'array',
          'description' => 'Only present when the diagram was fetched with ?include_properties=true.',
          'items' => 
          array (
            '$ref' => '#/components/schemas/NetworkObjectProperty',
          ),
        ),
      ),
    ),
    'NetworkNodeSizesPx' => 
    array (
      'type' => 'object',
      'description' => 'Pixel footprint for each node size class.',
      'properties' => 
      array (
        'small' => 
        array (
          'type' => 'integer',
          'example' => 40,
        ),
        'medium' => 
        array (
          'type' => 'integer',
          'example' => 56,
        ),
        'large' => 
        array (
          'type' => 'integer',
          'example' => 80,
        ),
        'marker' => 
        array (
          'type' => 'integer',
          'example' => 16,
        ),
      ),
    ),
    'NetworkObjectProperty' => 
    array (
      'type' => 'object',
      'description' => 'One typed CI property value (only present when a node was fetched with ?include_properties=true).',
      'properties' => 
      array (
        'property_key' => 
        array (
          'type' => 'string',
        ),
        'label' => 
        array (
          'type' => 'string',
        ),
        'type' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'text',
            1 => 'dropdown',
            2 => 'number',
            3 => 'date',
            4 => 'boolean',
            5 => 'object_ref',
            6 => 'person',
            7 => 'analyst',
            8 => 'team',
            9 => 'location',
            10 => 'company',
            11 => 'supplier',
            12 => 'contract',
          ),
        ),
        'value' => 
        array (
          'description' => 'Polymorphic value, typed per the field or property definition.',
        ),
      ),
    ),
    'NetworkPage' => 
    array (
      'type' => 'object',
      'description' => 'GH #433: one page (tab) of a diagram.',
      'properties' => 
      array (
        'page_key' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'sort' => 
        array (
          'type' => 'integer',
        ),
      ),
    ),
    'NetworkPaper' => 
    array (
      'type' => 'object',
      'description' => 'Print layout. Both fields null = no paper overlay in the editor.',
      'properties' => 
      array (
        'size' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'enum' => 
          array (
            0 => 'A4',
            1 => 'A3',
            2 => 'A2',
            3 => 'Letter',
            4 => 'Tabloid',
            5 => NULL,
          ),
        ),
        'orientation' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'enum' => 
          array (
            0 => 'portrait',
            1 => 'landscape',
            2 => NULL,
          ),
        ),
      ),
    ),
    'NetworkRelationshipRef' => 
    array (
      'type' => 'object',
      'nullable' => true,
      'description' => 'The CMDB relationship this connector represents, if any.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'verb' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'Null if the underlying CMDB relationship was since deleted.',
        ),
        'inverse_verb' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'NetworkShape' => 
    array (
      'type' => 'object',
      'description' => 'GH #433: a freestanding shape, imported icon or picture. Send the list back unchanged in a full-replace PATCH to keep it.',
      'properties' => 
      array (
        'uid' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'Stable id a connector end names (from_shape_uid / to_shape_uid).',
        ),
        'shape_type' => 
        array (
          'type' => 'string',
          'description' => 'A key of the shape library (rectangle, cloud, ...), or icon.',
        ),
        'x' => 
        array (
          'type' => 'integer',
        ),
        'y' => 
        array (
          'type' => 'integer',
        ),
        'w' => 
        array (
          'type' => 'integer',
        ),
        'h' => 
        array (
          'type' => 'integer',
        ),
        'rotation' => 
        array (
          'type' => 'integer',
        ),
        'text' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'style' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'GH #433: the look - fill, fillColour, strokeColour, strokeWidth, opacity, shadow, rounded, font, fontSize, fontColour, bold, italic, underline, align, valign. Null = the normal look.',
          'additionalProperties' => true,
        ),
        'layer' => 
        array (
          'type' => 'string',
          'description' => 'back = behind nodes, front = in front of them.',
          'enum' => 
          array (
            0 => 'back',
            1 => 'front',
          ),
        ),
        'z' => 
        array (
          'type' => 'integer',
        ),
        'icon_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'page_key' => 
        array (
          'type' => 'integer',
        ),
        'layer_key' => 
        array (
          'type' => 'integer',
        ),
        'group_key' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'article_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
      ),
    ),
    'NetworkSuggestion' => 
    array (
      'type' => 'object',
      'description' => 'One CMDB neighbour of an on-diagram object that isn\'t drawn yet.',
      'properties' => 
      array (
        'object' => 
        array (
          '$ref' => '#/components/schemas/NetworkSuggestionObject',
        ),
        'via' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/NetworkSuggestionVia',
          ),
        ),
      ),
    ),
    'NetworkSuggestionObject' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'is_planned' => 
        array (
          'type' => 'boolean',
        ),
        'class' => 
        array (
          '$ref' => '#/components/schemas/NetworkNodeClass',
        ),
      ),
    ),
    'NetworkSuggestionVia' => 
    array (
      'type' => 'object',
      'description' => 'One path linking the suggested object back to something already on the diagram.',
      'properties' => 
      array (
        'kind' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'relationship',
            1 => 'property',
          ),
          'description' => '\'relationship\' = a CMDB object relationship (either direction); \'property\' = an object_ref property link (either direction).',
        ),
        'from_object_id' => 
        array (
          'type' => 'integer',
          'description' => 'The on-diagram object this path originates from.',
        ),
        'label' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'The relationship verb (or its inverse) or the property label.',
        ),
        'relationship_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
          'description' => 'Only set for kind=\'relationship\'.',
        ),
      ),
    ),
    // Global Search: GET /search. One record in its results.
    'GlobalSearchRecord' => [
      'type' => 'object',
      'properties' => [
        'type'         => ['type' => 'string', 'description' => 'ticket, task, change, problem, contract, project, kb_article or document.'],
        'id'           => ['type' => 'integer'],
        'title'        => ['type' => 'string'],
        'reference'    => ['type' => 'string', 'nullable' => true, 'description' => 'Ticket, problem or contract number, where the record has one.'],
        'company_id'   => ['type' => 'integer', 'nullable' => true],
        'company_name' => ['type' => 'string', 'nullable' => true],
        'created'      => ['type' => 'string', 'nullable' => true, 'description' => 'When the record was created (UTC).'],
        'link'         => ['type' => 'string', 'nullable' => true, 'description' => 'Where it opens in FreeITSM, relative to the installation address.'],
        'doc_kind'     => ['type' => 'string', 'nullable' => true, 'enum' => ['file', 'link', 'files', null], 'description' => 'The kind of a document; null for every other record. For link, the link answers with JSON giving external_url rather than a file.'],
        'snippet'      => ['type' => 'string', 'description' => 'Plain text around the best match. Escape it before showing it as HTML.'],
        'matched'      => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'What matched: ticket, email, note, attachment, or the record type.'],
        'internal'     => ['type' => 'boolean', 'description' => 'The best match is an internal note.'],
      ],
    ],
    'GlobalSearchResult' => [
      'type' => 'object',
      'properties' => [
        'ok'             => ['type' => 'boolean', 'description' => 'False when nothing searchable was typed or the index is missing - see reason.'],
        'reason'         => ['type' => 'string', 'nullable' => true, 'description' => 'no_usable_terms or not_ready.'],
        'notices'        => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'unknown_module:<x>, bad_date:<key>:<value>, company_not_found.'],
        'dropped'        => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Words too short for the database to search.'],
        'min_length'     => ['type' => 'integer'],
        'terms'          => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The words and phrases searched for, for highlighting.'],
        'single_company' => ['type' => 'boolean'],
        'groups'         => ['type' => 'array', 'description' => 'Without exactly one in: - per group, its total and best records.', 'items' => ['type' => 'object', 'properties' => [
          'group'   => ['type' => 'string'],
          'total'   => ['type' => 'integer'],
          'results' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/GlobalSearchRecord']],
        ]]],
        'group'          => ['type' => 'string', 'description' => 'With exactly one in: - that group.'],
        'total'          => ['type' => 'integer', 'description' => 'With exactly one in: - every matching record.'],
        'results'        => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/GlobalSearchRecord'], 'description' => 'With exactly one in: - this page.'],
        'limit'          => ['type' => 'integer'],
        'offset'         => ['type' => 'integer'],
        'next_offset'    => ['type' => 'integer', 'nullable' => true, 'description' => 'With exactly one in: - the offset of the next page; null on the last page.'],
      ],
    ],
    'Problem' =>
    array (
      'type' => 'object',
      'description' => 'A problem record (Problem Management). Returned by list/create/update; GET by id returns the richer ProblemDetail.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'problem_number' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'example' => 'PRB-00001',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'status' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/StatusRef',
            ),
          ),
          'nullable' => true,
        ),
        'priority' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'assigned_analyst' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'is_known_error' => 
        array (
          'type' => 'boolean',
        ),
        'root_cause' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'workaround' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'company' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'created_by' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'linked_tickets_count' => 
        array (
          'type' => 'integer',
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'updated_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'closed_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'ProblemAuditEntry' => 
    array (
      'type' => 'object',
      'description' => 'A per-field audit row on a problem.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'action' => 
        array (
          'type' => 'string',
          'example' => 'modified',
        ),
        'field' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'old_value' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'new_value' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'analyst' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'ProblemChangeLinkResult' => 
    array (
      'type' => 'object',
      'description' => 'Returned by POST /problems/{id}/changes.',
      'properties' => 
      array (
        'problem_id' => 
        array (
          'type' => 'integer',
        ),
        'change_id' => 
        array (
          'type' => 'integer',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'linked' => 
        array (
          'type' => 'boolean',
          'example' => true,
        ),
      ),
    ),
    'ProblemChangeUnlinkResult' => 
    array (
      'type' => 'object',
      'description' => 'Returned by DELETE /problems/{id}/changes/{change_id}.',
      'properties' => 
      array (
        'problem_id' => 
        array (
          'type' => 'integer',
        ),
        'change_id' => 
        array (
          'type' => 'integer',
        ),
        'unlinked' => 
        array (
          'type' => 'boolean',
          'example' => true,
        ),
      ),
    ),
    'ProblemDeleteResult' => 
    array (
      'type' => 'object',
      'description' => 'Returned by DELETE /problems/{id}.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'deleted' => 
        array (
          'type' => 'boolean',
          'example' => true,
        ),
      ),
    ),
    'ProblemDetail' => 
    array (
      'type' => 'object',
      'description' => 'The full problem detail returned by GET /problems/{id}: every Problem field plus linked incidents and changes.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'problem_number' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'example' => 'PRB-00001',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'status' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/StatusRef',
            ),
          ),
          'nullable' => true,
        ),
        'priority' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'assigned_analyst' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'is_known_error' => 
        array (
          'type' => 'boolean',
        ),
        'root_cause' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'workaround' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'company' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'created_by' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'linked_tickets_count' => 
        array (
          'type' => 'integer',
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'updated_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'closed_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'linked_tickets' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/ProblemLinkedTicket',
          ),
        ),
        'linked_changes' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/ProblemLinkedChange',
          ),
        ),
      ),
    ),
    'ProblemLinkedChange' => 
    array (
      'type' => 'object',
      'description' => 'A change linked to a problem (via change_relations, related_type=problem).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'status' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'relation_type' => 
        array (
          'type' => 'string',
          'example' => 'fixes',
        ),
      ),
    ),
    'ProblemLinkedTicket' => 
    array (
      'type' => 'object',
      'description' => 'An incident (ticket) linked to a problem.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'ticket_number' => 
        array (
          'type' => 'string',
        ),
        'subject' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'status' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'linked_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'ProblemNote' => 
    array (
      'type' => 'object',
      'description' => 'An append-only journal entry on a problem.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'note' => 
        array (
          'type' => 'string',
        ),
        'analyst' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'ProblemNoteCreated' => 
    array (
      'type' => 'object',
      'description' => 'Returned by POST /problems/{id}/notes.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'problem_id' => 
        array (
          'type' => 'integer',
        ),
        'note' => 
        array (
          'type' => 'string',
        ),
      ),
    ),
    'ProblemTicketLinkResult' => 
    array (
      'type' => 'object',
      'description' => 'Returned by POST /problems/{id}/tickets.',
      'properties' => 
      array (
        'problem_id' => 
        array (
          'type' => 'integer',
        ),
        'ticket_id' => 
        array (
          'type' => 'integer',
        ),
        'ticket_number' => 
        array (
          'type' => 'string',
        ),
        'linked' => 
        array (
          'type' => 'boolean',
          'example' => true,
        ),
      ),
    ),
    'ProblemTicketUnlinkResult' => 
    array (
      'type' => 'object',
      'description' => 'Returned by DELETE /problems/{id}/tickets/{ticket_id}.',
      'properties' => 
      array (
        'problem_id' => 
        array (
          'type' => 'integer',
        ),
        'ticket_id' => 
        array (
          'type' => 'integer',
        ),
        'unlinked' => 
        array (
          'type' => 'boolean',
          'example' => true,
        ),
      ),
    ),
    'Requester' =>
    array (
      'type' => 'object',
      'properties' =>
      array (
        // GH #398: other companies they may raise portal requests for - on GET /users/{id} and PATCH.
        'acts_for' => ['type' => 'array', 'description' => 'Other companies this person may raise portal requests for, besides their own (only those the key can reach). Each ticket still belongs to one company.', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'is_active' => ['type' => 'boolean']]]],
        'id' =>
        array (
          'type' => 'integer',
        ),
        'email' =>
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'Null when the requester has no mailbox — staff who sign in through a directory are often never given one. Use `username` or `display_name` to identify them.',
        ),
        'username' =>
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'Directory sign-in name. Null for locally registered requesters.',
        ),
        'display_name' =>
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'preferred_name' =>
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'tenant_id' =>
        array (
          'type' => 'integer',
          'nullable' => true,
          'description' => 'Company this requester belongs to. null = not known; tickets they raise in the self-service portal go to triage.',
        ),
        'is_active' =>
        array (
          'type' => 'boolean',
          'description' => 'false = marked as left: kept on record, cannot sign in to the portal (3.5.0).',
        ),
        // GH #279
        'employee_id' => ['type' => 'string', 'nullable' => true, 'description' => 'Payroll / HR number - the key an HR or ERP system knows them by. Not unique.'],
        // GH #311: Where they sit - one of the record's company's locations or a shared one.
        'location' => ['type' => 'object', 'nullable' => true, 'description' => 'Where they sit (System -> Locations). Written as location_id.', 'properties' => [
          'id' => ['type' => 'integer'],
          'name' => ['type' => 'string'],
          'path' => ['type' => 'string', 'description' => 'The full path, e.g. UK > London > Floor 2.'],
        ]],
        // GH #279: custom fields (System -> Custom fields).
        'custom_fields' => ['type' => 'object', 'additionalProperties' => true, 'description' => 'The shared person fields and their company\'s own: each field key with its value, or null when not answered. Written the same way.'],
        // GH #160: the cost centre they are charged to.
        'cost_centre' =>
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' =>
          array (
            'id' => array ('type' => 'integer'),
            'code' => array ('type' => 'string'),
            'name' => array ('type' => 'string'),
          ),
        ),
        'created_at' =>
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'tickets' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'total' => 
            array (
              'type' => 'integer',
            ),
            'open' => 
            array (
              'type' => 'integer',
            ),
          ),
        ),
      ),
    ),
    'RequesterDetail' => 
    array (
      'description' => 'GET /users/{id} — Requester plus ticket counts scoped to the key\'s companies.',
      'allOf' => 
      array (
        0 => 
        array (
          '$ref' => '#/components/schemas/Requester',
        ),
        1 => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            // GH #160: the cost centre they are charged to.
            'cost_centre' =>
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' =>
              array (
                'id' => array ('type' => 'integer'),
                'code' => array ('type' => 'string'),
                'name' => array ('type' => 'string'),
              ),
            ),
            'tickets' => 
            array (
              '$ref' => '#/components/schemas/RequesterTicketCounts',
            ),
            'id' => 
            array (
              'type' => 'integer',
            ),
            'email' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'display_name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'preferred_name' =>
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'tenant_id' =>
            array (
              'type' => 'integer',
              'nullable' => true,
              'description' => 'Company this requester belongs to. null = not known; tickets they raise in the self-service portal go to triage.',
            ),
            'is_active' =>
            array (
              'type' => 'boolean',
              'description' => 'false = marked as left: kept on record, cannot sign in to the portal (3.5.0).',
            ),
            'created_at' =>
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
      ),
    ),
    'RequesterTicketCounts' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'total' => 
        array (
          'type' => 'integer',
        ),
        'open' => 
        array (
          'type' => 'integer',
        ),
      ),
    ),
    'ServiceImpactLevel' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'colour' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_default' => 
        array (
          'type' => 'boolean',
        ),
        'severity_order' => 
        array (
          'type' => 'integer',
          'description' => 'Worst-first; 1 = most severe (e.g. Major Outage).',
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'ServiceIncidentStatus' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'is_resolved' => 
        array (
          'type' => 'boolean',
        ),
        'colour' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_default' => 
        array (
          'type' => 'boolean',
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'SlaCalendarHoliday' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'holiday_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
        ),
      ),
    ),
    'SlaCalendarHour' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'weekday' => 
        array (
          'type' => 'integer',
        ),
        'start_time' => 
        array (
          'type' => 'string',
        ),
        'end_time' => 
        array (
          'type' => 'string',
        ),
      ),
    ),
    'SlaCalendarRef' => 
    array (
      'type' => 'object',
      'nullable' => true,
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'timezone' => 
        array (
          'type' => 'string',
        ),
        'hours' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/SlaCalendarHour',
          ),
        ),
        'holidays' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/SlaCalendarHoliday',
          ),
        ),
      ),
    ),
    'SlaPriorityRef' => 
    array (
      'type' => 'object',
      'nullable' => true,
      'description' => 'Raw ticket_priorities row (not passed through an API serializer).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'colour' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'sla_response_minutes' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'sla_resolution_minutes' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'sla_calendar_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
      ),
    ),
    'SlaWindow' => 
    array (
      'type' => 'object',
      'nullable' => true,
      'description' => 'Response or resolution SLA computation for one clock; null if the priority has no target for that clock.',
      'properties' => 
      array (
        'target_minutes' => 
        array (
          'type' => 'integer',
        ),
        'elapsed_minutes' => 
        array (
          'type' => 'integer',
        ),
        'remaining_minutes' => 
        array (
          'type' => 'integer',
        ),
        'percent' => 
        array (
          'type' => 'number',
        ),
        'breached' => 
        array (
          'type' => 'boolean',
        ),
        'achieved_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'achieved_minutes' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
      ),
    ),
    'SoftwareApp' => 
    array (
      'type' => 'object',
      'description' => 'An inventory application (list row) with compliance-relevant counts.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'publisher' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'install_count' => 
        array (
          'type' => 'integer',
          'description' => 'Distinct machines with this app installed.',
        ),
        'system_component' => 
        array (
          'type' => 'boolean',
        ),
        'licence_count' => 
        array (
          'type' => 'integer',
        ),
        'first_detected' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'SoftwareAppCompliance' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'installs' => 
        array (
          'type' => 'integer',
          'description' => 'Distinct non-system-component hosts with this app installed.',
        ),
        'licensed_seats' => 
        array (
          'type' => 'integer',
          'description' => 'Sum of quantity across Active licences.',
        ),
        'unmetered_licences' => 
        array (
          'type' => 'boolean',
          'description' => 'true if an Active licence exists with no seat count (e.g. a site licence).',
        ),
        'seats_available' => 
        array (
          'type' => 'integer',
          'nullable' => true,
          'description' => 'licensed_seats - installs; null when unmetered_licences is true.',
        ),
      ),
    ),
    'SoftwareAppComplianceLicence' => 
    array (
      'type' => 'object',
      'description' => 'A licence row summarised inside an app detail response.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'licence_type' => 
        array (
          'type' => 'string',
        ),
        'licence_term' =>
        array (
          'type' => 'string',
          'nullable' => true,
          'enum' =>
          array (
            0 => 'subscription',
            1 => 'perpetual',
            2 => 'perpetual_maintenance',
          ),
          'description' => 'How long it lasts (5.11.0). licence_type is how it is counted. Null = not said.',
        ),
        'quantity' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'renewal_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'status' => 
        array (
          'type' => 'string',
        ),
      ),
    ),
    'SoftwareAppDetail' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'publisher' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'first_detected' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'compliance' => 
        array (
          '$ref' => '#/components/schemas/SoftwareAppCompliance',
        ),
        'licences' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/SoftwareAppComplianceLicence',
          ),
        ),
      ),
    ),
    'SoftwareLicence' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'app' => 
        array (
          '$ref' => '#/components/schemas/SoftwareLicenceApp',
        ),
        'licence_type' => 
        array (
          'type' => 'string',
        ),
        'licence_term' =>
        array (
          'type' => 'string',
          'nullable' => true,
          'enum' =>
          array (
            0 => 'subscription',
            1 => 'perpetual',
            2 => 'perpetual_maintenance',
          ),
          'description' => 'How long it lasts (5.11.0). licence_type is how it is counted. Null = not said.',
        ),
        'licence_key' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'quantity' => 
        array (
          'type' => 'integer',
          'nullable' => true,
          'description' => 'Seat count; null for unmetered (e.g. site) licences.',
        ),
        'app_installs' => 
        array (
          'type' => 'integer',
          'description' => 'Distinct non-system-component machines running the app.',
        ),
        'renewal_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'renewal_status' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'enum' => 
          array (
            0 => 'ok',
            1 => 'due_soon',
            2 => 'overdue',
            3 => NULL,
          ),
          'description' => 'Computed from renewal_date vs today and notice_period_days; null if no renewal_date.',
        ),
        'notice_period_days' => 
        array (
          'type' => 'integer',
          'nullable' => true,
          'description' => 'Defaults to 30 (applied at read time) when null.',
        ),
        'portal_url' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'cost' => 
        array (
          'type' => 'number',
          'nullable' => true,
        ),
        'currency' => 
        array (
          'type' => 'string',
          'example' => 'GBP',
        ),
        'purchase_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'vendor_contact' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'notes' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'status' => 
        array (
          'type' => 'string',
          'example' => 'Active',
        ),
        'created_by' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/SoftwareLicenceCreatedBy',
            ),
          ),
          'nullable' => true,
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'updated_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'SoftwareLicenceApp' => 
    array (
      'type' => 'object',
      'description' => 'The application a licence belongs to.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'publisher' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'SoftwareLicenceCreatedBy' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'SoftwareLicenceDeleted' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'deleted' => 
        array (
          'type' => 'boolean',
          'example' => true,
        ),
      ),
    ),
    'SoftwareMachine' => 
    array (
      'type' => 'object',
      'description' => 'A machine an application is installed on.',
      'properties' => 
      array (
        'source'=>['type'=>'string'],
        'observed_at'=>['type'=>'string', 'format'=>'date-time', 'nullable'=>true],
        'imported_at'=>['type'=>'string', 'format'=>'date-time', 'nullable'=>true],

        'asset_id' => 
        array (
          'type' => 'integer',
          'description' => 'Joins to /assets.',
        ),
        'hostname' => 
        array (
          'type' => 'string',
        ),
        'version' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'install_date' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'Agent-reported install date, free-form.',
        ),
        'system_component' => 
        array (
          'type' => 'boolean',
        ),
        'last_seen' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'StatusImpactLevel' => 
    array (
      'type' => 'object',
      'description' => 'A reference impact level; severity_order drives worst-impact ordering (1 = worst).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'colour' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_default' => 
        array (
          'type' => 'boolean',
        ),
        'severity_order' => 
        array (
          'type' => 'integer',
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'StatusIncident' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'status' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/StatusIncidentStatusRef',
            ),
          ),
          'nullable' => true,
        ),
        'comment' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'services' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/StatusIncidentService',
          ),
        ),
        'created_by' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/StatusIncidentCreatedBy',
            ),
          ),
          'nullable' => true,
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'updated_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'resolved_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'StatusIncidentCreatedBy' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'StatusIncidentDeleted' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'deleted' => 
        array (
          'type' => 'boolean',
          'example' => true,
        ),
      ),
    ),
    'StatusIncidentService' => 
    array (
      'type' => 'object',
      'description' => 'One affected service on an incident, with its impact level.',
      'properties' => 
      array (
        'service_id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'impact' => 
        array (
          'type' => 'object',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/StatusIncidentServiceImpact',
            ),
          ),
          'nullable' => true,
        ),
      ),
    ),
    'StatusIncidentServiceImpact' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'colour' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'severity_order' => 
        array (
          'type' => 'integer',
        ),
      ),
    ),
    'StatusIncidentStatus' => 
    array (
      'type' => 'object',
      'description' => 'A reference incident-lifecycle status.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'is_resolved' => 
        array (
          'type' => 'boolean',
        ),
        'colour' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_default' => 
        array (
          'type' => 'boolean',
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'StatusIncidentStatusRef' => 
    array (
      'type' => 'object',
      'description' => 'The incident\'s lifecycle status.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'is_resolved' => 
        array (
          'type' => 'boolean',
        ),
        'colour' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'StatusLookupItem' => 
    array (
      'type' => 'object',
      'description' => 'A closeable, coloured status lookup, shared by change statuses and problem statuses. Change statuses also carry their stage (#180).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'is_closed' => 
        array (
          'type' => 'boolean',
        ),
        'is_default' => 
        array (
          'type' => 'boolean',
        ),
        'colour' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
        'stage' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'Change statuses only: draft, awaiting, approved, implementing, done or stopped; null = not yet classified.',
        ),
      ),
    ),
    'StatusRef' => 
    array (
      'type' => 'object',
      'nullable' => true,
      'description' => 'An id/name status reference with its closed flag. Null when unset. A change status also carries its stage (#180).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_closed' => 
        array (
          'type' => 'boolean',
        ),
        'stage' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'Change statuses only: draft, awaiting, approved, implementing, done or stopped; null = not yet classified.',
        ),
      ),
    ),
    'StatusService' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
        'display_order' => 
        array (
          'type' => 'integer',
        ),
        'current_status' => 
        array (
          '$ref' => '#/components/schemas/StatusServiceCurrentStatus',
        ),
        'open_incidents' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'object',
            'nullable' => true,
            'properties' => 
            array (
              'id' => 
              array (
                'type' => 'integer',
              ),
              'title' => 
              array (
                'type' => 'string',
                'nullable' => true,
              ),
              'status' => 
              array (
                'type' => 'object',
                'nullable' => true,
                'properties' => 
                array (
                  'id' => 
                  array (
                    'type' => 'integer',
                  ),
                  'name' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                  'is_resolved' => 
                  array (
                    'type' => 'boolean',
                  ),
                  'colour' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
              ),
              'comment' => 
              array (
                'type' => 'string',
                'nullable' => true,
              ),
              'services' => 
              array (
                'type' => 'array',
                'items' => 
                array (
                  'type' => 'object',
                  'nullable' => true,
                  'properties' => 
                  array (
                    'service_id' => 
                    array (
                      'type' => 'integer',
                    ),
                    'name' => 
                    array (
                      'type' => 'string',
                      'nullable' => true,
                    ),
                    'impact' => 
                    array (
                      'type' => 'object',
                      'nullable' => true,
                      'properties' => 
                      array (
                        'id' => 
                        array (
                          'type' => 'integer',
                        ),
                        'name' => 
                        array (
                          'type' => 'string',
                          'nullable' => true,
                        ),
                        'colour' => 
                        array (
                          'type' => 'string',
                          'nullable' => true,
                        ),
                        'severity_order' => 
                        array (
                          'type' => 'integer',
                        ),
                      ),
                    ),
                  ),
                ),
              ),
              'created_by' => 
              array (
                'type' => 'object',
                'nullable' => true,
                'properties' => 
                array (
                  'id' => 
                  array (
                    'type' => 'integer',
                  ),
                  'name' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
              ),
              'created_at' => 
              array (
                'type' => 'string',
                'nullable' => true,
              ),
              'updated_at' => 
              array (
                'type' => 'string',
                'nullable' => true,
              ),
              'resolved_at' => 
              array (
                'type' => 'string',
                'nullable' => true,
              ),
            ),
          ),
        ),
      ),
    ),
    'StatusServiceCurrentStatus' => 
    array (
      'type' => 'object',
      'description' => 'Derived worst-open-impact status (the default impact level — Operational unless renamed — when no open incident affects the service).',
      'properties' => 
      array (
        'name' => 
        array (
          'type' => 'string',
          'example' => 'Operational',
        ),
        'colour' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'severity_order' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
      ),
    ),
    'StatusServiceDeleted' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'deleted' => 
        array (
          'type' => 'boolean',
          'example' => true,
        ),
      ),
    ),
    'StatusServiceDetail' => 
    array (
      'allOf' => 
      array (
        0 => 
        array (
          '$ref' => '#/components/schemas/StatusService',
        ),
        1 => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'open_incidents' => 
            array (
              'type' => 'array',
              'description' => 'Open incidents currently touching this service.',
              'items' => 
              array (
                '$ref' => '#/components/schemas/StatusIncident',
              ),
            ),
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'description' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'is_active' => 
            array (
              'type' => 'boolean',
            ),
            'display_order' => 
            array (
              'type' => 'integer',
            ),
            'current_status' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'name' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'colour' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'severity_order' => 
                array (
                  'type' => 'integer',
                ),
              ),
            ),
          ),
        ),
      ),
    ),
    'Supplier' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'supplies_assets' => 
        array (
          'type' => 'boolean',
        ),
        'legal_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'trading_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'display_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'reg_number' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'vat_number' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'ticket_email' => ['type' => 'string', 'nullable' => true, 'description' => 'The address their service desk takes tickets on (GH #307)'],
        'customer_number' => ['type' => 'string', 'nullable' => true, 'maxLength' => 100, 'description' => 'The number this supplier knows you by - shown on contracts, purchase orders and the PO PDF (#601)'],
        'type' => 
        array (
          'type' => 'object',
          'nullable' => true,
        ),
        'status' => 
        array (
          'type' => 'object',
          'nullable' => true,
        ),
        'address' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'line_1' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'line_2' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'city' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'county' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'postcode' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'country' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'questionnaire' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'date_issued' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'date_received' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'comments' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
        'contact_count' => 
        array (
          'type' => 'integer',
        ),
        'contract_count' => 
        array (
          'type' => 'integer',
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'contacts' => 
        array (
          'type' => 'array',
        ),
      ),
    ),
    'SupplierAddress' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'line_1' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'line_2' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'city' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'county' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'postcode' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'country' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'SupplierContact' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
          'example' => 12,
        ),
        'first_name' => 
        array (
          'type' => 'string',
          'example' => 'Jo',
        ),
        'surname' => 
        array (
          'type' => 'string',
          'example' => 'Bates',
        ),
        'email' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'mobile' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'job_title' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'direct_dial' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'switchboard' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
      ),
      'required' => 
      array (
        0 => 'id',
        1 => 'first_name',
        2 => 'surname',
        3 => 'is_active',
      ),
    ),
    'SupplierQuestionnaire' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'date_issued' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'YYYY-MM-DD.',
        ),
        'date_received' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'YYYY-MM-DD.',
        ),
      ),
    ),
    'SupplierWithContacts' => 
    array (
      'allOf' => 
      array (
        0 => 
        array (
          '$ref' => '#/components/schemas/Supplier',
        ),
        1 => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'contacts' => 
            array (
              'type' => 'array',
              'items' => 
              array (
                '$ref' => '#/components/schemas/SupplierContact',
              ),
            ),
            'id' => 
            array (
              'type' => 'integer',
            ),
            'legal_name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'trading_name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'display_name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'reg_number' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'vat_number' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'ticket_email' => ['type' => 'string', 'nullable' => true],   // GH #307
            'customer_number' => ['type' => 'string', 'nullable' => true, 'maxLength' => 100],   // #601
            'type' => 
            array (
              'type' => 'object',
              'nullable' => true,
            ),
            'status' => 
            array (
              'type' => 'object',
              'nullable' => true,
            ),
            'address' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'line_1' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'line_2' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'city' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'county' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'postcode' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'country' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'questionnaire' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'date_issued' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'date_received' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'comments' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'supplies_assets' => 
            array (
              'type' => 'boolean',
            ),
            'is_active' => 
            array (
              'type' => 'boolean',
            ),
            'contact_count' => 
            array (
              'type' => 'integer',
            ),
            'contract_count' => 
            array (
              'type' => 'integer',
            ),
            'created_at' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
      ),
    ),
    'Task' => 
    array (
      'type' => 'object',
      'description' => 'A task as returned by list/create/update/move.',
      'required' => 
      array (
        0 => 'id',
        1 => 'title',
        2 => 'description',
        3 => 'status',
        4 => 'priority',
        5 => 'assigned_analyst',
        6 => 'assigned_team',
        7 => 'start_date',
        8 => 'due_date',
        9 => 'parent_task_id',
        10 => 'ticket_id',
        11 => 'change_id',
        12 => 'contract_id',
        13 => 'board_position',
        14 => 'tags',
        15 => 'subtasks',
        16 => 'created_by',
        17 => 'created_at',
        18 => 'updated_at',
        19 => 'completed_at',
      ),
      'properties' => 
      array (
        'related' => ['$ref' => '#/components/schemas/TaskRelated'],   // GH #328: only with ?include=related on the list; always on GET /tasks/{id}
        'company' => ['type' => 'object', 'nullable' => true, 'allOf' => [['$ref' => '#/components/schemas/NamedRef']],
          'description' => 'The company the task is in. A task stored with no company is in the Default company and is shown as it. null only on an install without companies set up.'],
        'collaborators' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [   // 5.2.0 docs tidy
          'id' => ['type' => 'integer'], 'name' => ['type' => 'string', 'nullable' => true],
          'is_completed' => ['type' => 'boolean'], 'completed_at' => ['type' => 'string', 'nullable' => true]]]],
        'id' => 
        array (
          'type' => 'integer',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'status' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
            'is_closed' => 
            array (
              'type' => 'boolean',
            ),
            'colour' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'priority' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
            'colour' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'assigned_analyst' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'assigned_team' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'contractor' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'contractor_contact' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'start_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'due_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'estimate_hours' => 
        array (
          'type' => 'number',
          'nullable' => true,
          'description' => 'How long the task should take, in hours (3.3.0).',
        ),
        'parent_task_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'ticket_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'change_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'contract_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'board_position' => 
        array (
          'type' => 'integer',
        ),
        'tags' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'subtasks' => 
        array (
          'type' => 'object',
          'description' => 'Done/total counts of this task\'s direct subtasks.',
          'required' => 
          array (
            0 => 'total',
            1 => 'done',
          ),
          'properties' => 
          array (
            'total' => 
            array (
              'type' => 'integer',
            ),
            'done' => 
            array (
              'type' => 'integer',
            ),
          ),
        ),
        'created_by' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'updated_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'completed_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'parent' => 
        array (
          'type' => 'object',
          'nullable' => true,
        ),
        'subtask_list' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'object',
            'nullable' => true,
            'properties' => 
            array (
              'id' => 
              array (
                'type' => 'integer',
              ),
              'title' => 
              array (
                'type' => 'string',
                'nullable' => true,
              ),
              'status' => 
              array (
                'type' => 'string',
                'nullable' => true,
              ),
              'is_closed' => 
              array (
                'type' => 'boolean',
              ),
              'board_position' => 
              array (
                'type' => 'integer',
              ),
            ),
          ),
        ),
        'linked_ticket' => 
        array (
          'type' => 'object',
          'nullable' => true,
        ),
        'linked_change' => 
        array (
          'type' => 'object',
          'nullable' => true,
        ),
        'comments' => 
        array (
          'type' => 'array',
        ),
      ),
    ),
    // #181: one entry of GET /tasks/{id}/history - TaskHistory::forTask(), as on the History tab.
    'TaskHistoryEntry' => [
        'type' => 'object',
        'required' => ['at', 'kind', 'type', 'who', 'actor_kind', 'from', 'to', 'detail', 'job_run_id'],
        'properties' => [
            'at'         => ['type' => 'string', 'format' => 'date-time', 'nullable' => true, 'description' => 'When it happened (UTC).'],
            'kind'       => ['type' => 'string', 'enum' => ['event', 'audit', 'step', 'read'],
                             'description' => 'event: the task\'s own record (#181). audit: the older field log (company moves, checklist overrides, calendar sync). step: a checklist step changed - only for a key that also has task_checklists.read, while Checklists is on. read: a comment or time entry read in from its own table (GH #430) - a comment is one line without its text; a time entry logged before its time_logged event was kept has detail.as_now = true.'],
            'type'       => ['type' => 'string', 'description' => 'For an event, what happened (created, status_changed, completed, reopened, due_date_changed, start_date_changed, assigned, team_assigned, skipped, successor, checklist_attached, checklist_removed, evidence_exported, removed; from GH #430 also title_changed, description_changed, estimate_changed, priority_changed, linked, unlinked, work_scheduled, tags_changed, time_logged, time_removed). For an audit entry, the field. For a step, the action. For a read entry, comment_added or time_logged.'],
            'who'        => ['type' => 'string', 'nullable' => true, 'description' => 'Who did it, by name; null for the system.'],
            'actor_kind' => ['type' => 'string', 'description' => 'analyst, api, portal, workflow or system (an audit entry can also carry its source, such as app).'],
            'from'       => ['type' => 'string', 'nullable' => true, 'description' => 'The value before, where there is one.'],
            'to'         => ['type' => 'string', 'nullable' => true, 'description' => 'The value after, where there is one.'],
            'detail'     => ['type' => 'object', 'additionalProperties' => true, 'description' => 'Anything else kept with the entry; empty when there is nothing. A description_changed event has no from / to: detail.revision is the id to read at GET /tasks/{id}/history/revisions/{revision}.'],
            'job_run_id' => ['type' => 'integer', 'nullable' => true, 'description' => 'The background job run that did it, for an event made by the system.'],
        ],
    ],
    // GH #430: GET /tasks/{id}/history/revisions/{revision}.
    'TaskDescriptionRevision' => [
        'type' => 'object',
        'required' => ['id', 'at', 'who', 'before', 'after'],
        'properties' => [
            'id'     => ['type' => 'integer'],
            'at'     => ['type' => 'string', 'format' => 'date-time', 'nullable' => true, 'description' => 'When the description was changed (UTC).'],
            'who'    => ['type' => 'string', 'nullable' => true, 'description' => 'Who changed it, by name; null for the system or a workflow.'],
            'before' => ['type' => 'string', 'nullable' => true, 'description' => 'The description before; null when it was empty.'],
            'after'  => ['type' => 'string', 'nullable' => true, 'description' => 'The description after; null when it was emptied.'],
        ],
    ],
    'TaskComment' =>
    array (
      'type' => 'object',
      'required' => 
      array (
        0 => 'id',
        1 => 'text',
        2 => 'analyst',
        3 => 'created_at',
      ),
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'text' => 
        array (
          'type' => 'string',
        ),
        'analyst' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
          ),
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'TaskCommentCreateAck' => 
    array (
      'type' => 'object',
      'description' => 'Response to posting a new comment — comments have no edit/delete in the product, so this is not the full TaskComment shape.',
      'required' => 
      array (
        0 => 'id',
        1 => 'task_id',
        2 => 'text',
      ),
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'task_id' => 
        array (
          'type' => 'integer',
        ),
        'text' => 
        array (
          'type' => 'string',
        ),
      ),
    ),
    'TaskDeleteAck' => 
    array (
      'type' => 'object',
      'description' => 'Acknowledgement for a hard delete — subtasks, comments and tag links are removed with it.',
      'required' => 
      array (
        0 => 'id',
        1 => 'deleted',
        2 => 'subtasks_deleted',
      ),
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'deleted' => 
        array (
          'type' => 'boolean',
          'example' => true,
        ),
        'subtasks_deleted' => 
        array (
          'type' => 'integer',
          'description' => 'Count of descendant subtasks deleted along with this task.',
        ),
      ),
    ),
    'TaskDetail' => 
    array (
      'description' => 'The full single-task view: everything in Task plus parent/subtask/comment/link detail.',
      'allOf' => 
      array (
        0 => 
        array (
          '$ref' => '#/components/schemas/Task',
        ),
        1 => 
        array (
          'type' => 'object',
          'required' => 
          array (
            0 => 'parent',
            1 => 'subtask_list',
            2 => 'linked_ticket',
            3 => 'linked_change',
            4 => 'comments',
          ),
          'properties' => 
          array (
            'related' => ['$ref' => '#/components/schemas/TaskRelated'],   // GH #328
            'parent' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'title' => 
                array (
                  'type' => 'string',
                ),
              ),
            ),
            'subtask_list' => 
            array (
              'type' => 'array',
              'items' => 
              array (
                '$ref' => '#/components/schemas/TaskSubtaskListItem',
              ),
            ),
            'linked_ticket' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'description' => 'Only populated when the API key\'s company scope could read this ticket directly.',
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'ticket_number' => 
                array (
                  'type' => 'string',
                ),
                'subject' => 
                array (
                  'type' => 'string',
                ),
              ),
            ),
            'linked_change' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'title' => 
                array (
                  'type' => 'string',
                ),
              ),
            ),
            'comments' => 
            array (
              'type' => 'array',
              'items' => 
              array (
                '$ref' => '#/components/schemas/TaskComment',
              ),
            ),
            'id' => 
            array (
              'type' => 'integer',
            ),
            'title' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'description' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'status' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'name' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'is_closed' => 
                array (
                  'type' => 'boolean',
                ),
                'colour' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'priority' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'name' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'colour' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'assigned_analyst' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'name' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'assigned_team' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'name' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'contractor' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'name' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'contractor_contact' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'name' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'start_date' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'due_date' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'parent_task_id' => 
            array (
              'type' => 'integer',
              'nullable' => true,
            ),
            'ticket_id' => 
            array (
              'type' => 'integer',
              'nullable' => true,
            ),
            'change_id' => 
            array (
              'type' => 'integer',
              'nullable' => true,
            ),
            'contract_id' => 
            array (
              'type' => 'integer',
              'nullable' => true,
            ),
            'board_position' => 
            array (
              'type' => 'integer',
            ),
            'tags' => 
            array (
              'type' => 'array',
            ),
            'subtasks' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'total' => 
                array (
                  'type' => 'integer',
                ),
                'done' => 
                array (
                  'type' => 'integer',
                ),
              ),
            ),
            'created_by' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'name' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'created_at' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'updated_at' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'completed_at' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
      ),
    ),
    'TaskPriority' => 
    array (
      'type' => 'object',
      'required' => 
      array (
        0 => 'id',
        1 => 'name',
        2 => 'is_default',
        3 => 'colour',
        4 => 'is_active',
      ),
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'is_default' => 
        array (
          'type' => 'boolean',
        ),
        'colour' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'TaskStatus' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'is_closed' => 
        array (
          'type' => 'boolean',
        ),
        'is_default' => 
        array (
          'type' => 'boolean',
        ),
        'colour' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
        ),
        'display_order' => 
        array (
          'type' => 'integer',
        ),
      ),
    ),
    'TaskSubtaskListItem' => 
    array (
      'type' => 'object',
      'required' => 
      array (
        0 => 'id',
        1 => 'title',
        2 => 'status',
        3 => 'is_closed',
        4 => 'board_position',
      ),
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'status' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_closed' => 
        array (
          'type' => 'boolean',
        ),
        'board_position' => 
        array (
          'type' => 'integer',
        ),
      ),
    ),
    'TaskTag' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'colour' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'task_count' => 
        array (
          'type' => 'integer',
        ),
      ),
    ),
    'Ticket' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'sensitivity' => ['type' => 'string', 'enum' => ['normal', 'confidential']],   // 5.2.0 docs tidy
        'related' => ['$ref' => '#/components/schemas/TicketRelated'],   // GH #328: only with ?include=related on the list; always on GET /tickets/{id}
        'id' => 
        array (
          'type' => 'integer',
        ),
        'ticket_number' => 
        array (
          'type' => 'string',
        ),
        'subject' => 
        array (
          'type' => 'string',
        ),
        'status' => 
        array (
          '$ref' => '#/components/schemas/TicketStatusRef',
        ),
        'priority' => 
        array (
          '$ref' => '#/components/schemas/IdNameRef',
        ),
        'ticket_type' => 
        array (
          '$ref' => '#/components/schemas/IdNameRef',
        ),
        'origin' => 
        array (
          '$ref' => '#/components/schemas/IdNameRef',
        ),
        'department' => 
        array (
          '$ref' => '#/components/schemas/IdNameRef',
        ),
        // GH #311: What the ticket is about - one of the record's company's locations or a shared one.
        'location' => ['type' => 'object', 'nullable' => true, 'description' => 'What the ticket is about (System -> Locations). Written as location_id.', 'properties' => [
          'id' => ['type' => 'integer'],
          'name' => ['type' => 'string'],
          'path' => ['type' => 'string', 'description' => 'The full path, e.g. UK > London > Floor 2.'],
        ]],
        'assigned_analyst' => 
        array (
          '$ref' => '#/components/schemas/IdNameRef',
        ),
        'requester' => 
        array (
          '$ref' => '#/components/schemas/TicketRequesterRef',
        ),
        'company' => 
        array (
          '$ref' => '#/components/schemas/IdNameRef',
        ),
        'workspace' => array ('type' => 'boolean'),
        'first_time_fix' => 
        array (
          'type' => 'boolean',
          'nullable' => true,
        ),
        'it_training_provided' => 
        array (
          'type' => 'boolean',
          'nullable' => true,
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'updated_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'closed_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'work_start_at' =>
        array (
          'type' => 'string',
          'description' => 'Local wall-clock time with no time zone, YYYY-MM-DDTHH:MM:SS - shown exactly as sent; a Z or offset is refused (GH #375).',
          'nullable' => true,
        ),
        'work_end_at' =>
        array (
          'type' => 'string',
          'description' => 'Local wall-clock time with no time zone, YYYY-MM-DDTHH:MM:SS - shown exactly as sent; a Z or offset is refused (GH #375).',
          'nullable' => true,
        ),
        'work_all_day' =>
        array (
          'type' => 'boolean',
        ),
        'snoozed_until' =>
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
          'description' => 'When a snoozed ticket returns to the working queue. Null when the ticket is not asleep. Read-only: snooze from the inbox.',
        ),
        'deleted_at' =>
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'description_html' =>
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'custom_fields' =>
        array (
          'type' => 'object',
          'additionalProperties' => true,
          'description' => 'Custom fields (Tickets -> Settings -> Custom fields), keyed by field key: every field this ticket has, null when unanswered. Returned by GET /tickets/{id}, POST and PATCH. Send the same object on POST or PATCH to set them; "" clears one.',
        ),
      ),
    ),
    'TicketAuditEntry' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'field' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'old_value' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'new_value' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'analyst' => 
        array (
          '$ref' => '#/components/schemas/TicketNoteAuthorRef',
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'TicketDetail' => 
    array (
      'description' => 'GET /tickets/{id} — full Ticket plus the original request body.',
      'allOf' => 
      array (
        0 => 
        array (
          '$ref' => '#/components/schemas/Ticket',
        ),
        1 => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'related' => ['$ref' => '#/components/schemas/TicketRelated'],   // GH #328
            'service_interruption' => ['$ref' => '#/components/schemas/TicketServiceInterruption'],   // GH #653
            'description_html' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'id' => 
            array (
              'type' => 'integer',
            ),
            'ticket_number' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'subject' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'status' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'name' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'is_closed' => 
                array (
                  'type' => 'boolean',
                ),
              ),
            ),
            'priority' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'name' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'ticket_type' => 
            array (
              'type' => 'object',
              'nullable' => true,
            ),
            'origin' => 
            array (
              'type' => 'object',
              'nullable' => true,
            ),
            'department' => 
            array (
              'type' => 'object',
              'nullable' => true,
            ),
            'assigned_analyst' => 
            array (
              'type' => 'object',
              'nullable' => true,
            ),
            'requester' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'email' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'name' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'company' => 
            array (
              'type' => 'object',
              'nullable' => true,
            ),
            'workspace' => array ('type' => 'boolean'),
            'first_time_fix' => 
            array (
              'type' => 'boolean',
              'nullable' => true,
            ),
            'it_training_provided' => 
            array (
              'type' => 'boolean',
              'nullable' => true,
            ),
            'created_at' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'updated_at' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'closed_at' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'work_start_at' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'work_end_at' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'work_all_day' => 
            array (
              'type' => 'boolean',
            ),
            'deleted_at' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
      ),
    ),
    'Checklist' => 
    array (
      'type' => 'object',
      'description' => 'A checklist on a ticket or a task - the same shape on both (GH #273).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'template_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'template_version' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'closure' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'warn',
            1 => 'block',
          ),
          'description' => 'What closing / completing does with mandatory steps outstanding.',
        ),
        'steps_done' => 
        array (
          'type' => 'integer',
        ),
        'steps_total' => 
        array (
          'type' => 'integer',
        ),
        'steps' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/ChecklistStep',
          ),
        ),
      ),
    ),
    'ChecklistStep' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'mandatory' => 
        array (
          'type' => 'boolean',
        ),
        'suggested_role' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'asks_for' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'tick',
            1 => 'value',
            2 => 'result',
          ),
        ),
        'value_prompt' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'completed' => 
        array (
          'type' => 'boolean',
        ),
        'value' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'result' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'pass',
            1 => 'fail',
            2 => 'na',
          ),
          'nullable' => true,
        ),
        'note' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'What went wrong, on a fail.',
        ),
        'completed_by' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'completed_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'TicketWatcher' => 
    array (
      'type' => 'object',
      'description' => 'An analyst watching a ticket (GH #277).',
      'properties' => 
      array (
        'analyst' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
          ),
        ),
        'added_by' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
          ),
          'nullable' => true,
        ),
        'added_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'TicketWatcherRemoved' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'ticket_id' => 
        array (
          'type' => 'integer',
        ),
        'analyst_id' => 
        array (
          'type' => 'integer',
        ),
        'removed' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'TicketParticipant' => 
    array (
      'type' => 'object',
      'description' => 'An end user copied on the emails of a ticket (GH #432).',
      'properties' => 
      array (
        'person' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
            'email' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'is_active' => 
            array (
              'type' => 'boolean',
            ),
          ),
        ),
        'company' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
          ),
          'nullable' => true,
        ),
        'added_by' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
          ),
          'nullable' => true,
        ),
        'source' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'analyst',
            1 => 'api',
          ),
        ),
        'added_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'TicketParticipantRemoved' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'ticket_id' => 
        array (
          'type' => 'integer',
        ),
        'user_id' => 
        array (
          'type' => 'integer',
        ),
        'removed' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'TicketNote' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'text' => 
        array (
          'type' => 'string',
        ),
        'is_internal' => 
        array (
          'type' => 'boolean',
        ),
        'analyst' => 
        array (
          '$ref' => '#/components/schemas/TicketNoteAuthorRef',
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'edited_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
          'description' => 'GH #626: when the text was last changed, or null.',
        ),
        'edited_by' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'deleted_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
          'description' => 'GH #626: when the note was deleted (its text is then empty), or null.',
        ),
        'deleted_by' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'TicketNoteChanged' => 
    array (
      'description' => 'PATCH / DELETE /tickets/{id}/notes/{note_id} response (GH #626).',
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'ticket_id' => 
        array (
          'type' => 'integer',
        ),
        'edited_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'deleted' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'TicketNoteAuthorRef' => 
    array (
      'type' => 'object',
      'nullable' => true,
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'TicketNoteCreated' => 
    array (
      'description' => 'POST /tickets/{id}/notes response — a narrower shape than TicketNote (no analyst/created_at).',
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'ticket_id' => 
        array (
          'type' => 'string',
          'description' => 'Echoes the {id} path segment verbatim (not cast to int).',
        ),
        'text' => 
        array (
          'type' => 'string',
        ),
        'is_internal' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'TicketPriority' => 
    array (
      'type' => 'object',
      'description' => 'A ticket priority with its SLA targets (GET /priorities).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'sla_response_minutes' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'sla_resolution_minutes' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
      ),
    ),
    'TicketRequesterRef' => 
    array (
      'type' => 'object',
      'nullable' => true,
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'email' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'TicketSla' => 
    array (
      'type' => 'object',
      'description' => 'Live, compute-on-read SLA state for a ticket (same engine the UI uses).',
      'properties' => 
      array (
        'enabled' => 
        array (
          'type' => 'boolean',
        ),
        'reason_disabled' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'Why SLA is not enforced/computed for this ticket; informational only when enabled=false.',
        ),
        'priority' => 
        array (
          '$ref' => '#/components/schemas/SlaPriorityRef',
        ),
        'calendar' => 
        array (
          '$ref' => '#/components/schemas/SlaCalendarRef',
        ),
        'response' => 
        array (
          '$ref' => '#/components/schemas/SlaWindow',
        ),
        'resolution' => 
        array (
          '$ref' => '#/components/schemas/SlaWindow',
        ),
      ),
    ),
    'TicketStatus' => 
    array (
      'type' => 'object',
      'description' => 'A ticket status (GET /statuses).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'is_closed' => 
        array (
          'type' => 'boolean',
        ),
        'is_default' => 
        array (
          'type' => 'boolean',
        ),
        'pauses_sla' => 
        array (
          'type' => 'boolean',
        ),
        'colour' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'TicketStatusRef' => 
    array (
      'type' => 'object',
      'nullable' => true,
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'is_closed' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'TicketThreadMessage' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'direction' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_initial' => 
        array (
          'type' => 'boolean',
        ),
        'channel' => 
        array (
          'type' => 'string',
        ),
        'subject' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'from' => 
        array (
          '$ref' => '#/components/schemas/TicketThreadMessageFromRef',
        ),
        'to' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'cc' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'body_preview' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'body_html' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'received_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'TicketThreadMessageFromRef' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'address' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'name' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'TimeEntry' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'minutes' => 
        array (
          'type' => 'integer',
        ),
        'notes' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'analyst' => 
        array (
          '$ref' => '#/components/schemas/TicketNoteAuthorRef',
        ),
        'entry_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'TimeEntryCreated' => 
    array (
      'description' => 'POST /tickets/{id}/time-entries response — a narrower shape than TimeEntry (no notes/analyst).',
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'ticket_id' => 
        array (
          'type' => 'string',
          'description' => 'Echoes the {id} path segment verbatim (not cast to int).',
        ),
        'minutes' => 
        array (
          'type' => 'integer',
        ),
        'entry_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'Workflow' => 
    array (
      'type' => 'object',
      'description' => 'A workflow with its full rule body — used by get/create/update.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'trigger_event' => 
        array (
          'type' => 'string',
        ),
        'company' => 
        array (
          'type' => 'object',
          'description' => 'The company this workflow runs for. Null = shared: it runs for every company (and on a single-company install, always).',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'is_active' =>
        array (
          'type' => 'boolean',
        ),
        'run_order' =>
        array (
          'type' => 'integer',
          'description' => 'Its place in the run order on its trigger (Workflows -> Run order). 0 = not placed yet: runs after the placed ones, oldest first. Set the order in the app.',
        ),
        'stop_after' =>
        array (
          'type' => 'boolean',
          'description' => 'When this workflow runs (its conditions match), the workflows after it on the same trigger do not run for that event; their run log says which one stopped them.',
        ),
        'created_by' =>
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'updated_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'last_run' => 
        array (
          '$ref' => '#/components/schemas/WorkflowLastRun',
        ),
        'run_count' => 
        array (
          'type' => 'integer',
        ),
        'conditions' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/WorkflowCondition',
          ),
        ),
        'actions' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/WorkflowActionStep',
          ),
        ),
      ),
    ),
    'WorkflowAction' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'key' => 
        array (
          'type' => 'string',
          'description' => 'The action type key, e.g. "ticket.set_status".',
        ),
        'label' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'args' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/WorkflowActionArg',
          ),
        ),
      ),
    ),
    'WorkflowActionArg' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'name' => 
        array (
          'type' => 'string',
        ),
        'type' => 
        array (
          'type' => 'string',
          'description' => 'Input type, e.g. text, select, lookup.',
        ),
        'label' => 
        array (
          'type' => 'string',
        ),
        'required' => 
        array (
          'type' => 'boolean',
        ),
        'default' => 
        array (
          'description' => 'The arg\'s default value; shape depends on its type (text, a number, true/false...), or null if none.',
        ),
        'supports_vars' => 
        array (
          'type' => 'boolean',
          'description' => 'Whether {{template}} variables may be used in this arg.',
        ),
        'lookup' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'Reference-data source to populate this arg from (e.g. "statuses"), if applicable.',
        ),
        'new_default' => 
        array (
          'nullable' => true,
          'type' => 'string',
          'description' => 'The value a NEWLY added action starts with, when it differs from default (a saved action missing the arg keeps meaning what it always meant). Send it when you create an action: the engine does not fill in a missing arg.',
        ),
        'options' => 
        array (
          'nullable' => true,
          'type' => 'array',
          'description' => 'For type select: the fixed choices. Send the value.',
          'items' => 
          array (
            'type' => 'object',
            'properties' => 
            array (
              'value' => 
              array (
                'type' => 'string',
              ),
              'label' => 
              array (
                'type' => 'string',
              ),
            ),
          ),
        ),
        'show_when' => 
        array (
          'nullable' => true,
          'type' => 'object',
          'description' => 'Only relevant when another arg of this action has one of the listed values, e.g. {"preset": ["custom"]}.',
        ),
      ),
    ),
    'WorkflowActionStep' => 
    array (
      'type' => 'object',
      'description' => 'One action step. type must be one of the engine\'s known action types (see GET /workflow-actions); args is a free-form map of that action\'s named arguments, values may contain {{template.vars}}.',
      'properties' => 
      array (
        'type' => 
        array (
          'type' => 'string',
        ),
        'args' => 
        array (
          'type' => 'object',
          'description' => 'Action-specific named arguments (dynamic — see GET /workflow-actions for the shape per action type).',
          'properties' => 
          array (
            'ticket_id' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'to' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'subject' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'body' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'x' => 
        array (
          'type' => 'integer',
        ),
        'y' => 
        array (
          'type' => 'integer',
        ),
      ),
    ),
    'WorkflowCondition' => 
    array (
      'type' => 'object',
      'description' => 'One condition clause. field is a dotted path into the trigger payload (see GET /workflow-triggers); op must be one of the engine\'s known operators for that field\'s type; value shape depends on the operator (e.g. a single value, or an array for "in").',
      'properties' => 
      array (
        'field' => 
        array (
          'type' => 'string',
        ),
        'op' => 
        array (
          'type' => 'string',
        ),
        'value' => 
        array (
          'nullable' => true,
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
        ),
        'x' => 
        array (
          'type' => 'integer',
        ),
        'y' => 
        array (
          'type' => 'integer',
        ),
      ),
    ),
    'WorkflowDeleted' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'deleted' => 
        array (
          'type' => 'boolean',
        ),
      ),
    ),
    'WorkflowExecution' => 
    array (
      'type' => 'object',
      'description' => 'Full execution detail, including the trigger payload snapshot and per-step log — used by GET /workflow-executions/{id}.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'workflow' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
              'nullable' => true,
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'trigger_event' => 
        array (
          'type' => 'string',
        ),
        'company' => 
        array (
          'type' => 'object',
          'description' => 'The company the triggering event belonged to. Null = none known (a settings event, or a run from before companies were recorded on runs).',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'status' => 
        array (
          'type' => 'string',
          'description' => 'One of: running, success, failed, skipped, aborted.',
        ),
        'started_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'finished_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'error_message' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'trigger_payload' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'Event payload snapshot (dynamic - its keys depend on the event).',
          'additionalProperties' => true,
          'properties' => 
          array (
            'ticket' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'subject' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
                'priority_id' => 
                array (
                  'type' => 'integer',
                ),
                'status_id' => 
                array (
                  'type' => 'integer',
                ),
                'department_id' => 
                array (
                  'type' => 'integer',
                  'nullable' => true,
                ),
                'type_id' => 
                array (
                  'type' => 'integer',
                  'nullable' => true,
                ),
                'assigned_analyst_id' => 
                array (
                  'type' => 'integer',
                ),
                'owner_id' => 
                array (
                  'type' => 'integer',
                ),
                'origin_id' => 
                array (
                  'type' => 'integer',
                  'nullable' => true,
                ),
                'created_by' => 
                array (
                  'type' => 'integer',
                ),
                'requester_email' => 
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'analyst_id' => 
            array (
              'type' => 'integer',
            ),
            'team_id' => 
            array (
              'type' => 'integer',
              'nullable' => true,
            ),
          ),
        ),
        'step_log' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'object',
            'properties' => 
            array (
              'kind' => 
              array (
                'type' => 'string',
                'nullable' => true,
              ),
              'index' => 
              array (
                'type' => 'integer',
              ),
              'field' => 
              array (
                'type' => 'string',
                'nullable' => true,
              ),
              'op' => 
              array (
                'type' => 'string',
                'nullable' => true,
              ),
              'value' => ['description' => 'What the condition compared against - any type'],
              'actual' => ['description' => 'The value the record had - any type'],
              'passed' => 
              array (
                'type' => 'boolean',
              ),
            ),
            'additionalProperties' => true,   // a condition step and an action step carry different keys
          ),
          'description' => 'Per-step results (dynamic).',
        ),
      ),
    ),
    'WorkflowExecutionSummary' => 
    array (
      'type' => 'object',
      'description' => 'An execution without its payload/step-log detail — used by the list endpoints.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'workflow' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
              'nullable' => true,
              'description' => 'Null when the parent workflow has been deleted (see name for the attribution snapshot).',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'trigger_event' => 
        array (
          'type' => 'string',
        ),
        'company' => 
        array (
          'type' => 'object',
          'description' => 'The company the triggering event belonged to. Null = none known (a settings event, or a run from before companies were recorded on runs).',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'status' => 
        array (
          'type' => 'string',
          'description' => 'One of: running, success, failed, skipped, aborted.',
        ),
        'started_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'finished_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'error_message' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'WorkflowFireResult' => 
    array (
      'type' => 'object',
      'description' => 'The manual test-fire result — a real execution that does NOT bump the workflow\'s run_count / last_run.',
      'properties' => 
      array (
        'execution_id' => 
        array (
          'type' => 'integer',
        ),
        'workflow_id' => 
        array (
          'type' => 'integer',
        ),
        'status' => 
        array (
          'type' => 'string',
          'description' => 'One of: success, failed, skipped, aborted.',
        ),
        'step_log' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'object',
          ),
          'description' => 'Per-step results (dynamic shape per action type).',
        ),
        'error_message' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
      ),
    ),
    'WorkflowLastRun' => 
    array (
      'type' => 'object',
      'nullable' => true,
      'description' => 'Null until the workflow has run at least once (manual test-fires do not update this).',
      'properties' => 
      array (
        'at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'status' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'One of: success, failed, skipped, aborted.',
        ),
      ),
    ),
    'WorkflowSummary' => 
    array (
      'type' => 'object',
      'description' => 'A workflow without its rule body — used by GET /workflows (the landing-page list).',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'trigger_event' => 
        array (
          'type' => 'string',
        ),
        'company' => 
        array (
          'type' => 'object',
          'description' => 'The company this workflow runs for. Null = shared: it runs for every company (and on a single-company install, always).',
          'allOf' => 
          array (
            0 => 
            array (
              '$ref' => '#/components/schemas/NamedRef',
            ),
          ),
          'nullable' => true,
        ),
        'is_active' =>
        array (
          'type' => 'boolean',
        ),
        'run_order' =>
        array (
          'type' => 'integer',
          'description' => 'Its place in the run order on its trigger (Workflows -> Run order). 0 = not placed yet: runs after the placed ones, oldest first. Set the order in the app.',
        ),
        'stop_after' =>
        array (
          'type' => 'boolean',
          'description' => 'When this workflow runs (its conditions match), the workflows after it on the same trigger do not run for that event; their run log says which one stopped them.',
        ),
        'created_by' =>
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'updated_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'last_run' => 
        array (
          '$ref' => '#/components/schemas/WorkflowLastRun',
        ),
        'run_count' => 
        array (
          'type' => 'integer',
        ),
        'conditions_count' => 
        array (
          'type' => 'integer',
        ),
        'actions_count' => 
        array (
          'type' => 'integer',
        ),
      ),
    ),
    'WorkflowTrigger' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'key' => 
        array (
          'type' => 'string',
          'description' => 'The trigger event key, e.g. "ticket.created".',
        ),
        'label' => 
        array (
          'type' => 'string',
        ),
        'fields' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/WorkflowTriggerField',
          ),
        ),
      ),
    ),
    'WorkflowTriggerField' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'path' => 
        array (
          'type' => 'string',
          'description' => 'Dotted condition-field path, e.g. "ticket.priority_id".',
        ),
        'type' => 
        array (
          'type' => 'string',
          'description' => 'The field\'s data type (e.g. string, number, boolean, select, date).',
        ),
        'operators' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
          'description' => 'The comparison operators valid for this field type.',
        ),
      ),
    ),
    'Project' => 
    array (
      'type' => 'object',
      'description' => 'A project (3.2.0). health is worked out, not stored - the health the portfolio shows.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'code' => 
        array (
          'type' => 'string',
          'description' => 'The reference people say out loud: the issued number (6.4.0 numbering, e.g. ORG-AP-IT-2027-0001) or, until it has one, PRJ-0042.',
        ),
        'number' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => '6.4.0: the number issued in its own format (Projects -> Settings -> Numbering); null until issued. Never changes once issued.',
        ),
        'number_values' => 
        array (
          'type' => 'object',
          'description' => '6.4.0: the value chosen from each numbering list, {list_id: value_id}.',
          'additionalProperties' => 
          array (
            'type' => 'integer',
          ),
        ),
        'parent' =>
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => '6.4.0 nested projects: the project this one sits inside, {id, code, name} - null at the top, or when the key\'s owner may not open the parent. Write it as parent_project_id.',
          'properties' =>
          array (
            'id' => array ('type' => 'integer'),
            'code' => array ('type' => 'string'),
            'name' => array ('type' => 'string'),
          ),
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'summary' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'goal' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'company' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'null = the Default company.',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'methodology' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'simple',
            1 => 'staged',
            2 => 'agile',
          ),
        ),
        'status' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'proposed',
            1 => 'active',
            2 => 'on_hold',
            3 => 'closed',
            4 => 'cancelled',
          ),
        ),
        'health' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'enum' => 
          array (
            0 => 'green',
            1 => 'amber',
            2 => 'red',
          ),
          'description' => 'null for a closed or cancelled project.',
        ),
        'health_mode' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'auto',
            1 => 'manual',
          ),
          'description' => 'auto = worked out; manual = set by hand.',
        ),
        'health_note' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'priority' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'low',
            1 => 'medium',
            2 => 'high',
            3 => 'critical',
          ),
          'description' => 'How much the project matters next to the others (3.3.0). The words shown for each are a setting.',
        ),
        'visibility' =>
        array (
          'type' => 'string',
          'enum' =>
          array (
            0 => 'everyone',
            1 => 'members',
          ),
          'description' => 'Who can see it (3.3.0): everyone with Projects, or its team and people who manage Projects. A members-only project the key\'s analyst may not see is not found.',
        ),
        'approval' =>
        array (
          'type' => 'string',
          'nullable' => true,
          'enum' => 
          array (
            0 => 'pending',
            1 => 'approved',
            2 => 'rejected',
          ),
          'description' => '3.3.0. Where a proposal\'s approval stands; null when the project needed none.',
        ),
        // GH #311: The site it is about - one of the record's company's locations or a shared one.
        'location' => ['type' => 'object', 'nullable' => true, 'description' => 'The site it is about (System -> Locations). Written as location_id.', 'properties' => [
          'id' => ['type' => 'integer'],
          'name' => ['type' => 'string'],
          'path' => ['type' => 'string', 'description' => 'The full path, e.g. UK > London > Floor 2.'],
        ]],
        'project_manager' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'start_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'target_end_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'actual_end_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'colour' => 
        array (
          'type' => 'string',
        ),
        'icon' => 
        array (
          'type' => 'string',
        ),
        'tools' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
          'description' => 'The tools switched on: people, scope, raci, raid, gates, budget.',
        ),
        'progress' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'percent' => 
            array (
              'type' => 'integer',
            ),
            'tasks_total' => 
            array (
              'type' => 'integer',
            ),
            'tasks_done' => 
            array (
              'type' => 'integer',
            ),
            'tasks_overdue' => 
            array (
              'type' => 'integer',
            ),
          ),
        ),
        'active_stage' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'exceptions' => 
        array (
          'type' => 'array',
          'description' => 'Tolerances exceeded now. kind: time, stage_time, risk or cost.',
          'items' => 
          array (
            'type' => 'object',
            'properties' => 
            array (
              'kind' => 
              array (
                'type' => 'string',
                'enum' => 
                array (
                  0 => 'time',
                  1 => 'stage_time',
                  2 => 'risk',
                  3 => 'cost',
                ),
              ),
              'allowed' => 
              array (
                'type' => 'integer',
              ),
              'late_days' => 
              array (
                'type' => 'integer',
                'nullable' => true,
              ),
              'score' => 
              array (
                'type' => 'integer',
                'nullable' => true,
              ),
              'over_pct' => 
              array (
                'type' => 'integer',
                'nullable' => true,
              ),
            ),
          ),
        ),
        'budget' => 
        array (
          'type' => 'object',
          'description' => 'Totals in the project\'s currency; see GET /projects/{id}/budget for the detail.',
          'properties' => 
          array (
            'currency' => 
            array (
              'type' => 'string',
            ),
            'planned' => 
            array (
              'type' => 'number',
            ),
            'actual' => 
            array (
              'type' => 'number',
            ),
            'forecast' => 
            array (
              'type' => 'number',
              'description' => '3.3.0. What it is now expected to cost.',
            ),
          ),
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
        ),
        'updated_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
        ),
        'closed_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'ProjectDeleteResult' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
          'description' => 'The project id from the path.',
        ),
        'deleted' => 
        array (
          'type' => 'boolean',
        ),
        'tasks_detached' => 
        array (
          'type' => 'integer',
          'description' => 'Its tasks are kept, taken out of the project.',
        ),
      ),
    ),
    'ProjectStage' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'kind' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'phase',
            1 => 'stage',
            2 => 'sprint',
          ),
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'goal' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'status' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'planned',
            1 => 'active',
            2 => 'closed',
          ),
        ),
        'position' => 
        array (
          'type' => 'integer',
        ),
        'start_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'end_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'tasks_total' => 
        array (
          'type' => 'integer',
        ),
        'tasks_done' => 
        array (
          'type' => 'integer',
        ),
        'gate' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'decision' => 
            array (
              'type' => 'string',
              'enum' => 
              array (
                0 => 'go',
                1 => 'go_with_conditions',
                2 => 'stop',
              ),
            ),
            'notes' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'decided_by' => 
            array (
              'type' => 'integer',
              'nullable' => true,
            ),
            'decided_at' => 
            array (
              'type' => 'string',
              'format' => 'date-time',
              'nullable' => true,
            ),
          ),
        ),
      ),
    ),
    'ProjectGateResult' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'stage' => 
        array (
          '$ref' => '#/components/schemas/ProjectStage',
        ),
        'closed' => 
        array (
          'type' => 'boolean',
        ),
        'next_stage' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'The stage this decision started, if any.',
        ),
      ),
    ),
    'ProjectItem' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'contributes_to' => 
        array (
          'type' => 'array',
          'description' => 'GH #592: objective item ids, in projects above, it contributes to (only projects the key may see)',
          'items' => 
          array (
            'type' => 'integer',
          ),
        ),
        'id' => 
        array (
          'type' => 'integer',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'acceptance_criteria' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'moscow' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'enum' => 
          array (
            0 => 'must',
            1 => 'should',
            2 => 'could',
            3 => 'wont',
          ),
        ),
        'status' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'proposed',
            1 => 'agreed',
            2 => 'in_progress',
            3 => 'accepted',
            4 => 'dropped',
          ),
        ),
        'stage' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'position' => 
        array (
          'type' => 'integer',
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
        ),
        'updated_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
        ),
      ),
    ),
    'ProjectRaidEntry' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'type' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'risk',
            1 => 'assumption',
            2 => 'issue',
            3 => 'decision',
            4 => 'lesson',
            5 => 'dependency',
          ),
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'status' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'open',
            1 => 'closed',
          ),
        ),
        'probability' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'impact' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'score' => 
        array (
          'type' => 'integer',
          'nullable' => true,
          'description' => 'probability x impact, risks only.',
        ),
        'response' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'enum' => 
          array (
            0 => 'avoid',
            1 => 'reduce',
            2 => 'transfer',
            3 => 'accept',
            4 => 'share',
          ),
        ),
        'response_plan' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'owner' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'due_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'ticket' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'number' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'subject' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'raised_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'updated_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'closed_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
        'escalation' =>
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'Set while the entry is escalated (3.3.0).',
          'properties' =>
          array (
            'at' =>
            array (
              'type' => 'string',
              'format' => 'date-time',
              'nullable' => true,
            ),
            'by' =>
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' =>
              array (
                'id' =>
                array (
                  'type' => 'integer',
                ),
                'name' =>
                array (
                  'type' => 'string',
                  'nullable' => true,
                ),
              ),
            ),
            'note' =>
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'decided_by' =>
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'Decisions: who decided (a name).',
        ),
        'decided_date' =>
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'rationale' =>
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'actions' =>
        array (
          'type' => 'array',
          'description' => 'Follow-up actions - project tasks (3.3.0).',
          'items' =>
          array (
            'type' => 'object',
            'properties' =>
            array (
              'task_id' =>
              array (
                'type' => 'integer',
              ),
              'title' =>
              array (
                'type' => 'string',
              ),
              'done' =>
              array (
                'type' => 'boolean',
              ),
              'due_date' =>
              array (
                'type' => 'string',
                'format' => 'date',
                'nullable' => true,
              ),
              'assignee' =>
              array (
                'type' => 'string',
                'nullable' => true,
              ),
            ),
          ),
        ),
      ),
    ),
    'ProjectBudgetLine' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'category' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'hardware',
            1 => 'software',
            2 => 'services',
            3 => 'labour',
            4 => 'travel',
            5 => 'other',
          ),
        ),
        'planned' => 
        array (
          'type' => 'number',
          'nullable' => true,
        ),
        'actual' => 
        array (
          'type' => 'number',
          'nullable' => true,
          'description' => 'What counts: the amount entered, else the contract\'s value in the same currency.',
        ),
        'actual_entered' => 
        array (
          'type' => 'number',
          'nullable' => true,
        ),
        'actual_source' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'enum' => 
          array (
            0 => 'typed',
            1 => 'contract',
          ),
        ),
        'currency_mismatch' => 
        array (
          'type' => 'boolean',
          'description' => 'true = its contract is in another currency: shown, not counted.',
        ),
        'contract' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'title' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'number' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'value' => 
            array (
              'type' => 'number',
              'nullable' => true,
            ),
            'currency' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'cost_centre' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'code' => 
            array (
              'type' => 'string',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
          ),
        ),
        'notes' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'planned_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
          'description' => '3.3.0. When the money is expected to go out.',
        ),
        'spent_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
          'description' => '3.3.0. When it went out.',
        ),
        'forecast' => 
        array (
          'type' => 'number',
          'nullable' => true,
          'description' => '3.3.0. What the line is now expected to cost: forecast_entered, otherwise the larger of planned and actual. null when it has neither.',
        ),
        'forecast_entered' => 
        array (
          'type' => 'number',
          'nullable' => true,
          'description' => '3.3.0. The forecast somebody typed, or null.',
        ),
        'accounts' => 
        array (
          'type' => 'array',
          'description' => '#282. The chart-of-accounts account(s) the line counts in, with the share of each (percent, adding up to 100). Empty = the project\'s account for other spending. Send it on POST/PATCH as [{account_id}] for one account, [{account_id, percent}] for a split, or [{account_id, amount}] with account_split "amount" (amounts must add up to the line\'s planned, else actual, else forecast). Leave it out to keep the line\'s accounts; [] removes them.',
          'items' => 
          array (
            'type' => 'object',
            'properties' => 
            array (
              'id' => 
              array (
                'type' => 'integer',
              ),
              'code' => 
              array (
                'type' => 'string',
              ),
              'name' => 
              array (
                'type' => 'string',
              ),
              'kind' => 
              array (
                'type' => 'string',
                'enum' => 
                array (
                  0 => 'expense',
                  1 => 'fixed_asset',
                  2 => 'payroll',
                  3 => 'income',
                ),
              ),
              'percent' => 
              array (
                'type' => 'number',
              ),
            ),
          ),
        ),
        'account_split' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => '#282. How a split was entered: percent or amount. The shares are always stored as percentages.',
        ),
        'task_id' =>
        array (
          'type' => 'integer',
          'nullable' => true,
          'description' => 'The top-level task of this project the line is a cost of; null = a cost of the project as a whole. Send it on POST/PATCH (null or 0 for none); leave it out to keep the line as it is. A task that leaves the project leaves its costs behind, as costs of the whole project.',
        ),
        'task' =>
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'The task named by task_id: id, title and stage_id (its stage, or null). Read only.',
          'properties' =>
          array (
            'id' =>
            array (
              'type' => 'integer',
            ),
            'title' =>
            array (
              'type' => 'string',
            ),
            'stage_id' =>
            array (
              'type' => 'integer',
              'nullable' => true,
            ),
          ),
        ),
      ),
    ),
    'ProjectBudget' => 
    array (
      'type' => 'object',
      'description' => 'In the project\'s currency. Amounts in different currencies are never added.',
      'properties' => 
      array (
        'currency' => 
        array (
          'type' => 'string',
        ),
        'planned' => 
        array (
          'type' => 'number',
        ),
        'actual' => 
        array (
          'type' => 'number',
        ),
        'remaining' => 
        array (
          'type' => 'number',
        ),
        'forecast' => 
        array (
          'type' => 'number',
          'description' => '3.3.0. What the project is now expected to cost (estimate at completion).',
        ),
        'cost_basis' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'actual',
            1 => 'forecast',
          ),
          'description' => '3.3.0. What the overspend tolerance measures.',
        ),
        'labour' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'mode' => 
            array (
              'type' => 'string',
              'enum' => 
              array (
                0 => 'hours',
                1 => 'rate',
                2 => 'analyst',
              ),
            ),
            'minutes' => 
            array (
              'type' => 'integer',
            ),
            'cost' => 
            array (
              'type' => 'number',
              'nullable' => true,
              'description' => 'null when labour is shown in hours.',
            ),
            'unpriced_minutes' => 
            array (
              'type' => 'integer',
            ),
            'to_come_hours' => 
            array (
              'type' => 'number',
              'description' => '3.3.0. Hours left on open tasks\' estimates.',
            ),
            'to_come_cost' => 
            array (
              'type' => 'number',
              'nullable' => true,
              'description' => '3.3.0. Those hours priced at today\'s rate; null in hours mode, with no rate, or when estimates are left out of the forecast.',
            ),
          ),
        ),
        'lines' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/ProjectBudgetLine',
          ),
        ),
        'by_account' => 
        array (
          '$ref' => '#/components/schemas/ProjectAccountBreakdown',
        ),
        'income' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => '#282. Income: totals and lines (null before Database Verification).',
          'properties' => 
          array (
            'planned' => 
            array (
              'type' => 'number',
            ),
            'received' => 
            array (
              'type' => 'number',
            ),
            'lines' => 
            array (
              'type' => 'array',
              'items' => 
              array (
                '$ref' => '#/components/schemas/ProjectIncomeLine',
              ),
            ),
          ),
        ),
        'labour_by_account' => 
        array (
          'type' => 'array',
          'nullable' => true,
          'description' => '#282. Where the logged time counts, account by account (null before Database Verification). account null = not assigned to an account. is_default = counted in the project\'s account for time because the task names none. cost null in hours mode.',
          'items' => 
          array (
            'type' => 'object',
            'properties' => 
            array (
              'account' => 
              array (
                'type' => 'object',
                'properties' => 
                array (
                  'id' => 
                  array (
                    'type' => 'integer',
                  ),
                  'code' => 
                  array (
                    'type' => 'string',
                  ),
                  'name' => 
                  array (
                    'type' => 'string',
                  ),
                  'kind' => 
                  array (
                    'type' => 'string',
                    'enum' => 
                    array (
                      0 => 'expense',
                      1 => 'fixed_asset',
                      2 => 'payroll',
                      3 => 'income',
                    ),
                  ),
                ),
                'nullable' => true,
              ),
              'minutes' => 
              array (
                'type' => 'integer',
              ),
              'cost' => 
              array (
                'type' => 'number',
                'nullable' => true,
              ),
              'is_default' => 
              array (
                'type' => 'boolean',
              ),
            ),
          ),
        ),
        'default_accounts' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => '#282. Where the project\'s time (labour) and its lines with no account (other) count. Each null when there is none. Change them with PATCH /projects/{id}/budget.',
          'properties' => 
          array (
            'labour' => 
            array (
              'type' => 'object',
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'code' => 
                array (
                  'type' => 'string',
                ),
                'name' => 
                array (
                  'type' => 'string',
                ),
                'kind' => 
                array (
                  'type' => 'string',
                  'enum' => 
                  array (
                    0 => 'expense',
                    1 => 'fixed_asset',
                    2 => 'payroll',
                    3 => 'income',
                  ),
                ),
                'source' => 
                array (
                  'type' => 'string',
                  'description' => 'project (its own) or install (Projects - Settings - Budget, by code)',
                ),
              ),
              'nullable' => true,
            ),
            'other' => 
            array (
              'type' => 'object',
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'code' => 
                array (
                  'type' => 'string',
                ),
                'name' => 
                array (
                  'type' => 'string',
                ),
                'kind' => 
                array (
                  'type' => 'string',
                  'enum' => 
                  array (
                    0 => 'expense',
                    1 => 'fixed_asset',
                    2 => 'payroll',
                    3 => 'income',
                  ),
                ),
                'source' => 
                array (
                  'type' => 'string',
                  'description' => 'project (its own) or install (Projects - Settings - Budget, by code)',
                ),
              ),
              'nullable' => true,
            ),
          ),
        ),
      ),
    ),
    'ProjectTaskSummary' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'stage_id' => 
        array (
          'type' => 'integer',
          'nullable' => true,
        ),
        'status' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'is_done' => 
        array (
          'type' => 'boolean',
        ),
        'due_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'assignee' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
      ),
    ),
    'ProjectLinks' => 
    array (
      'type' => 'object',
      'description' => 'By kind - asset, change, ticket, contract, cmdb, article, problem - only those the key\'s analyst may open.',
      'additionalProperties' => 
      array (
        'type' => 'array',
        'items' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'label' => 
            array (
              'type' => 'string',
            ),
            'detail' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'status' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
      ),
    ),
    'ProjectHistoryEntry' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'field' => 
        array (
          'type' => 'string',
        ),
        'old_value' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'new_value' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'source' => 
        array (
          'type' => 'string',
        ),
        'analyst' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
        ),
      ),
    ),
    'CostCentre' => 
    array (
      'type' => 'object',
      'description' => 'A cost centre (GH #160). Always one company\'s. The code is text, returned exactly as stored - "0010" stays "0010".',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'code' => 
        array (
          'type' => 'string',
          'description' => 'Unique per company, ignoring capitals.',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'billing_name' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'GH #614: the organisation or site a purchase order charged here is billed to. null on both billing fields = the parent cost centre\'s are used.',
        ),
        'billing_address' => 
        array (
          'type' => 'string',
          'nullable' => true,
          'description' => 'GH #614: the billing address, one line per line of the address.',
        ),
        'parent' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'null = top level.',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'code' => 
            array (
              'type' => 'string',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
          ),
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
          'description' => 'false = not offered for new assignments; kept on anything already charged to it.',
        ),
        'company' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
          ),
        ),
        'child_count' => 
        array (
          'type' => 'integer',
        ),
        'owner' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'GH #160: who answers for it, when a person. null when there is none, or the owner is a people group.',
          'properties' =>
          array (
            'id' =>
            array (
              'type' => 'integer',
            ),
            'name' =>
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'email' =>
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'active' =>
            array (
              'type' => 'boolean',
              'description' => 'false: the person has since been deactivated - kept and flagged, not removed.',
            ),
          ),
        ),
        'owner_group' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'The owner as a people group, when a team shares the budget. null otherwise.',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
              'nullable' => true,
            ),
          ),
        ),
        'deputy' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'Covers for the owner. null when there is none.',
          'properties' =>
          array (
            'id' =>
            array (
              'type' => 'integer',
            ),
            'name' =>
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'email' =>
            array (
              'type' => 'string',
              'nullable' => true,
            ),
            'active' =>
            array (
              'type' => 'boolean',
              'description' => 'false: the person has since been deactivated - kept and flagged, not removed.',
            ),
          ),
        ),
        // 31 Dec 2026
        'observers' =>
        array (
          'type' => 'array',
          'description' => 'The People groups who may see what is charged to this cost centre (and to the ones beneath it). Empty when there are none.',
          'items' =>
          array (
            'type' => 'object',
            'properties' =>
            array (
              'id' =>
              array (
                'type' => 'integer',
              ),
              'name' =>
              array (
                'type' => 'string',
              ),
              'active' =>
              array (
                'type' => 'boolean',
                'description' => 'false: the group has since been switched off - kept and flagged, and counts for nothing.',
              ),
            ),
          ),
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
        ),
        'updated_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    // 31 Dec 2026: the groups who observe every cost centre
    'CostCentreObserveAll' =>
    array (
      'type' => 'object',
      'properties' =>
      array (
        'groups' =>
        array (
          'type' => 'array',
          'items' =>
          array (
            'type' => 'object',
            'properties' =>
            array (
              'id' =>
              array (
                'type' => 'integer',
              ),
              'name' =>
              array (
                'type' => 'string',
              ),
              'active' =>
              array (
                'type' => 'boolean',
                'description' => 'false: the group has since been switched off - kept and flagged, and counts for nothing.',
              ),
            ),
          ),
        ),
      ),
    ),
    'CostCentreSyncResult' => 
    array (
      'type' => 'object',
      'description' => 'What a sync did (or, with dry_run, would do).',
      'properties' => 
      array (
        'company_id' => 
        array (
          'type' => 'integer',
        ),
        'applied' => 
        array (
          'type' => 'boolean',
        ),
        'dry_run' => 
        array (
          'type' => 'boolean',
        ),
        'counts' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'create' => 
            array (
              'type' => 'integer',
            ),
            'update' => 
            array (
              'type' => 'integer',
            ),
            'unchanged' => 
            array (
              'type' => 'integer',
            ),
            'deactivate' => 
            array (
              'type' => 'integer',
            ),
          ),
        ),
        'changes' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'object',
            'properties' => 
            array (
              'line' => 
              array (
                'type' => 'integer',
                'nullable' => true,
                'description' => '1-based position in cost_centres; null for one made inactive because it was missing from the list.',
              ),
              'code' => 
              array (
                'type' => 'string',
              ),
              'name' => 
              array (
                'type' => 'string',
              ),
              'action' => 
              array (
                'type' => 'string',
                'enum' => 
                array (
                  0 => 'create',
                  1 => 'update',
                  2 => 'deactivate',
                ),
              ),
              'changes' => 
              array (
                'type' => 'array',
                'items' => 
                array (
                  'type' => 'string',
                  'enum' => 
                  array (
                    0 => 'code',
                    1 => 'name',
                    2 => 'description',
                    3 => 'is_active',
                    4 => 'parent',
                  ),
                ),
              ),
            ),
          ),
        ),
      ),
    ),
    'Account' => 
    array (
      'type' => 'object',
      'description' => 'A account (GH #160). Always one company\'s. The code is text, returned exactly as stored - "0010" stays "0010".',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'code' => 
        array (
          'type' => 'string',
          'description' => 'Unique per company, ignoring capitals.',
        ),
        'name' => 
        array (
          'type' => 'string',
        ),
        'kind' => 
        array (
          'type' => 'string',
          'enum' => 
          array (
            0 => 'expense',
            1 => 'fixed_asset',
            2 => 'payroll',
            3 => 'income',
          ),
          'description' => 'Which section of a project\'s By-account breakdown the account is counted in.',
        ),
        'description' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'parent' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => 'null = top level.',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'code' => 
            array (
              'type' => 'string',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
          ),
        ),
        'is_active' => 
        array (
          'type' => 'boolean',
          'description' => 'false = not offered for new assignments; kept on anything already charged to it.',
        ),
        'company' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
          ),
        ),
        'child_count' => 
        array (
          'type' => 'integer',
        ),
        'catalogue_account' =>
        array (
          'type' => 'object',
          'nullable' => true,
          'description' => '6.4.0: the account of the second catalogue (System -> Chart of Accounts) this one rolls up to, {id, code, name}, or null. Write it as catalogue_account_id.',
          'properties' =>
          array (
            'id' => array ('type' => 'integer'),
            'code' => array ('type' => 'string'),
            'name' => array ('type' => 'string'),
          ),
        ),
        'created_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
        ),
        'updated_at' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
          'nullable' => true,
        ),
      ),
    ),
    'AccountSyncResult' => 
    array (
      'type' => 'object',
      'description' => 'What a sync did (or, with dry_run, would do).',
      'properties' => 
      array (
        'company_id' => 
        array (
          'type' => 'integer',
        ),
        'applied' => 
        array (
          'type' => 'boolean',
        ),
        'dry_run' => 
        array (
          'type' => 'boolean',
        ),
        'counts' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'create' => 
            array (
              'type' => 'integer',
            ),
            'update' => 
            array (
              'type' => 'integer',
            ),
            'unchanged' => 
            array (
              'type' => 'integer',
            ),
            'deactivate' => 
            array (
              'type' => 'integer',
            ),
          ),
        ),
        'changes' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'object',
            'properties' => 
            array (
              'line' => 
              array (
                'type' => 'integer',
                'nullable' => true,
                'description' => '1-based position in accounts; null for one made inactive because it was missing from the list.',
              ),
              'code' => 
              array (
                'type' => 'string',
              ),
              'name' => 
              array (
                'type' => 'string',
              ),
              'action' => 
              array (
                'type' => 'string',
                'enum' => 
                array (
                  0 => 'create',
                  1 => 'update',
                  2 => 'deactivate',
                ),
              ),
              'changes' => 
              array (
                'type' => 'array',
                'items' => 
                array (
                  'type' => 'string',
                  'enum' => 
                  array (
                    0 => 'code',
                    1 => 'name',
                    2 => 'description',
                    3 => 'is_active',
                    4 => 'parent',
                  ),
                ),
              ),
            ),
          ),
        ),
      ),
    ),
    'ProjectTaskAccounts' => 
    array (
      'type' => 'object',
      'description' => '#282. Where a project task\'s logged time counts. accounts null = none of its own (a subtask then follows parent_accounts; a task, the project\'s account for time). Set with PATCH {accounts: [] | [{account_id}] | [{account_id, percent}, ...] adding up to 100}; percentages only. Each change is a version from that day (history); Projects - Settings - Budget decides whether all of a task\'s time follows the latest version or each hour the version in force when it was logged.',
      'properties' => 
      array (
        'task_id' => 
        array (
          'type' => 'integer',
        ),
        'accounts' => 
        array (
          'type' => 'array',
          'nullable' => true,
          'items' => 
          array (
            'type' => 'object',
            'properties' => 
            array (
              'id' => 
              array (
                'type' => 'integer',
              ),
              'code' => 
              array (
                'type' => 'string',
              ),
              'name' => 
              array (
                'type' => 'string',
              ),
              'kind' => 
              array (
                'type' => 'string',
                'enum' => 
                array (
                  0 => 'expense',
                  1 => 'fixed_asset',
                  2 => 'payroll',
                  3 => 'income',
                ),
              ),
              'percent' => 
              array (
                'type' => 'number',
              ),
            ),
          ),
        ),
        'parent_accounts' => 
        array (
          'type' => 'array',
          'nullable' => true,
          'items' => 
          array (
            'type' => 'object',
            'properties' => 
            array (
              'id' => 
              array (
                'type' => 'integer',
              ),
              'code' => 
              array (
                'type' => 'string',
              ),
              'name' => 
              array (
                'type' => 'string',
              ),
              'kind' => 
              array (
                'type' => 'string',
                'enum' => 
                array (
                  0 => 'expense',
                  1 => 'fixed_asset',
                  2 => 'payroll',
                  3 => 'income',
                ),
              ),
              'percent' => 
              array (
                'type' => 'number',
              ),
            ),
          ),
        ),
        'history' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'object',
            'properties' => 
            array (
              'from' => 
              array (
                'type' => 'string',
                'format' => 'date',
              ),
              'accounts' => 
              array (
                'type' => 'array',
                'items' => 
                array (
                  'type' => 'object',
                  'properties' => 
                  array (
                    'id' => 
                    array (
                      'type' => 'integer',
                    ),
                    'code' => 
                    array (
                      'type' => 'string',
                    ),
                    'name' => 
                    array (
                      'type' => 'string',
                    ),
                    'kind' => 
                    array (
                      'type' => 'string',
                      'enum' => 
                      array (
                        0 => 'expense',
                        1 => 'fixed_asset',
                        2 => 'payroll',
                        3 => 'income',
                      ),
                    ),
                    'percent' => 
                    array (
                      'type' => 'number',
                    ),
                  ),
                ),
              ),
            ),
          ),
        ),
      ),
    ),
    'ProjectIncomeLine' => 
    array (
      'type' => 'object',
      'description' => '#282. Money a project brings in, in its currency. Never part of the budget\'s planned / actual. On POST/PATCH send title (required), planned, received, planned_date, received_date (not in the future), account_id (an active income account of the project\'s company), notes.',
      'properties' => 
      array (
        'id' => 
        array (
          'type' => 'integer',
        ),
        'title' => 
        array (
          'type' => 'string',
        ),
        'planned' => 
        array (
          'type' => 'number',
          'nullable' => true,
        ),
        'received' => 
        array (
          'type' => 'number',
          'nullable' => true,
        ),
        'planned_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'received_date' => 
        array (
          'type' => 'string',
          'format' => 'date',
          'nullable' => true,
        ),
        'notes' => 
        array (
          'type' => 'string',
          'nullable' => true,
        ),
        'account' => 
        array (
          'type' => 'object',
          'nullable' => true,
          'properties' => 
          array (
            'id' => 
            array (
              'type' => 'integer',
            ),
            'code' => 
            array (
              'type' => 'string',
            ),
            'name' => 
            array (
              'type' => 'string',
            ),
            'kind' => 
            array (
              'type' => 'string',
            ),
          ),
        ),
      ),
    ),
    'ProjectAccountBreakdown' => 
    array (
      'type' => 'object',
      'description' => '#282. Costs and income by chart-of-accounts account, in one currency. The costs equal the budget\'s planned / actual / forecast (the same rules, including "nothing counted twice" for labour); a line or time with no account counts in the project\'s default account, or in unassigned. Income is never netted into costs; net = income less costs.',
      'properties' => 
      array (
        'currency' => 
        array (
          'type' => 'string',
        ),
        'projects' => 
        array (
          'type' => 'integer',
          'description' => 'GET /projects/by-account only: how many projects are in this currency\'s figures.',
        ),
        'sections' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'expense' => 
            array (
              'type' => 'object',
              'properties' => 
              array (
                'rows' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'object',
                    'properties' => 
                    array (
                      'account' => 
                      array (
                        'type' => 'object',
                        'nullable' => true,
                        'properties' => 
                        array (
                          'id' => 
                          array (
                            'type' => 'integer',
                          ),
                          'code' => 
                          array (
                            'type' => 'string',
                          ),
                          'name' => 
                          array (
                            'type' => 'string',
                          ),
                          'kind' => 
                          array (
                            'type' => 'string',
                          ),
                        ),
                      ),
                      'planned' => 
                      array (
                        'type' => 'number',
                      ),
                      'actual' => 
                      array (
                        'type' => 'number',
                      ),
                      'forecast' => 
                      array (
                        'type' => 'number',
                      ),
                      'minutes' => 
                      array (
                        'type' => 'integer',
                        'description' => 'Time logged in this account (labour has no money in hours mode).',
                      ),
                    ),
                  ),
                ),
                'planned' => 
                array (
                  'type' => 'number',
                ),
                'actual' => 
                array (
                  'type' => 'number',
                ),
                'forecast' => 
                array (
                  'type' => 'number',
                ),
                'minutes' => 
                array (
                  'type' => 'integer',
                ),
              ),
            ),
            'fixed_asset' => 
            array (
              'type' => 'object',
              'properties' => 
              array (
                'rows' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'object',
                    'properties' => 
                    array (
                      'account' => 
                      array (
                        'type' => 'object',
                        'nullable' => true,
                        'properties' => 
                        array (
                          'id' => 
                          array (
                            'type' => 'integer',
                          ),
                          'code' => 
                          array (
                            'type' => 'string',
                          ),
                          'name' => 
                          array (
                            'type' => 'string',
                          ),
                          'kind' => 
                          array (
                            'type' => 'string',
                          ),
                        ),
                      ),
                      'planned' => 
                      array (
                        'type' => 'number',
                      ),
                      'actual' => 
                      array (
                        'type' => 'number',
                      ),
                      'forecast' => 
                      array (
                        'type' => 'number',
                      ),
                      'minutes' => 
                      array (
                        'type' => 'integer',
                        'description' => 'Time logged in this account (labour has no money in hours mode).',
                      ),
                    ),
                  ),
                ),
                'planned' => 
                array (
                  'type' => 'number',
                ),
                'actual' => 
                array (
                  'type' => 'number',
                ),
                'forecast' => 
                array (
                  'type' => 'number',
                ),
                'minutes' => 
                array (
                  'type' => 'integer',
                ),
              ),
            ),
            'payroll' => 
            array (
              'type' => 'object',
              'properties' => 
              array (
                'rows' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'object',
                    'properties' => 
                    array (
                      'account' => 
                      array (
                        'type' => 'object',
                        'nullable' => true,
                        'properties' => 
                        array (
                          'id' => 
                          array (
                            'type' => 'integer',
                          ),
                          'code' => 
                          array (
                            'type' => 'string',
                          ),
                          'name' => 
                          array (
                            'type' => 'string',
                          ),
                          'kind' => 
                          array (
                            'type' => 'string',
                          ),
                        ),
                      ),
                      'planned' => 
                      array (
                        'type' => 'number',
                      ),
                      'actual' => 
                      array (
                        'type' => 'number',
                      ),
                      'forecast' => 
                      array (
                        'type' => 'number',
                      ),
                      'minutes' => 
                      array (
                        'type' => 'integer',
                        'description' => 'Time logged in this account (labour has no money in hours mode).',
                      ),
                    ),
                  ),
                ),
                'planned' => 
                array (
                  'type' => 'number',
                ),
                'actual' => 
                array (
                  'type' => 'number',
                ),
                'forecast' => 
                array (
                  'type' => 'number',
                ),
                'minutes' => 
                array (
                  'type' => 'integer',
                ),
              ),
            ),
            'income' => 
            array (
              'type' => 'object',
              'properties' => 
              array (
                'rows' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'object',
                    'properties' => 
                    array (
                      'account' => 
                      array (
                        'type' => 'object',
                        'nullable' => true,
                        'properties' => 
                        array (
                          'id' => 
                          array (
                            'type' => 'integer',
                          ),
                          'code' => 
                          array (
                            'type' => 'string',
                          ),
                          'name' => 
                          array (
                            'type' => 'string',
                          ),
                          'kind' => 
                          array (
                            'type' => 'string',
                          ),
                        ),
                      ),
                      'planned' => 
                      array (
                        'type' => 'number',
                      ),
                      'actual' => 
                      array (
                        'type' => 'number',
                      ),
                      'forecast' => 
                      array (
                        'type' => 'number',
                      ),
                      'minutes' => 
                      array (
                        'type' => 'integer',
                        'description' => 'Time logged in this account (labour has no money in hours mode).',
                      ),
                    ),
                  ),
                ),
                'planned' => 
                array (
                  'type' => 'number',
                ),
                'actual' => 
                array (
                  'type' => 'number',
                ),
                'forecast' => 
                array (
                  'type' => 'number',
                ),
                'minutes' => 
                array (
                  'type' => 'integer',
                ),
              ),
            ),
          ),
        ),
        'unassigned' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'account' => 
            array (
              'type' => 'object',
              'nullable' => true,
              'properties' => 
              array (
                'id' => 
                array (
                  'type' => 'integer',
                ),
                'code' => 
                array (
                  'type' => 'string',
                ),
                'name' => 
                array (
                  'type' => 'string',
                ),
                'kind' => 
                array (
                  'type' => 'string',
                ),
              ),
            ),
            'planned' => 
            array (
              'type' => 'number',
            ),
            'actual' => 
            array (
              'type' => 'number',
            ),
            'forecast' => 
            array (
              'type' => 'number',
            ),
            'minutes' => 
            array (
              'type' => 'integer',
              'description' => 'Time logged in this account (labour has no money in hours mode).',
            ),
          ),
          'nullable' => true,
        ),
        'costs' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'planned' => 
            array (
              'type' => 'number',
            ),
            'actual' => 
            array (
              'type' => 'number',
            ),
            'forecast' => 
            array (
              'type' => 'number',
            ),
          ),
        ),
        'income' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'planned' => 
            array (
              'type' => 'number',
            ),
            'actual' => 
            array (
              'type' => 'number',
            ),
            'forecast' => 
            array (
              'type' => 'number',
            ),
          ),
        ),
        'net' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'planned' => 
            array (
              'type' => 'number',
            ),
            'actual' => 
            array (
              'type' => 'number',
            ),
            'forecast' => 
            array (
              'type' => 'number',
            ),
          ),
        ),
      ),
    ),
  ),
  'responses' => 
  array (
    // Major incidents
    'GET /major-incidents' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/MajorIncident']],
    'POST /major-incidents' => ['$ref' => '#/components/schemas/MajorIncident'],
    'GET /major-incidents/{id}' => ['$ref' => '#/components/schemas/MajorIncident'],
    'PATCH /major-incidents/{id}' => ['$ref' => '#/components/schemas/MajorIncident'],
    'POST /major-incidents/{id}/updates' => ['$ref' => '#/components/schemas/MajorIncident'],
    'PUT /major-incidents/{id}/roles/{role_id}' => ['$ref' => '#/components/schemas/MajorIncident'],
    'POST /major-incidents/{id}/resolve' => ['$ref' => '#/components/schemas/MajorIncident'],
    'POST /major-incidents/{id}/stand-down' => ['$ref' => '#/components/schemas/MajorIncident'],
    'GET /major-incident-roles' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/MajorIncidentRole']],
    'GET /major-incident-criteria' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/MajorIncidentCriterion']],
    // News (wiki News-Design)
    'GET /news/stories' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/NewsStory']],
    'POST /news/stories' => ['$ref' => '#/components/schemas/NewsStory'],
    'GET /news/stories/{id}' => ['$ref' => '#/components/schemas/NewsStory'],
    'PATCH /news/stories/{id}' => ['$ref' => '#/components/schemas/NewsStory'],
    'DELETE /news/stories/{id}' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'deleted' => ['type' => 'boolean']]],
    'POST /news/stories/{id}/publish' => ['$ref' => '#/components/schemas/NewsStory'],
    'POST /news/stories/{id}/withdraw' => ['$ref' => '#/components/schemas/NewsStory'],
    'GET /news/stories/{id}/reads' => ['$ref' => '#/components/schemas/NewsReads'],
    'POST /news/stories/{id}/images' => ['$ref' => '#/components/schemas/NewsImage'],
    'GET /users/{id}/photo' => ['$ref' => '#/components/schemas/ProfilePhoto'],
    'PUT /users/{id}/photo' => ['$ref' => '#/components/schemas/ProfilePhoto'],
    'DELETE /users/{id}/photo' => ['$ref' => '#/components/schemas/ProfilePhoto'],
    'GET /analysts/{id}/photo' => ['$ref' => '#/components/schemas/ProfilePhoto'],
    'PUT /analysts/{id}/photo' => ['$ref' => '#/components/schemas/ProfilePhoto'],
    'DELETE /analysts/{id}/photo' => ['$ref' => '#/components/schemas/ProfilePhoto'],
    'GET /news/topics' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/NewsTopic']],
    'GET /news/templates' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/NewsTemplate']],
    'GET /news/templates/{id}' => ['$ref' => '#/components/schemas/NewsTemplate'],
    // #554: /shipments
    'GET /shipments' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Shipment']],
    'POST /shipments' => ['$ref' => '#/components/schemas/Shipment'],
    'GET /shipments/track' => ['$ref' => '#/components/schemas/ShipmentTrack'],
    'GET /shipments/{id}' => ['$ref' => '#/components/schemas/Shipment'],
    'PATCH /shipments/{id}' => ['$ref' => '#/components/schemas/Shipment'],
    'POST /shipments/{id}/state' => ['$ref' => '#/components/schemas/Shipment'],
    'POST /shipments/{id}/assets' => ['$ref' => '#/components/schemas/Shipment'],
    'DELETE /shipments/{id}/assets/{asset_id}' => ['$ref' => '#/components/schemas/Shipment'],
    'POST /shipments/{id}/acknowledge' => ['$ref' => '#/components/schemas/Shipment'],
    'POST /shipments/{id}/links' => ['$ref' => '#/components/schemas/Shipment'],
    'DELETE /shipments/{id}/links/{link_id}' => ['$ref' => '#/components/schemas/Shipment'],
    'GET /shipment-states' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/ShipmentState']],
    'GET /shipment-purposes' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/ShipmentPurpose']],
    'GET /courier-services' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/CourierService']],
    // 7.0.0: /purchase-orders
    'GET /purchase-orders' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/PurchaseOrder']],
    'POST /purchase-orders' => ['$ref' => '#/components/schemas/PurchaseOrder'],
    'GET /purchase-orders/{id}' => ['$ref' => '#/components/schemas/PurchaseOrder'],
    'PATCH /purchase-orders/{id}' => ['$ref' => '#/components/schemas/PurchaseOrder'],
    'DELETE /purchase-orders/{id}' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'deleted' => ['type' => 'boolean']]],
    'GET /purchase-orders/{id}/history' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/PurchaseOrderHistoryEntry']],
    'GET /purchase-orders/spend' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/PurchaseOrderSpend']],
    'GET /purchase-order-statuses' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/PurchaseOrderStatus']],
    'GET /purchase-orders/budgets' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/PurchaseOrderBudget']],   // 7.0.0 stage 3
    'GET /purchase-orders/budgets/{id}' => ['$ref' => '#/components/schemas/PurchaseOrderBudget'],
    'POST /purchase-orders/{id}/received' => ['$ref' => '#/components/schemas/PurchaseOrder'],
    'GET /purchase-orders/{id}/approval' => ['$ref' => '#/components/schemas/PurchaseOrderApproval'],
    'POST /purchase-orders/{id}/approval' => ['$ref' => '#/components/schemas/PurchaseOrderApproval'],
    'POST /purchase-orders/{id}/approval/decision' => ['$ref' => '#/components/schemas/PurchaseOrderApproval'],
    'POST /purchase-orders/{id}/approval/withdraw' => ['$ref' => '#/components/schemas/PurchaseOrderApproval'],
    'POST /purchase-orders/{id}/approval/resubmit' => ['$ref' => '#/components/schemas/PurchaseOrderApproval'],
    'POST /purchase-orders/{id}/approval/reopen' => ['$ref' => '#/components/schemas/PurchaseOrderApproval'],
    'GET /knowledge/folders' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/KnowledgeFolder']],
    'POST /knowledge/folders' => ['$ref' => '#/components/schemas/KnowledgeFolder'],
    'GET /knowledge/folders/{id}' => ['$ref' => '#/components/schemas/KnowledgeFolder'],
    'GET /search' => ['$ref' => '#/components/schemas/GlobalSearchResult'],   // Global Search
    'GET /knowledge/articles/{id}/images' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/KnowledgeImage']],
    'POST /knowledge/articles/{id}/images' => ['$ref' => '#/components/schemas/KnowledgeImage'],
    'GET /knowledge/images/constraints' => ['$ref' => '#/components/schemas/KnowledgeImageConstraints'],
    'GET /knowledge/articles/{id}/documents' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/KnowledgeDocument']],
    'POST /knowledge/articles/{id}/documents' => ['$ref' => '#/components/schemas/KnowledgeDocument'],
    'POST /knowledge/articles/{id}/documents/{document_id}/link' => ['$ref' => '#/components/schemas/KnowledgeDocument'],
    'PATCH /knowledge/articles/{id}/documents/{document_id}' => ['$ref' => '#/components/schemas/KnowledgeDocument'],
    'DELETE /knowledge/articles/{id}/documents/{document_id}' => ['$ref' => '#/components/schemas/KnowledgeDocumentRemoved'],
    'GET /uploads/limits' => ['$ref' => '#/components/schemas/UploadLimits'],
    'POST /uploads' => ['$ref' => '#/components/schemas/Upload'],
    'PUT /uploads/{upload_id}' => ['$ref' => '#/components/schemas/Upload'],
    'GET /uploads/{upload_id}' => ['$ref' => '#/components/schemas/Upload'],
    'DELETE /uploads/{upload_id}' => ['$ref' => '#/components/schemas/UploadDeleted'],
    'GET /knowledge/articles/{id}/access' => ['$ref' => '#/components/schemas/KnowledgeAccess'],
    'GET /knowledge/folders/{id}/access' => ['$ref' => '#/components/schemas/KnowledgeAccess'],
    'PATCH /knowledge/articles/{id}/access' => ['$ref' => '#/components/schemas/KnowledgeAccess'],
    'PATCH /knowledge/folders/{id}/access' => ['$ref' => '#/components/schemas/KnowledgeAccess'],
    'GET /domains/{id}/endpoints' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/DomainEndpoint',
      ),
    ),
    'POST /domains/{id}/endpoints' => 
    array (
      '$ref' => '#/components/schemas/DomainEndpoint',
    ),
    'PATCH /domains/{id}/endpoints/{endpoint_id}' => 
    array (
      '$ref' => '#/components/schemas/DomainEndpoint',
    ),
    'DELETE /domains/{id}/endpoints/{endpoint_id}' => 
    array (
      '$ref' => '#/components/schemas/DeleteAck',
    ),
    'GET /domains/{id}/expected-records' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/DomainExpectedRecord',
      ),
    ),
    'POST /domains/{id}/expected-records' => 
    array (
      '$ref' => '#/components/schemas/DomainExpectedRecord',
    ),
    'PATCH /domains/{id}/expected-records/{record_id}' => 
    array (
      '$ref' => '#/components/schemas/DomainExpectedRecord',
    ),
    'DELETE /domains/{id}/expected-records/{record_id}' => 
    array (
      '$ref' => '#/components/schemas/DeleteAck',
    ),
    'GET /domain-trust-profiles' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/DomainTrustProfile',
      ),
    ),
    'POST /domain-trust-profiles' => 
    array (
      '$ref' => '#/components/schemas/DomainTrustProfile',
    ),
    'PATCH /domain-trust-profiles/{id}' => 
    array (
      '$ref' => '#/components/schemas/DomainTrustProfile',
    ),
    'DELETE /domain-trust-profiles/{id}' => 
    array (
      '$ref' => '#/components/schemas/DeleteAck',
    ),
    'GET /changes/{id}/attachments' => ['type'=>'array','items'=>['$ref'=>'#/components/schemas/ChangeEvidenceAttachment']],
    'GET /projects/{id}/documents' => ['type'=>'array','items'=>['$ref'=>'#/components/schemas/ProjectDocument']],
    'POST /projects/{id}/documents' => ['$ref'=>'#/components/schemas/ProjectDocument'],
    'POST /projects/{id}/documents/{document_id}/link' => ['$ref'=>'#/components/schemas/ProjectDocument'],
    // GH #606: a contract's documents have exactly a project's fields (apiSerializeDocumentAt), content_url under the contract.
    'GET /contracts/{id}/documents' => ['type'=>'array','items'=>['$ref'=>'#/components/schemas/ContractDocument']],
    'POST /contracts/{id}/documents' => ['$ref'=>'#/components/schemas/ContractDocument'],
    'POST /contracts/{id}/documents/{document_id}/link' => ['$ref'=>'#/components/schemas/ContractDocument'],
    'POST /changes/{id}/attachments' => ['$ref'=>'#/components/schemas/ChangeEvidenceAttachment'],
    'GET /assets/{id}/inventory'=>['type'=>'array','items'=>['$ref'=>'#/components/schemas/AssetInventoryProvenance']],
    'GET /assets/{id}/connections'=>['$ref'=>'#/components/schemas/AssetConnections'],
    'POST /assets/{id}/inventory'=>['$ref'=>'#/components/schemas/AssetInventoryResult'],
    'DELETE /assets/{id}/inventory/{source}'=>['type'=>'object', 'properties'=>[
      'asset_id'=>['type'=>'integer'], 'source'=>['type'=>'string'],
      'removed'=>['type'=>'object', 'properties'=>['software'=>['type'=>'integer'], 'disks'=>['type'=>'integer'], 'network_adapters'=>['type'=>'integer']]],
    ]],
    'DELETE /domains/{id}' => 
    array (
      '$ref' => '#/components/schemas/DeleteAck',
    ),
    'GET /domain-registrar-accounts' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/DomainRegistrarAccount',
      ),
    ),
    'GET /domain-statuses' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/DomainStatus',
      ),
    ),
    'GET /domains' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/Domain',
      ),
    ),
    'GET /domains/{id}' => 
    array (
      '$ref' => '#/components/schemas/Domain',
    ),
    'GET /domains/{id}/findings' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/DomainFinding',
      ),
    ),
    'GET /domains/{id}/history' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/DomainHistoryEntry',
      ),
    ),
    'PATCH /analysts/{id}' => 
    array (
      '$ref' => '#/components/schemas/AnalystDetail',
    ),
    'PATCH /analysts/{id}/access' => 
    array (
      '$ref' => '#/components/schemas/AnalystAccess',
    ),
    'PATCH /domains/{id}' => 
    array (
      '$ref' => '#/components/schemas/Domain',
    ),
    'POST /analysts' => 
    array (
      '$ref' => '#/components/schemas/AnalystDetail',
    ),
    'POST /domains' => 
    array (
      '$ref' => '#/components/schemas/Domain',
    ),
    'POST /domains/{id}/check' => 
    array (
      '$ref' => '#/components/schemas/DomainCheckResult',
    ),
    'POST /domains/{id}/move-to-company' => ['$ref' => '#/components/schemas/DomainMoved'],   // GH #384
    'POST /changes/{id}/move-to-company' => ['$ref' => '#/components/schemas/ChangeMoved'],   // GH #390
    'POST /domains/{id}/lookup' => 
    array (
      '$ref' => '#/components/schemas/DomainWithChanges',
    ),
    'DELETE /assets/{id}/assignments/{user_id}' => 
    array (
      '$ref' => '#/components/schemas/AssetAssignmentDeleted',
    ),
    'DELETE /calendar/events/{id}' => 
    array (
      '$ref' => '#/components/schemas/CalendarEventDeleted',
    ),
    'DELETE /changes/{id}' => 
    array (
      '$ref' => '#/components/schemas/ChangeDeleteResult',
    ),
    'DELETE /changes/{id}/comments/{comment_id}' => 
    array (
      '$ref' => '#/components/schemas/ChangeCommentDeleteResult',
    ),
    'DELETE /cmdb/objects/{id}' => 
    array (
      '$ref' => '#/components/schemas/CmdbObjectDeleteResult',
    ),
    'DELETE /cmdb/objects/{id}/relationships/{rel_id}' => 
    array (
      '$ref' => '#/components/schemas/CmdbRelationshipDeleteResult',
    ),
    'DELETE /cmdb/objects/{id}/tickets/{ticket_id}' => 
    array (
      '$ref' => '#/components/schemas/CmdbTicketUnlinkResult',
    ),
    'DELETE /contracts/{id}' => 
    array (
      '$ref' => '#/components/schemas/DeleteAck',
    ),
    'DELETE /forms/{id}' => 
    array (
      '$ref' => '#/components/schemas/FormDeleted',
    ),
    'DELETE /forms/{id}/submissions/{submission_id}' => 
    array (
      '$ref' => '#/components/schemas/FormSubmissionDeleted',
    ),
    'DELETE /knowledge/articles/{id}' => 
    array (
      '$ref' => '#/components/schemas/KnowledgeArticleArchiveAck',
    ),
    'DELETE /knowledge/articles/{id}/permanent' => 
    array (
      '$ref' => '#/components/schemas/KnowledgeArticlePurgeAck',
    ),
    'DELETE /morning-checks/checks/{id}' => 
    array (
      '$ref' => '#/components/schemas/MorningCheckDeleted',
    ),
    'DELETE /network-diagrams/{id}' => 
    array (
      '$ref' => '#/components/schemas/NetworkDiagramDeleteAck',
    ),
    'DELETE /network-diagrams/{id}/connectors/{connector_id}' => 
    array (
      '$ref' => '#/components/schemas/NetworkConnectorDeleteAck',
    ),
    'DELETE /network-diagrams/{id}/nodes/{node_id}' => 
    array (
      '$ref' => '#/components/schemas/NetworkNodeDeleteAck',
    ),
    'DELETE /problems/{id}' => 
    array (
      '$ref' => '#/components/schemas/ProblemDeleteResult',
    ),
    'DELETE /problems/{id}/changes/{change_id}' => 
    array (
      '$ref' => '#/components/schemas/ProblemChangeUnlinkResult',
    ),
    'DELETE /problems/{id}/tickets/{ticket_id}' => 
    array (
      '$ref' => '#/components/schemas/ProblemTicketUnlinkResult',
    ),
    'DELETE /service-status/incidents/{id}' => 
    array (
      '$ref' => '#/components/schemas/StatusIncidentDeleted',
    ),
    'DELETE /service-status/services/{id}' => 
    array (
      '$ref' => '#/components/schemas/StatusServiceDeleted',
    ),
    'DELETE /software/licences/{id}' => 
    array (
      '$ref' => '#/components/schemas/SoftwareLicenceDeleted',
    ),
    'DELETE /suppliers/{id}' => 
    array (
      '$ref' => '#/components/schemas/DeleteAck',
    ),
    'DELETE /suppliers/{id}/contacts/{contact_id}' => 
    array (
      '$ref' => '#/components/schemas/DeleteAck',
    ),
    'DELETE /tasks/{id}' => 
    array (
      '$ref' => '#/components/schemas/TaskDeleteAck',
    ),
    'DELETE /tickets/{id}' => 
    array (
      '$ref' => '#/components/schemas/DeleteAck',
    ),
    'DELETE /tickets/{id}/time-entries/{entry_id}' => 
    array (
      '$ref' => '#/components/schemas/DeleteAck',
    ),
    'DELETE /workflows/{id}' => 
    array (
      '$ref' => '#/components/schemas/WorkflowDeleted',
    ),
    'GET /' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'name' => 
        array (
          'type' => 'string',
        ),
        'version' => 
        array (
          'type' => 'integer',
        ),
        'endpoints' => 
        array (
          'type' => 'array',
          'items' => 
          array (
            'type' => 'string',
          ),
          'description' => 'Every route, formatted as "METHOD /path" (e.g. "GET /tickets/{id}").',
        ),
      ),
    ),
    'GET /analysts' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/Analyst',
      ),
    ),
    'GET /analysts/{id}' => 
    array (
      '$ref' => '#/components/schemas/AnalystDetail',
    ),
    'GET /analysts/{id}/access' => 
    array (
      '$ref' => '#/components/schemas/AnalystAccess',
    ),
    'GET /asset-locations' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/AssetLocation',
      ),
    ),
    'GET /asset-statuses' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/LookupWithDescription',
      ),
    ),
    'GET /asset-types' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/LookupWithDescription',
      ),
    ),
    'GET /assets' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/Asset',
      ),
    ),
    'GET /assets/{id}' => 
    array (
      '$ref' => '#/components/schemas/AssetDetail',
    ),
    'GET /assets/{id}/assignments' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/AssetAssignment',
      ),
    ),
    'GET /assets/{id}/custody' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/AssetCustodyEntry',
      ),
    ),
    'GET /assets/{id}/devices' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/AssetDevice',
      ),
    ),
    'GET /assets/{id}/disks' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/AssetDisk',
      ),
    ),
    'GET /assets/{id}/history' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/AssetHistoryEntry',
      ),
    ),
    'GET /assets/{id}/physical-disks' =>
    array (
      'type' => 'array',
      'items' =>
      array (
        '$ref' => '#/components/schemas/AssetPhysicalDisk',
      ),
    ),
    'GET /assets/{id}/network-adapters' =>
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/AssetNetworkAdapter',
      ),
    ),
    'GET /assets/{id}/software' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/AssetSoftware',
      ),
    ),
    'GET /calendar-categories' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/CalendarCategory',
      ),
    ),
    'GET /calendar/events' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/CalendarEvent',
      ),
    ),
    'GET /calendar/events/{id}' => 
    array (
      '$ref' => '#/components/schemas/CalendarEvent',
    ),
    'GET /change-categories' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/LookupWithDescription',
      ),
    ),
    'GET /change-risk-policy' => ['$ref' => '#/components/schemas/ChangeRiskPolicy'],
    'GET /change-impacts' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/ColouredLookupItem',
      ),
    ),
    'GET /change-priorities' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/ColouredLookupItem',
      ),
    ),
    'GET /change-statuses' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/StatusLookupItem',
      ),
    ),
    'GET /change-types' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/ColouredLookupItem',
      ),
    ),
    'GET /changes' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/Change',
      ),
    ),
    'GET /changes/{id}' => 
    array (
      '$ref' => '#/components/schemas/ChangeDetail',
    ),
    'GET /changes/{id}/audit' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/ChangeAuditEntry',
      ),
    ),
    'GET /changes/{id}/cab' => 
    array (
      '$ref' => '#/components/schemas/ChangeCab',
    ),
    'GET /changes/{id}/approvals' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/ChangeApprovalRound',
      ),
    ),
    'GET /changes/{id}/revisions' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/ChangeRevision',
      ),
    ),
    'GET /changes/{id}/revisions/{revision_id}' => 
    array (
      '$ref' => '#/components/schemas/ChangeRevisionDetail',
    ),
    'GET /changes/{id}/comments' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/ChangeComment',
      ),
    ),
    'GET /cmdb-icons' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/CmdbIcon',
      ),
    ),
    'GET /cmdb-relationship-types' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/CmdbRelationshipType',
      ),
    ),
    'GET /cmdb/classes' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/CmdbClass',
      ),
    ),
    'GET /cmdb/classes/{id}' => 
    array (
      '$ref' => '#/components/schemas/CmdbClassDetail',
    ),
    'GET /cmdb/objects' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/CmdbObject',
      ),
    ),
    'GET /cmdb/objects/{id}' => 
    array (
      '$ref' => '#/components/schemas/CmdbObjectDetail',
    ),
    'GET /cmdb/objects/{id}/impact' => 
    array (
      '$ref' => '#/components/schemas/CmdbImpact',
    ),
    'GET /cmdb/objects/{id}/tickets' =>
    array (
      'type' => 'array',
      'items' =>
      array (
        '$ref' => '#/components/schemas/CmdbLinkedTicket',
      ),
    ),
    // GH #508: a CI's change history, newest first.
    'GET /cmdb/objects/{id}/history' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/CmdbHistoryEntry']],
    // GH #509: the changes a CI is linked to; and on the change, its CIs.
    'GET /cmdb/objects/{id}/changes' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/CmdbLinkedChange']],
    'GET /changes/{id}/configuration-items' => ['$ref' => '#/components/schemas/ChangeConfigurationItems'],
    'POST /changes/{id}/configuration-items' => ['$ref' => '#/components/schemas/ChangeCiLinkResult'],
    'DELETE /changes/{id}/configuration-items/{cmdb_object_id}' => ['$ref' => '#/components/schemas/ChangeCiLinkResult'],
    'GET /companies' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/Company',
      ),
    ),
    'GET /companies/{id}' => ['$ref' => '#/components/schemas/Company'],
    'POST /companies' => ['$ref' => '#/components/schemas/Company'],
    'PATCH /companies/{id}' => ['$ref' => '#/components/schemas/Company'],
    'POST /companies/upsert' => ['$ref' => '#/components/schemas/CompanyUpsertResult'],
    'GET /contract-statuses' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/LookupWithDescription',
      ),
    ),
    'GET /contract-term-tabs' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/LookupWithDescription',
      ),
    ),
    'GET /contracts' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/Contract',
      ),
    ),
    'GET /contracts/{id}' => 
    array (
      '$ref' => '#/components/schemas/Contract',
    ),
    'GET /contracts/{id}/terms' => 
    array (
      'type' => 'array',
      'description' => 'Every active term tab with this contract\'s content for it.',
      'items' => 
      array (
        '$ref' => '#/components/schemas/ContractTerm',
      ),
    ),
    'GET /departments/{id}' => ['$ref' => '#/components/schemas/Department'],
    'POST /departments' => ['$ref' => '#/components/schemas/Department'],
    'PATCH /departments/{id}' => ['$ref' => '#/components/schemas/Department'],
    'PUT /departments/{id}/teams' => ['$ref' => '#/components/schemas/Department'],
    'GET /teams' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Team']],
    'GET /teams/{id}' => ['$ref' => '#/components/schemas/Team'],
    'POST /teams' => ['$ref' => '#/components/schemas/Team'],
    'PATCH /teams/{id}' => ['$ref' => '#/components/schemas/Team'],
    'GET /asset-locations/{id}' => ['$ref' => '#/components/schemas/AssetLocationDetail'],
    'POST /asset-locations' => ['$ref' => '#/components/schemas/AssetLocationDetail'],
    'PATCH /asset-locations/{id}' => ['$ref' => '#/components/schemas/AssetLocationDetail'],
    'GET /departments' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/LookupWithDescription',
      ),
    ),
    'GET /forms' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/FormSummary',
      ),
    ),
    'GET /forms/{id}' => 
    array (
      '$ref' => '#/components/schemas/Form',
    ),
    'GET /forms/{id}/submissions' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/FormSubmission',
      ),
    ),
    'GET /forms/{id}/submissions/{submission_id}' => 
    array (
      '$ref' => '#/components/schemas/FormSubmission',
    ),
    'GET /forms/{id}/versions' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/FormSummary',
      ),
    ),
    'GET /knowledge/articles' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/KnowledgeArticleSummary',
      ),
    ),
    'GET /knowledge/articles/{id}' => 
    array (
      '$ref' => '#/components/schemas/KnowledgeArticle',
    ),
    'GET /knowledge/articles/{id}/versions' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/KnowledgeArticleVersion',
      ),
    ),
    'GET /knowledge/articles/{id}/versions/{version}' => 
    array (
      '$ref' => '#/components/schemas/KnowledgeArticleVersionDetail',
    ),
    'GET /knowledge/tags' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/KnowledgeTag',
      ),
    ),
    'GET /morning-check-statuses' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/MorningCheckStatus',
      ),
    ),
    'GET /morning-checks/board' => 
    array (
      '$ref' => '#/components/schemas/MorningCheckBoard',
    ),
    'GET /morning-checks/checks' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/MorningCheck',
      ),
    ),
    'GET /morning-checks/checks/{id}' => 
    array (
      '$ref' => '#/components/schemas/MorningCheck',
    ),
    'GET /morning-checks/results' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/MorningCheckResult',
      ),
    ),
    'GET /morning-checks/results/{id}' => 
    array (
      '$ref' => '#/components/schemas/MorningCheckResult',
    ),
    'GET /network-diagrams' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/NetworkDiagramSummary',
      ),
    ),
    'GET /network-diagrams/{id}' => 
    array (
      '$ref' => '#/components/schemas/NetworkDiagram',
    ),
    'GET /network-diagrams/{id}/suggestions' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/NetworkSuggestion',
      ),
    ),
    'GET /network-diagrams/{id}/versions' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/NetworkDiagramSummary',
      ),
    ),
    'GET /origins' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/LookupIdNameActive',
      ),
    ),
    'GET /payment-schedules' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/LookupWithDescription',
      ),
    ),
    'GET /ping' => 
    array (
      'type' => 'object',
      'properties' => 
      array (
        'ok' => 
        array (
          'type' => 'boolean',
        ),
        'key' => 
        array (
          'type' => 'object',
          'properties' => 
          array (
            'name' => 
            array (
              'type' => 'string',
            ),
            'acts_as' => 
            array (
              'type' => 'string',
              'nullable' => true,
              'description' => 'The analyst this key acts as, if it is bound to one.',
            ),
            'permissions' => 
            array (
              'type' => 'object',
              'description' => 'Map of resource name to the granted actions for it, e.g. {"tickets": ["read", "create"]}.',
              'additionalProperties' => 
              array (
                'type' => 'array',
                'items' => 
                array (
                  'type' => 'string',
                ),
              ),
              'properties' => 
              array (
                'tickets' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'ticket_notes' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'ticket_thread' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'ticket_audit' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'ticket_sla' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'ticket_time_entries' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'assets' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'asset_assignments' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'asset_history' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'asset_inventory' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'problems' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'problem_notes' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'problem_audit' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'problem_links' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'changes' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'change_comments' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'change_audit' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'change_cab' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'change_approvals' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'change_revisions' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'knowledge' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'knowledge_versions' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'tasks' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'task_comments' =>
                array (
                  'type' => 'array',
                  'items' =>
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'task_history' => ['type' => 'array', 'items' => ['type' => 'string', 'nullable' => true]],   // #181
                'cmdb_classes' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'cmdb_objects' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'cmdb_relationships' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'cmdb_ticket_links' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'domains' =>
                array (
                  'type' => 'array',
                  'items' =>
                  array (
                    'type' => 'string',
                  ),
                ),
                'cost_centres' =>
                array (
                  'type' => 'array',
                  'items' =>
                  array (
                    'type' => 'string',
                  ),
                ),
                'accounts' =>
                array (
                  'type' => 'array',
                  'items' =>
                  array (
                    'type' => 'string',
                  ),
                ),
                'projects' =>
                array (
                  'type' => 'array',
                  'items' =>
                  array (
                    'type' => 'string',
                  ),
                ),
                'mcp' =>
                array (
                  'type' => 'array',
                  'items' =>
                  array (
                    'type' => 'string',
                  ),
                ),
                'contracts' =>
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'contract_terms' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'suppliers' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'supplier_contacts' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'calendar_events' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'software_inventory' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'software_licences' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'services' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'service_incidents' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'morning_checks' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'morning_check_results' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'forms' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'form_submissions' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'workflows' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'workflow_executions' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'network_diagrams' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'users' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'analysts' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'analyst_access' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'companies' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
                'reference' => 
                array (
                  'type' => 'array',
                  'items' => 
                  array (
                    'type' => 'string',
                    'nullable' => true,
                  ),
                ),
              ),
            ),
            'companies' => 
            array (
              'type' => 'array',
              'nullable' => true,
              'description' => 'The companies this key is scoped to, or null if it can see all companies.',
              'items' => 
              array (
                'type' => 'object',
                'properties' => 
                array (
                  'id' => 
                  array (
                    'type' => 'integer',
                  ),
                  'name' => 
                  array (
                    'type' => 'string',
                  ),
                ),
              ),
            ),
            'expires_at' => 
            array (
              'type' => 'string',
              'format' => 'date-time',
              'nullable' => true,
            ),
          ),
        ),
        'server_time' => 
        array (
          'type' => 'string',
          'format' => 'date-time',
        ),
      ),
    ),
    'GET /priorities' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/TicketPriority',
      ),
    ),
    'GET /problem-priorities' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/ColouredLookupItem',
      ),
    ),
    'GET /problem-statuses' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/StatusLookupItem',
      ),
    ),
    'GET /problems' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/Problem',
      ),
    ),
    'GET /problems/{id}' => 
    array (
      '$ref' => '#/components/schemas/ProblemDetail',
    ),
    'GET /problems/{id}/audit' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/ProblemAuditEntry',
      ),
    ),
    'GET /problems/{id}/notes' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/ProblemNote',
      ),
    ),
    'GET /service-impact-levels' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/ServiceImpactLevel',
      ),
    ),
    'GET /service-incident-statuses' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/ServiceIncidentStatus',
      ),
    ),
    'GET /service-status/incidents' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/StatusIncident',
      ),
    ),
    'GET /service-status/incidents/{id}' => 
    array (
      '$ref' => '#/components/schemas/StatusIncident',
    ),
    'GET /service-status/services' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/StatusService',
      ),
    ),
    'GET /service-status/services/{id}' => 
    array (
      '$ref' => '#/components/schemas/StatusServiceDetail',
    ),
    'GET /software/apps' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/SoftwareApp',
      ),
    ),
    'GET /software/apps/{id}' => 
    array (
      '$ref' => '#/components/schemas/SoftwareAppDetail',
    ),
    'GET /software/apps/{id}/machines' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/SoftwareMachine',
      ),
    ),
    'GET /software/licences' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/SoftwareLicence',
      ),
    ),
    'GET /software/licences/{id}' => 
    array (
      '$ref' => '#/components/schemas/SoftwareLicence',
    ),
    'GET /statuses' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/TicketStatus',
      ),
    ),
    'GET /supplier-statuses' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/LookupWithDescription',
      ),
    ),
    'GET /supplier-types' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/LookupWithDescription',
      ),
    ),
    'GET /suppliers' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/Supplier',
      ),
    ),
    'GET /suppliers/{id}' => 
    array (
      '$ref' => '#/components/schemas/SupplierWithContacts',
    ),
    'GET /suppliers/{id}/contacts' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/SupplierContact',
      ),
    ),
    'GET /task-priorities' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/ColouredLookupItem',
      ),
    ),
    'GET /task-statuses' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/TaskStatus',
      ),
    ),
    'GET /task-tags' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/TaskTag',
      ),
    ),
    'GET /tasks' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/Task',
      ),
    ),
    'GET /tasks/{id}' => 
    array (
      '$ref' => '#/components/schemas/TaskDetail',
    ),
    // GH #441
    'POST /tasks/{id}/clone' => ['$ref' => '#/components/schemas/Task'],
    // GH #505 stage 2
    'POST /access-changes/{id}/result' => ['type' => 'object', 'properties' => [
      'id' => ['type' => 'integer'], 'state' => ['type' => 'string', 'enum' => ['done', 'failed']],
      'grant_state' => ['type' => 'string', 'description' => "The person's access now: active / removed when done, failed when failed, adding / removing while other groups are still on their way"],
    ]],
    'GET /tasks/{id}/links' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/TaskLink']],
    'POST /tasks/{id}/links' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/TaskLink']],
    'DELETE /tasks/{id}/links/{link_id}' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/TaskLink']],
    'DELETE /tasks/{id}/dependencies/{dependency_id}' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/TaskLink']],
    'GET /tasks/{id}/comments' =>
    array (
      'type' => 'array',
      'items' =>
      array (
        '$ref' => '#/components/schemas/TaskComment',
      ),
    ),
    // #181
    'GET /tasks/{id}/history' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/TaskHistoryEntry']],
    'GET /tasks/{id}/history/revisions/{revision}' => ['$ref' => '#/components/schemas/TaskDescriptionRevision'],   // GH #430
    'GET /ticket-types' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/LookupIdNameActive',
      ),
    ),
    'GET /tickets' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/Ticket',
      ),
    ),
    // GH #328
    'GET /tickets/{id}/attachments' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/TicketAttachment']],
    'GET /tickets/{id}' => 
    array (
      '$ref' => '#/components/schemas/TicketDetail',
    ),
    'GET /tickets/{id}/audit' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/TicketAuditEntry',
      ),
    ),
    'GET /tickets/{id}/checklists' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/Checklist',
      ),
    ),
    'PATCH /tickets/{id}/checklists/steps/{step_id}' => 
    array (
      '$ref' => '#/components/schemas/ChecklistStep',
    ),
    'GET /tasks/{id}/checklists' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/Checklist',
      ),
    ),
    'PATCH /tasks/{id}/checklists/steps/{step_id}' => 
    array (
      '$ref' => '#/components/schemas/ChecklistStep',
    ),
    'GET /tickets/{id}/watchers' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/TicketWatcher',
      ),
    ),
    'POST /tickets/{id}/watchers' => 
    array (
      '$ref' => '#/components/schemas/TicketWatcher',
    ),
    'DELETE /tickets/{id}/watchers/{analyst_id}' => 
    array (
      '$ref' => '#/components/schemas/TicketWatcherRemoved',
    ),
    'GET /tickets/{id}/participants' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/TicketParticipant',
      ),
    ),
    'POST /tickets/{id}/participants' => 
    array (
      '$ref' => '#/components/schemas/TicketParticipant',
    ),
    'DELETE /tickets/{id}/participants/{user_id}' => 
    array (
      '$ref' => '#/components/schemas/TicketParticipantRemoved',
    ),
    'GET /tickets/{id}/notes' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/TicketNote',
      ),
    ),
    'GET /tickets/{id}/sla' => 
    array (
      '$ref' => '#/components/schemas/TicketSla',
    ),
    'GET /tickets/{id}/thread' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/TicketThreadMessage',
      ),
    ),
    'GET /tickets/{id}/time-entries' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/TimeEntry',
      ),
    ),
    'GET /users' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/Requester',
      ),
    ),
    'GET /users/{id}' => 
    array (
      '$ref' => '#/components/schemas/RequesterDetail',
    ),
    'GET /workflow-actions' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/WorkflowAction',
      ),
    ),
    'GET /workflow-executions' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/WorkflowExecutionSummary',
      ),
    ),
    'GET /workflow-executions/{id}' => 
    array (
      '$ref' => '#/components/schemas/WorkflowExecution',
    ),
    'GET /workflow-triggers' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/WorkflowTrigger',
      ),
    ),
    'GET /workflows' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/WorkflowSummary',
      ),
    ),
    'GET /workflows/{id}' => 
    array (
      '$ref' => '#/components/schemas/Workflow',
    ),
    'GET /workflows/{id}/executions' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/WorkflowExecutionSummary',
      ),
    ),
    'PATCH /assets/{id}' => 
    array (
      '$ref' => '#/components/schemas/Asset',
    ),
    'PATCH /calendar/events/{id}' => 
    array (
      '$ref' => '#/components/schemas/CalendarEvent',
    ),
    'PATCH /changes/{id}' => 
    array (
      '$ref' => '#/components/schemas/Change',
    ),
    'PATCH /cmdb/objects/{id}' => 
    array (
      '$ref' => '#/components/schemas/CmdbObject',
    ),
    'PATCH /contracts/{id}' => 
    array (
      '$ref' => '#/components/schemas/Contract',
    ),
    'PATCH /forms/{id}' => 
    array (
      '$ref' => '#/components/schemas/Form',
    ),
    'PATCH /knowledge/articles/{id}' => 
    array (
      '$ref' => '#/components/schemas/KnowledgeArticle',
    ),
    'PATCH /morning-checks/checks/{id}' => 
    array (
      '$ref' => '#/components/schemas/MorningCheck',
    ),
    'PATCH /network-diagrams/{id}' => 
    array (
      '$ref' => '#/components/schemas/NetworkDiagram',
    ),
    'PATCH /network-diagrams/{id}/connectors/{connector_id}' => 
    array (
      '$ref' => '#/components/schemas/NetworkConnector',
    ),
    'PATCH /network-diagrams/{id}/nodes/{node_id}' => 
    array (
      '$ref' => '#/components/schemas/NetworkNode',
    ),
    'PATCH /problems/{id}' => 
    array (
      '$ref' => '#/components/schemas/Problem',
    ),
    'PATCH /service-status/incidents/{id}' => 
    array (
      '$ref' => '#/components/schemas/StatusIncident',
    ),
    'PATCH /service-status/services/{id}' => 
    array (
      '$ref' => '#/components/schemas/StatusService',
    ),
    'PATCH /software/licences/{id}' => 
    array (
      '$ref' => '#/components/schemas/SoftwareLicence',
    ),
    'PATCH /suppliers/{id}' => 
    array (
      '$ref' => '#/components/schemas/Supplier',
    ),
    'PATCH /suppliers/{id}/contacts/{contact_id}' => 
    array (
      '$ref' => '#/components/schemas/SupplierContact',
    ),
    'PATCH /tasks/{id}' => 
    array (
      '$ref' => '#/components/schemas/Task',
    ),
    'PATCH /tickets/{id}' => 
    array (
      '$ref' => '#/components/schemas/Ticket',
    ),
    'PATCH /users/{id}' => 
    array (
      '$ref' => '#/components/schemas/Requester',
    ),
    'PATCH /workflows/{id}' => 
    array (
      '$ref' => '#/components/schemas/Workflow',
    ),
    'POST /assets' => 
    array (
      '$ref' => '#/components/schemas/Asset',
    ),
    'POST /assets/{id}/assignments' => 
    array (
      '$ref' => '#/components/schemas/AssetAssignmentCreated',
    ),
    'POST /calendar/events' => 
    array (
      '$ref' => '#/components/schemas/CalendarEvent',
    ),
    'POST /changes' => 
    array (
      '$ref' => '#/components/schemas/Change',
    ),
    'POST /changes/{id}/cab' => 
    array (
      '$ref' => '#/components/schemas/ChangeCab',
    ),
    'POST /changes/{id}/cab/vote' => 
    array (
      '$ref' => '#/components/schemas/ChangeCabVoteResult',
    ),
    'POST /changes/{id}/approval/decide' => 
    array (
      '$ref' => '#/components/schemas/ChangeApprovalDecideResult',
    ),
    'POST /changes/{id}/cancel' => 
    array (
      '$ref' => '#/components/schemas/ChangeDetail',
    ),
    'POST /changes/{id}/comments' => 
    array (
      '$ref' => '#/components/schemas/ChangeCommentCreateResult',
    ),
    'POST /cmdb/objects' => 
    array (
      '$ref' => '#/components/schemas/CmdbObject',
    ),
    'POST /cmdb/objects/{id}/relationships' => 
    array (
      '$ref' => '#/components/schemas/CmdbRelationshipCreateResult',
    ),
    'POST /cmdb/objects/{id}/tickets' => 
    array (
      '$ref' => '#/components/schemas/CmdbTicketLinkResult',
    ),
    'POST /contracts' => 
    array (
      '$ref' => '#/components/schemas/Contract',
    ),
    'POST /contracts/{id}/terms' => 
    array (
      'type' => 'array',
      'description' => 'The full term set after the upsert (same shape as GET .../terms).',
      'items' => 
      array (
        '$ref' => '#/components/schemas/ContractTerm',
      ),
    ),
    'POST /forms' => 
    array (
      '$ref' => '#/components/schemas/Form',
    ),
    'POST /forms/{id}/submissions' => 
    array (
      '$ref' => '#/components/schemas/FormSubmission',
    ),
    'POST /forms/{id}/versions' => 
    array (
      '$ref' => '#/components/schemas/Form',
    ),
    'POST /knowledge/articles' => 
    array (
      '$ref' => '#/components/schemas/KnowledgeArticle',
    ),
    'POST /knowledge/articles/{id}/restore' => 
    array (
      '$ref' => '#/components/schemas/KnowledgeArticle',
    ),
    'POST /morning-checks/checks' => 
    array (
      '$ref' => '#/components/schemas/MorningCheck',
    ),
    'POST /morning-checks/results' => 
    array (
      '$ref' => '#/components/schemas/MorningCheckResult',
    ),
    'POST /network-diagrams' => 
    array (
      '$ref' => '#/components/schemas/NetworkDiagram',
    ),
    'POST /network-diagrams/{id}/connectors' => 
    array (
      '$ref' => '#/components/schemas/NetworkConnector',
    ),
    'POST /network-diagrams/{id}/nodes' => 
    array (
      'description' => 'A single node object (body = one node), or an array of nodes when the body was {"nodes": [...]}.',
      'oneOf' => 
      array (
        0 => 
        array (
          '$ref' => '#/components/schemas/NetworkNode',
        ),
        1 => 
        array (
          'type' => 'array',
          'items' => 
          array (
            '$ref' => '#/components/schemas/NetworkNode',
          ),
        ),
      ),
    ),
    'POST /network-diagrams/{id}/versions' => 
    array (
      '$ref' => '#/components/schemas/NetworkDiagram',
    ),
    'POST /problems' => 
    array (
      '$ref' => '#/components/schemas/Problem',
    ),
    'POST /problems/{id}/changes' => 
    array (
      '$ref' => '#/components/schemas/ProblemChangeLinkResult',
    ),
    'POST /problems/{id}/notes' => 
    array (
      '$ref' => '#/components/schemas/ProblemNoteCreated',
    ),
    'POST /problems/{id}/tickets' => 
    array (
      '$ref' => '#/components/schemas/ProblemTicketLinkResult',
    ),
    'POST /service-status/incidents' => 
    array (
      '$ref' => '#/components/schemas/StatusIncident',
    ),
    'POST /service-status/services' => 
    array (
      '$ref' => '#/components/schemas/StatusService',
    ),
    'POST /software/licences' => 
    array (
      '$ref' => '#/components/schemas/SoftwareLicence',
    ),
    'POST /suppliers' => 
    array (
      '$ref' => '#/components/schemas/Supplier',
    ),
    'POST /suppliers/{id}/contacts' => 
    array (
      '$ref' => '#/components/schemas/SupplierContact',
    ),
    'POST /tasks' => 
    array (
      '$ref' => '#/components/schemas/Task',
    ),
    'POST /tasks/{id}/comments' => 
    array (
      '$ref' => '#/components/schemas/TaskCommentCreateAck',
    ),
    'POST /tasks/{id}/move' => 
    array (
      '$ref' => '#/components/schemas/Task',
    ),
    'POST /tickets' => 
    array (
      '$ref' => '#/components/schemas/Ticket',
    ),
    'POST /tickets/{id}/notes' => 
    array (
      '$ref' => '#/components/schemas/TicketNoteCreated',
    ),
    'PATCH /tickets/{id}/notes/{note_id}' => 
    array (
      '$ref' => '#/components/schemas/TicketNoteChanged',
    ),
    'DELETE /tickets/{id}/notes/{note_id}' => 
    array (
      '$ref' => '#/components/schemas/TicketNoteChanged',
    ),
    'POST /tickets/{id}/restore' => 
    array (
      '$ref' => '#/components/schemas/Ticket',
    ),
    'POST /tickets/{id}/time-entries' => 
    array (
      '$ref' => '#/components/schemas/TimeEntryCreated',
    ),
    'POST /users' => 
    array (
      '$ref' => '#/components/schemas/Requester',
    ),
    'POST /workflows' => 
    array (
      '$ref' => '#/components/schemas/Workflow',
    ),
    'POST /workflows/{id}/fire' => 
    array (
      '$ref' => '#/components/schemas/WorkflowFireResult',
    ),
    'GET /projects' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/Project',
      ),
    ),
    'POST /projects' => 
    array (
      '$ref' => '#/components/schemas/Project',
    ),
    'GET /projects/{id}' => 
    array (
      '$ref' => '#/components/schemas/Project',
    ),
    'PATCH /projects/{id}' => 
    array (
      '$ref' => '#/components/schemas/Project',
    ),
    'DELETE /projects/{id}' => 
    array (
      '$ref' => '#/components/schemas/ProjectDeleteResult',
    ),
    'GET /projects/{id}/stages' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/ProjectStage',
      ),
    ),
    'POST /projects/{id}/stages' => 
    array (
      '$ref' => '#/components/schemas/ProjectStage',
    ),
    'PATCH /projects/{id}/stages/{stage_id}' => 
    array (
      '$ref' => '#/components/schemas/ProjectStage',
    ),
    'DELETE /projects/{id}/stages/{stage_id}' => 
    array (
      '$ref' => '#/components/schemas/DeleteAck',
    ),
    'POST /projects/{id}/stages/{stage_id}/gate' => 
    array (
      '$ref' => '#/components/schemas/ProjectGateResult',
    ),
    'GET /projects/{id}/items' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/ProjectItem',
      ),
    ),
    'POST /projects/{id}/items' => 
    array (
      '$ref' => '#/components/schemas/ProjectItem',
    ),
    'PATCH /projects/{id}/items/{item_id}' => 
    array (
      '$ref' => '#/components/schemas/ProjectItem',
    ),
    'DELETE /projects/{id}/items/{item_id}' => 
    array (
      '$ref' => '#/components/schemas/DeleteAck',
    ),
    'GET /projects/{id}/raid' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/ProjectRaidEntry',
      ),
    ),
    'POST /projects/{id}/raid' => 
    array (
      '$ref' => '#/components/schemas/ProjectRaidEntry',
    ),
    'PATCH /projects/{id}/raid/{raid_id}' => 
    array (
      '$ref' => '#/components/schemas/ProjectRaidEntry',
    ),
    'DELETE /projects/{id}/raid/{raid_id}' => 
    array (
      '$ref' => '#/components/schemas/DeleteAck',
    ),
    'GET /projects/by-account' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/ProjectAccountBreakdown',
      ),
    ),
    'GET /projects/{id}/budget' => 
    array (
      '$ref' => '#/components/schemas/ProjectBudget',
    ),
    'POST /projects/{id}/income-lines' => 
    array (
      '$ref' => '#/components/schemas/ProjectIncomeLine',
    ),
    'PATCH /projects/{id}/income-lines/{line_id}' => 
    array (
      '$ref' => '#/components/schemas/ProjectIncomeLine',
    ),
    'DELETE /projects/{id}/income-lines/{line_id}' => 
    array (
      '$ref' => '#/components/schemas/DeleteAck',
    ),
    'GET /projects/{id}/tasks/{task_id}/accounts' => 
    array (
      '$ref' => '#/components/schemas/ProjectTaskAccounts',
    ),
    'PATCH /projects/{id}/tasks/{task_id}/accounts' => 
    array (
      '$ref' => '#/components/schemas/ProjectTaskAccounts',
    ),
    'PATCH /projects/{id}/budget' => 
    array (
      '$ref' => '#/components/schemas/ProjectBudget',
    ),
    'POST /projects/{id}/budget-lines' => 
    array (
      '$ref' => '#/components/schemas/ProjectBudgetLine',
    ),
    'PATCH /projects/{id}/budget-lines/{line_id}' => 
    array (
      '$ref' => '#/components/schemas/ProjectBudgetLine',
    ),
    'DELETE /projects/{id}/budget-lines/{line_id}' => 
    array (
      '$ref' => '#/components/schemas/DeleteAck',
    ),
    'GET /projects/{id}/tasks' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/ProjectTaskSummary',
      ),
    ),
    'GET /projects/{id}/links' => 
    array (
      '$ref' => '#/components/schemas/ProjectLinks',
    ),
    'GET /projects/{id}/history' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/ProjectHistoryEntry',
      ),
    ),
    'DELETE /accounts/{id}' => 
    array (
      '$ref' => '#/components/schemas/DeleteAck',
    ),
    'GET /accounts' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/Account',
      ),
    ),
    'GET /accounts/{id}' => 
    array (
      '$ref' => '#/components/schemas/Account',
    ),
    'PATCH /accounts/{id}' => 
    array (
      '$ref' => '#/components/schemas/Account',
    ),
    'POST /accounts' => 
    array (
      '$ref' => '#/components/schemas/Account',
    ),
    'POST /accounts/sync' => 
    array (
      '$ref' => '#/components/schemas/AccountSyncResult',
    ),
    'DELETE /cost-centres/{id}' => 
    array (
      '$ref' => '#/components/schemas/DeleteAck',
    ),
    'GET /cost-centres' => 
    array (
      'type' => 'array',
      'items' => 
      array (
        '$ref' => '#/components/schemas/CostCentre',
      ),
    ),
    'GET /cost-centres/{id}' => 
    array (
      '$ref' => '#/components/schemas/CostCentre',
    ),
    'PATCH /cost-centres/{id}' => 
    array (
      '$ref' => '#/components/schemas/CostCentre',
    ),
    'POST /cost-centres' => 
    array (
      '$ref' => '#/components/schemas/CostCentre',
    ),
    'POST /cost-centres/sync' => 
    array (
      '$ref' => '#/components/schemas/CostCentreSyncResult',
    ),
    'GET /cost-centres/observe-all' =>
    array (
      '$ref' => '#/components/schemas/CostCentreObserveAll',
    ),
    'PUT /cost-centres/observe-all' =>
    array (
      '$ref' => '#/components/schemas/CostCentreObserveAll',
    ),
  ),
  'requestBodies' => 
  array (
    // GH #505 stage 2
    'POST /access-changes/{id}/result' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['result'], 'properties' => [
      'result' => ['type' => 'string', 'enum' => ['done', 'failed']],
      'message' => ['type' => 'string', 'description' => 'What the other system did or why it failed - shown on the access service (up to 900 characters)'],
    ]],
    // GH #441
    'POST /tasks/{id}/links' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['task_id', 'kind'], 'properties' => [
      'task_id' => ['type' => 'integer', 'description' => 'The other task - in the same company'],
      'kind' => ['type' => 'string', 'enum' => ['relates', 'waits_for', 'blocks', 'duplicates', 'duplicated', 'causes', 'caused_by', 'cloned_from', 'cloned_to'], 'description' => 'Read from the task in the path: it waits for / duplicates / causes... task_id'],
    ]],
    // GH #509
    'POST /changes/{id}/configuration-items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['cmdb_object_id'], 'properties' => [
      'cmdb_object_id' => ['type' => 'integer', 'description' => 'The CI to link - in the same company as the change'],
    ]],
    'POST /knowledge/articles' => ['allOf' => [['$ref' => '#/components/schemas/KnowledgeArticleWrite'], ['type' => 'object', 'required' => ['title']]]],
    'PATCH /knowledge/articles/{id}' => ['$ref' => '#/components/schemas/KnowledgeArticleWrite'],
    // GH #416. A file goes as multipart/form-data with a part named file and the same fields as text.
    'POST /knowledge/articles/{id}/documents' => ['type' => 'object', 'additionalProperties' => false, 'properties' => [
      'external_url' => ['type' => 'string', 'maxLength' => 2048, 'description' => 'http(s) URL - a link document. A file is sent as multipart/form-data instead.'],
      'upload_id' => ['type' => 'string', 'pattern' => '^u_[0-9a-f]{32}$', 'description' => 'GH #417: a finished upload with purpose knowledge_document - a file of any size up to the limit.'],
      'title' => ['type' => 'string', 'maxLength' => 255], 'description' => ['type' => 'string', 'nullable' => true],
      'show_in_help_centre' => ['type' => 'boolean', 'default' => false],
      'client_reference' => ['type' => 'string', 'maxLength' => 191],
      'expected_revision' => ['type' => 'string'],
    ]],
    'POST /knowledge/articles/{id}/documents/{document_id}/link' => ['type' => 'object', 'additionalProperties' => false, 'properties' => [
      'show_in_help_centre' => ['type' => 'boolean', 'default' => false], 'expected_revision' => ['type' => 'string'],
    ]],
    'PATCH /knowledge/articles/{id}/documents/{document_id}' => ['type' => 'object', 'additionalProperties' => false, 'properties' => [
      'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255], 'description' => ['type' => 'string', 'nullable' => true],
      'show_in_help_centre' => ['type' => 'boolean'], 'expected_revision' => ['type' => 'string'],
    ]],
    'POST /knowledge/folders' =>['type' => 'object', 'required' => ['name'], 'additionalProperties' => false, 'properties' => [
      'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
      'parent_id' => ['type' => 'integer', 'nullable' => true, 'minimum' => 1],
      'tenant_id' => ['type' => 'integer', 'nullable' => true, 'minimum' => 1],
      'access' => ['$ref' => '#/components/schemas/KnowledgeAccess'],
      'client_reference' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
    ]],
    'POST /knowledge/articles/{id}/images' => ['type' => 'object', 'additionalProperties' => false,
      // GH #416 / #417: the picture as base64, or as a finished upload (POST /uploads) - one or the other.
      'oneOf' => [['required' => ['filename', 'content_base64']], ['required' => ['upload_id']]],
      'properties' => ['filename' => ['type' => 'string'], 'content_base64' => ['type' => 'string', 'format' => 'byte', 'maxLength' => 13981016],
        'upload_id' => ['type' => 'string', 'pattern' => '^u_[0-9a-f]{32}$', 'description' => 'A finished upload with purpose knowledge_image. filename then defaults to the upload\'s.'],
        'client_reference' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191]]],
    'POST /uploads' => ['type' => 'object', 'required' => ['purpose', 'filename', 'size'], 'additionalProperties' => false, 'properties' => [
      'purpose' => ['type' => 'string', 'enum' => ['knowledge_image', 'knowledge_document']],
      'filename' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
      'size' => ['type' => 'integer', 'minimum' => 1],
      'sha256' => ['type' => 'string', 'pattern' => '^[0-9a-fA-F]{64}$', 'description' => 'Optional: the assembled file must match it.'],
    ]],
    'PATCH /knowledge/articles/{id}/access' => ['type' => 'object', 'required' => ['access', 'expected_revision'], 'additionalProperties' => false, 'properties' => ['access' => ['$ref' => '#/components/schemas/KnowledgeAccess'], 'expected_revision' => ['type' => 'string', 'pattern' => '^[0-9a-f]{64}$']]],
    'PATCH /knowledge/folders/{id}/access' => ['type' => 'object', 'required' => ['access', 'expected_revision'], 'additionalProperties' => false, 'properties' => ['access' => ['$ref' => '#/components/schemas/KnowledgeAccess'], 'expected_revision' => ['type' => 'string', 'pattern' => '^[0-9a-f]{64}$']]],
    // GH #279: companies. Only the fields sent change on a PATCH or an upsert that finds one.
    'POST /companies' => [
      'type' => 'object', 'required' => ['name'],
      'properties' => [
        'name' => ['type' => 'string', 'maxLength' => 150],
        'is_active' => ['type' => 'boolean', 'description' => 'The Default company cannot be made inactive (422).'],
        'ticket_code' => ['type' => 'string', 'nullable' => true, 'description' => 'Ticket number prefix; unique when set. null or "" clears it.'],
        'external_ref' => ['type' => 'string', 'nullable' => true, 'maxLength' => 100, 'description' => 'Your ERP / CRM key; unique when set, ignoring case (409 when taken). null or "" clears it.'],
        'tax_id' => ['type' => 'string', 'nullable' => true, 'maxLength' => 50, 'description' => 'Tax number; unique when set, ignoring case (409 when taken). null or "" clears it.'],
      ],
    ],
    'PATCH /companies/{id}' => [
      'type' => 'object',
      'properties' => [
        'name' => ['type' => 'string', 'maxLength' => 150],
        'is_active' => ['type' => 'boolean', 'description' => 'The Default company cannot be made inactive (422).'],
        'ticket_code' => ['type' => 'string', 'nullable' => true, 'description' => 'Ticket number prefix; unique when set. null or "" clears it.'],
        'external_ref' => ['type' => 'string', 'nullable' => true, 'maxLength' => 100, 'description' => 'Your ERP / CRM key; unique when set, ignoring case (409 when taken). null or "" clears it.'],
        'tax_id' => ['type' => 'string', 'nullable' => true, 'maxLength' => 50, 'description' => 'Tax number; unique when set, ignoring case (409 when taken). null or "" clears it.'],
      ],
    ],
    'POST /companies/upsert' => [
      'type' => 'object', 'required' => ['external_ref'],
      'description' => 'Finds the company by external_ref (ignoring case, active or not): updates the fields sent, or creates it (name then required).',
      'properties' => [
        'name' => ['type' => 'string', 'maxLength' => 150],
        'is_active' => ['type' => 'boolean', 'description' => 'The Default company cannot be made inactive (422).'],
        'ticket_code' => ['type' => 'string', 'nullable' => true, 'description' => 'Ticket number prefix; unique when set. null or "" clears it.'],
        'external_ref' => ['type' => 'string', 'nullable' => true, 'maxLength' => 100, 'description' => 'Your ERP / CRM key; unique when set, ignoring case (409 when taken). null or "" clears it.'],
        'tax_id' => ['type' => 'string', 'nullable' => true, 'maxLength' => 50, 'description' => 'Tax number; unique when set, ignoring case (409 when taken). null or "" clears it.'],
      ],
    ],
    'PATCH /tickets/{id}' => [
      'type' => 'object',
      'properties' => [
        'workspace' => ['type' => 'boolean', 'description' => 'Audited ticket workspace flag. A flag-only update does not trigger workflow events.'],
      ],
      'additionalProperties' => true,
    ],
    // Custom fields are dynamic, so their keys/types come from the asset's
    // field catalogue. Other existing core input properties remain accepted.
    'POST /assets' => [
      'type' => 'object',
      'required' => ['hostname'],
      'properties' => [
        'hostname' => ['type' => 'string', 'maxLength' => 50],
        'asset_tag' => ['type' => 'string', 'maxLength' => 64, 'description' => 'The label number, unique within the company; empty clears it. A clash is 409 and nothing else in the request is written.'],
        'purchase_cost_basis' => ['type' => 'string', 'enum' => ['net', 'gross', ''], 'nullable' => true, 'description' => 'GH #403: net (excluding tax) or gross (including tax); empty or null = not specified. Any other value is 422.'],
        'fields' => [
          'type' => 'object',
          'description' => 'Custom values keyed by applicable field_key. Omitted keys are kept; null or an empty string clears a non-required value. An empty object changes nothing. Unknown/inapplicable keys and invalid values are 422. Core and custom edits are atomic.',
          'additionalProperties' => ['oneOf' => [
            ['type' => 'string', 'nullable' => true], ['type' => 'number'], ['type' => 'boolean'],
          ]],
        ],
      ],
      'additionalProperties' => true,
    ],
    'PATCH /assets/{id}' => [
      'type' => 'object',
      'properties' => [
        'asset_tag' => ['type' => 'string', 'maxLength' => 64, 'description' => 'The label number, unique within the company; empty clears it. A clash is 409 and nothing else in the request is written.'],
        'purchase_cost_basis' => ['type' => 'string', 'enum' => ['net', 'gross', ''], 'nullable' => true, 'description' => 'GH #403: net (excluding tax) or gross (including tax); empty or null = not specified. Any other value is 422.'],
        'fields' => [
          'type' => 'object',
          'description' => 'Partial custom-field map, with the same validation and clear semantics as POST /assets. Values not supplied remain unchanged. An empty object changes nothing. Invalid custom values roll back core edits too.',
          'additionalProperties' => ['oneOf' => [
            ['type' => 'string', 'nullable' => true], ['type' => 'number'], ['type' => 'boolean'],
          ]],
        ],
      ],
      'additionalProperties' => true,
    ],
    'POST /changes/{id}/attachments' => [
      'type'=>'object', 'required'=>['file'],
      'properties'=>[
        'file'=>['type'=>'string','format'=>'binary'],
        'client_reference'=>['type'=>'string','maxLength'=>128,'pattern'=>'^[A-Za-z0-9._:-]{1,128}$',
          'description'=>'Optional retry key, unique per change and acting analyst. Same filename/bytes returns the original (200); conflicting reuse is 409.'],
      ],
    ],
    'POST /assets/{id}/inventory'=>['$ref'=>'#/components/schemas/AssetInventorySnapshot'],
    // News: one picture, then use its id in a headline or gallery block.
    'POST /news/stories/{id}/images' => [
      'type' => 'object', 'required' => ['image'],
      'properties' => ['image' => ['type' => 'string', 'format' => 'binary', 'description' => 'PNG, JPEG, GIF or WebP, at most 5 MB (never SVG)']],
    ],
  ),
  'requestContentTypes' => ['POST /changes/{id}/attachments'=>'multipart/form-data', 'POST /news/stories/{id}/images' => 'multipart/form-data',
    // Discussion #545: the picture is the body.
    'PUT /users/{id}/photo' => 'image/*', 'PUT /analysts/{id}/photo' => 'image/*'],
  'responseContents' => [
    // #627: a ticket's attachment - the file, or for a note's link document where it lives.
    'GET /tickets/{id}/attachments/{attachment_id}/content' => [
      'application/octet-stream' => ['schema' => ['type' => 'string', 'format' => 'binary']],
      'application/json' => ['schema' => ['type' => 'object', 'properties' => ['data' => ['type' => 'object', 'properties' => [
        'kind' => ['type' => 'string', 'enum' => ['link']], 'external_url' => ['type' => 'string']]]]]],
    ],
    'GET /news/stories/{id}/images/{image_id}/content' => ['image/*' => ['schema' => ['type' => 'string', 'format' => 'binary']]],
    'GET /knowledge/images/{id}/content' => ['image/*' => ['schema' => ['type' => 'string', 'format' => 'binary']]],
    'GET /users/{id}/photo/content' => ['image/jpeg' => ['schema' => ['type' => 'string', 'format' => 'binary']]],      // discussion #545
    'GET /analysts/{id}/photo/content' => ['image/jpeg' => ['schema' => ['type' => 'string', 'format' => 'binary']]],
    // GH #416: the file - or, for a link, where it lives.
    'GET /knowledge/articles/{id}/documents/{document_id}/content' => [
      'application/octet-stream' => ['schema' => ['type' => 'string', 'format' => 'binary']],
      'application/json' => ['schema' => ['type' => 'object', 'properties' => ['data' => ['type' => 'object', 'properties' => [
        'kind' => ['type' => 'string', 'enum' => ['link']], 'external_url' => ['type' => 'string']]]]]],
    ],
    'GET /changes/{id}/attachments/{attachment_id}/content'=>[
      'application/octet-stream'=>['schema'=>['type'=>'string','format'=>'binary']],
    ],
  ],
);
