<?php

namespace App\Http\Controllers;

use App\Auth\Zalo\ZaloUpstreamException;
use App\Services\AuditLogger;
use App\Services\AuthentikUserProvisioning;
use App\Services\ZaloMiniAppService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

use function Illuminate\Support\defer;

class MiniAppAuthController extends Controller
{
    public function __construct(
        private readonly ZaloMiniAppService $miniapp,
        private readonly AuditLogger $audit,
    ) {}

    public function session(Request $request, AuthentikUserProvisioning $provisioning): JsonResponse
    {
        abort_if(config('bridge.mock_mode'), 404);
        $data = $request->validate([
            'access_token' => ['required', 'string', 'min:8', 'max:2048'],
        ]);

        try {
            $result = $this->miniapp->authenticate($data['access_token'], identityOnly: true);
        } catch (ZaloUpstreamException) {
            $this->audit->log('miniapp.rejected', null, ['reason' => 'upstream']);

            return response()->json(['error' => 'invalid_credentials'], 401);
        }

        if ($provisioning->enabled()) {
            defer(fn () => $provisioning->ensureUser($result->user));
        }

        return response()->json(['verified' => true])->header('Cache-Control', 'no-store');
    }

    /**
     * POST /api/v1/auth/zalo/miniapp
     *
     * Only server-verified identity is trusted. Any client-supplied user id,
     * name or phone is ignored.
     */
    public function store(Request $request, AuthentikUserProvisioning $provisioning): JsonResponse
    {
        abort_if(config('bridge.mock_mode'), 404);
        $data = $request->validate([
            'access_token' => ['required', 'string', 'min:8', 'max:2048'],
            'phone_token' => ['nullable', 'string', 'min:8', 'max:2048'],
        ]);

        try {
            $result = $this->miniapp->authenticate(
                $data['access_token'],
                $data['phone_token'] ?? null,
            );
        } catch (ZaloUpstreamException $e) {
            $this->audit->log('miniapp.rejected', null, ['reason' => 'upstream']);

            return response()->json([
                'error' => 'invalid_credentials',
                'message' => $e->getMessage(),
            ], 401);
        }

        return response()->json([
            'data' => [
                'user_id' => $result->user->bridge_subject,
                'display_name' => $result->user->name,
                'app_scope' => $result->identity->app_scope,
                'external_subject' => $result->identity->external_subject,
                'phone_verified' => $result->identity->phone_verified_at !== null,
                'phone_masked' => $result->identity->phone_encrypted !== null
                    ? '••••••'.substr((string) $result->identity->phone_encrypted, -3)
                    : null,
                'created' => $result->created,
                'registration_complete' => true,
                'discourse_requires_authentik' => config('bridge.discourse.provision_via_api')
                    || config('bridge.discourse.use_native_oidc') || config('bridge.discourse.use_miniapp_zalo_session')
                    || config('bridge.discourse.require_authentik'),
                'discourse_provision_via_api' => config('bridge.discourse.provision_via_api'),
                'forum_email_verified' => $result->user->email_verified_at !== null,
                'authentik_synced' => $provisioning->enabled()
                    ? $provisioning->ensureUser($result->user)
                    : null,
            ],
        ])->header('Cache-Control', 'no-store');
    }
}
