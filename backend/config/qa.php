<?php

return [
    // Explicit opt-in for staging/testing only. Never enable on live resident production.
    'enabled' => env('QA_CENTER_ENABLED', false),
    'isolated_fixtures' => env('QA_CENTER_ISOLATED_FIXTURES', false),
    'miniapp_url' => env('QA_CENTER_MINI_APP_URL', ''),
    'glpi_url' => env('QA_CENTER_GLPI_URL', ''),
    'forum_url' => env('QA_CENTER_FORUM_URL', ''),
];
