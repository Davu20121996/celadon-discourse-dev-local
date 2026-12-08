<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class DiscourseUserContact extends Model
{
    protected $fillable = ['forum_key', 'discourse_user_id', 'phone'];

    protected $hidden = ['phone'];

    protected function casts(): array
    {
        return ['phone' => 'encrypted'];
    }
}
