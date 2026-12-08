<?php

namespace App\Http\Controllers;

use App\Models\DiscourseAdminRole;
use App\Models\ExternalIdentity;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\AuthentikUserProvisioning;
use App\Services\AuthentikWebLogin;
use App\Services\DiscourseMiniAppSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdminDiscourseRoleController extends Controller
{
    public function index(Request $request): View
    {
        $callback = $this->callback();
        $subject = $request->session()->get('discourse_role_subject');

        return view('backend-admin-discourse-roles', [
            'callback' => $callback,
            'candidate' => is_string($subject) ? $this->zaloWebUsers()->where('bridge_subject', $subject)->first() : null,
            'roles' => DiscourseAdminRole::query()->where('forum_callback', $callback)->where('enabled', true)
                ->with('user:id,name,bridge_subject')->latest('updated_at')->simplePaginate(20),
        ]);
    }

    public function find(Request $request): RedirectResponse
    {
        abort_if($this->callback() === null, 503);
        $data = $request->validate(['discourse_role_lookup' => ['required', 'string', 'max:80']]);
        $lookup = trim($data['discourse_role_lookup']);
        $users = $this->zaloWebUsers();

        if (Str::isUuid($lookup)) {
            $user = $users->where('bridge_subject', Str::lower($lookup))->first();
        } else {
            $phone = preg_replace('/[\s().-]/', '', $lookup);
            if (! preg_match('/\A(?:0|\+?84)([35789][0-9]{8})\z/', $phone, $match)) {
                return back()->withErrors(['discourse_role_lookup' => 'Hãy nhập số di động Việt Nam hoặc mã tài khoản diễn đàn.']);
            }

            $hashes = array_map(fn (string $prefix) => hash_hmac('sha256', $prefix.$match[1], (string) config('app.key')), ['0', '84']);
            $owners = ExternalIdentity::query()->where('provider', 'zalo')
                ->whereIn('app_scope', [config('bridge.zalo.web_app_scope'), config('bridge.zalo.miniapp_app_scope')])
                ->whereNotNull('phone_verified_at')->whereIn('phone_lookup_hash', $hashes)
                ->distinct()->limit(2)->pluck('user_id');
            if ($owners->count() > 1) {
                return back()->withErrors(['discourse_role_lookup' => 'Số điện thoại khớp nhiều tài khoản. Hãy tìm bằng mã tài khoản diễn đàn.']);
            }
            $user = $owners->isEmpty() ? null : $users->find($owners->first());
        }

        if ($user === null) {
            return back()->withErrors(['discourse_role_lookup' => 'Chưa tìm thấy tài khoản Zalo Web phù hợp. Hãy dùng mã tài khoản trong trang hồ sơ sau khi đăng nhập diễn đàn.']);
        }

        return redirect()->route('admin.discourse-admins')->with('discourse_role_subject', $user->bridge_subject);
    }

    public function update(Request $request, AuditLogger $audit, AuthentikWebLogin $authentik, AuthentikUserProvisioning $provisioning): RedirectResponse
    {
        $data = $request->validate([
            'forum_callback' => ['required', 'string', 'max:512'],
            'subject' => ['required', 'uuid'],
            'enabled' => ['required', 'boolean'],
        ]);
        $callback = $this->callback();
        abort_if($callback === null || ! hash_equals($callback, $data['forum_callback']), 409,
            'Cấu hình diễn đàn đã thay đổi. Hãy mở lại trang quản lý quyền.');
        $user = $this->zaloWebUsers()->where('bridge_subject', $data['subject'])->firstOrFail();
        $enabled = $request->boolean('enabled');
        if ($enabled && ! ($authentik->enabled() && $authentik->configured() && $provisioning->enabled())) {
            return back()->withErrors(['discourse_role_lookup' => 'Hãy bật và hoàn tất cấu hình đăng nhập Authentik trước khi cấp quyền.'])
                ->with('discourse_role_subject', $user->bridge_subject);
        }

        $adminId = $request->user('backend_admin')->id;
        $updated = DB::transaction(function () use ($audit, $callback, $enabled, $user, $adminId): bool {
            if ($enabled) {
                DiscourseAdminRole::query()->upsert([
                    ['forum_callback' => $callback, 'user_id' => $user->id, 'enabled' => true],
                ], ['forum_callback', 'user_id'], ['enabled']);
            } else {
                $changed = DiscourseAdminRole::query()->where('forum_callback', $callback)->where('user_id', $user->id)
                    ->where('enabled', true)->update(['enabled' => false]);
                if ($changed === 0) {
                    return false;
                }
            }
            $audit->log($enabled ? 'discourse.admin_granted' : 'discourse.admin_revoked', $user, [
                'forum' => $callback,
                'backend_admin_id' => $adminId,
            ]);

            return true;
        }, 3);

        return redirect()->route('admin.discourse-admins')->with('status', match (true) {
            ! $updated => 'Tài khoản không còn quyền Quản trị viên do Laravel quản lý.',
            $enabled => 'Đã lưu quyền Quản trị viên. Quyền áp dụng ở lần đăng nhập diễn đàn tiếp theo.',
            default => 'Đã lưu yêu cầu thu hồi. Discourse áp dụng khi tài khoản đăng nhập lại.',
        });
    }

    private function callback(): ?string
    {
        $callback = DiscourseMiniAppSettings::connectCallback(DiscourseMiniAppSettings::current());

        return ! config('bridge.mock_mode') && $callback !== null && strlen($callback) <= 512 ? $callback : null;
    }

    /** @return Builder<User> */
    private function zaloWebUsers(): Builder
    {
        return User::query()->whereNotNull('bridge_subject')->whereHas('externalIdentities', fn (Builder $query) => $query
            ->where('provider', 'zalo')->where('app_scope', config('bridge.zalo.web_app_scope')));
    }
}
