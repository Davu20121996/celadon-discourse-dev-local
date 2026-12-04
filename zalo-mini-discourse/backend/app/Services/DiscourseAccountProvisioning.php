<?php

namespace App\Services;

use App\Models\ServiceConnection;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class DiscourseAccountProvisioning
{
    public function ensureUser(User $user): bool
    {
        $settings = ServiceConnection::settings('discourse');
        $baseUrl = $settings['base_url'];
        $key = $settings['credentials']['api_key'] ?? '';
        $apiUsername = $settings['credentials']['api_username'] ?? '';
        if (! ServiceConnection::validBaseUrl($baseUrl) || $key === '' || $apiUsername === '') {
            Log::warning('discourse.provisioning.not_configured');

            return false;
        }

        $client = Http::baseUrl($baseUrl)->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(6)
            ->withHeaders(['Api-Key' => $key, 'Api-Username' => $apiUsername]);

        try {
            $existing = $this->hasVerifiedEmail($client, $user->email);
            if ($existing !== false) {
                return $existing === true;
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

            $response = $client->post('/users.json', [
                'name' => Str::limit($user->name, 100, ''),
                'email' => $user->email,
                'username' => 'zalo_'.substr(hash('sha256', $user->bridge_subject), 0, 14),
                'password' => Str::random(48),
                'active' => true,
            ]);

            if ($response->successful() && $response->json('success') === true && (int) $response->json('user_id') > 0) {
                return true;
            }

            Log::warning('discourse.provisioning.create_failed', ['status' => $response->status()]);

            // A concurrent request may have created the user using the same verified email.
            return ($response->successful() || in_array($response->status(), [400, 409, 422], true))
                && $this->hasVerifiedEmail($client, $user->email) === true;
        } catch (ConnectionException) {
            Log::warning('discourse.provisioning.connection_failed');

            return false;
        }
    }

    /** Return null if the API does not provide an authoritative response. */
    private function hasVerifiedEmail(PendingRequest $client, string $email): ?bool
    {
        $response = $client->get('/admin/users/list/all.json', ['filter' => $email, 'show_emails' => 'true']);
        $users = $response->json();
        if (! $response->ok() || ! is_array($users) || ! array_is_list($users)) {
            Log::warning('discourse.provisioning.lookup_failed', ['status' => $response->status()]);

            return null;
        }

        foreach ($users as $user) {
            if (is_array($user) && (int) ($user['id'] ?? 0) > 0
                && is_string($user['email'] ?? null) && strcasecmp($user['email'], $email) === 0) {
                return true;
            }
        }

        return false;
    }
}
