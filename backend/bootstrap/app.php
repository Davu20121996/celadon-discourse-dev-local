<?php

use App\Http\Controllers\AuthentikOAuthController;
use App\Http\Middleware\BridgeResponseHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::prefix('oauth')->middleware('throttle:60,1')->group(function (): void {
                Route::post('token', [AuthentikOAuthController::class, 'token']);
                Route::get('userinfo', [AuthentikOAuthController::class, 'userinfo']);
            });
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(BridgeResponseHeaders::class);
        $middleware->redirectGuestsTo(fn (Request $request) => route(match (true) {
            $request->is('admin', 'admin/*') => 'admin.login',
            $request->routeIs('me') => 'auth.zalo.redirect',
            default => 'login',
        }));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*', 'oauth/*') || $request->expectsJson());
        $exceptions->dontFlash(['current_password', 'password', 'password_confirmation', 'access_token', 'phone_token', 'verification_code', 'link_code', 'ticket', 'api_token', 'api_key', 'user_token', 'app_token',
            'discourse_secret', 'discourse_role_lookup', 'discourse_contact_phone', 'oidc_client_secret', 'oidc_signing_key']);
        $exceptions->respond(fn (Response $response) => BridgeResponseHeaders::apply(request(), $response));
    })->create();
