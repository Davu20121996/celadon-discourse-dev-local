<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

final class BackendAdmin extends Authenticatable
{
    public $incrementing = false;

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return ['password' => 'hashed'];
    }
}
