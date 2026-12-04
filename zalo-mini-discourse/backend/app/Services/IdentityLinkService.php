<?php

namespace App\Services;

use App\Auth\Zalo\ZaloProfile;
use App\Models\ExternalIdentity;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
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
 * Links a verified Zalo identity to an internal UUID user.
 *
 * Subject is scoped by (provider, app_scope), so web login and Mini App
 * identities never collide. There is no auto-merge by phone number.
 */
class IdentityLinkService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function link(ZaloProfile $profile, string $appScope, bool $phoneVerified = false): IdentityLinkResult
    {
        try {
            return $this->persist($profile, $appScope, $phoneVerified);
        } catch (UniqueConstraintViolationException) {
            // Another request may have linked this subject while this one was creating it.
            return $this->persist($profile, $appScope, $phoneVerified);
        }
    }

    private function persist(ZaloProfile $profile, string $appScope, bool $phoneVerified): IdentityLinkResult
    {
        return DB::transaction(function () use ($profile, $appScope, $phoneVerified) {
            $identity = ExternalIdentity::query()
                ->where('provider', 'zalo')
                ->where('app_scope', $appScope)
                ->where('external_subject', $profile->externalSubject)
                ->lockForUpdate()
                ->first();

            if ($identity !== null) {
                $this->syncPhone($identity, $profile->phone, $phoneVerified);

                if ($profile->displayName !== '' && $profile->displayName !== $identity->user->name) {
                    $identity->user->forceFill(['name' => Str::limit($profile->displayName, 250, '')])->save();
                }

                $this->audit->log('identity.reused', $identity->user, [
                    'app_scope' => $appScope,
                    'subject_suffix' => substr($profile->externalSubject, -6),
                ]);

                return new IdentityLinkResult($identity->user, $identity, false);
            }

            $subject = (string) Str::uuid();
            $user = new User([
                'name' => Str::limit($profile->displayName ?: 'Người dùng Zalo', 250, ''),
                'email' => $subject.'@zalo.invalid',
                'password' => Str::random(64),
            ]);
            $user->forceFill(['bridge_subject' => $subject])->save();

            $identity = ExternalIdentity::create([
                'user_id' => $user->id,
                'provider' => 'zalo',
                'app_scope' => $appScope,
                'external_subject' => $profile->externalSubject,
            ]);

            $this->syncPhone($identity, $profile->phone, $phoneVerified);

            $this->audit->log('identity.linked', $user, [
                'app_scope' => $appScope,
                'subject_suffix' => substr($profile->externalSubject, -6),
            ]);

            return new IdentityLinkResult($user, $identity, true);
        }, 3);
    }

    /**
     * Store an optional phone encrypted, with a keyed lookup hash. Never log it.
     */
    private function syncPhone(ExternalIdentity $identity, ?string $phone, bool $verified): void
    {
        if ($phone === null || $phone === '') {
            return;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if ($digits === '') {
            return;
        }

        if ($identity->phone_verified_at !== null && $identity->phone_encrypted !== $digits && ! $verified) {
            return;
        }

        $identity->forceFill([
            'phone_encrypted' => $digits,
            'phone_lookup_hash' => hash_hmac('sha256', $digits, (string) config('app.key')),
            'phone_verified_at' => $verified ? now() : $identity->phone_verified_at,
        ])->save();
    }
}
