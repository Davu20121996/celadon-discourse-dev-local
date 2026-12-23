<?php

namespace App\MiniCrm\Http;

use App\Auth\Zalo\ZaloUpstreamException;
use App\Services\MiniAppSso;
use App\Services\ZaloMiniAppService;
use App\MiniCrm\Services\Crm;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class AuthenticateCrm
{
    public function handle(Request $request, Closure $next, string $mode)
    {
        $request->headers->set('Accept', 'application/json');
        if ($mode === 'staff') {
            if (config('auth.backend_admin.enabled') && ($admin = Auth::guard('backend_admin')->user())) {
                $request->attributes->set('crm_actor', 'admin:'.$admin->id);
                $request->attributes->set('crm_actor_name', $admin->name ?? $admin->email);
                $request->attributes->set('crm_roles', ['super_admin']);
            } else {
                $user = app(MiniAppSso::class)->currentUser($request);
                abort_unless($user, 401);
                $roles = DB::table('minicrm_staff')->where('user_id', $user->id)->pluck('role')->all();
                abort_unless($roles, 403);
                $request->attributes->set('crm_actor', 'user:'.$user->id);
                $request->attributes->set('crm_actor_name', $user->name);
                $request->attributes->set('crm_roles', $roles);
            }
        } else {
            abort_if(config('bridge.mock_mode'), 404);
            $token = $request->bearerToken();
            abort_unless(is_string($token) && strlen($token) >= 8 && strlen($token) <= 2048, 401);
            try {
                $user = app(ZaloMiniAppService::class)->authenticate($token, identityOnly: true)->user;
            } catch (ZaloUpstreamException) {
                abort(401, 'invalid_credentials');
            }
            $request->attributes->set('crm_user', $user);
            $request->attributes->set('crm_actor', 'user:'.$user->id);
            $request->attributes->set('crm_actor_name', $user->name);
            $request->attributes->set('crm_roles', []);
            // Serialize resident operations with the global switch, without holding
            // a database lock during Zalo token verification.
            return DB::transaction(function () use ($request, $next) {
                $active = Crm::systemActive(true);
                $request->attributes->set('crm_system_active', $active);
                abort_unless($active || $request->is('api/v1/minicrm/me'), 403, 'minicrm_inactive');
                return $next($request)->header('Cache-Control', 'private, no-store');
            });
        }

        return $next($request)->header('Cache-Control', 'private, no-store');
    }
}
