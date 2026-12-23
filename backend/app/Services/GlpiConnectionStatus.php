<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/** Last verified result for the exact server-side GLPI configuration. */
final class GlpiConnectionStatus
{
    private const TTL_MINUTES = 15;

    public static function current(array $settings): array
    {
        $hasUserToken = filled($settings['credentials']['user_token'] ?? null);
        $missing = [];
        if (blank($settings['base_url'])) $missing[] = 'GLPI_BASE_URL';
        if (! $hasUserToken) $missing[] = 'GLPI_USER_TOKEN';

        if ($missing !== []) {
            return [
                'state' => 'missing', 'label' => 'Chưa cấu hình', 'checked_at' => null,
                'message' => 'Backend chưa nhận: '.implode(', ', $missing).'. Điền biến trong Dockhand → mini-app-a6a → Environment và triển khai lại stack.',
            ];
        }

        $last = Cache::get(self::key($settings));
        if (! is_array($last)) {
            return ['state' => 'unchecked', 'label' => 'Chưa kiểm tra', 'checked_at' => null,
                'message' => 'Đã nhận cấu hình ENV. Bấm Kiểm tra kết nối để xác thực API GLPI.'];
        }

        return [
            'state' => $last['success'] ? 'connected' : 'failed',
            'label' => $last['success'] ? 'Kết nối thành công' : 'Kết nối lỗi',
            'checked_at' => $last['checked_at'],
            'message' => $last['message'],
        ];
    }

    public static function record(array $settings, ?string $error): void
    {
        if (blank($settings['base_url']) || blank($settings['credentials']['user_token'] ?? null)) return;

        Cache::put(self::key($settings), [
            'success' => $error === null,
            'message' => $error ?? 'Xác thực API thành công: đã mở và đóng phiên GLPI.',
            'checked_at' => now()->timezone('Asia/Ho_Chi_Minh')->format('H:i:s d/m/Y'),
        ], now()->addMinutes(self::TTL_MINUTES));
    }

    private static function key(array $settings): string
    {
        // Never store credentials, only a keyed fingerprint. Changing either
        // token or the URL invalidates a previous success/failure automatically.
        return 'glpi:connection-status:'.hash_hmac('sha256', serialize($settings), (string) config('app.key'));
    }
}
