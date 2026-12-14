<?php

namespace App\Jobs;

use App\Exceptions\ForumDeliveryException;
use App\Models\ForumInteraction;
use App\Services\DiscourseInteractionDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class DeliverForumInteraction implements ShouldQueue
{
    use Queueable;

    public int $tries = 8;

    public int $timeout = 65;

    public function __construct(public readonly string $interactionId)
    {
        $this->onConnection('database')->onQueue(ForumInteraction::QUEUE);
    }

    public function middleware(): array
    {
        // Lock 10s thay vì 15s — giảm thời gian chờ khi job retry
        return [(new WithoutOverlapping($this->interactionId))->releaseAfter(10)->expireAfter(80)];
    }

    public function backoff(): array
    {
        // Retry nhanh hơn ở lần đầu: 5s, 15s, 60s, 300s, 900s, 1800s, 3600s
        return [5, 15, 60, 300, 900, 1800, 3600];
    }

    public function handle(DiscourseInteractionDelivery $delivery): void
    {
        $entry = ForumInteraction::find($this->interactionId);
        if ($entry === null || $entry->finished_at !== null) {
            return;
        }
        $entry->update(['attempts' => $entry->attempts + 1, 'status' => 'processing']);

        try {
            [$status, $postId] = $delivery->deliver($entry);
            $entry->update([
                'status' => $status, 'discourse_post_id' => $postId, 'body' => null,
                'available_at' => null, 'finished_at' => now(),
            ]);
        } catch (ForumDeliveryException $error) {
            $this->recordFailure($entry, $error->getMessage(), $error->retryable, $error->retryAfter);
        } catch (HttpExceptionInterface $error) {
            $status = $error->getStatusCode();
            $this->recordFailure($entry, $status === 404 ? 'topic_unavailable' : 'dependency_http_'.$status, $status >= 500 || $status === 429);
        }
    }

    private function recordFailure(ForumInteraction $entry, string $reason, bool $retryable, ?int $retryAfter = null): void
    {
        $retry = $retryable && $this->attempts() < $this->tries;
        $index = max(0, $this->attempts() - 1);
        $limited = str_ends_with($reason, 'http_429');
        $backoffSeconds = $limited
            ? ($retryAfter ?? [2, 4, 8, 16, 30, 60, 120][$index] ?? 120)
            : ($this->backoff()[$index] ?? 3600);
        // Nếu Discourse rate-limit (429), ghi lại thời điểm có thể gửi lại để mini app hiển thị countdown.
        $availableAt = ($retry && $limited) ? now()->addSeconds($backoffSeconds) : null;
        $entry->update([
            'status' => $retry ? 'queued' : 'failed',
            'last_error' => $reason,
            'available_at' => $availableAt,
            'finished_at' => $retry ? null : now(),
        ]);
        if ($retry) {
            $this->release($backoffSeconds);
        }
    }

    public function failed(?Throwable $exception): void
    {
        ForumInteraction::query()->whereKey($this->interactionId)->whereNull('finished_at')->update([
            'status' => 'failed', 'last_error' => 'queue_interrupted', 'finished_at' => now(),
        ]);
    }
}
