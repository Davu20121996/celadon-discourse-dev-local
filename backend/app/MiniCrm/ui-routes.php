<?php

// Mini CRM UI delivery routes (registered from routes/web.php).
// These only serve the page shells + static UI assets located in
// backend/resources/MiniCrm/. All data access goes through the existing
// API routes (admin-routes.php / api-routes.php) and their auth checks;
// the shells themselves contain no data.

use Illuminate\Support\Facades\Route;

Route::get('/admin/minicrm', fn () => view('minicrm::admin'))
    ->name('admin.minicrm');

Route::get('/minicrm', fn () => view('minicrm::resident'))
    ->name('minicrm.resident');

Route::get('/minicrm/ui-assets/{asset}', function (string $asset) {
    // Whitelist only — the request can never escape resources/MiniCrm.
    $assets = [
        'admin.css' => ['css/admin.css', 'text/css; charset=UTF-8'],
        'resident.css' => ['css/resident.css', 'text/css; charset=UTF-8'],
        'admin.js' => ['js/admin.js', 'application/javascript; charset=UTF-8'],
        'resident.js' => ['js/resident.js', 'application/javascript; charset=UTF-8'],
        'api.js' => ['js/api.js', 'application/javascript; charset=UTF-8'],
        'format.js' => ['js/format.js', 'application/javascript; charset=UTF-8'],
        'ui.js' => ['js/ui.js', 'application/javascript; charset=UTF-8'],
    ];
    abort_unless(isset($assets[$asset]), 404);
    [$relative, $contentType] = $assets[$asset];
    $path = resource_path('MiniCrm/'.$relative);
    abort_unless(is_file($path), 404);

    return response()->file($path, [
        'Content-Type' => $contentType,
        'Cache-Control' => 'private, must-revalidate',
    ]);
})->name('minicrm.assets');
