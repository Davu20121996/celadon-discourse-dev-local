<?php

use App\Http\Controllers\DiscourseConnectController;
use App\Http\Controllers\ForumZaloController;
use App\Http\Controllers\ForumEmojiController;
use App\Http\Controllers\GlpiSsoController;
use App\Http\Controllers\HtmlDocumentController;
use App\Http\Controllers\MiniAppAuthController;
use App\Http\Controllers\MiniAppContentController;
use App\Http\Controllers\MiniAppEnrollmentController;
use App\Http\Controllers\MiniAppForumInteractionController;
use App\Http\Controllers\MiniAppIdentityLinkController;
use App\Http\Controllers\PublicForumController;
use App\Http\Controllers\ZaloMiniAppWebhookController;
use App\Services\MiniAppContent;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/zalo/webhook')->middleware('throttle:60,1')->group(function (): void {
    Route::get('/', [ZaloMiniAppWebhookController::class, 'status'])->name('api.miniapp.webhook');
    Route::post('/', [ZaloMiniAppWebhookController::class, 'receive']);
});

Route::post('v1/auth/glpi/handoff', [GlpiSsoController::class, 'exchange'])->middleware('throttle:60,1');

Route::middleware('throttle:120,1')->prefix('v1/miniapp/content')->group(function (): void {
    Route::get('/', [MiniAppContentController::class, 'show']);
    Route::get('/images/{filename}', [MiniAppContentController::class, 'image'])
        ->where('filename', MiniAppContent::IMAGE_PATTERN)->name('api.miniapp.content.image');
});

// Only expose a feature flag, never private category content or credentials.
Route::get('v1/miniapp/features', function () {
    return response()->json([
        'review_category_enabled' => isset(\App\Services\DiscourseMiniAppSettings::current()['categories']['review']),
    ])->header('Cache-Control', 'no-store');
})->middleware('throttle:120,1');

Route::get('v1/forum/emojis', ForumEmojiController::class)->middleware('throttle:180,1')->name('api.forum.emojis');

Route::middleware('throttle:90,1')->prefix('v1/forum')->group(function (): void {
    Route::get('/link', [PublicForumController::class, 'link']);
    Route::get('/topics', [PublicForumController::class, 'index']);
    Route::get('/topics/{topic}/comments', [PublicForumController::class, 'comments'])
        ->where('topic', '[1-9][0-9]{0,18}');
    Route::get('/topics/{selector}', [PublicForumController::class, 'show'])
        ->where('selector', '[a-z0-9-]{1,60}');
    Route::get('/categories/{category}/topics', [PublicForumController::class, 'category'])
        ->where('category', '[a-z0-9-]{1,60}');
});

// Tài liệu HTML cho Zalo Mini App — render inline thay vì <iframe>
Route::get('v1/documents/{id}', [HtmlDocumentController::class, 'apiShow'])
    ->whereUuid('id')
    ->middleware('throttle:120,1')
    ->name('api.documents.show');

Route::prefix('v1/auth/zalo/miniapp')->group(function (): void {
    Route::post('/', [MiniAppAuthController::class, 'store'])->middleware('throttle:miniapp')->name('api.miniapp.auth');
    Route::post('/session', [MiniAppAuthController::class, 'session'])->middleware('throttle:miniapp');

    Route::post('/discourse', [DiscourseConnectController::class, 'issue'])->middleware('throttle:miniapp');
    Route::post('/glpi', [GlpiSsoController::class, 'issue'])->middleware('throttle:miniapp');

    Route::prefix('forum')->middleware('throttle:miniapp-forum')->group(function (): void {
        Route::post('/read/{resource}', [MiniAppForumInteractionController::class, 'read'])
            ->whereIn('resource', ['category', 'events', 'topic', 'comments']);
        Route::post('/account', [MiniAppForumInteractionController::class, 'account']);
        Route::post('/{topic}/actions', [MiniAppForumInteractionController::class, 'store'])->where('topic', '[1-9][0-9]{0,18}');
        Route::post('/{topic}/status', [MiniAppForumInteractionController::class, 'status'])->where('topic', '[1-9][0-9]{0,18}');
    });

    Route::middleware('throttle:miniapp-enrollment')->group(function (): void {
        Route::post('/link-code', [MiniAppIdentityLinkController::class, 'issue']);
        Route::post('/register', [MiniAppEnrollmentController::class, 'register']);
        Route::post('/verify-email', [MiniAppEnrollmentController::class, 'verify']);
    });
});

Route::prefix('v1/discourse/zalo')->middleware('throttle:90,1')->group(function (): void {
    Route::post('/token', [ForumZaloController::class, 'token']);
    Route::get('/userinfo', [ForumZaloController::class, 'userinfo']);
});

require app_path('MiniCrm/api-routes.php');

require app_path('Helpdesk/api-routes.php');

Route::prefix('v1/miniapp/campaigns')->middleware('throttle:miniapp')->group(function(){
    Route::get('banners',[\App\MiniAppContent\CampaignController::class,'banners']);
    Route::get('banners/summary',[\App\MiniAppContent\CampaignController::class,'bannerSummary']);
    Route::get('images/{campaign}',[\App\MiniAppContent\CampaignController::class,'image'])->whereNumber('campaign');
    Route::post('popup/claim',[\App\MiniAppContent\CampaignController::class,'claim']);
    Route::post('impressions/{impression}',[\App\MiniAppContent\CampaignController::class,'event'])->whereNumber('impression');
});
