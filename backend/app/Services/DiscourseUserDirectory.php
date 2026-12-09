<?php

namespace App\Services;

use App\Models\ServiceConnection;
use App\Models\User;
use App\Support\DiscourseConnectPayload;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class DiscourseUserDirectory
{
    private const API_PAGE_SIZE = 100;

    private const DISPLAY_PAGE_SIZE = 25;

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
        $users = [];
        for ($apiPage = 1; ; $apiPage++) {
            $response = $this->send('GET', '/admin/users/list/all.json', ['query' => [
                'page' => $apiPage, 'order' => 'username', 'asc' => 'true', 'show_emails' => 'false',
            ]]);
            $rows = $this->userList($response);

            $previousCount = count($users);
            foreach ($rows as $row) {
                $user = $this->parseUser($row);
                if ($user !== null) {
                    $users[$user['id']] = $user;
                }
            }

            if (count($rows) < self::API_PAGE_SIZE) {
                break;
            }

            abort_if(count($users) === $previousCount, 502, 'Discourse không trả thêm tài khoản khi chuyển trang. Hãy thử tải lại danh sách.');
        }

        $search = Str::squish(ltrim(trim($search), '@'));
        if ($search !== '') {
            $foldedSearch = Str::ascii($search, 'vi');
            $users = array_filter($users, static function (array $user) use ($search, $foldedSearch): bool {
                $label = Str::squish($user['name'].' '.$user['username']);

                return Str::contains($label, $search, ignoreCase: true)
                    || Str::contains(Str::ascii($label, 'vi'), $foldedSearch, ignoreCase: true);
            });
        }

        $total = count($users);
        $lastPage = max(1, (int) ceil($total / self::DISPLAY_PAGE_SIZE));
        $page = min($page, $lastPage);

        return [
            'users' => array_slice($users, ($page - 1) * self::DISPLAY_PAGE_SIZE, self::DISPLAY_PAGE_SIZE),
            'total' => $total,
            'page' => $page,
            'last_page' => $lastPage,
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

    public function provision(User $user, string $secret): string
    {
        return $this->provisionProfile($user, $secret)['username'];
    }

    public function provisionVisitor(User $user, string $secret, ?string $avatar, bool $refreshAvatar): string
    {
        $account = $this->provisionProfile($user, $secret, visitor: true, avatar: $avatar, refreshAvatar: $refreshAvatar);
        abort_unless(preg_match('/\A[1-9][0-9]{0,18}\z/', $account['id']), 502, 'Discourse chưa trả mã tài khoản đã đồng bộ.');

        return $account['id'];
    }

    private function provisionProfile(
        User $user,
        string $secret,
        bool $visitor = false,
        ?string $avatar = null,
        bool $refreshAvatar = false,
    ): array {
        $profile = DiscourseConnectPayload::profile($user);
        $existing = $this->send('GET', '/u/by-external/'.rawurlencode($profile['external_id']).'.json');
        $newAccount = $existing->notFound();

        if ($newAccount) {
            $emailLookup = $this->send('GET', '/admin/users/list/all.json', ['query' => [
                'email' => $profile['email'], 'show_emails' => 'true',
            ]]);
            foreach ($this->userList($emailLookup) as $row) {
                $email = $row['email'] ?? null;
                if (! is_string($email)) {
                    Log::warning('discourse.api_unexpected_response', ['operation' => 'lookup_email', 'reason' => 'email_missing']);
                    abort(502, 'API Username của Discourse chưa trả được email để kiểm tra tài khoản trùng.');
                }
                abort_if(strcasecmp($email, $profile['email']) === 0, 409,
                    'Email đã thuộc về một tài khoản diễn đàn. Vui lòng báo Ban Quản trị để liên kết tài khoản hiện có.');
            }

            $profile['username'] = 'zalo_'.substr(hash('sha256', $profile['external_id']), 0, 14);
            if ($visitor) {
                $group = $this->send('GET', '/groups/visitor.json');
                $hasVisitorGroup = $group->ok() && Str::lower((string) $group->json('group.name')) === 'visitor';
                if ($hasVisitorGroup) {
                    $profile['add_groups'] = 'visitor';
                }
            }
            $account = $this->syncProfile($profile, $secret, $avatar);
        } else {
            $this->ensureOk($existing, 'tra tài khoản Zalo theo mã liên kết');
            $account = $existing->json('user');
            if ($refreshAvatar && $avatar !== null) {
                $this->syncProfile($profile, $secret, $avatar);
            }
        }

        $username = $account['username'] ?? null;
        if (! is_string($username) || $username === '') {
            Log::warning('discourse.api_unexpected_response', ['operation' => $newAccount ? 'sync_sso' : 'lookup_external_id', 'reason' => 'username_missing']);
            abort(502, 'Discourse chưa xác nhận được tên đăng nhập đã đồng bộ.');
        }

        return ['id' => (string) ($account['id'] ?? ''), 'username' => $username];
    }

    private function syncProfile(array $profile, string $secret, ?string $avatar): array
    {
        if ($avatar !== null) {
            $profile['avatar_url'] = $avatar;
        }
        $response = $this->send('POST', '/admin/users/sync_sso', ['json' => DiscourseConnectPayload::sign($profile, $secret)]);
        abort_if($response->notFound(), 502, 'Discourse chưa cho phép đồng bộ tài khoản. Kiểm tra DiscourseConnect và quyền API Username.');
        abort_if(in_array($response->status(), [400, 422], true), 502,
            'Discourse từ chối hồ sơ đồng bộ. Kiểm tra khóa bí mật DiscourseConnect và cấu hình tài khoản.');
        abort_if($response->forbidden() && $response->json('success') === false && is_string($response->json('message')), 502,
            'Discourse từ chối lưu tài khoản qua DiscourseConnect. Ban Quản trị cần kiểm tra quy tắc tạo tài khoản trên diễn đàn.');
        $this->ensureOk($response, 'đồng bộ tài khoản qua DiscourseConnect');
        $account = $response->json();
        abort_unless(is_array($account), 502, 'Discourse trả hồ sơ đồng bộ không hợp lệ.');

        return $account;
    }

    private function userList(Response $response): array
    {
        $this->ensureOk($response, 'đọc danh sách tài khoản');
        $data = $response->json();
        $users = $data['users'] ?? $data;
        abort_unless(is_array($users) && array_is_list($users), 502, 'Discourse trả danh sách tài khoản không hợp lệ.');

        return $users;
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
            || ! preg_match('/\A-?[1-9][0-9]{0,18}\z/', (string) $data['id'])
            || ! is_string($data['username'] ?? null) || $data['username'] === ''
            || ! is_bool($data['admin'] ?? null)) {
            return null;
        }

        return [
            'id' => (string) $data['id'],
            'username' => $data['username'],
            'name' => is_string($data['name'] ?? null) ? $data['name'] : '',
            'admin' => $data['admin'],
            'active' => ($data['active'] ?? true) !== false,
            'system' => str_starts_with((string) $data['id'], '-'),
        ];
    }

    private function send(string $method, string $path, array $options = []): Response
    {
        $baseUrl = $this->baseUrl();
        abort_if($baseUrl === null, 503, 'Lưu URL gốc, API Key và API Username trong mục Kết nối Discourse.');

        $operation = match (true) {
            str_starts_with($path, '/u/by-external/') => 'lookup_external_id',
            $path === '/admin/users/list/all.json' => isset($options['query']['email']) ? 'lookup_email' : 'list_users',
            $path === '/groups/visitor.json' => 'lookup_visitor_group',
            $path === '/admin/users/sync_sso' => 'sync_sso',
            default => 'manage_user',
        };

        try {
            $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(6)
                ->withHeaders([
                    'Api-Key' => $this->connection['credentials']['api_key'],
                    'Api-Username' => $this->connection['credentials']['api_username'],
                ])->send($method, $baseUrl.$path, $options);
        } catch (ConnectionException) {
            Log::warning('discourse.api_connection_failed', ['operation' => $operation]);
            abort(503, 'Không nhận được phản hồi từ Discourse. Hãy kiểm tra lại kết nối và trạng thái tài khoản.');
        }

        if (! $response->successful() && ! ($response->notFound() && in_array($operation, ['lookup_external_id', 'lookup_visitor_group'], true))) {
            Log::warning('discourse.api_failed', ['operation' => $operation, 'upstream_status' => $response->status()]);
        }

        return $response;
    }

    private function ensureOk(Response $response, ?string $operation = null): void
    {
        $context = $operation === null ? '' : ' khi '.$operation;
        abort_unless($response->ok(), 502, match ($response->status()) {
            401, 403 => 'Discourse từ chối quyền API (HTTP '.$response->status().')'.$context.'. Vui lòng báo Ban Quản trị.',
            404 => 'Discourse không tìm thấy tài khoản hoặc API được yêu cầu.',
            429 => 'Discourse đang giới hạn số lượt gọi. Hãy thử lại sau.',
            default => 'Discourse trả HTTP '.$response->status().$context.'. Hãy kiểm tra lại kết nối và trạng thái tài khoản.',
        });
    }
}
