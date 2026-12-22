<?php

namespace App\Services;

use App\Exceptions\DiscourseApiAccessDenied;
use App\Models\ServiceConnection;
use App\Models\User;
use App\Support\DiscourseConnectPayload;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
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

    private function allUsers(bool $activeOnly = false): array
    {
        $users = [];
        for ($apiPage = 1; ; $apiPage++) {
            $response = $this->send('GET', $activeOnly ? '/admin/users/list/active.json' : '/admin/users/list/all.json', ['query' => [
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

        return $users;
    }

    /** Active forum accounts only; the CRM maps these IDs to its own users. */
    public function activeUserIds(): array
    {
        $forum = $this->baseUrl();
        abort_if($forum === null, 503, 'Chưa cấu hình kết nối Discourse để xác minh tài khoản Active.');
        $key = 'discourse-active-users:'.hash('sha256', json_encode([$forum, $this->connection['credentials']]));

        return Cache::remember($key, 30, fn () => array_values(array_column(
            $this->residentCandidates($this->allUsers(activeOnly: true)), 'id'
        )));
    }

    private function residentCandidates(array $users): array
    {
        return array_filter($users, static fn ($user) => $user['active'] && ! $user['system']
            && ! str_contains($user['username'], ','));
    }

    public function addResidents(array $ids): void
    {
        $users = $this->residentCandidates($this->allUsers());
        $selected = array_intersect_key($users, array_flip($ids));
        abort_if(count($selected) !== count($ids), 409, 'Có tài khoản không còn hợp lệ. Hãy tải lại danh sách.');

        $group = $this->send('GET', '/groups/cu-dan.json');
        abort_if($group->notFound(), 404, 'Không tìm thấy nhóm cu-dan trên Discourse.');
        $this->ensureOk($group);
        $id = DiscoursePublicReader::id($group->json('group.id'));
        abort_unless($id !== null && $group->json('group.name') === 'cu-dan'
            && $group->json('group.automatic') !== true, 502, 'Không xác nhận được nhóm cu-dan.');

        $residentKey = config('services.discourse.resident_api_key');
        $provisionKey = config('services.discourse.provisioning_api_key');
        $response = $this->send('PUT', "/groups/{$id}/members.json", [
            'json' => ['user_ids' => implode(',', $ids), 'notify_users' => false],
        ], apiKey: $residentKey ?: $provisionKey);
        if ($response->forbidden() || $response->unauthorized()) {
            $source = $residentKey ? 'DISCOURSE_RESIDENT_API_KEY'
                : ($provisionKey ? 'DISCOURSE_PROVISION_API_KEY' : 'Kết nối Discourse');
            throw new DiscourseApiAccessDenied(
                "Discourse từ chối thêm vào cu-dan (HTTP {$response->status()}, ID nhóm {$id}). "
                ."Khóa đang dùng: {$source}. Kiểm tra API Username và quyền groups.manage_groups cho id={$id}. "
                .'Có thể cấu hình khóa riêng DISCOURSE_RESIDENT_API_KEY trong Dockhand.'
            );
        }
        $this->ensureOk($response, 'thêm thành viên nhóm cu-dan');
        $names = $response->json('usernames');
        $confirmed = is_array($names)
            ? ! array_diff(array_column($selected, 'username'), $names)
            : in_array($response->json('success'), [true, 'OK'], true);
        abort_if(filled($response->json('errors')) || ! $confirmed, 502,
            'Discourse chưa xác nhận đủ thành viên. Hãy kiểm tra nhóm cu-dan trước khi thử lại.');
    }

    public function page(int $page, string $search): array
    {
        $users = $this->allUsers();
        $candidates = $this->residentCandidates($users);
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
            'candidates' => $candidates,
            'page' => $page,
            'last_page' => $lastPage,
        ];
    }

    public function user(string $id): array
    {
        $user = $this->findUser($id);
        abort_if($user === null, 502, 'Discourse không tìm thấy tài khoản hoặc API được yêu cầu.');

        return $user;
    }

    public function findUser(string $id): ?array
    {
        $response = $this->send('GET', '/admin/users/'.$id.'.json');
        if ($response->notFound()) {
            return null;
        }
        $this->ensureOk($response);
        $data = $response->json();
        $user = $this->parseUser($data);
        abort_unless($user !== null && $user['id'] === $id, 502, 'Discourse trả tài khoản không khớp yêu cầu.');

        return $user + [
            'external_id' => data_get($data, 'single_sign_on_record.external_id'),
            'groups' => is_array($data['groups'] ?? null) ? $data['groups'] : null,
            'moderator' => ($data['moderator'] ?? false) === true,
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

    public function assignVisitor(string $userId, string $username): void
    {
        $group = $this->send('GET', '/groups/visitor.json');
        if ($group->notFound()) {
            return;
        }
        $this->ensureOk($group, 'đọc nhóm visitor');
        $groupId = DiscoursePublicReader::id($group->json('group.id'));
        abort_unless($groupId !== null && Str::lower((string) $group->json('group.name')) === 'visitor'
            && $group->json('group.automatic') !== true, 409, 'Discourse chưa xác nhận nhóm tùy chỉnh visitor.');

        abort_if(DiscoursePublicReader::id($userId) === null, 502, 'Chưa xác nhận ID tài khoản để gán nhóm visitor.');
        $response = $this->send('PUT', '/groups/'.$groupId.'/members.json', [
            'json' => ['user_ids' => $userId, 'notify_users' => false],
        ], apiKey: config('services.discourse.provisioning_api_key'));
        abort_if($response->unauthorized() || $response->forbidden(), 409,
            'Discourse từ chối quyền groups.manage_groups khi gán visitor (HTTP '.$response->status().').');

        $usernames = $response->json('usernames');
        if ($response->successful() && is_array($usernames) && in_array($username, $usernames, true)) {
            return;
        }

        // A retry can reach Discourse after the previous attempt already added this ID.
        $members = $this->send('GET', '/groups/visitor/members.json', ['query' => ['filter' => $username]]);
        $this->ensureOk($members, 'kiểm tra thành viên visitor');
        $rows = $members->json('members');
        if (is_array($rows) && collect($rows)->contains(fn ($member) => DiscoursePublicReader::id($member['id'] ?? null) === $userId)) {
            return;
        }

        abort(502, 'Discourse chưa xác nhận gán nhóm visitor (HTTP '.$response->status().').');
    }

    public function isMemberOfAny(string $id, string $username, ?array $groups, array $names): bool
    {
        $names = array_unique(array_map('strtolower', $names));
        foreach ($names as $name) {
            abort_unless(preg_match('/\A[a-z0-9_-]{1,100}\z/', $name), 503, 'forum_group_invalid');
        }
        // Only use membership from a fresh server-side Discourse account lookup.
        foreach ($groups ?? [] as $row) {
            if (is_string($row['name'] ?? null) && in_array(strtolower($row['name']), $names, true)) {
                return true;
            }
        }

        if ($groups !== null) {
            return false;
        }
        foreach ($names as $name) {
            if ($this->lookupGroupMember($id, $username, $name)) {
                return true;
            }
        }

        return false;
    }

    private function lookupGroupMember(string $id, string $username, string $group): bool
    {
        // Some profile responses omit groups. Match both identifiers, never a partial filter hit.
        $response = $this->send('GET', '/groups/'.$group.'/members.json', ['query' => ['filter' => $username]]);
        if ($response->notFound()) {
            return false;
        }
        abort_if($response->unauthorized() || $response->forbidden(), 502, 'forum_group_api_denied');
        abort_if($response->status() === 429, 429, 'forum_group_rate_limit');
        $rows = $response->json('members');
        abort_unless($response->ok() && is_array($rows), 502, 'forum_group_unavailable');

        return collect($rows)->contains(fn ($row) => is_array($row)
            && DiscoursePublicReader::id($row['id'] ?? null) === $id
            && is_string($row['username'] ?? null) && strcasecmp($row['username'], $username) === 0);
    }

    public function findByExternalId(string $subject): ?array
    {
        $response = $this->send('GET', '/u/by-external/'.rawurlencode($subject).'.json');
        if ($response->notFound()) {
            return null;
        }

        $this->ensureOk($response, 'tra tài khoản Zalo theo mã liên kết');
        $account = $response->json('user');
        abort_unless(is_array($account) && filled($account['username'] ?? null), 502,
            'Discourse trả hồ sơ tài khoản không hợp lệ.');

        return $account;
    }

    public function assertEmailAvailable(string $emailAddress): void
    {
        $response = $this->send('GET', '/admin/users/list/all.json', ['query' => [
            'email' => $emailAddress, 'show_emails' => 'true',
        ]]);
        foreach ($this->userList($response) as $row) {
            $email = $row['email'] ?? null;
            if (! is_string($email)) {
                Log::warning('discourse.api_unexpected_response', ['operation' => 'lookup_email', 'reason' => 'email_missing']);
                abort(502, 'API Username của Discourse chưa trả được email để kiểm tra tài khoản trùng.');
            }
            abort_if(strcasecmp($email, $emailAddress) === 0, 409,
                'Email đã thuộc về một tài khoản diễn đàn. Vui lòng báo Ban Quản trị để liên kết tài khoản hiện có.');
        }
    }

    private function provisionProfile(
        User $user,
        string $secret,
        bool $visitor = false,
        ?string $avatar = null,
        bool $refreshAvatar = false,
    ): array {
        $profile = DiscourseConnectPayload::profile($user);
        $account = $this->findByExternalId($profile['external_id']);
        $newAccount = $account === null;

        if ($newAccount) {
            $this->assertEmailAvailable($profile['email']);

            $profile['username'] = DiscourseConnectPayload::username($profile['external_id']);
            if ($visitor) {
                $group = $this->send('GET', '/groups/visitor.json');
                $hasVisitorGroup = $group->ok() && Str::lower((string) $group->json('group.name')) === 'visitor';
                if ($hasVisitorGroup) {
                    $profile['add_groups'] = 'visitor';
                }
            }
            $account = $this->syncProfile($profile, $secret, $avatar);
        } else {
            if ($visitor) {
                // Tài khoản đã tồn tại — thử gán group visitor nếu chưa có
                // (trường hợp group được tạo sau khi tài khoản đã có)
                $this->assignVisitor((string) ($account['id'] ?? ''), $account['username']);
            }
            if ($refreshAvatar && $avatar !== null) {
                $this->syncProfile($profile, $secret, $avatar, allowMissingEndpoint: $visitor);
            }
        }

        $username = $account['username'] ?? null;
        if (! is_string($username) || $username === '') {
            Log::warning('discourse.api_unexpected_response', ['operation' => $newAccount ? 'sync_sso' : 'lookup_external_id', 'reason' => 'username_missing']);
            abort(502, 'Discourse chưa xác nhận được tên đăng nhập đã đồng bộ.');
        }

        return ['id' => (string) ($account['id'] ?? ''), 'username' => $username];
    }

    private function syncProfile(array $profile, string $secret, ?string $avatar, bool $allowMissingEndpoint = false): ?array
    {
        if ($avatar !== null) {
            $profile['avatar_url'] = $avatar;
        }
        $response = $this->send('POST', '/admin/users/sync_sso', ['json' => DiscourseConnectPayload::sign($profile, $secret)]);
        if ($allowMissingEndpoint && $response->notFound()) {
            return null;
        }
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

    private function send(string $method, string $path, array $options = [], ?string $apiKey = null): Response
    {
        $baseUrl = $this->baseUrl();
        abort_if($baseUrl === null, 503, 'Lưu URL gốc, API Key và API Username trong mục Kết nối Discourse.');

        $operation = match (true) {
            str_starts_with($path, '/u/by-external/') => 'lookup_external_id',
            $path === '/admin/users/list/all.json' => isset($options['query']['email']) ? 'lookup_email' : 'list_users',
            $path === '/admin/users/list/active.json' => 'list_active_users',
            $path === '/groups/visitor.json' => 'lookup_visitor_group',
            $path === '/groups/cu-dan.json' => 'lookup_resident_group',
            $method === 'PUT' && str_starts_with($path, '/groups/') => 'assign_group_members',
            $path === '/groups/visitor/members.json' => 'lookup_visitor_members',
            str_starts_with($path, '/groups/') && str_ends_with($path, '/members.json') => 'lookup_resident_members',
            $path === '/admin/users/sync_sso' => 'sync_sso',
            default => 'manage_user',
        };

        try {
            $response = DiscourseHttp::client($baseUrl)->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(6)
                ->withHeaders([
                    'Api-Key' => $apiKey ?: $this->connection['credentials']['api_key'],
                    'Api-Username' => $this->connection['credentials']['api_username'],
                ])->send($method, $path, $options);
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
        if ($response->unauthorized() || $response->forbidden()) {
            throw new DiscourseApiAccessDenied('Discourse từ chối quyền API (HTTP '.$response->status().')'.$context.'. Vui lòng báo Ban Quản trị.');
        }

        abort_unless($response->ok(), 502, match ($response->status()) {
            404 => 'Discourse không tìm thấy tài khoản hoặc API được yêu cầu.',
            429 => 'Discourse đang giới hạn số lượt gọi. Hãy thử lại sau.',
            default => 'Discourse trả HTTP '.$response->status().$context.'. Hãy kiểm tra lại kết nối và trạng thái tài khoản.',
        });
    }
}
