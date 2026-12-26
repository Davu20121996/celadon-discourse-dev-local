<?php
return [
    'glpi_enabled' => env('MINICRM_GLPI_ENABLED', false),
    'glpi_approver_id' => (int) env('MINICRM_GLPI_APPROVER_ID', 0),
    'glpi_unlink_category_id' => (int) env('MINICRM_GLPI_UNLINK_CATEGORY_ID', 0),
    'glpi_entity_id' => (int) env('MINICRM_GLPI_ENTITY_ID', 0),
    // Custom Asset itemtypes are deployment-specific; never guess from display labels.
    'glpi_asset_types' => [
        'apartment'=>env('MINICRM_GLPI_ASSET_APARTMENT_TYPE','Glpi\\CustomAsset\\CanHoAsset'),
        'parking'=>env('MINICRM_GLPI_ASSET_PARKING_TYPE','Glpi\\CustomAsset\\OXeOtoAsset'),
        'resident_card'=>env('MINICRM_GLPI_ASSET_RESIDENT_CARD_TYPE','Glpi\\CustomAsset\\TheCuDanAsset'),
        'car_card'=>env('MINICRM_GLPI_ASSET_CAR_CARD_TYPE','Glpi\\CustomAsset\\TheOtoAsset'),
    ],
    // Explicit opt-in for ordinary Group_User additions after the live mapping is verified.
    'glpi_department_write_enabled'=>env('MINICRM_GLPI_DEPARTMENT_WRITE_ENABLED',false),
];
