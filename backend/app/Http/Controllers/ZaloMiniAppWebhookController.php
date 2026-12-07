<?php

namespace App\Http\Controllers;

use App\Models\ExternalIdentity;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class ZaloMiniAppWebhookController extends Controller
{
    public function status(): JsonResponse
    {
        return response()->json(['status' => 'ok']);
    }

    public function receive(Request $request): JsonResponse
    {
        $appId = (string) config('services.zalo.miniapp_app_id');
        $key = (string) config('services.zalo.miniapp_webhook_key');
        abort_if(config('bridge.mock_mode') || ! ctype_digit($appId) || $key === '', 503);

        $signature = (string) $request->header('X-ZEvent-Signature', '');
        abort_unless(preg_match('/\A[0-9a-f]{64}\z/i', $signature) === 1, 401);

        // Verify the original JSON values before Laravel trims request inputs.
        $body = json_decode($request->getContent(), false, 32, JSON_BIGINT_AS_STRING);
        abort_unless($body instanceof \stdClass, 400);
        $payload = get_object_vars($body);
        ksort($payload, SORT_STRING);

        $signed = '';
        foreach ($payload as $value) {
            $signed .= is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        abort_unless(hash_equals(hash('sha256', $signed.$key), strtolower($signature)), 401);

        $receivedAppId = $payload['appId'] ?? null;
        if ((is_string($receivedAppId) || is_int($receivedAppId)) && (string) $receivedAppId === $appId
            && ($payload['event'] ?? null) === 'user.revoke.consent') {
            // This event signs concatenated values. Require its exact fields and
            // a fixed-width timestamp so digits cannot shift into the user ID.
            $event = Validator::make(['payload' => $payload], [
                'payload' => ['array:appId,event,timestamp,userId'],
                'payload.userId' => ['required', 'regex:/\A[0-9]{1,32}\z/'],
                'payload.timestamp' => ['required', 'regex:/\A[0-9]{13}\z/'],
            ])->validate()['payload'];
            $occurredAt = Carbon::createFromTimestampMs($event['timestamp'], config('app.timezone'));
            abort_if($occurredAt->isAfter(now()->addMinutes(5)), 422);

            $this->revoke((string) $event['userId'], $occurredAt);
        }

        return $this->status();
    }

    private function revoke(string $subject, Carbon $occurredAt): void
    {
        DB::transaction(function () use ($subject, $occurredAt): void {
            $identity = ExternalIdentity::query()
                ->where('provider', 'zalo')
                ->where('app_scope', config('bridge.zalo.miniapp_app_scope'))
                ->where('external_subject', $subject)
                ->where('created_at', '<=', $occurredAt)
                ->lockForUpdate()
                ->first();

            if ($identity === null) {
                return;
            }

            $user = User::lockForUpdate()->findOrFail($identity->user_id);
            $identity->delete();
            DB::table('miniapp_enrollments')->where('user_id', $user->id)->delete();

            if (! $user->externalIdentities()->exists()) {
                DB::table('audit_events')->where('user_id', $user->id)->delete();
                if (config('session.driver') === 'database') {
                    DB::connection(config('session.connection'))->table(config('session.table'))->where('user_id', $user->id)->delete();
                }
                $user->delete();
            }
        }, 3);
    }
}
