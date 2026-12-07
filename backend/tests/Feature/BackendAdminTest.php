<?php

namespace Tests\Feature;

use App\Models\BackendAdmin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BackendAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_backend_admin_sync_and_login_are_separate_from_the_zalo_session(): void
    {
        $email = 'admin@zalo-bridge.test';
        $password = 'test-password-for-the-bridge';
        config([
            'auth.backend_admin.enabled' => true,
            'auth.backend_admin.email' => $email,
            'auth.backend_admin.password' => $password,
        ]);

        User::factory()->create(['email' => $email]);
        $this->artisan('backend:sync-admin')->assertSuccessful();
        $hash = BackendAdmin::sole()->password;
        $this->assertNotSame($password, $hash);
        $this->assertTrue(Hash::check($password, $hash));
        $this->artisan('backend:sync-admin')->assertSuccessful();
        $this->assertSame($hash, BackendAdmin::sole()->password);

        $this->get('/admin/login')->assertOk()
            ->assertSee('href="/backend-admin.css"', false)
            ->assertSee('type="password"', false);
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->post('/admin/login', ['email' => $email, 'password' => 'incorrect'])
            ->assertSessionHasErrors('email');
        $this->post('/admin/login', ['email' => $email, 'password' => $password])->assertRedirect('/admin');
        $this->get('/admin')->assertOk()->assertSee($email)->assertHeader('Cache-Control', 'no-store, private');
        config(['app.url' => 'https://miniapp.example.com']);
        $this->get('/admin')->assertOk()
            ->assertSee('https://miniapp.example.com/api/v1/zalo/webhook')
            ->assertSee('https://miniapp.example.com/dieu-khoan-su-dung');
        $this->get('/me')->assertRedirect(route('auth.zalo.redirect'));
        $this->post('/admin/logout')->assertRedirect('/admin/login');
        $this->assertGuest('backend_admin');

        $newPassword = 'updated-password-for-the-bridge';
        config(['auth.backend_admin.password' => $newPassword]);
        $this->artisan('backend:sync-admin')->assertSuccessful();
        $this->assertFalse(Hash::check($password, BackendAdmin::sole()->password));
        $this->assertTrue(Hash::check($newPassword, BackendAdmin::sole()->password));

        config(['auth.backend_admin.enabled' => false]);
        $this->get('/admin/login')->assertNotFound();
    }
}
