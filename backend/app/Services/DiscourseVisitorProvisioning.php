<?php

namespace App\Services;

use App\Models\DiscourseUserContact;
use App\Models\ExternalIdentity;
use App\Models\User;
use App\Support\DiscourseConnectPayload;
use Illuminate\Support\Facades\DB;

final class DiscourseVisitorProvisioning
{
    public function __construct(private readonly DiscourseUserDirectory $directory) {}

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
            DiscourseUserContact::query()->updateOrCreate([
                'forum_key' => hash('sha256', $forum),
                'discourse_user_id' => $discourseId,
            ], ['zalo_identity_id' => $identity->id]);
        }, 3);
    }

    public function recoverBrowserContact(IdentityLinkResult $result): bool
    {
        $forum = $this->forum();
        $account = $this->directory->findByExternalId($result->user->bridge_subject);
        $discourseId = (string) ($account['id'] ?? '');
        if (! preg_match('/\A[1-9][0-9]{0,18}\z/', $discourseId)) {
            return false;
        }

        return DB::transaction(function () use ($result, $forum, $discourseId): bool {
            $identity = ExternalIdentity::query()->where('user_id', $result->user->id)
                ->whereNotNull('forum_profile_synced_at')->lockForUpdate()->find($result->identity->id);
            if ($identity === null) {
                return false;
            }

            $contact = DiscourseUserContact::query()->firstOrCreate([
                'forum_key' => hash('sha256', $forum),
                'discourse_user_id' => $discourseId,
            ], ['zalo_identity_id' => $identity->id]);
            if ($contact->zalo_identity_id === null) {
                DiscourseUserContact::query()->whereKey($contact->id)->whereNull('zalo_identity_id')
                    ->update(['zalo_identity_id' => $identity->id]);
                $contact->refresh();
            }

            return $contact->zalo_identity_id === $identity->id;
        }, 3);
    }

    private function forum(): string
    {
        $forum = $this->directory->baseUrl();
        abort_if($forum === null, 503, 'Chưa có URL, API Key hoặc API Username hợp lệ trong mục Kết nối Discourse.');
        $callback = DiscourseMiniAppSettings::connectCallback(DiscourseMiniAppSettings::current());
        abort_if($callback === null, 503, 'Chưa có URL HTTPS hoặc khóa bí mật hợp lệ trong mục Discourse Mini App.');
        abort_unless($callback === $forum.'/session/sso_login', 503,
            'URL trong Kết nối Discourse và Discourse Mini App phải trùng nhau.');

        return $forum;
    }
}
