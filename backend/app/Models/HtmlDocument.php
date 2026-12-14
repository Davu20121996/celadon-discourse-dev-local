<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class HtmlDocument extends Model
{
    use HasUuids;

    protected $hidden = ['html'];

    protected $casts = ['published' => 'boolean', 'interactive' => 'boolean'];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    public function publicUrl(): string
    {
        return rtrim(config('app.url'), '/').route('documents.show', $this, absolute: false);
    }
}
