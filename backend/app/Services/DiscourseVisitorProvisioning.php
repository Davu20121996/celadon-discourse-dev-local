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
        abort_unless($forum !== null && DiscourseMiniAppSettings::connectCallback($settings) === $forum.'/session/sso_login',
            503, 'URL gốc API Discourse và diễn đàn DiscourseConnect phải trùng nhau.');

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
