<?php

namespace App\MiniCrm\Services;

use App\Models\ExternalIdentity;
use App\Models\ServiceAccountLink;
use App\Models\User;
use App\Services\DiscourseUserDirectory;
use App\Services\ZaloMiniAppService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class AdminUserDirectory
{
    /** Never match by display name; local IDs remain the CRM's source of identity. */
    public function activeUsers(): Builder
    {
        $forum = app(DiscourseUserDirectory::class);
        $active = array_fill_keys($forum->activeUserIds(), true);
        $forumKey = ServiceAccountLink::instanceKey($forum->baseUrl());
        $links = ServiceAccountLink::query()->where('service', 'discourse')->where('instance_key', $forumKey)
            ->get(['user_id', 'remote_id']);
        $linkedUsers = $links->pluck('user_id')->flip();
        $linkedRemote = $links->pluck('remote_id')->flip();
        $ids = $links->filter(fn ($link) => isset($active[$link->remote_id]))->pluck('user_id')->all();

        // Legacy contacts may precede service_account_links. Do not let a stale
        // contact override an existing account link or count a remote ID twice.
        $contacts = DB::table('discourse_user_contacts as contacts')
            ->join('external_identities as identities', 'identities.id', '=', 'contacts.zalo_identity_id')
            ->where('contacts.forum_key', $forumKey)->where('identities.provider', 'zalo')
            ->get(['contacts.discourse_user_id', 'identities.user_id']);
        foreach ($contacts as $contact) {
            if (isset($active[$contact->discourse_user_id]) && ! $linkedRemote->has($contact->discourse_user_id)
                && ! $linkedUsers->has($contact->user_id)) {
                $ids[] = $contact->user_id;
            }
        }

        return User::query()->whereIntegerInRaw('users.id', array_unique($ids));
    }

    /** Return only previously stored, validated Zalo avatar URLs; no new Zalo calls. */
    public function avatars(array $userIds): array
    {
        $avatars = [];
        $identities = ExternalIdentity::query()->where('provider', 'zalo')->whereIn('user_id', $userIds)
            ->whereNotNull('avatar_url')->orderByDesc('updated_at')->orderBy('id')->get(['id', 'user_id', 'avatar_url']);
        foreach ($identities as $identity) {
            if (isset($avatars[$identity->user_id])) {
                continue;
            }
            try {
                $avatar = ZaloMiniAppService::avatarUrl($identity->avatar_url);
                if ($avatar !== null) {
                    $avatars[$identity->user_id] = $avatar;
                }
            } catch (DecryptException) {
                // Old encrypted avatar data must not prevent loading the directory.
            }
        }

        return $avatars;
    }
}
