<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class ForumAccountRequest extends Model
{
    use HasUuids;

    public const QUEUE = 'forum-accounts';

    protected $guarded = [];

    protected $attributes = ['status' => 'queued', 'attempts' => 0];

    protected function casts(): array
    {
        return ['finished_at' => 'datetime'];
    }

    public function scopeForResident(Builder $query, ExternalIdentity $identity, string $forum): Builder
    {
        return $query->where('external_identity_id', $identity->id)->where('user_id', $identity->user_id)
            ->where('forum_key', hash('sha256', rtrim($forum, '/')));
    }

    public function publicStatus(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'message' => $this->status === 'failed' ? $this->last_error : null,
        ];
    }
}
