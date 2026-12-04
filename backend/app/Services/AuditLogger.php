<?php

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\User;
use App\Support\Redactor;
use Illuminate\Support\Facades\Log;

/**
 * Minimal, redacted audit trail. No tokens, codes, raw phones or full IPs.
 */
class AuditLogger
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function log(string $event, ?User $user = null, array $context = [], ?string $appScope = null): void
    {
        $context = Redactor::scrub($context);

        AuditEvent::create([
            'event' => $event,
            'user_id' => $user?->id,
            'provider' => 'zalo',
            'app_scope' => $appScope,
            'ip_hash' => Redactor::hashIp(request()->ip()),
            'context' => $context,
        ]);

        Log::info('bridge.'.$event, [
            'user_id' => $user?->id,
            'context' => $context,
        ]);
    }
}
