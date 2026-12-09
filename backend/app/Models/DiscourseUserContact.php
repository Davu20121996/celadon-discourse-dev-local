<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class DiscourseUserContact extends Model
{
    protected $fillable = ['forum_key', 'discourse_user_id', 'phone', 'zalo_identity_id'];

    protected $hidden = ['phone'];

    protected function casts(): array
    {
        return ['phone' => 'encrypted'];
    }

    public function zaloIdentity(): BelongsTo
    {
        return $this->belongsTo(ExternalIdentity::class, 'zalo_identity_id');
    }
}
