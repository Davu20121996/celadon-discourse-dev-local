<?php

use App\Http\Controllers\AdminDiscourseRoleController;
use App\Http\Controllers\AdminForumInteractionController;
use App\Http\Controllers\AdminMiniAppSettingsController;
use App\Http\Controllers\AdminServiceConnectionController;
use App\Http\Controllers\AuthentikOAuthController;
use App\Http\Controllers\BackendAdminController;
use App\Http\Controllers\DiscourseConnectController;
use App\Http\Controllers\ForumZaloController;
use App\Http\Controllers\GlpiSsoController;
use App\Http\Controllers\HtmlDocumentController;
use App\Http\Controllers\MiniAppContentController;
use App\Http\Controllers\MiniAppIdentityLinkController;
use App\Http\Controllers\ZaloAuthController;
use App\Http\Middleware\EnsureBackendAdminEnabled;
use App\Models\ServiceConnection;
use Illuminate\Support\Facades\Route;

// Trang chủ công khai: "/" chuyển hướng về UI tĩnh Diamond Alnata Plus
// (thư mục public/diamond-alnata-plus/, do nginx/Laravel phục vụ như static).
// Bản sao trong backend dùng đường dẫn tuyệt đối (/diamond-alnata-plus/...) cho
// CSS/JS/ảnh nên trang hiển thị đúng ở cả /diamond-alnata-plus và .../ .
Route::redirect('/', '/diamond-alnata-plus', 302);
Route::get('/diamond-alnata-plus', function () {
    return response(file_get_contents(public_path('diamond-alnata-plus/index.html')), 200, [
        'Content-Type' => 'text/html; charset=UTF-8',
    ]);
})->name('homepage');
Route::view('/login', 'welcome')->name('login');
Route::view('/dieu-khoan-su-dung', 'miniapp-terms')->name('miniapp.terms');
Route::get('/documents/{id}', [HtmlDocumentController::class, 'show'])->whereUuid('id')->name('documents.show');

Route::prefix('admin')->name('admin.')->middleware(EnsureBackendAdminEnabled::class)->group(function (): void {
    Route::get('/login', [BackendAdminController::class, 'form'])->name('login');
    Route::post('/login', [BackendAdminController::class, 'login'])
        ->middleware('throttle:5,1')->block(10, 10)->name('authenticate');

    Route::middleware(['auth:backend_admin', 'auth.session'])->group(function (): void {
        Route::controller(HtmlDocumentController::class)->prefix('documents')->name('documents.')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('/component', 'component')->middleware('throttle:10,1')->name('component');
            Route::get('/{document}/preview', 'preview')->name('preview');
            Route::post('/external', 'saveExternal')->middleware('throttle:15,1')->name('external');
            Route::post('/{document}/external', 'saveExternal')->middleware('throttle:15,1')->name('external.update');
            Route::post('/{document?}', 'save')->middleware('throttle:15,1')->name('save');
            Route::post('/{document}/publication', 'publication')->middleware('throttle:30,1')->name('publication');
        });
        Route::get('/', [BackendAdminController::class, 'index'])->name('index');
        Route::post('/connections/{service}/reveal/{field}', [BackendAdminController::class, 'revealApiCredential'])
            ->middleware('throttle:10,1')->name('connections.reveal');
        Route::get('/discourse-categories', [BackendAdminController::class, 'index'])
            ->middleware('throttle:15,1')->name('discourse-categories');
        Route::get('/discourse-admins', [AdminDiscourseRoleController::class, 'index'])->name('discourse-admins');
        Route::get('/forum-interactions', [AdminForumInteractionController::class, 'index'])->name('forum-interactions');
        Route::post('/discourse-admins/residents/preview', [AdminDiscourseRoleController::class, 'previewResidents'])
            ->middleware('throttle:10,1')->name('discourse-admins.residents.preview');
        Route::post('/discourse-admins/residents', [AdminDiscourseRoleController::class, 'addResidents'])
            ->middleware('throttle:10,1')->name('discourse-admins.residents');
        Route::post('/discourse-admins/find', [AdminDiscourseRoleController::class, 'find'])
            ->middleware('throttle:20,1')->name('discourse-admins.find');
        Route::post('/discourse-admins/provision', [AdminDiscourseRoleController::class, 'provisionDirectoryUser'])
            ->middleware('throttle:10,1')->block(35, 10)->name('discourse-admins.provision');
        Route::post('/discourse-admins', [AdminDiscourseRoleController::class, 'update'])
            ->middleware('throttle:10,1')->block(20, 10)->name('discourse-admins.update');
        Route::post('/discourse-admins/users/{user}/grant', [AdminDiscourseRoleController::class, 'grantDirectoryUser'])
            ->where('user', '[1-9][0-9]{0,18}')->middleware('throttle:10,1')->block(25, 10)->name('discourse-admins.users.grant');
        Route::post('/discourse-admins/users/{user}/phone', [AdminDiscourseRoleController::class, 'saveDirectoryPhone'])
            ->where('user', '[1-9][0-9]{0,18}')->middleware('throttle:20,1')->name('discourse-admins.users.phone');
        Route::post('/discourse-admins/users/{user}/sync-profile', [AdminDiscourseRoleController::class, 'syncDirectoryProfile'])
            ->where('user', '[1-9][0-9]{0,18}')->middleware('throttle:20,1')->name('discourse-admins.users.sync-profile');
        Route::get('/campaigns',[\App\MiniAppContent\CampaignController::class,'index'])->name('campaigns.index');
        Route::post('/campaigns',[\App\MiniAppContent\CampaignController::class,'save'])->name('campaigns.create');
        Route::post('/campaigns/{campaign}',[\App\MiniAppContent\CampaignController::class,'save'])->whereNumber('campaign')->name('campaigns.update');
        Route::get('/campaigns/{campaign}/image',[\App\MiniAppContent\CampaignController::class,'adminImage'])->whereNumber('campaign')->name('campaigns.image');
        Route::get('/miniapp-content', [MiniAppContentController::class, 'edit'])->name('miniapp-content.edit');
        Route::post('/miniapp-content', [MiniAppContentController::class, 'update'])
            ->middleware('throttle:10,1')->name('miniapp-content.update');
        Route::post('/connections/{service}', [AdminServiceConnectionController::class, 'update'])
            ->whereIn('service', array_keys(ServiceConnection::SERVICES))
            ->middleware('throttle:15,1')->block(20, 10)->name('connections.update');
        Route::post('/discourse-miniapp', [AdminMiniAppSettingsController::class, 'discourse'])
            ->middleware('throttle:15,1')->block(20, 10)->name('discourse-miniapp');
        Route::post('/glpi-miniapp', [AdminMiniAppSettingsController::class, 'glpi'])
            ->middleware('throttle:15,1')->block(20, 10)->name('glpi-miniapp');
        Route::post('/authentik-provider', [AdminMiniAppSettingsController::class, 'authentik'])
            ->middleware('throttle:15,1')->block(20, 10)->name('authentik-provider');
        Route::post('/logout', [BackendAdminController::class, 'logout'])->block(10, 10)->name('logout');
    });
});

