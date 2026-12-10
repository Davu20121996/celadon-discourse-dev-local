<?php

namespace App\Services;

use App\Models\ServiceConnection;
use App\Models\User;
use App\Support\DiscourseConnectPayload;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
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

    private function client(): ?PendingRequest
    {
        $settings = ServiceConnection::settings('discourse');
        $baseUrl = $settings['base_url'];
        $key = $settings['credentials']['api_key'] ?? '';
        $apiUsername = $settings['credentials']['api_username'] ?? '';
        if (! ServiceConnection::validBaseUrl($baseUrl) || $key === '' || $apiUsername === '') {
            Log::warning('discourse.provisioning.not_configured');

            return null;
        }

        return Http::baseUrl($baseUrl)->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(6)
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

            $response = $client->post('/users.json', $this->userPayload($user, $user->email));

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

    public function ensureMiniAppUser(User $user, DiscourseUserDirectory $directory): array
    {
        // Discourse requires an address. The reserved domain has no mailbox and the
        // alias stays stable across retries without changing the resident's email.
        $key = (string) config('app.key');
        abort_if($key === '', 503, 'Máy chủ chưa cấu hình khóa ứng dụng.');
        $alias = 'miniapp-'.substr(hash_hmac('sha256', 'discourse:'.$user->bridge_subject, $key), 0, 48).'@zalo.invalid';
        $email = $this->verifiedEmail($user) ?? $alias;
        $client = $this->client();
        abort_if($client === null, 503, 'Chưa cấu hình API quản trị Discourse.');
        $payload = $this->userPayload($user, $email);
        $id = null;

        try {
            // A prior request may have created the account before a real email was verified.
            $existing = $this->findEmailAccount($client, $alias);
            if ($existing === false && $email !== $alias) {
                $existing = $this->findEmailAccount($client, $email);
            }
            abort_if($existing === null, 502, 'Không kiểm tra được email trên diễn đàn. Hãy thử lại.');
            if ($existing === false) {
                $response = $client->post('/users.json', $payload);
                if ($response->successful() && $response->json('success') === true) {
                    $id = DiscoursePublicReader::id($response->json('user_id'));
                }
                if ($id === null) {
                    Log::warning('discourse.provisioning.create_unconfirmed', ['status' => $response->status()]);
                    $existing = $this->findEmailAccount($client, $email);
                    abort_if($existing === false && $email === $alias && filled($response->json('errors.email')), 409,
                        'Discourse từ chối địa chỉ hệ thống @zalo.invalid. Ban Quản trị cần kiểm tra chính sách đăng ký của diễn đàn.');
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
    private function findEmailAccount(PendingRequest $client, string $email): array|false|null
    {
        $response = $client->get('/admin/users/list/all.json', ['email' => $email, 'show_emails' => 'true']);
        $users = $response->json('users') ?? $response->json();
        if (! $response->ok() || ! is_array($users) || ! array_is_list($users)) {
            Log::warning('discourse.provisioning.lookup_failed', ['status' => $response->status()]);

            return null;
        }

        foreach ($users as $user) {
            if (! is_array($user) || ! is_string($user['email'] ?? null)) {
                Log::warning('discourse.provisioning.lookup_email_missing');

                return null;
            }
            if (strcasecmp($user['email'], $email) === 0) {
                return DiscoursePublicReader::id($user['id'] ?? null) !== null ? $user : null;
            }
        }

        return false;
    }
}
