<?php

namespace App\Jobs;

use App\Models\ExternalIdentity;
use App\Models\ForumAccountRequest;
use App\Services\AuthentikUserProvisioning;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

final class ReconcileMiniAppAuthentikAccount implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 45;

    public int $uniqueFor = 900;

    public function __construct(
        public readonly string $identityId,
        public readonly int $userId,
        public readonly string $instanceKey,
    ) {
        $this->onConnection('database')->onQueue(ForumAccountRequest::QUEUE);
    }

    public function uniqueId(): string
    {
        return $this->instanceKey.':'.$this->userId;
    }

    public function backoff(): array
    {
        return [15, 60, 120];
    }

    public function handle(AuthentikUserProvisioning $provisioning): void
    {
        $identity = ExternalIdentity::query()->where('provider', 'zalo')->where('user_id', $this->userId)
            ->where('app_scope', config('bridge.zalo.miniapp_app_scope'))->whereNotNull('forum_profile_synced_at')
            ->with('user')->find($this->identityId);
        if ($identity?->user === null || ! $provisioning->enabled() || $provisioning->instanceKey() !== $this->instanceKey) {
            return;
        }

        if (! $provisioning->reconcileMiniAppUser($identity->user, $this->instanceKey)) {
            throw new RuntimeException('Authentik chưa xác nhận liên kết tài khoản Mini App.');
        }
    }
}
