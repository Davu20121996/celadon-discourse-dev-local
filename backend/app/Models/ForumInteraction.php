<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class ForumInteraction extends Model
{
    use HasUuids;

    public const QUEUE = 'forum-interactions';

    protected $guarded = [];

    protected $hidden = ['body'];

    protected $attributes = ['status' => 'queued', 'attempts' => 0];

    protected function casts(): array
    {
        return ['body' => 'encrypted', 'finished_at' => 'datetime'];
    }

    public function publicStatus(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'status' => $this->status,
            'post_id' => $this->discourse_post_id,
            'reply_to_post_id' => $this->reply_to_post_id,
            'error' => $this->status === 'failed' ? $this->last_error : null,
            'draft' => $this->status === 'failed' && $this->kind === 'comment' ? $this->body : null,
        ];
    }
}
