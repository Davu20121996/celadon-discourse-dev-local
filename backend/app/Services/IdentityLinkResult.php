<?php

namespace App\Services;

use App\Models\ExternalIdentity;
use App\Models\User;

final readonly class IdentityLinkResult
{
    public function __construct(
        public User $user,
        public ExternalIdentity $identity,
        public bool $created,
    ) {}
}
