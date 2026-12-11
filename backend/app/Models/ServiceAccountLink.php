<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class ServiceAccountLink extends Model
{
    protected $fillable = ['user_id', 'service', 'instance_key', 'remote_id', 'remote_username', 'verified_at'];

    protected function casts(): array
    {
        return ['verified_at' => 'datetime', 'profile_synced_at' => 'datetime', 'profile_notice_sent_at' => 'datetime'];
    }

    public static function instanceKey(string $baseUrl): string
    {
        return hash('sha256', rtrim($baseUrl, '/'));
    }

    public function scopeForAccount(Builder $query, string $service, string $baseUrl): Builder
    {
        return $query->where('service', $service)->where('instance_key', self::instanceKey($baseUrl));
    }

    public static function remember(User $user, string $service, string $baseUrl, string $remoteId, ?string $username): void
    {
        $scope = ['service' => $service, 'instance_key' => self::instanceKey($baseUrl)];
        abort_if(self::query()->where($scope + ['remote_id' => $remoteId])->where('user_id', '!=', $user->id)->exists(),
            409, 'Tài khoản từ hệ thống kết nối đã thuộc hồ sơ cư dân khác. Vui lòng báo Ban Quản trị.');

        $values = [
            'remote_id' => $remoteId,
            ...($username === null ? [] : ['remote_username' => $username]),
            'verified_at' => now(),
        ];
        $link = self::query()->firstOrCreate($scope + ['user_id' => $user->id], $values);
        if ($link->remote_id !== $remoteId) {
            $link->profile_synced_at = null;
            $link->profile_notice_sent_at = null;
        }
        $link->fill($values)->save();
    }
}
