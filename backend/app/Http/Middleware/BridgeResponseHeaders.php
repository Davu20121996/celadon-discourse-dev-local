<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class BridgeResponseHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        return self::apply($request, $next($request));
    }

    public static function apply(Request $request, Response $response): Response
    {
        if ($request->is('auth/*', 'oauth/*', 'api/v1/auth/*', 'api/v1/minicrm/*', 'login', 'logout', 'me', 'admin', 'admin/*')) {
            $response->headers->set('Cache-Control', 'no-store');
            if (! $response->headers->has('Referrer-Policy')) {
                $response->headers->set('Referrer-Policy', 'no-referrer');
            }
            $response->headers->set('X-Frame-Options', 'DENY');
            $response->headers->set('X-Content-Type-Options', 'nosniff');
        }

        return $response;
    }
}