Route::get('/oauth/authorize', [AuthentikOAuthController::class, 'authorize'])
    ->middleware('throttle:60,1')->block(45, 10)->name('oauth.authorize');

Route::prefix('auth')->middleware('throttle:zalo-oauth')->group(function (): void {
    Route::get('/zalo/redirect', [ZaloAuthController::class, 'redirect'])->block(45, 10)->name('auth.zalo.redirect');
    Route::get('/zalo/callback', [ZaloAuthController::class, 'callback'])->block(45, 10)->name('auth.zalo.callback');
    Route::get('/authentik/callback', [ZaloAuthController::class, 'authentikCallback'])->block(45, 10)->name('auth.authentik.callback');
    Route::get('/discourse', DiscourseConnectController::class)->block(45, 10)->name('auth.discourse');
    Route::get('/discourse/zalo', [ForumZaloController::class, 'authorize'])
        ->block(45, 10)->name('auth.discourse.zalo');
    Route::get('/discourse/miniapp', [DiscourseConnectController::class, 'launch'])->name('auth.discourse.launch');
    Route::post('/discourse/miniapp', [DiscourseConnectController::class, 'redeem'])->block(45, 10)->name('auth.discourse.redeem');
    Route::get('/glpi', GlpiSsoController::class)->block(45, 10)->name('auth.glpi');
    Route::get('/glpi/miniapp', [GlpiSsoController::class, 'launch'])->name('auth.glpi.launch');
    Route::post('/glpi/miniapp', [GlpiSsoController::class, 'redeem'])->block(45, 10)->name('auth.glpi.redeem');
});

Route::middleware('auth:web')->group(function (): void {
    Route::get('/me', [ZaloAuthController::class, 'me'])->name('me');
    Route::post('/auth/zalo/miniapp/link', [MiniAppIdentityLinkController::class, 'consume'])
        ->middleware('throttle:miniapp-enrollment')->block(45, 10)->name('miniapp.link');
    Route::post('/logout', [ZaloAuthController::class, 'logout'])->block(45, 10)->name('logout');
});

require app_path('MiniCrm/admin-routes.php');
require app_path('MiniCrm/ui-routes.php');
require app_path('QaCenter/routes.php');
