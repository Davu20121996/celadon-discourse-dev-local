<?php

namespace App\Http\Controllers;

use App\Auth\Zalo\ZaloUpstreamException;
use App\Models\User;
use App\Services\AuthentikUserProvisioning;
use App\Services\ZaloMiniAppService;
use App\Support\Pkce;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

final class MiniAppEnrollmentController extends Controller
{
    public function __construct(private readonly ZaloMiniAppService $miniapp) {}

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'access_token' => ['required', 'string', 'min:8', 'max:2048'],
            'email' => ['required', 'email:rfc', 'max:254'],
        ]);

        $user = $this->verifiedUser($data['access_token']);
        abort_if(config('bridge.discourse.provision_via_api') && config('mail.default') === 'log', 503,
            'Máy chủ chưa bật gửi email xác minh.');
        $email = Str::lower($data['email']);
        abort_if(str_ends_with($email, '.invalid'), 422, 'Địa chỉ email không hợp lệ.');

        $code = Pkce::token();
        DB::transaction(function () use ($user, $email, $code): void {
            $lockedUser = User::lockForUpdate()->findOrFail($user->id);
            abort_if($lockedUser->email_verified_at !== null, 409, 'Hồ sơ đã xác minh email.');
            DB::table('miniapp_enrollments')->upsert([[
                'user_id' => $user->id,
                'email' => $email,
                'code_hash' => Pkce::hash($code),
                'expires_at' => now()->addMinutes(15)->timestamp,
            ]], ['user_id'], ['email', 'code_hash', 'expires_at']);
        }, 3);

        Mail::raw("Mã xác minh đăng ký A6A của bạn:\n\n{$code}\n\nMã có hiệu lực 15 phút.", function ($message) use ($email): void {
            $message->to($email)->subject('Xác minh email đăng ký A6A');
        });

        return response()->json(['status' => 'verification_sent'], 202);
    }

    public function verify(Request $request, AuthentikUserProvisioning $provisioning): JsonResponse
    {
        $data = $request->validate([
            'access_token' => ['required', 'string', 'min:8', 'max:2048'],
            'verification_code' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{43}\z/'],
        ]);

        $user = $this->verifiedUser($data['access_token']);
        try {
            $user = DB::transaction(function () use ($user, $data): User {
                $lockedUser = User::lockForUpdate()->findOrFail($user->id);
                abort_if($lockedUser->email_verified_at !== null, 409, 'Hồ sơ đã xác minh email.');
                $pending = DB::table('miniapp_enrollments')->where('user_id', $user->id);
                $challenge = (clone $pending)->first();
                $hash = Pkce::hash($data['verification_code']);
                abort_unless($challenge && $challenge->expires_at > now()->timestamp
                    && hash_equals($challenge->code_hash, $hash), 422, 'Mã xác minh không hợp lệ hoặc đã hết hạn.');

                abort_unless($pending->where('code_hash', $hash)->delete() === 1, 422, 'Mã xác minh đã được sử dụng.');
                $lockedUser->forceFill([
                    'email' => $challenge->email,
                    'email_verified_at' => now(),
                    'forum_access_granted_at' => now(),
                ])->save();

                return $lockedUser;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Email đã gắn với tài khoản khác.');
        }

        return response()->json([
            'status' => 'registered',
            'user_id' => $user->bridge_subject,
            'authentik_synced' => $provisioning->enabled() ? $provisioning->ensureUser($user) : null,
        ]);
    }

    private function verifiedUser(string $token): User
    {
        abort_if(config('bridge.mock_mode'), 404);
        try {
            $user = $this->miniapp->authenticate($token, null)->user;
            abort_unless(config('bridge.discourse.provision_via_api') || $user->externalIdentities()->where('provider', 'zalo')
                ->where('app_scope', config('bridge.zalo.web_app_scope'))->exists(),
                409, 'Cần liên kết tài khoản Zalo Web trước khi đăng ký.');

            return $user;
        } catch (ZaloUpstreamException) {
            abort(401, 'Không xác thực được access token Zalo.');
        }
    }
}