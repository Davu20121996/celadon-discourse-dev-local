<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_root_redirects_to_the_diamond_alnata_plus_homepage(): void
    {
        $this->get('/')->assertRedirect('/diamond-alnata-plus');

        foreach (['/diamond-alnata-plus', '/diamond-alnata-plus/'] as $path) {
            $this->get($path)->assertOk()
                ->assertSee('Diamond Alnata Plus')
                ->assertSee('/diamond-alnata-plus/assets/logo-a6a-trans.png', false);
        }
    }

    public function test_login_page_shows_the_resident_introduction(): void
    {
        config(['auth.backend_admin.enabled' => true]);

        $this->get('/login')->assertOk()
            ->assertSee('Cộng đồng Diamond A6')
            ->assertSee('href="/diamond-welcome.css"', false)
            ->assertSee('zalo-platform-site-verification')
            ->assertDontSee('/admin/login')
            ->assertDontSee('/auth/zalo/redirect')
            ->assertDontSee('Tiếp tục với Zalo');
    }
}
