<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureBackendAdminEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('auth.backend_admin.enabled'), 404);

        return $next($request);
    }
}
