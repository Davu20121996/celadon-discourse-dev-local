<?php

namespace App\Services;

use RuntimeException;

/** Only sanitized connection/API diagnostics are exposed to callers. */
final class GlpiApiException extends RuntimeException {}
