<?php

namespace App\Services;

use RuntimeException;

/** Only sanitized connection/API diagnostics are exposed to callers. */
final class GlpiApiException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $createRejected = false, public readonly ?int $httpStatus = null, public readonly ?string $apiCode = null)
    {
        parent::__construct($message);
    }
}
