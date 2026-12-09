<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AuthentikUserProvisioning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AuthentikUserProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_existing_authentik_user_without_the_bridge_attribute_is_repaired(): void
    {
        $user = $this->zaloUser();
        $patched = null;
        Http::preventStrayRequests();
        Http::fake([
            'https://authentik.example.test/api/v3/core/users/*' => function (Request $request) use ($user, &$patched) {
                if ($request->method() === 'GET') {
                    return Http::response(['results' => [[
                        'pk' => 7,
                        'username' => 'zalo-'.$user->bridge_subject,
                        'is_active' => true,
                        'attributes' => ['existing' => true],
                    ]]]);
                }

                $this->assertSame('PATCH', $request->method());
                $patched = $request->data();

                return Http::response(['pk' => 7, 'is_active' => true]);
            },
        ]);

        $this->assertTrue(app(AuthentikUserProvisioning::class)->ensureUser($user));
        $this->assertSame([
            'existing' => true,
            'zalo_bridge_sub' => $user->bridge_subject,
        ], $patched['attributes']);
    }

    public function test_an_existing_authentik_user_with_a_different_bridge_subject_is_not_overwritten(): void
    {
        $user = $this->zaloUser();
        Http::preventStrayRequests();
        Http::fake([
            'https://authentik.example.test/api/v3/core/users/*' => Http::response(['results' => [[
                'pk' => 7,
                'username' => 'zalo-'.$user->bridge_subject,
                'is_active' => true,
                'attributes' => ['zalo_bridge_sub' => 'another-subject'],
            ]]]),
        ]);

        $this->assertFalse(app(AuthentikUserProvisioning::class)->ensureUser($user));
        Http::assertNotSent(fn (Request $request) => $request->method() === 'PATCH');
    }

    private function zaloUser(): User
    {
        config([
            'services.authentik.base_url' => 'https://authentik.example.test',
            'services.authentik.provision_users' => true,
            'services.authentik.provision_token' => 'test-provision-token',
        ]);

        return User::factory()->create(['bridge_subject' => (string) \Illuminate\Support\Str::uuid()]);
    }
}
