<?php

namespace App\Services;

use App\Jobs\ReconcileMiniAppAuthentikAccount;
use App\Models\ServiceAccountLink;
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

    public function instanceKey(): string
    {
        return ServiceAccountLink::instanceKey(ServiceConnection::settings('authentik')['base_url']);
    }

    public function queueMiniAppAccount(IdentityLinkResult $result): void
    {
        if ($this->enabled()) {
            ReconcileMiniAppAuthentikAccount::dispatch($result->identity->id, $result->user->id, $this->instanceKey());
        }
    }

    public function reconcileMiniAppUser(User $user, string $expectedInstance): bool
    {
        return $this->resolveUser($user, requireActive: false, create: true, expectedInstance: $expectedInstance);
    }

    private function resolveUser(User $user, bool $requireActive, bool $create, ?string $expectedInstance = null): bool
    {
        $settings = ServiceConnection::settings('authentik');
        $baseUrl = rtrim($settings['base_url'], '/');
        $token = $settings['credentials']['api_token'] ?? '';
        if (! ServiceConnection::validBaseUrl($baseUrl) || $token === '') {
            Log::warning('authentik.provisioning.not_configured');

            return false;
        }

        $endpoint = $baseUrl.'/api/v3/core/users/';
        $username = 'zalo-'.$user->bridge_subject;
        $client = Http::withToken($token)->acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(8);

        try {
            if ($expectedInstance !== null) {
                if ($expectedInstance !== ServiceAccountLink::instanceKey($baseUrl)) {
                    return false;
                }
                $known = $this->verifyMappedUser($client, $baseUrl, $endpoint, $user);
                if ($known !== null) {
                    return $known;
                }
            }

            $existing = $this->findUser($client, $baseUrl, $endpoint, $user, $username, $requireActive);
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
                $pk = $this->accountId($response->json('pk'));
                if ($pk !== null) {
                    ServiceAccountLink::remember($user, 'authentik', $baseUrl, $pk, $username);
                } elseif ($expectedInstance !== null) {
                    return false;
                }

                return ! $requireActive || $response->json('is_active') === true;
            }

            Log::warning('authentik.provisioning.create_failed', ['status' => $response->status()]);

            // A concurrent login may have created the account after the lookup.
            return in_array($response->status(), [400, 409], true)
                && $this->findUser($client, $baseUrl, $endpoint, $user, $username, $requireActive) === true;
        } catch (ConnectionException) {
            Log::warning('authentik.provisioning.connection_failed');

            return false;
        }
    }

    /** Null means that there is no known account at this instance. */
    private function verifyMappedUser(PendingRequest $client, string $baseUrl, string $endpoint, User $user): ?bool
    {
        $link = $user->serviceAccountLinks()->forAccount('authentik', $baseUrl)->first();
        if ($link === null) {
            return null;
        }

        $response = $client->get($endpoint.rawurlencode($link->remote_id).'/');
        if ($response->notFound()) {
            return null;
        }
        if (! $response->ok() || $this->accountId($response->json('pk')) !== $link->remote_id
            || $response->json('attributes.zalo_bridge_sub') !== $user->bridge_subject) {
            Log::warning('authentik.provisioning.mapped_account_unconfirmed', ['status' => $response->status()]);

            return false;
        }

        $username = $response->json('username');
        ServiceAccountLink::remember($user, 'authentik', $baseUrl, $link->remote_id, is_string($username) ? $username : null);

        return true;
    }

    /** Return false for a missing user, true for a matching identity, or null on failure. */
    private function findUser(PendingRequest $client, string $baseUrl, string $endpoint, User $user, string $username, bool $requireActive): ?bool
    {
        $response = $client->get($endpoint, ['search' => $username]);
        $results = $response->json('results');
        if (! $response->ok() || ! is_array($results)) {
            Log::warning('authentik.provisioning.lookup_failed', ['status' => $response->status()]);

            return null;
        }

        $expectedSubject = $user->bridge_subject;
        foreach ($results as $record) {
            if (($record['username'] ?? null) !== $username) {
                continue;
            }

            $attributes = is_array($record['attributes'] ?? null) ? $record['attributes'] : [];
            $storedSubject = $attributes['zalo_bridge_sub'] ?? null;
            $pk = $this->accountId($record['pk'] ?? null);
            if (is_string($storedSubject) && $storedSubject !== '' && $storedSubject !== $expectedSubject) {
                // A different identity already owns this username; never overwrite it.
                return null;
            }

            if ($pk !== null && ServiceAccountLink::forAccount('authentik', $baseUrl)->where('remote_id', $pk)
                ->where('user_id', '!=', $user->id)->exists()) {
                return null;
            }

            if ($storedSubject !== $expectedSubject) {
                $attributes['zalo_bridge_sub'] = $expectedSubject;
                $repaired = $pk !== null
                    ? $client->patch($endpoint.$pk.'/', ['attributes' => $attributes])
                    : null;
                if ($repaired === null || ! $repaired->successful()) {
                    Log::warning('authentik.provisioning.attributes_repair_failed', [
                        'status' => $repaired?->status(),
                    ]);
                } else {
                    $storedSubject = $expectedSubject;
                }
            }

            if ($pk !== null && $storedSubject === $expectedSubject) {
                ServiceAccountLink::remember($user, 'authentik', $baseUrl, $pk, $username);
            }

            return ! $requireActive || ($record['is_active'] ?? null) === true ? true : null;
        }

        return false;
    }

    private function accountId(mixed $id): ?string
    {
        return (is_int($id) || is_string($id)) && preg_match('/\A[1-9][0-9]{0,18}\z/', (string) $id) ? (string) $id : null;
    }
}
