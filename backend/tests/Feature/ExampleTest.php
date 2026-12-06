<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_public_pages_show_the_resident_introduction(): void
    {
        config(['auth.backend_admin.enabled' => true]);

        foreach (['/', '/login'] as $path) {
            $this->get($path)->assertOk()
                ->assertSee('Cộng đồng Diamond A6')
                ->assertSee('href="/diamond-welcome.css"', false)
                ->assertSee('zalo-platform-site-verification')
                ->assertDontSee('/admin/login')
                ->assertDontSee('/auth/zalo/redirect')
                ->assertDontSee('Tiếp tục với Zalo');
        }
    }
}
