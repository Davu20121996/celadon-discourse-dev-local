<?php

namespace App\Support;

use Illuminate\Support\Str;

final class Pkce
{
    /**
     * RFC 7636 code verifier: 64 URL-safe characters.
     */
    public static function verifier(): string
    {
        return self::base64Url(random_bytes(48));
    }

    /**
     * S256 code challenge. Zalo OAuth v4 uses the PKCE S256 flow.
     */
    public static function challenge(string $verifier): string
    {
        return self::base64Url(hash('sha256', $verifier, true));
    }

    /**
     * Opaque, cryptographically random state / handoff code.
     */
    public static function token(int $bytes = 32): string
    {
        return self::base64Url(random_bytes($bytes));
    }

    public static function hash(string $value): string
    {
        return hash('sha256', $value);
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * Best-effort check that a value is a well-formed opaque token.
     */
    public static function looksValid(string $value): bool
    {
        return Str::length($value) >= 16
            && Str::length($value) <= 256
            && preg_match('/^[A-Za-z0-9\-_]+$/', $value) === 1;
    }
}
