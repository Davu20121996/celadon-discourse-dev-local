<?php

namespace App\Jobs;

use App\Exceptions\DiscourseApiAccessDenied;
use App\Models\ForumAccountRequest;
use App\Services\DiscourseVisitorProvisioning;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class ProvisionForumAccount implements ShouldQueue
{
    use Queueable;

    public int $tries = 6;

    public int $timeout = 65;

    public function __construct(public readonly string $requestId)
    {
        $this->onConnection('database')->onQueue(ForumAccountRequest::QUEUE);
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->requestId))->releaseAfter(15)->expireAfter(80)];
    }

    public function backoff(): array
    {
        return [10, 30, 120, 300, 900];
    }

    public function handle(DiscourseVisitorProvisioning $visitors): void
    {
        $entry = ForumAccountRequest::find($this->requestId);
        if ($entry === null || $entry->finished_at !== null) {
            return;
        }
        $entry->update(['attempts' => $entry->attempts + 1, 'status' => 'processing']);

        try {
            $id = $visitors->provisionApiAccount($entry);
            $entry->update(['discourse_user_id' => $id, 'status' => 'ready', 'last_error' => null, 'finished_at' => now()]);
        } catch (HttpExceptionInterface $error) {
            $status = $error->getStatusCode();
            $retry = ! ($error instanceof DiscourseApiAccessDenied)
                && ($status >= 500 || $status === 429) && $this->attempts() < $this->tries;
            $entry->update([
                'status' => $retry ? 'queued' : 'failed',
                'last_error' => Str::limit($error->getMessage(), 255, ''),
                'finished_at' => $retry ? null : now(),
            ]);
            if ($retry) {
                $this->release($this->backoff()[max(0, $this->attempts() - 1)]);
            }
        }
    }

    public function failed(?Throwable $exception): void
    {
        ForumAccountRequest::query()->whereKey($this->requestId)->whereNull('finished_at')->update([
            'status' => 'failed', 'last_error' => 'Quá trình cấp tài khoản bị gián đoạn. Bạn có thể thử lại.', 'finished_at' => now(),
        ]);
    }
}
