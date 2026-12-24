<?php
return [
    'enabled' => env('HELPDESK_ENABLED', false),
    'entity_id' => (int) env('HELPDESK_GLPI_ENTITY_ID', 0),
    // Admin-approved GLPI category ID => display name, by ticket type.
    'categories' => [
        'incident' => json_decode((string) env('HELPDESK_INCIDENT_CATEGORIES', '{}'), true) ?: [],
        'request' => json_decode((string) env('HELPDESK_REQUEST_CATEGORIES', '{}'), true) ?: [],
    ],
];
