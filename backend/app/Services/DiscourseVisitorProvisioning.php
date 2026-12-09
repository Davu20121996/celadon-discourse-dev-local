<?php

namespace App\Services;

use App\Models\DiscourseUserContact;
use App\Models\ExternalIdentity;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class DiscourseVisitorProvisioning
{
    public function __construct(private readonly DiscourseUserDirectory $directory) {}

    public function ensureVisitor(IdentityLinkResult $result, bool $refreshAvatar = false): void
    {
        $settings = DiscourseMiniAppSettings::current();
        $forum = $this->directory->baseUrl();
        abort_if($forum === null, 503, 'Chưa có URL, API Key hoặc API Username hợp lệ trong mục Kết nối Discourse.');
        $callback = DiscourseMiniAppSettings::connectCallback($settings);
        abort_if($callback === null, 503, 'Chưa có URL HTTPS hoặc khóa bí mật hợp lệ trong mục Discourse Mini App.');
        abort_unless($callback === $forum.'/session/sso_login', 503,
            'URL trong Kết nối Discourse và Discourse Mini App phải trùng nhau.');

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
}
