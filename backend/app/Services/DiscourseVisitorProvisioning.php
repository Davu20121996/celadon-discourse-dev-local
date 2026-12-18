<?php

namespace App\Services;

use App\Jobs\ProvisionForumAccount;
use App\Models\DiscourseUserContact;
use App\Models\ExternalIdentity;
use App\Models\ForumAccountRequest;
use App\Models\ServiceAccountLink;
use App\Models\User;
use App\Support\DiscourseConnectPayload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

final class DiscourseVisitorProvisioning
{
    public function __construct(
        private readonly DiscourseUserDirectory $directory,
        private readonly DiscourseAccountProvisioning $provisioning,
    ) {}

    public function recentAccount(ExternalIdentity $identity, User $user, string $forum): ?array
    {
        // Cache ngắn 10s — nhiều job cùng topic không lookup lại Discourse liên tục
        $cacheKey = 'discourse-account:'.hash('sha256', $forum.':'.$identity->id.':'.$user->bridge_subject);

        $account = Cache::remember($cacheKey, 10, function () use ($identity, $user, $forum) {
            return $this->accountFor($identity, $user, $forum);
        });
        // A cached profile must never grant group access after a membership change.
        unset($account['groups']);

        return $account;
    }

    // OAuth logins have a verified service link but may have no DiscourseConnect record.
    private function webAccount(ExternalIdentity $identity, User $user, string $forum): ?array
    {
        $id = ServiceAccountLink::forAccount('discourse', $forum)->where('user_id', $user->id)
            ->whereNotNull('verified_at')->value('remote_id');
        if (DiscoursePublicReader::id($id) === null) {
            return null;
        }
        abort_unless($forum === $this->directory->baseUrl(), 503);
        abort_unless($identity->user_id === $user->id && $identity->provider === 'zalo'
            && $identity->app_scope === config('bridge.zalo.miniapp_app_scope'), 409);
        $account = $this->directory->findUser((string) $id);
        if ($account === null) {
            return null;
        }
        abort_if(! $account['active'] || $account['system'] || $account['admin'] || $account['moderator'], 403);
        abort_if(filled($account['external_id']) && $account['external_id'] !== $user->bridge_subject, 409);
        abort_if(DiscourseUserContact::where('forum_key', hash('sha256', $forum))
            ->where('discourse_user_id', $id)->whereNotNull('zalo_identity_id')
            ->where('zalo_identity_id', '!=', $identity->id)->exists(), 409);

        return $account;
    }

    public function recoverWebContact(IdentityLinkResult $result, string $forum): bool
    {
        if ($forum === '' || $forum !== $this->directory->baseUrl()) {
            return false;
        }
        $account = $this->webAccount($result->identity, $result->user, $forum);
        if ($account === null) {
            return false;
        }

        // Keep the network call outside the transaction. Recheck ownership under lock.
        return DB::transaction(function () use ($result, $forum, $account): bool {
            $identity = ExternalIdentity::where('user_id', $result->user->id)
                ->lockForUpdate()->find($result->identity->id);
            $link = ServiceAccountLink::forAccount('discourse', $forum)->where('user_id', $result->user->id)
                ->whereNotNull('verified_at')->lockForUpdate()->first();
            if (! $identity || $link?->remote_id !== $account['id']) {
                return false;
            }
            $existing = DiscourseUserContact::where('forum_key', hash('sha256', $forum))
                ->where('zalo_identity_id', $identity->id)->latest('id')->value('discourse_user_id');
            if ($existing !== null) {
                return $existing === $account['id'];
            }

            return $this->linkContact($forum, $account['id'], $identity)->zalo_identity_id === $identity->id;
        }, 3);
    }

    public function accountFor(ExternalIdentity $identity, User $user, string $forum): ?array
    {
        $forumKey = hash('sha256', $forum);
        $id = DiscourseUserContact::query()->where('forum_key', $forumKey)->where('zalo_identity_id', $identity->id)
            ->latest('id')->value('discourse_user_id');
        if (DiscoursePublicReader::id($id) !== null) {
            $account = $this->directory->findUser($id);
            if ($account !== null) {
                abort_if(filled($account['external_id']) && $account['external_id'] !== $user->bridge_subject,
                    409, 'Liên kết tài khoản diễn đàn đã thay đổi. Vui lòng báo Ban Quản trị.');

                return $account;
            }
        }

        if ($id === null && config('bridge.discourse.provision_via_api')) {
            $linked = $this->webAccount($identity, $user, $forum);
            if ($linked !== null) {
                return $linked;
            }
        }
        $account = $this->directory->findByExternalId($user->bridge_subject);
        $accountId = DiscoursePublicReader::id($account['id'] ?? null);
        if ($accountId === null) {
            return null;
        }
        abort_if(DiscourseUserContact::query()->where(['forum_key' => $forumKey, 'discourse_user_id' => $accountId])
            ->whereNotNull('zalo_identity_id')->where('zalo_identity_id', '!=', $identity->id)->exists(),
            409, 'Tài khoản diễn đàn đã liên kết với danh tính Zalo khác.');

        return $account;
    }

