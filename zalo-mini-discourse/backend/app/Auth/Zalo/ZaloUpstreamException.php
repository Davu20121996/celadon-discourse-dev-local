<?php

namespace App\Auth\Zalo;

use RuntimeException;

/**
 * Raised for network failures, invalid codes or non-zero Zalo error codes.
 * The message is safe to surface to the demo UI; details go to the log
 * through the redacting logger only.
 */
class ZaloUpstreamException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $upstreamCode = null,
    ) {
        parent::__construct($message);
    }
}
