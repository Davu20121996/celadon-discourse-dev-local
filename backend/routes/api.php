<?php

use App\Http\Controllers\DiscourseConnectController;
use App\Http\Controllers\GlpiSsoController;
use App\Http\Controllers\MiniAppAuthController;
use App\Http\Controllers\MiniAppEnrollmentController;
use App\Http\Controllers\MiniAppIdentityLinkController;
use App\Http\Controllers\PublicForumController;
use Illuminate\Support\Facades\Route;

Route::post('v1/auth/glpi/handoff', [GlpiSsoController::class, 'exchange'])->middleware('throttle:60,1');

Route::middleware('throttle:90,1')->prefix('v1/forum')->group(function (): void {
    Route::get('/topics', [PublicForumController::class, 'index']);
    Route::get('/topics/{selector}', [PublicForumController::class, 'show'])
        ->where('selector', '[a-z0-9-]{1,60}');
    Route::get('/categories/{category}/topics', [PublicForumController::class, 'category'])
        ->where('category', '[a-z0-9-]{1,60}');
});

Route::prefix('v1/auth/zalo/miniapp')->group(function (): void {
    Route::post('/', [MiniAppAuthController::class, 'store'])->middleware('throttle:miniapp')->name('api.miniapp.auth');

    Route::post('/discourse', [DiscourseConnectController::class, 'issue'])->middleware('throttle:miniapp');
    Route::post('/glpi', [GlpiSsoController::class, 'issue'])->middleware('throttle:miniapp');

    Route::middleware('throttle:miniapp-enrollment')->group(function (): void {
        Route::post('/link-code', [MiniAppIdentityLinkController::class, 'issue']);
        Route::post('/register', [MiniAppEnrollmentController::class, 'register']);
        Route::post('/verify-email', [MiniAppEnrollmentController::class, 'verify']);
    });
});
