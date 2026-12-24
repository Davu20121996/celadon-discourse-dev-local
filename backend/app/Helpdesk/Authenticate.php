<?php
namespace App\Helpdesk;

use App\Auth\Zalo\ZaloUpstreamException;
use App\Services\ZaloMiniAppService;
use Illuminate\Http\Request;
use Closure;

final class Authenticate
{
    public function handle(Request $r, Closure $next)
    {
        $r->headers->set('Accept','application/json');
        abort_unless(config('helpdesk.enabled') && !config('bridge.mock_mode'),503,'helpdesk_disabled');
        $token = $r->bearerToken();
        abort_unless(is_string($token) && strlen($token) >= 8 && strlen($token) <= 2048,401);
        try {
            $user = app(ZaloMiniAppService::class)->authenticate($token, identityOnly: true)->user;
        } catch (ZaloUpstreamException) {
            abort(401,'invalid_credentials');
        }
        $r->attributes->set('helpdesk_user',$user);
        return $next($r)->header('Cache-Control','private, no-store');
    }
}
