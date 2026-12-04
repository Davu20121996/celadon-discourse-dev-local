<?php

namespace App\Auth\Zalo;

use RuntimeException;

class ZaloAuthException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'oauth_error')
    {
        parent::__construct($message);
    }
}
