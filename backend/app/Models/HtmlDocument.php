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

    public function isExternal(): bool
    {
        return filled($this->external_url);
    }

    public function publicUrl(): string
    {
        if ($this->external_url && ! filled($this->html)) {
            return $this->external_url;
        }

        return rtrim(config('app.url'), '/').route('documents.show', $this, absolute: false);
    }

    public function discourseEmbed(): string
    {
        if ($this->external_url && ! filled($this->html)) {
            $label = str_replace(['[', ']', "\n", "\r"], '', $this->title) ?: 'Tài liệu đính kèm';

            return '['.$label.']('.e($this->external_url).")\n\n".$this->external_url;
        }

        return '<iframe src="'.e($this->publicUrl()).'" width="100%" height="1000" frameborder="0"'
            .' style="border:none; border-radius:12px;"></iframe>';
    }
}
