<?php
return [
    'enabled' => env('HELPDESK_ENABLED', false),
    'entity_id' => (int) env('HELPDESK_GLPI_ENTITY_ID', 0),
    // Use the authenticated integration account as GLPI requester; MiniCRM owns resident permissions.
    'requester_mode' => env('HELPDESK_REQUESTER_MODE', 'service'),
    // Admin-approved GLPI category ID => display name, by ticket type.
    'categories' => [
        'incident' => json_decode((string) env('HELPDESK_INCIDENT_CATEGORIES', '{}'), true) ?: [],
        'request' => json_decode((string) env('HELPDESK_REQUEST_CATEGORIES', '{}'), true) ?: [],
    ],
];