    public function guardBrowserLogin(User $user): void
    {
        $email = DiscourseConnectPayload::verifiedEmail($user);
        if ($email !== null && $email !== $user->bridge_subject.'@zalo.invalid') {
            $this->forum();
            if ($this->directory->findByExternalId($user->bridge_subject) === null) {
                $this->directory->assertEmailAvailable($email);
            }
        }
    }

    public function ensureVisitor(IdentityLinkResult $result, bool $refreshAvatar = false): void
    {
        $settings = DiscourseMiniAppSettings::current();
        $forum = $this->forum();

        DB::transaction(function () use ($result, $forum, $settings, $refreshAvatar): void {
            $identity = ExternalIdentity::query()->lockForUpdate()->find($result->identity->id);
            abort_unless($identity !== null && $identity->user_id === $result->user->id
                && $identity->forum_profile_synced_at !== null, 409, 'Danh tính Zalo đã thay đổi. Hãy xác minh hồ sơ lại.');
            $user = User::query()->lockForUpdate()->findOrFail($identity->user_id);
            $discourseId = $this->directory->provisionVisitor($user, $settings['secret'], $identity->avatar_url, $refreshAvatar);

            $contact = $this->linkContact($forum, $discourseId, $identity);
            abort_unless($contact->zalo_identity_id === $identity->id, 409,
                'Tài khoản diễn đàn đã liên kết với danh tính Zalo khác.');
            ServiceAccountLink::remember($user, 'discourse', $forum, $discourseId, null);
        }, 3);
    }

    public function latestAccountRequest(ExternalIdentity $identity): ?ForumAccountRequest
    {
        return ForumAccountRequest::forResident($identity, DiscourseMiniAppSettings::current()['base_url'])
            ->orderByRaw('CASE WHEN finished_at IS NULL THEN 0 ELSE 1 END')
            ->latest()->orderByDesc('id')->first();
    }

    public function canAutoRefreshProfile(ExternalIdentity $identity): bool
    {
        if (! config('bridge.discourse.provision_via_api') || $identity->forum_profile_synced_at === null
            || blank(config('services.discourse.interactions_api_key'))) {
            return false;
        }

        $forum = DiscourseMiniAppSettings::current()['base_url'];
        $link = ServiceAccountLink::query()->forAccount('discourse', $forum)->where('user_id', $identity->user_id)->first();
        if ($link === null || $link->profile_synced_at !== null) {
            return false;
        }

        $latest = $this->latestAccountRequest($identity);

        return $latest === null || ($latest->finished_at !== null
            && ($latest->status !== 'failed' || $latest->finished_at->lt(now()->subDay())));
    }

    public function queueApiAccount(IdentityLinkResult $result, bool $automatic = false): ?ForumAccountRequest
    {
        $forum = $this->forum(requireConnect: false);

        return DB::transaction(function () use ($result, $forum, $automatic): ?ForumAccountRequest {
            $identity = ExternalIdentity::query()->where('user_id', $result->user->id)->lockForUpdate()->find($result->identity->id);
            abort_if($identity === null, 409, 'Danh tính Zalo đã thay đổi. Hãy xác minh hồ sơ lại.');
            $pending = ForumAccountRequest::forResident($identity, $forum)->whereNull('finished_at')->first();
            if ($pending !== null) {
                return $pending;
            }
            if ($automatic && ! $this->canAutoRefreshProfile($identity)) {
                return null;
            }

            $identity->forceFill(['forum_profile_synced_at' => now()])->save();
            $entry = ForumAccountRequest::create([
                'external_identity_id' => $identity->id,
                'user_id' => $identity->user_id,
                'forum_key' => hash('sha256', $forum),
            ]);
            Queue::connection('database')->push(new ProvisionForumAccount($entry->id), queue: ForumAccountRequest::QUEUE);

            return $entry;
        }, 3);
    }

