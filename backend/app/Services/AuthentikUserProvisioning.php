<?php

namespace App\Services;

use App\Models\ServiceConnection;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

final class AuthentikUserProvisioning
{
    public function enabled(): bool
    {
        return ! config('bridge.mock_mode') && config('services.authentik.provision_users');
    }

    public function ensureUser(User $user, bool $requireActive = false): bool
    {
        return $this->resolveUser($user, $requireActive, create: true);
    }

    public function hasActiveUser(User $user): bool
    {
        return $this->resolveUser($user, requireActive: true, create: false);
    }

    private function resolveUser(User $user, bool $requireActive, bool $create): bool
    {
        $settings = ServiceConnection::settings('authentik');
        $baseUrl = $settings['base_url'];
        $token = $settings['credentials']['api_token'] ?? '';
        if (! ServiceConnection::validBaseUrl($baseUrl) || $token === '') {
            Log::warning('authentik.provisioning.not_configured');

            return false;
        }

        $endpoint = $baseUrl.'/api/v3/core/users/';
        $username = 'zalo-'.$user->bridge_subject;
        $client = Http::withToken($token)->acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(8);

        try {
            $existing = $this->findUser($client, $endpoint, $username, $requireActive);
            if ($existing !== false || ! $create) {
                return $existing === true;
            }

            $profile = [
                'username' => $username,
                'name' => $user->name,
                'type' => 'external',
                'attributes' => ['zalo_bridge_sub' => $user->bridge_subject],
            ];
            if ($user->email_verified_at !== null && $user->forum_access_granted_at !== null) {
                $profile['email'] = $user->email;
            }
            $response = $client->post($endpoint, $profile);

            if ($response->status() === 201) {
                return ! $requireActive || $response->json('is_active') === true;
            }

            Log::warning('authentik.provisioning.create_failed', ['status' => $response->status()]);

            // A concurrent login may have created the account after the lookup.
            return in_array($response->status(), [400, 409], true)
                && $this->findUser($client, $endpoint, $username, $requireActive) === true;
        } catch (ConnectionException) {
            Log::warning('authentik.provisioning.connection_failed');

            return false;
        }
    }

    /** Return false for a missing user, true for a matching identity, or null on failure. */
    private function findUser(PendingRequest $client, string $endpoint, string $username, bool $requireActive): ?bool
    {
        $response = $client->get($endpoint, ['search' => $username]);
        $results = $response->json('results');
        if (! $response->ok() || ! is_array($results)) {
            Log::warning('authentik.provisioning.lookup_failed', ['status' => $response->status()]);

            return null;
        }

        $expectedSubject = substr($username, strlen('zalo-'));
        foreach ($results as $record) {
            if (($record['username'] ?? null) !== $username) {
                continue;
            }

            $attributes = is_array($record['attributes'] ?? null) ? $record['attributes'] : [];
            $storedSubject = $attributes['zalo_bridge_sub'] ?? null;
            if (is_string($storedSubject) && $storedSubject !== '' && $storedSubject !== $expectedSubject) {
                // A different identity already owns this username; never overwrite it.
                return null;
            }

            if ($storedSubject !== $expectedSubject) {
                $attributes['zalo_bridge_sub'] = $expectedSubject;
                $pk = $record['pk'] ?? null;
                $hasPk = is_int($pk) || (is_string($pk) && $pk !== '');
                $repaired = $hasPk
                    ? $client->patch($endpoint.$pk.'/', ['attributes' => $attributes])
                    : null;
                if ($repaired === null || ! $repaired->successful()) {
                    Log::warning('authentik.provisioning.attributes_repair_failed', [
                        'status' => $repaired?->status(),
                    ]);
                }
            }

            return ! $requireActive || ($record['is_active'] ?? null) === true ? true : null;
        }

        return false;
    }
}
