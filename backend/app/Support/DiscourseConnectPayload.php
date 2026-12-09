<?php

namespace App\Support;

use App\Models\User;

final class DiscourseConnectPayload
{
    public static function verifiedEmail(User $user): ?string
    {
        return $user->email_verified_at !== null && filter_var($user->email, FILTER_VALIDATE_EMAIL)
            ? $user->email : null;
    }

    public static function username(string $subject): string
    {
        return 'zalo_'.substr(hash('sha256', $subject), 0, 14);
    }

    public static function profile(User $user): array
    {
        return [
            'external_id' => $user->bridge_subject,
            'email' => self::verifiedEmail($user) ?? $user->bridge_subject.'@zalo.invalid',
            'name' => $user->name,
            'require_activation' => 'false',
        ];
    }

    public static function sign(array $fields, string $secret): array
    {
        $payload = base64_encode(http_build_query($fields, '', '&', PHP_QUERY_RFC3986));

        return ['sso' => $payload, 'sig' => hash_hmac('sha256', $payload, $secret)];
    }
}