    public function provisionApiAccount(ForumAccountRequest $entry): string
    {
        $forum = $this->queuedForum($entry);
        $identity = $this->queuedIdentity($entry);
        $user = $identity->user;
        $existing = $this->accountFor($identity, $user, $forum);
        $account = $existing ?? $this->provisioning->ensureMiniAppUser($user, $this->directory);
        $discourseId = DiscoursePublicReader::id($account['id'] ?? null);
        abort_if($discourseId === null, 502, 'Discourse chưa xác nhận mã tài khoản.');
        $entry->update(['discourse_user_id' => $discourseId]);
        if ($existing === null) {
            $this->directory->assignVisitor($discourseId, $account['username']);
        }

        DB::transaction(function () use ($entry, $user, $discourseId, $account): void {
            $forum = $this->queuedForum($entry);
            $identity = $this->queuedIdentity($entry, lock: true);
            $currentUser = User::query()->lockForUpdate()->findOrFail($identity->user_id);
            abort_unless($currentUser->bridge_subject === $user->bridge_subject && $currentUser->email === $user->email
                && $currentUser->email_verified_at?->timestamp === $user->email_verified_at?->timestamp,
                409, 'Hồ sơ cư dân đã thay đổi. Hãy thử cấp tài khoản lại.');

            $contact = $this->linkContact($forum, $discourseId, $identity);
            abort_unless($contact->zalo_identity_id === $identity->id, 409,
                'Tài khoản diễn đàn đã liên kết với danh tính Zalo khác.');
            ServiceAccountLink::remember($currentUser, 'discourse', $forum, $discourseId, $account['username']);

            DiscourseUserContact::query()->where('forum_key', $contact->forum_key)->where('zalo_identity_id', $identity->id)
                ->whereKeyNot($contact->id)->update(['zalo_identity_id' => null]);
        }, 3);

        if (! array_key_exists('moderator', $account)) {
            $account = $this->directory->findUser($discourseId);
            abort_if($account === null, 409, 'Không tìm thấy tài khoản đã liên kết trên Discourse.');
        }
        $username = $this->provisioning->syncMiniAppProfile($forum, $account, $user, $identity->avatar_url);
        if ($username !== $account['username']) {
            $confirmed = $this->directory->findUser($discourseId);
            abort_unless(($confirmed['username'] ?? null) === $username, 502, 'Discourse chưa xác nhận tên đăng nhập mới.');
        }
        ServiceAccountLink::query()->forAccount('discourse', $forum)->where('user_id', $user->id)
            ->where('remote_id', $discourseId)->update([
                'remote_username' => $username,
                ...($identity->avatar_url === null ? [] : ['profile_synced_at' => now()]),
            ]);

        return $discourseId;
    }

    public function recoverBrowserContact(IdentityLinkResult $result): bool
    {
        $forum = $this->forum();
        $account = $this->directory->findByExternalId($result->user->bridge_subject);
        $discourseId = (string) ($account['id'] ?? '');
        if (! preg_match('/\A[1-9][0-9]{0,18}\z/', $discourseId)) {
            return false;
        }

        return DB::transaction(function () use ($result, $forum, $discourseId, $account): bool {
            $identity = ExternalIdentity::query()->where('user_id', $result->user->id)
                ->whereNotNull('forum_profile_synced_at')->lockForUpdate()->find($result->identity->id);
            if ($identity === null) {
                return false;
            }

            $linked = $this->linkContact($forum, $discourseId, $identity)->zalo_identity_id === $identity->id;
            if ($linked) {
                ServiceAccountLink::remember($result->user, 'discourse', $forum, $discourseId, $account['username']);
            }

            return $linked;
        }, 3);
    }

    private function linkContact(string $forum, string $discourseId, ExternalIdentity $identity): DiscourseUserContact
    {
        $contact = DiscourseUserContact::query()->firstOrCreate([
            'forum_key' => hash('sha256', $forum),
            'discourse_user_id' => $discourseId,
        ], ['zalo_identity_id' => $identity->id]);
        if ($contact->zalo_identity_id === null) {
            DiscourseUserContact::query()->whereKey($contact->id)->whereNull('zalo_identity_id')
                ->update(['zalo_identity_id' => $identity->id]);
            $contact->refresh();
        }

        return $contact;
    }

    private function queuedIdentity(ForumAccountRequest $entry, bool $lock = false): ExternalIdentity
    {
        $identity = ExternalIdentity::query()->where('provider', 'zalo')->where('user_id', $entry->user_id)
            ->where('app_scope', config('bridge.zalo.miniapp_app_scope'))->whereNotNull('forum_profile_synced_at')
            ->when($lock, fn ($query) => $query->lockForUpdate())->find($entry->external_identity_id);
        abort_unless($identity?->user_id !== null, 409, 'Danh tính Zalo đã thay đổi. Hãy xác minh hồ sơ lại.');

        return $identity;
    }

    private function queuedForum(ForumAccountRequest $entry): string
    {
        abort_if(config('bridge.mock_mode') || ! config('bridge.discourse.provision_via_api'), 409,
            'Chế độ cấp tài khoản diễn đàn đã thay đổi.');
        $forum = $this->forum(requireConnect: false);
        abort_unless(hash_equals($entry->forum_key, hash('sha256', $forum)), 409, 'Diễn đàn đã thay đổi. Hãy gửi yêu cầu mới.');

        return $forum;
    }

    private function forum(bool $requireConnect = true): string
    {
        $forum = $this->directory->baseUrl();
        abort_if($forum === null, 503, 'Chưa có URL, API Key hoặc API Username hợp lệ trong mục Kết nối Discourse.');
        abort_unless($forum === DiscourseMiniAppSettings::current()['base_url'], 503,
            'URL trong Kết nối Discourse và Discourse Mini App phải trùng nhau.');
        if (! $requireConnect) {
            return $forum;
        }
        $callback = DiscourseMiniAppSettings::connectCallback(DiscourseMiniAppSettings::current());
        abort_if($callback === null, 503, 'Chưa có URL HTTPS hoặc khóa bí mật hợp lệ trong mục Discourse Mini App.');
        abort_unless($callback === $forum.'/session/sso_login', 503,
            'URL trong Kết nối Discourse và Discourse Mini App phải trùng nhau.');

        return $forum;
    }
}
