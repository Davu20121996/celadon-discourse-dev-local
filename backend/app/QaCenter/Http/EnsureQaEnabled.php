<?php

namespace App\QaCenter\Http;

use Closure;
use Illuminate\Http\Request;

final class EnsureQaEnabled
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless(config('qa.enabled'), 404);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        return $response;
    }
}
