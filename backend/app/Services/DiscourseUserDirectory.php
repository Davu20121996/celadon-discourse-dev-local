<?php

namespace App\Services;

use App\Models\ServiceConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

final class DiscourseUserDirectory
{
    private const PAGE_SIZE = 100;

    private readonly array $connection;

    public function __construct()
    {
        $this->connection = ServiceConnection::settings('discourse');
    }

    public function baseUrl(): ?string
    {
        $url = rtrim($this->connection['base_url'], '/');

        return ! config('bridge.mock_mode') && ServiceConnection::validBaseUrl($url)
            && filled($this->connection['credentials']['api_key'] ?? null)
            && filled($this->connection['credentials']['api_username'] ?? null) ? $url : null;
    }

    public function page(int $page, string $search): array
    {
        $response = $this->send('GET', '/admin/users.json', ['query' => array_filter([
            'page' => $page, 'filter' => $search, 'order' => 'username', 'asc' => 'true', 'show_emails' => 'false',
        ], static fn ($value) => $value !== '')]);
        $this->ensureOk($response);
        $rows = $response->json();
        abort_unless(is_array($rows) && array_is_list($rows), 502, 'Discourse trả danh sách tài khoản không hợp lệ.');

        return [
            'users' => array_values(array_filter(array_map($this->parseUser(...), $rows))),
            'has_next' => count($rows) >= self::PAGE_SIZE,
        ];
    }

    public function user(string $id): array
    {
        $response = $this->send('GET', '/admin/users/'.$id.'.json');
        $this->ensureOk($response);
        $data = $response->json();
        $user = $this->parseUser($data);
        abort_unless($user !== null && $user['id'] === $id, 502, 'Discourse trả tài khoản không khớp yêu cầu.');

        return $user + [
            'external_id' => data_get($data, 'single_sign_on_record.external_id'),
            'can_grant_admin' => $data['can_grant_admin'] ?? null,
        ];
    }

    public function requestAdmin(string $id): string
    {
        $response = $this->send('PUT', '/admin/users/'.$id.'/grant_admin.json');
        if (filled($response->json('second_factor_challenge_nonce')) || $response->json('second_factor_required') === true) {
            return 'second_factor';
        }
        $this->ensureOk($response);
        abort_if(filled($response->json('errors')) || $response->json('success') === false, 502,
            'Discourse chưa chấp nhận yêu cầu cấp quyền.');

        return $response->json('email_confirmation_required') === true ? 'email' : 'submitted';
    }

    private function parseUser(mixed $data): ?array
    {
        if (! is_array($data) || ! (is_int($data['id'] ?? null) || is_string($data['id'] ?? null))
            || ! preg_match('/\A[1-9][0-9]{0,18}\z/', (string) $data['id'])
            || ! is_string($data['username'] ?? null) || $data['username'] === ''
            || ! is_bool($data['admin'] ?? null)) {
            return null;
        }

        return [
            'id' => (string) $data['id'],
            'username' => $data['username'],
            'name' => is_string($data['name'] ?? null) ? $data['name'] : '',
            'admin' => $data['admin'],
        ];
    }

    private function send(string $method, string $path, array $options = []): Response
    {
        $baseUrl = $this->baseUrl();
        abort_if($baseUrl === null, 503, 'Lưu URL gốc, API Key và API Username trong mục Kết nối Discourse.');

        try {
            return Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(6)
                ->withHeaders([
                    'Api-Key' => $this->connection['credentials']['api_key'],
                    'Api-Username' => $this->connection['credentials']['api_username'],
                ])->send($method, $baseUrl.$path, $options);
        } catch (ConnectionException) {
            abort(503, 'Không nhận được phản hồi từ Discourse. Hãy kiểm tra lại kết nối và trạng thái tài khoản.');
        }
    }

    private function ensureOk(Response $response): void
    {
        abort_unless($response->ok(), 502, match ($response->status()) {
            401, 403 => 'API Key hoặc API Username của Discourse chưa có quyền cho thao tác này.',
            404 => 'Discourse không tìm thấy tài khoản hoặc API được yêu cầu.',
            429 => 'Discourse đang giới hạn số lượt gọi. Hãy thử lại sau.',
            default => 'Discourse trả HTTP '.$response->status().'. Hãy kiểm tra lại kết nối và trạng thái tài khoản.',
        });
    }
}
