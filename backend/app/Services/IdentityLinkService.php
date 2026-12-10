<?php

namespace App\Services;

use App\Auth\Zalo\ZaloProfile;
use App\Models\DiscourseAdminRole;
use App\Models\ExternalIdentity;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class IdentityLinkResult
{
    public function __construct(
        public User $user,
        public ExternalIdentity $identity,
        public bool $created,
    ) {}
}

/**
 * Web and Mini App can share a verified subject within one Zalo application.
 */
class IdentityLinkService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function link(ZaloProfile $profile, string $appScope, bool $phoneVerified = false, bool $shareMiniAppPhone = false): IdentityLinkResult
    {
        $scopes = $this->identityScopes($appScope);

        try {
            return $this->persist($profile, $appScope, $phoneVerified, $shareMiniAppPhone, $scopes);
        } catch (UniqueConstraintViolationException) {
            // A simultaneous login may have linked this subject first.
            return $this->persist($profile, $appScope, $phoneVerified, $shareMiniAppPhone, $scopes);
        }
    }

    private function persist(ZaloProfile $profile, string $appScope, bool $phoneVerified, bool $shareMiniAppPhone, array $scopes): IdentityLinkResult
    {
        return DB::transaction(function () use ($profile, $appScope, $phoneVerified, $shareMiniAppPhone, $scopes) {
            $identities = ExternalIdentity::query()
                ->where('provider', 'zalo')
                ->whereIn('app_scope', $scopes)
                ->where('external_subject', $profile->externalSubject)
                ->orderBy('app_scope')
                ->lockForUpdate()
                ->get()->keyBy('app_scope');

            $created = $identities->isEmpty();
            $user = $created ? $this->createUser($profile) : $this->existingUser($identities, $appScope);

            // Both channels insert the same ordered keys, even on simultaneous first logins.
            foreach ($scopes as $scope) {
                if (! $identities->has($scope)) {
                    $identities->put($scope, ExternalIdentity::create([
                        'user_id' => $user->id,
                        'provider' => 'zalo',
                        'app_scope' => $scope,
                        'external_subject' => $profile->externalSubject,
                    ]));
                }
            }

            $identity = $identities->get($appScope);
            $this->syncPhone($identity, $profile->phone, $phoneVerified, $shareMiniAppPhone);
            if (! $created && $profile->displayName !== '' && $profile->displayName !== $user->name) {
                $user->forceFill(['name' => Str::limit($profile->displayName, 250, '')])->save();
            }

            $this->audit->log($created ? 'identity.linked' : 'identity.reused', $user, [
                'app_scope' => $appScope,
                'subject_suffix' => substr($profile->externalSubject, -6),
            ]);

            return new IdentityLinkResult($user, $identity, $created);
        }, 3);
    }

    /** @return list<string> */
    private function identityScopes(string $appScope): array
    {
        $scopes = array_values(array_unique([
            (string) config('bridge.zalo.web_app_scope'),
            (string) config('bridge.zalo.miniapp_app_scope'),
        ]));
        $webAppId = (string) config('services.zalo.app_id');
        $webSecret = (string) config('services.zalo.app_secret');
        // The Mini App SDK token is verified with the web app secret when a separate
        // Mini App secret is not configured, so the same fallback applies to its app id.
        $miniAppId = (string) (config('services.zalo.miniapp_app_id') ?: $webAppId);
        $miniAppSecret = (string) (config('services.zalo.miniapp_app_secret') ?: $webSecret);

        if (config('bridge.mock_mode') || ! in_array($appScope, $scopes, true) || in_array('', $scopes, true)
            || $webAppId === '' || $webAppId !== $miniAppId
            || $webSecret === '' || ! hash_equals($webSecret, $miniAppSecret)) {
            return [$appScope];
        }

        sort($scopes, SORT_STRING);

        return $scopes;
    }

    private function createUser(ZaloProfile $profile): User
    {
        $subject = (string) Str::uuid();
        $user = new User([
            'name' => Str::limit($profile->displayName ?: 'Người dùng Zalo', 250, ''),
            'email' => $subject.'@zalo.invalid',
            'password' => Str::random(64),
        ]);
        $user->forceFill(['bridge_subject' => $subject])->save();

        return $user;
    }

    /** @param Collection<string, ExternalIdentity> $identities */
    private function existingUser(Collection $identities, string $appScope): User
    {
        $current = $identities->get($appScope) ?? $identities->first();
        $owners = $identities->pluck('user_id')->unique()->all();
        if (count($owners) === 1) {
            return $current->user;
        }

        $users = User::query()->whereKey($owners)->orderBy('id')->lockForUpdate()->get();
        $identityIds = $identities->pluck('id');
        $protected = $users->filter(fn (User $user) => $user->forum_access_granted_at !== null || $user->email_verified_at !== null
            || $user->serviceAccountLinks()->exists()
            || $user->externalIdentities()->whereNotIn('id', $identityIds)->exists()
            || DB::table('miniapp_enrollments')->where('user_id', $user->id)->exists()
            || DiscourseAdminRole::query()->where('user_id', $user->id)->exists());

        if ($protected->count() > 1) {
            $this->audit->log('identity.link_conflict', $current->user, [], $appScope);

            return $current->user;
        }

        $canonical = $protected->first() ?? $users->first();
        foreach ($identities as $identity) {
            if ($identity->user_id !== $canonical->id) {
                $identity->forceFill(['user_id' => $canonical->id])->save();
                $identity->setRelation('user', $canonical);
            }
        }
        $this->audit->log('identity.reconciled', $canonical, [], $appScope);

        return $canonical;
    }

    /**
     * Store an optional phone encrypted, with a keyed lookup hash. Never log it.
     */
    private function syncPhone(ExternalIdentity $identity, ?string $phone, bool $verified, bool $shareMiniAppPhone): void
    {
        if ($phone === null || $phone === '') {
            return;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if ($digits === '') {
            return;
        }

        $samePhone = $identity->phone_encrypted === $digits;
        if ($identity->phone_verified_at !== null && ! $samePhone && ! $verified) {
            return;
        }

        $verifiedAt = $verified ? now() : $identity->phone_verified_at;
        $identity->forceFill([
            'phone_encrypted' => $digits,
            'phone_lookup_hash' => hash_hmac('sha256', $digits, (string) config('app.key')),
            'phone_verified_at' => $verifiedAt,
            'miniapp_phone_shared_at' => $verified && $shareMiniAppPhone
                ? $verifiedAt : ($samePhone ? $identity->miniapp_phone_shared_at : null),
        ])->save();
    }
}
