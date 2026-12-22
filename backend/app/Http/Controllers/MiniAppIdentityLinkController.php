<?php

namespace App\Http\Controllers;

use App\Auth\Zalo\ZaloUpstreamException;
use App\Models\ExternalIdentity;
use App\Models\User;
use App\Services\ZaloMiniAppService;
use App\Support\Pkce;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class MiniAppIdentityLinkController extends Controller
{
    public function issue(Request $request, ZaloMiniAppService $miniapp): JsonResponse
    {
        abort_if(config('bridge.mock_mode'), 404);
        abort_if($this->webScope() === $this->miniappScope(), 409, 'Web và Mini App đã dùng chung phạm vi định danh Zalo.');
        $data = $request->validate(['access_token' => ['required', 'string', 'min:8', 'max:2048']]);

        try {
            $result = $miniapp->authenticate($data['access_token'], null);
        } catch (ZaloUpstreamException) {
            abort(401, 'Không xác thực được access token Zalo.');
        }

        $code = Pkce::token();
        DB::transaction(function () use ($result, $code): void {
            $identity = ExternalIdentity::lockForUpdate()->findOrFail($result->identity->id);
            $this->assertLinkable($identity->user);
            DB::table('miniapp_identity_links')->upsert([[
                'external_identity_id' => $identity->id,
                'code_hash' => Pkce::hash($code),
                'expires_at' => now()->addMinutes(5)->timestamp,
            ]], ['external_identity_id'], ['code_hash', 'expires_at']);
        }, 3);

        return response()->json(['link_code' => $code, 'expires_in' => 300], 201);
    }

    public function consume(Request $request): RedirectResponse
    {
        abort_if(config('bridge.mock_mode'), 404);
        abort_if($this->webScope() === $this->miniappScope(), 409);
        $data = $request->validate(['link_code' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{43}\z/']]);
        $webUser = $request->user();
        abort_unless($webUser->bridge_subject !== null
            && $request->session()->get('bridge.live_zalo_user') === $webUser->bridge_subject, 403);

        DB::transaction(function () use ($webUser, $data): void {
            $hash = Pkce::hash($data['link_code']);
            $pending = DB::table('miniapp_identity_links')->where('code_hash', $hash);
            $record = (clone $pending)->first();
            abort_unless($record && $record->expires_at > now()->timestamp, 422, 'Mã liên kết không hợp lệ hoặc đã hết hạn.');

            $identity = ExternalIdentity::lockForUpdate()->findOrFail($record->external_identity_id);
            $target = User::lockForUpdate()->findOrFail($webUser->id);
            $this->assertLinkable($identity->user);
            abort_unless($identity->provider === 'zalo' && $identity->app_scope === $this->miniappScope()
                && $target->externalIdentities()->where('provider', 'zalo')->where('app_scope', $this->webScope())->exists(), 403);
            abort_if($target->externalIdentities()->where('provider', 'zalo')->where('app_scope', $this->miniappScope())->exists(),
                409, 'Tài khoản web này đã liên kết với một tài khoản Mini App.');
            abort_unless($pending->delete() === 1, 422, 'Mã liên kết đã được sử dụng.');

            DB::table('miniapp_enrollments')->where('user_id', $identity->user_id)->delete();
            $identity->forceFill(['user_id' => $target->id])->save();
        }, 3);

        return redirect()->route('me')->with('status', 'Đã liên kết Mini App. Quay lại Mini App để hoàn tất đăng ký.');
    }

    private function assertLinkable(User $user): void
    {
        abort_if($user->email_verified_at !== null || $user->forum_access_granted_at !== null
            || $user->externalIdentities()->where('app_scope', $this->webScope())->exists()
            || \App\MiniCrm\Services\Crm::protectsUser($user->id),
            409, 'Danh tính Mini App này đã được đăng ký hoặc liên kết.');
    }

    private function webScope(): string
    {
        return (string) config('bridge.zalo.web_app_scope');
    }

    private function miniappScope(): string
    {
        return (string) config('bridge.zalo.miniapp_app_scope');
    }
}