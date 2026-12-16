<?php

namespace App\Http\Controllers;

use App\Models\DiscourseAdminRole;
use App\Models\DiscourseUserContact;
use App\Models\ExternalIdentity;
use App\Models\ServiceAccountLink;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\AuthentikUserProvisioning;
use App\Services\AuthentikWebLogin;
use App\Services\DiscourseMiniAppSettings;
use App\Services\DiscourseUserDirectory;
use App\Services\DiscourseVisitorProvisioning;
use App\Services\IdentityLinkResult;
use App\Services\ResidentImport;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class AdminDiscourseRoleController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly AuthentikWebLogin $authentik,
        private readonly AuthentikUserProvisioning $provisioning,
    ) {}

    public function previewResidents(Request $request, DiscourseUserDirectory $directory, ResidentImport $import): array
    {
        $data = $request->validate([
            'forum_key' => ['required', 'string', 'size:64'],
            'file' => ['required', 'file', 'extensions:xlsx', 'max:2048'],
        ]);
        $url = $directory->baseUrl();
        abort_unless($url && hash_equals(hash('sha256', $url), $data['forum_key']), 409,
            'Kết nối diễn đàn đã thay đổi. Hãy tải lại trang.');

        return $import->preview($data['file'], $data['forum_key']);
    }

    public function addResidents(Request $request, DiscourseUserDirectory $directory): RedirectResponse
    {
        $data = $request->validate([
            'forum_key' => ['required', 'string', 'size:64'],
            'residents' => ['required', 'array', 'list', 'max:500'],
            'residents.*' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,18}\z/', 'distinct'],
        ]);
        $url = $directory->baseUrl();
        if (! $url || ! hash_equals(hash('sha256', $url), $data['forum_key'])) {
            return back()->withErrors(['residents' => 'Kết nối diễn đàn đã thay đổi. Hãy tải lại trang.']);
        }

        try {
            $directory->addResidents($data['residents']);
        } catch (HttpException $error) {
            return back()->withInput()->withErrors(['residents' => $error->getMessage()]);
        }

        return back()->with('status', 'Discourse đã xác nhận yêu cầu thêm thành viên vào nhóm cu-dan.');
    }

    public function index(Request $request, DiscourseUserDirectory $directory): View
    {
        $callback = $this->callback();
        $subject = $request->session()->get('discourse_role_subject');
        $tab = $request->query('tab', $subject || $request->session()->get('role_tab') || $request->has('page') ? 'roles' : 'accounts');
        if (! in_array($tab, ['accounts', 'residents', 'roles'], true)) {
            $tab = 'accounts';
        }
        $filters = $this->directoryFilters($request);
        $forumUrl = $directory->baseUrl();
        $forumKey = $forumUrl === null ? null : hash('sha256', $forumUrl);
        $accounts = ['users' => []];
        if ($tab !== 'roles') {
            try {
                $accounts = $directory->page($filters['users_page'], $filters['users_query']);
                $filters['users_page'] = $accounts['page'];
            } catch (HttpException $exception) {
                $accounts['error'] = $exception->getMessage();
            }
        }
        $contacts = DiscourseUserContact::query()->where('forum_key', $forumKey)->with('zaloIdentity')
            ->whereIn('discourse_user_id', array_column($accounts['users'], 'id'))->get()->keyBy('discourse_user_id');

        return view('backend-admin-discourse-roles', [
            'tab' => $tab,
            'callback' => $callback,
            'candidate' => is_string($subject) ? $this->zaloWebUsers()->where('bridge_subject', $subject)->first() : null,
            'roles' => DiscourseAdminRole::query()->where('forum_callback', $callback)->where('enabled', true)
                ->with('user:id,name,bridge_subject')->latest('updated_at')->simplePaginate(20)->appends(['tab' => 'roles']),
            'directoryAccounts' => $accounts,
            'directoryFilters' => $filters,
            'directoryUrl' => $forumUrl,
            'directoryKey' => $forumKey,
            'directoryContacts' => $contacts,
            'directorySyncNotices' => ServiceAccountLink::query()->where('service', 'discourse')->where('instance_key', $forumKey)
                ->whereIn('remote_id', array_column($accounts['users'], 'id'))->whereNotNull('profile_notice_sent_at')
                ->get(['remote_id', 'profile_notice_sent_at'])->keyBy('remote_id'),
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

    public function update(Request $request): RedirectResponse
    {
        $request->session()->flash('role_tab', true);
        $data = $request->validate([
            'forum_callback' => ['required', 'string', 'max:512'],
            'subject' => ['required', 'uuid'],
            'enabled' => ['required', 'boolean'],
        ]);
        $callback = $this->callback();
        abort_if($callback === null || ! hash_equals($callback, $data['forum_callback']), 409,
            'Cấu hình diễn đàn đã thay đổi. Hãy mở lại trang quản lý quyền.');
        $user = $this->zaloWebUsers()->where('bridge_subject', $data['subject'])->firstOrFail();

        return $this->saveRole($request, $user, $callback, $request->boolean('enabled'), redirect()->route('admin.discourse-admins'));
    }

    public function provisionDirectoryUser(Request $request, DiscourseUserDirectory $directory): RedirectResponse
    {
        $data = $request->validate(['authentik_account' => ['required', 'string', 'max:41']]);
        $subject = Str::chopStart(Str::lower($data['authentik_account']), 'zalo-');
        $return = redirect()->route('admin.discourse-admins', $this->directoryFilters($request));

        try {
            abort_unless(Str::isUuid($subject), 422, 'Nhập username Authentik dạng zalo-UUID hoặc mã UUID của tài khoản.');
            $settings = DiscourseMiniAppSettings::current();
            $forum = $directory->baseUrl();
            abort_unless($forum !== null && DiscourseMiniAppSettings::connectCallback($settings) === $forum.'/session/sso_login',
                409, 'URL gốc API Discourse và diễn đàn DiscourseConnect phải trùng nhau trước khi tạo tài khoản.');

            $user = User::query()->where('bridge_subject', $subject)->whereHas('externalIdentities', fn (Builder $query) => $query
                ->where('provider', 'zalo')->whereIn('app_scope', [config('bridge.zalo.web_app_scope'), config('bridge.zalo.miniapp_app_scope')]))->first();
            abort_if($user === null, 404, 'Chưa tìm thấy hồ sơ Zalo đã xác minh tương ứng trong Laravel.');
            abort_unless($this->provisioning->hasActiveUser($user), 422,
                'Chưa xác nhận được tài khoản Authentik đang hoạt động và khớp danh tính Zalo. Kiểm tra tài khoản và quyền đọc API Authentik.');

            $username = DB::transaction(function () use ($user, $directory, $settings): string {
                $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);
                abort_unless($lockedUser->externalIdentities()->where('provider', 'zalo')->exists(), 409,
                    'Danh tính Zalo đã được cập nhật. Hãy nhập mã của tài khoản đang liên kết.');
                $username = $directory->provision($lockedUser, $settings['secret']);
                if ($lockedUser->forum_access_granted_at === null) {
                    $lockedUser->forceFill(['forum_access_granted_at' => now()])->save();
                }

                return $username;
            }, 3);
            Log::info('discourse.account_provisioned', [
                'backend_admin_id' => $request->user('backend_admin')->id,
                'forum' => $forum,
                'bridge_subject' => $user->bridge_subject,
            ]);

            return redirect()->route('admin.discourse-admins', ['users_query' => '@'.$username])
                ->with('status', 'Tài khoản diễn đàn đã sẵn sàng.');
        } catch (HttpException $exception) {
            return $return->withErrors(['authentik_account' => $exception->getMessage()])->withInput($data);
        }
    }

    public function grantDirectoryUser(Request $request, string $user, DiscourseUserDirectory $directory): RedirectResponse
    {
        $return = redirect()->route('admin.discourse-admins', $this->directoryFilters($request));

        try {
            $account = $this->directoryUser($request, $directory, $user);
            $callback = $this->callback();
            if ($callback === $account['forum_url'].'/session/sso_login' && is_string($account['external_id'])) {
                $linked = User::query()->where('bridge_subject', $account['external_id'])->first();
                if ($linked !== null) {
                    if (! $this->zaloWebUsers()->whereKey($linked->id)->exists()) {
                        return $return->withErrors(['directory_user' => 'Tài khoản này cần liên kết Zalo Web trước khi cấp quyền qua Authentik.']);
                    }

                    return $this->saveRole($request, $linked, $callback, true, $return);
                }
            }

            if ($account['admin']) {
                return $return->with('status', 'Tài khoản đã là Quản trị viên Discourse.');
            }
            if ($account['can_grant_admin'] === false) {
                abort(403, 'API Username hiện tại chưa được phép cấp quyền cho tài khoản này.');
            }

            $result = $directory->requestAdmin($user);
            Log::info('discourse.admin_grant_request', [
                'backend_admin_id' => $request->user('backend_admin')->id,
                'forum' => $account['forum_url'],
                'discourse_user_id' => $user,
                'result' => $result,
            ]);

            $message = match ($result) {
                'email' => 'Discourse yêu cầu quản trị viên xác nhận qua email trước khi cấp quyền.',
                'second_factor' => 'Discourse yêu cầu xác minh hai bước. Mở hồ sơ quản trị tài khoản trên diễn đàn để hoàn tất.',
                default => $directory->user($user)['admin'] ? 'Đã cấp quyền Quản trị viên trên Discourse.'
                    : 'Discourse đã nhận yêu cầu. Quyền Quản trị viên chưa được xác nhận.',
            };

            return $return->with('status', $message);
        } catch (HttpException $exception) {
            return $return->withErrors(['directory_user' => $exception->getMessage()]);
        }
    }

    public function syncDirectoryProfile(Request $request, string $user, DiscourseUserDirectory $directory,
        DiscourseVisitorProvisioning $visitors): RedirectResponse
    {
        $return = redirect()->route('admin.discourse-admins', $this->directoryFilters($request));
        try {
            abort_unless(config('bridge.discourse.provision_via_api'), 409, 'Cần bật cấp tài khoản Discourse qua API.');
            $account = $this->directoryUser($request, $directory, $user);
            $identity = DiscourseUserContact::query()->where([
                'forum_key' => $account['forum_key'], 'discourse_user_id' => $user,
            ])->first()?->zaloIdentity;
            abort_unless($identity?->user !== null && $identity->provider === 'zalo'
                && $identity->app_scope === config('bridge.zalo.miniapp_app_scope') && $identity->forum_profile_synced_at !== null,
                409, 'Tài khoản chưa có hồ sơ Zalo Mini App đã được đồng ý chia sẻ.');
            $entry = $visitors->queueApiAccount(new IdentityLinkResult($identity->user, $identity, false));

            return $return->with('status', 'Đã đưa hồ sơ Zalo vào hàng đợi. Mã yêu cầu '.$entry->id.'.');
        } catch (HttpException $exception) {
            return $return->withErrors(['directory_user' => $exception->getMessage()]);
        }
    }

    public function saveDirectoryPhone(Request $request, string $user, DiscourseUserDirectory $directory): RedirectResponse
    {
        $data = $request->validate(['discourse_contact_phone' => ['present', 'nullable', 'string', 'max:32']]);
        $phone = preg_replace('/[\s().-]/', '', (string) $data['discourse_contact_phone']);
        $return = redirect()->route('admin.discourse-admins', $this->directoryFilters($request));
        if ($phone !== '' && ! preg_match('/\A\+?[0-9]{8,15}\z/', $phone)) {
            return $return->withErrors(['discourse_contact_phone' => 'Hãy nhập số điện thoại hợp lệ hoặc để trống để xóa.']);
        }

        try {
            $account = $this->directoryUser($request, $directory, $user);
        } catch (HttpException $exception) {
            return $return->withErrors(['directory_user' => $exception->getMessage()]);
        }

        $key = ['forum_key' => $account['forum_key'], 'discourse_user_id' => $user];
        if ($phone === '') {
            $contact = DiscourseUserContact::query()->where($key)->first();
            if ($contact?->zalo_identity_id !== null) {
                $contact->update(['phone' => null]);
            } else {
                $contact?->delete();
            }
        } else {
            DiscourseUserContact::query()->updateOrCreate($key, ['phone' => $phone]);
        }

        return $return->with('status', $phone === '' ? 'Đã xóa số điện thoại liên hệ.' : 'Đã lưu số điện thoại liên hệ.');
    }

    private function directoryUser(Request $request, DiscourseUserDirectory $directory, string $id): array
    {
        $data = $request->validate(['forum_key' => ['required', 'string', 'size:64'], 'username' => ['required', 'string', 'max:255']]);
        $forumUrl = $directory->baseUrl();
        $forumKey = $forumUrl === null ? '' : hash('sha256', $forumUrl);
        abort_unless(hash_equals($forumKey, $data['forum_key']), 409, 'Kết nối API diễn đàn đã thay đổi. Hãy tải lại danh sách.');
        $account = $directory->user($id);
        abort_unless($account['username'] === $data['username'], 409, 'Tên đăng nhập đã thay đổi. Hãy tải lại danh sách.');

        return $account + ['forum_key' => $forumKey, 'forum_url' => $forumUrl];
    }

    private function directoryFilters(Request $request): array
    {
        $search = $request->query('users_query', '');

        return [
            'users_page' => min(100000, max(1, $request->integer('users_page', 1))),
            'users_query' => is_string($search) ? Str::limit(trim($search), 80, '') : '',
        ];
    }

    private function saveRole(Request $request, User $user, string $callback, bool $enabled, RedirectResponse $return): RedirectResponse
    {
        if ($enabled && ! ($this->authentik->enabled() && $this->authentik->configured() && $this->provisioning->enabled())) {
            return $return->withErrors(['discourse_role_lookup' => 'Hãy bật và hoàn tất cấu hình đăng nhập Authentik trước khi cấp quyền.'])
                ->with('discourse_role_subject', $user->bridge_subject);
        }

        $adminId = $request->user('backend_admin')->id;
        $updated = DB::transaction(function () use ($callback, $enabled, $user, $adminId): bool {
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
            $this->audit->log($enabled ? 'discourse.admin_granted' : 'discourse.admin_revoked', $user, [
                'forum' => $callback,
                'backend_admin_id' => $adminId,
            ]);

            return true;
        }, 3);

        return $return->with('status', match (true) {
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
