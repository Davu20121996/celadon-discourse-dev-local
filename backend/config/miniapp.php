<?php

return [
    'r2' => [
        'endpoint' => env('R2_ENDPOINT', ''),
        'bucket' => env('R2_BUCKET', ''),
        'key' => env('R2_ACCESS_KEY_ID', ''),
        'secret' => env('R2_SECRET_ACCESS_KEY', ''),
    ],
];
