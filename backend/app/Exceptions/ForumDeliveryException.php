<?php

namespace App\Exceptions;

use RuntimeException;

final class ForumDeliveryException extends RuntimeException
{
    public function __construct(string $code, public readonly bool $retryable = false)
    {
        parent::__construct($code);
    }
}
