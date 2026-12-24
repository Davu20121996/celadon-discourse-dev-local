<?php
return [
    'glpi_enabled' => env('MINICRM_GLPI_ENABLED', false),
    'glpi_approver_id' => (int) env('MINICRM_GLPI_APPROVER_ID', 0),
    'glpi_unlink_category_id' => (int) env('MINICRM_GLPI_UNLINK_CATEGORY_ID', 0),
    'glpi_entity_id' => (int) env('MINICRM_GLPI_ENTITY_ID', 0),
];
