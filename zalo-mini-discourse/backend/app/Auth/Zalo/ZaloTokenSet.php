<?php

namespace App\Auth\Zalo;

final readonly class ZaloTokenSet
{
    public function __construct(
        public string $accessToken,
        public ?string $refreshToken = null,
        public ?int $expiresIn = null,
    ) {}
}
