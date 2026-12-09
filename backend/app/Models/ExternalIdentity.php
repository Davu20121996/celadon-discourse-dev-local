<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExternalIdentity extends Model
{
    use HasUuids;

    protected $hidden = ['avatar_url', 'phone_encrypted', 'phone_lookup_hash'];

    protected $fillable = [
    'user_id',
    'provider',
    'app_scope',
    'external_subject',
    'phone_encrypted',
    'phone_lookup_hash',
    'phone_verified_at',
];

    protected function casts(): array
    {
        return [
            'avatar_url' => 'encrypted',
            'forum_profile_synced_at' => 'datetime',
            'phone_encrypted' => 'encrypted',
            'phone_verified_at' => 'datetime',
            'miniapp_phone_shared_at' => 'datetime',
        ];
    }

    public function maskedPhone(): ?string
    {
        $phone = $this->phone_encrypted;

        return $phone === null ? null : '••••••'.substr($phone, -3);
    }

    public function hasSharedMiniAppPhone(): bool
    {
        return $this->miniapp_phone_shared_at !== null && $this->phone_verified_at !== null;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
