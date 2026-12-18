<?php

namespace App\Services;

use App\Models\ServiceConnection;
use App\Models\User;
use App\Support\DiscourseConnectPayload;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class DiscourseAccountProvisioning
{
    private function verifiedEmail(User $user): ?string
    {
        $email = DiscourseConnectPayload::verifiedEmail($user);

        return $email !== null && ! str_ends_with(strtolower($email), '.invalid') ? $email : null;
    }

    private function client(bool $provisioning = false): ?PendingRequest
    {
        $settings = ServiceConnection::settings('discourse');
        $baseUrl = $settings['base_url'];
        $key = ($provisioning ? config('services.discourse.provisioning_api_key') : null)
            ?: ($settings['credentials']['api_key'] ?? '');
        $apiUsername = $settings['credentials']['api_username'] ?? '';
        if (! ServiceConnection::validBaseUrl($baseUrl) || $key === '' || $apiUsername === '') {
            Log::warning('discourse.provisioning.not_configured');

            return null;
        }

        return DiscourseHttp::client($baseUrl)->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(6)
            ->withHeaders(['Api-Key' => $key, 'Api-Username' => $apiUsername]);
    }

    public function ensureUser(User $user): bool
    {
        $client = $this->client();
        if ($client === null) {
            return false;
        }

        try {
            $existing = $this->findEmailAccount($client, $user->email);
            if ($existing !== false) {
                return is_array($existing);
            }

            if ($user->forum_access_granted_at !== null) {
                $legacy = $client->get('/u/by-external/'.$user->bridge_subject.'.json');
                abort_if($legacy->ok() && (int) $legacy->json('user.id') > 0, 409,
                    'Tài khoản Discourse trước đây cần cập nhật email đã xác minh. Vui lòng liên hệ Ban Quản trị.');
                if ($legacy->status() !== 404) {
                    Log::warning('discourse.provisioning.legacy_lookup_failed', ['status' => $legacy->status()]);

                    return false;
                }
            }

            $writer = $this->client(provisioning: true);
            if ($writer === null) {
                return false;
            }
            $response = $writer->post('/users.json', $this->userPayload($user, $user->email));

            if ($response->successful() && $response->json('success') === true && (int) $response->json('user_id') > 0) {
                return true;
            }

            Log::warning('discourse.provisioning.create_failed', ['status' => $response->status()]);

            // A concurrent request may have created the user using the same verified email.
            return ($response->successful() || in_array($response->status(), [400, 409, 422], true))
                && is_array($this->findEmailAccount($client, $user->email));
        } catch (ConnectionException) {
            Log::warning('discourse.provisioning.connection_failed');

            return false;
        }
    }

    private function alias(User $user, ?string $key = null): string
    {
        // Discourse requires an address. The reserved domain has no mailbox and the
        // alias stays stable across retries without changing the resident's email.
        $key ??= (string) config('app.key');
        abort_if($key === '', 503, 'Máy chủ chưa cấu hình khóa ứng dụng.');

        return 'miniapp-'.substr(hash_hmac('sha256', 'discourse:'.$user->bridge_subject, $key), 0, 48).'@zalo.invalid';
    }

    public function forumLoginEmail(User $user, string $id): string
    {
        $client = $this->client();
        abort_unless($client, 503);
        // Only the user's verified address or a server-generated alias may bind this login.
        $emails = [$this->alias($user), $this->verifiedEmail($user), $user->bridge_subject.'@zalo.invalid'];
        // After key rotation, accept a previous alias only for the same Discourse ID.
        foreach (config('app.previous_keys', []) as $key) {
            $emails[] = $this->alias($user, $key);
        }
        foreach (array_unique(array_filter($emails)) as $email) {
            $match = $this->findEmailAccount($client, $email);
            abort_if($match === null, 502);
            if (is_array($match) && (string) $match['id'] === $id) {
                return $email;
            }
        }
        abort(409, 'Không xác nhận được liên kết tài khoản diễn đàn.');
    }

    public function ensureMiniAppUser(User $user, DiscourseUserDirectory $directory): array
    {
        $alias = $this->alias($user);
        $email = $this->verifiedEmail($user) ?? $alias;
        $client = $this->client();
        abort_if($client === null, 503, 'Chưa cấu hình API quản trị Discourse.');
        $payload = $this->userPayload($user, $email);
        $username = $payload['username'];
        $id = null;

        try {
            // A prior request may have created the account before a real email was verified.
            $existing = $this->findEmailAccount($client, $alias);
            if ($existing === false) {
                $existing = $this->findEmailAccount($client, $email, $username, $alias);
            }
            if ($existing === false && $email !== $alias) {
                $existing = $this->findEmailAccount($client, $email);
            }
            abort_if($existing === null, 502, 'Không kiểm tra được email trên diễn đàn. Hãy thử lại.');
            if ($existing === false) {
                $writer = $this->client(provisioning: true);
                abort_if($writer === null, 503, 'Chưa cấu hình API cấp tài khoản Discourse.');
                $response = $writer->post('/users.json', $payload);
                if ($response->successful() && $response->json('success') === true) {
                    $id = DiscoursePublicReader::id($response->json('user_id'));
                }
                if ($id === null) {
                    $existing = $this->findEmailAccount($client, $email);
                    if ($existing === false) {
                        $existing = $this->findEmailAccount($client, $email, $username, $alias);
                    }
                    if (! is_array($existing)) {
                        $this->reportUnconfirmedCreate($response, $existing === null);
                    }
                }
            }

            if (is_array($existing)) {
                abort_unless(($existing['username'] ?? null) === $payload['username'], 409,
                    'Email đã thuộc tài khoản diễn đàn khác. Vui lòng báo Ban Quản trị để liên kết.');
                $id = DiscoursePublicReader::id($existing['id'] ?? null);
            }
            abort_if($id === null, 502, 'Discourse chưa xác nhận tạo tài khoản. Hãy thử lại hoặc báo Ban Quản trị.');
            $account = $directory->findUser($id);
            abort_unless($account !== null && $account['username'] === $payload['username'], 502,
                'Discourse chưa xác nhận đúng tài khoản vừa tạo.');
            abort_if($account['admin'] || $account['moderator'] || filled($account['external_id']), 409,
                'Tài khoản đã có liên kết hoặc quyền quản trị. Vui lòng báo Ban Quản trị.');

            return $account;
        } catch (ConnectionException) {
            Log::warning('discourse.provisioning.connection_failed');
            abort(503, 'Không nhận được phản hồi từ Discourse. Hãy thử lại.');
        }
    }

    public function syncMiniAppProfile(string $forum, array $account, User $user, ?string $avatar, bool $rename = true): string
    {
        $name = Str::limit($user->name, 100, '');
        $updateName = $name !== '' && $name !== ($account['name'] ?? '');
        $username = $account['username'];
        $preferred = rtrim(substr(Str::slug($name, '_'), 0, 20), '_');
        $alternative = rtrim(substr($preferred, 0, 13), '_').'_'.substr(hash('sha256', $user->bridge_subject), 0, 6);
        if ($preferred !== '' && strlen($preferred) < 3) {
            $preferred = $alternative;
        }
        $updateUsername = $rename && $preferred !== '' && ! $account['admin'] && ! $account['moderator']
            && ! in_array(Str::lower($username), [$preferred, $alternative], true);
        $avatar = ZaloMiniAppService::avatarUrl($avatar);
        if (! $updateName && ! $updateUsername && $avatar === null) {
            return $username;
        }

        $key = config('services.discourse.interactions_api_key');
        abort_if(blank($key), 409, 'Cần cấu hình DISCOURSE_INTERACTIONS_API_KEY để đồng bộ tên và ảnh đại diện.');
        $client = DiscourseHttp::client($forum)->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(8)
            ->withHeaders(['Api-Key' => $key, 'Api-Username' => $account['username']]);
        $profile = '/u/'.rawurlencode($account['username']);

        try {
            if ($updateName) {
                $this->ensureProfileUpdated($client->put($profile.'.json', ['name' => $name]), 'cập nhật tên');
            }
            if ($updateUsername) {
                $username = $this->updateMiniAppUsername(clone $client, $profile, $preferred, $alternative);
                $profile = '/u/'.rawurlencode($username);
                $client->replaceHeaders(['Api-Username' => $username]);
            }
            if ($avatar === null) {
                return $username;
            }

            $image = Http::withoutRedirecting()->connectTimeout(3)->timeout(8)
                ->withOptions(['stream' => true, 'read_timeout' => 8])->get($avatar);
            $stream = $image->toPsrResponse()->getBody();
            try {
                abort_unless($image->successful(), 409, 'Không tải được ảnh đại diện từ Zalo. Hãy cập nhật lại hồ sơ Zalo.');
                $limit = 2 * 1024 * 1024;
                try {
                    $bytes = Utils::copyToString($stream, $limit + 1);
                } catch (\RuntimeException) {
                    abort(502, 'Chưa đọc được ảnh đại diện từ Zalo. Hãy thử lại.');
                }
            } finally {
                $stream->close();
            }
            abort_if($bytes === '' || strlen($bytes) > $limit, 409, 'Ảnh đại diện Zalo cần là ảnh hợp lệ tối đa 2 MB.');
            $extension = match (@getimagesizefromstring($bytes)[2] ?? null) {
                IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif', default => null,
            };
            abort_if($extension === null, 409, 'Ảnh đại diện Zalo cần là ảnh JPEG, PNG, WebP hoặc GIF.');

            $upload = (clone $client)->attach('file', $bytes, 'zalo-avatar.'.$extension)->post('/uploads.json', [
                'upload_type' => 'avatar', 'user_id' => $account['id'], 'synchronous' => 'true',
            ]);
            abort_if($upload->unprocessableEntity(), 409,
                'Discourse từ chối ảnh đại diện (HTTP 422). Kiểm tra nhóm được phép tải ảnh và cài đặt ghi đè ảnh từ đăng nhập ngoài.');
            $this->ensureProfileUpdated($upload, 'tải ảnh lên Discourse');
            $uploadId = DiscoursePublicReader::id($upload->json('id'));
            abort_if($uploadId === null, 502, 'Discourse chưa xác nhận ảnh đại diện đã tải lên.');
            $this->ensureProfileUpdated($client->put($profile.'/preferences/avatar/pick.json', [
                'type' => 'uploaded', 'upload_id' => (int) $uploadId,
            ]), 'đặt ảnh đại diện');

            return $username;
        } catch (ConnectionException) {
            abort(502, 'Chưa kết nối được để đồng bộ hồ sơ. Hãy thử lại.');
        }
    }

    private function updateMiniAppUsername(PendingRequest $client, string $profile, string $preferred, string $alternative): string
    {
        $admin = ServiceConnection::settings('discourse')['credentials']['api_username'];
        $client->replaceHeaders(['Api-Username' => $admin]);
        $path = $profile.'/preferences/username.json';
        $result = $client->put($path, ['new_username' => $preferred]);
        if ($preferred !== $alternative && in_array($result->status(), [409, 422], true)) {
            $preferred = $alternative;
            $result = $client->put($path, ['new_username' => $preferred]);
        }
        $this->ensureProfileUpdated($result, 'cập nhật tên người dùng');

        return $preferred;
    }

    private function ensureProfileUpdated(Response $response, string $step): void
    {
        if ($response->successful() && $response->json('success') !== false && ! filled($response->json('errors'))) {
            return;
        }

        $status = $response->status();
        abort($status === 429 ? 429 : ($status >= 500 ? 502 : 409), 'Không thể '.$step.' (HTTP '.$status.').');
    }

    private function reportUnconfirmedCreate(Response $response, bool $lookupUnavailable): never
    {
        $status = $response->status();
        $fields = [
            'email' => 'email', 'primary_email' => 'email', 'username' => 'tên đăng nhập',
            'name' => 'họ tên', 'password' => 'mật khẩu', 'user_fields' => 'thông tin đăng ký bắt buộc',
            'invite_code' => 'mã mời', 'captcha' => 'CAPTCHA',
        ];
        $errors = $response->json('errors');
        $rejectedFields = is_array($errors) ? array_unique(array_intersect_key($fields, $errors)) : [];
        Log::warning('discourse.provisioning.create_unconfirmed', ['status' => $status, 'fields' => array_keys($rejectedFields)]);

        $context = 'POST /users.json trả HTTP '.$status.'.';
        if ($response->unauthorized() || $response->forbidden() || $response->notFound()) {
            abort(409, $context.' Kiểm tra quyền users.create của khóa cấp tài khoản và API Username.');
        }
        if ($status === 429 || $status >= 500 || $response->redirect()) {
            abort($status === 429 ? 429 : 502, $context.' Discourse chưa xử lý xong yêu cầu.');
        }
        if ($rejectedFields !== []) {
            abort(409, $context.' Discourse từ chối trường '.implode(', ', $rejectedFields).'. Kiểm tra cài đặt đăng ký.');
        }
        if ($response->clientError() || $response->json('success') === false) {
            abort(409, $context.' Discourse từ chối đăng ký. Kiểm tra cấu hình đăng ký hoặc trường bắt buộc.');
        }

        abort(502, $context.($lookupUnavailable
            ? ' API quản trị chưa tra được tài khoản để xác nhận ID.'
            : ' Chưa tìm được tài khoản khớp tên đăng nhập và email để xác nhận ID.'));
    }

    private function userPayload(User $user, string $email): array
    {
        return [
            'name' => Str::limit($user->name, 100, ''),
            'email' => $email,
            'username' => DiscourseConnectPayload::username($user->bridge_subject),
            'password' => Str::random(48),
            'active' => true,
        ];
    }

    /** Return null if the API does not provide an authoritative response. */
    private function findEmailAccount(PendingRequest $client, string $email, ?string $username = null, ?string $alias = null): array|false|null
    {
        $query = $username === null ? ['email' => $email] : ['filter' => $username];
        $response = $client->get('/admin/users/list/all.json', $query + ['show_emails' => 'true']);
        $users = $response->json('users') ?? $response->json();
        if (! $response->ok() || ! is_array($users) || ! array_is_list($users)) {
            Log::warning('discourse.provisioning.lookup_failed', ['status' => $response->status()]);

            return null;
        }

        foreach ($users as $user) {
            if ($username !== null && ($user['username'] ?? null) !== $username) {
                continue;
            }
            if (! is_array($user) || ! is_string($user['email'] ?? null)) {
                Log::warning('discourse.provisioning.lookup_email_missing');

                return null;
            }
            if (strcasecmp($user['email'], $email) === 0 || ($alias !== null && strcasecmp($user['email'], $alias) === 0)) {
                return DiscoursePublicReader::id($user['id'] ?? null) !== null ? $user : null;
            }
            abort_if($username !== null, 409, 'Tên đăng nhập dự kiến đã thuộc tài khoản diễn đàn khác. Vui lòng báo Ban Quản trị.');
        }

        return false;
    }
}
