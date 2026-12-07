<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ZaloMiniAppWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK = '/api/v1/zalo/webhook';

    private const APP_ID = '1519815886763164419';

    private const SUBJECT = '2836211951173838919';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'auth.backend_admin.enabled' => false,
            'bridge.mock_mode' => false,
            'bridge.zalo.miniapp_app_scope' => 'zalo-miniapp',
            'services.zalo.miniapp_app_id' => self::APP_ID,
            'services.zalo.miniapp_webhook_key' => 'test-key',
        ]);
    }

    public function test_both_urls_work_without_a_login(): void
    {
        $this->get('/dieu-khoan-su-dung')->assertOk()->assertSee('Diamond A6');
        $this->get(self::WEBHOOK)->assertOk()->assertExactJson(['status' => 'ok']);
    }

    public function test_only_a_signed_event_for_this_app_revokes_its_mini_app_identity(): void
    {
        $user = User::factory()->create();
        $identity = $user->externalIdentities()->create([
            'provider' => 'zalo', 'app_scope' => 'zalo-miniapp', 'external_subject' => self::SUBJECT,
        ]);
        $webIdentity = $user->externalIdentities()->create([
            'provider' => 'zalo', 'app_scope' => 'zalo-web', 'external_subject' => self::SUBJECT,
        ]);
        DB::table('miniapp_enrollments')->insert([
            'user_id' => $user->id, 'email' => $user->email, 'code_hash' => str_repeat('a', 64),
            'expires_at' => now()->addMinutes(5)->timestamp,
        ]);
        DB::table('miniapp_identity_links')->insert([
            'external_identity_id' => $identity->id, 'code_hash' => str_repeat('b', 64),
            'expires_at' => now()->addMinutes(5)->timestamp,
        ]);

        $timestamp = now()->getTimestampMs();
        $payload = $this->event($timestamp);
        $this->postJson(self::WEBHOOK, $payload)->assertUnauthorized();
        $this->postJson(self::WEBHOOK, $payload, ['X-ZEvent-Signature' => str_repeat('0', 64)])->assertUnauthorized();
        $this->postJson(self::WEBHOOK, $this->event($timestamp, '999'), $this->signature($timestamp, '999'))->assertOk();
        $this->assertModelExists($identity);

        $this->postJson(self::WEBHOOK, $payload, $this->signature($timestamp))->assertOk();
        $this->postJson(self::WEBHOOK, $payload, $this->signature($timestamp))->assertOk();
        $this->assertModelMissing($identity);
        $this->assertModelExists($webIdentity);
        $this->assertModelExists($user);
        $this->assertDatabaseMissing('miniapp_enrollments', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('miniapp_identity_links', ['external_identity_id' => $identity->id]);
    }

    public function test_old_events_preserve_new_identities_and_current_events_delete_mini_app_only_accounts(): void
    {
        $user = User::factory()->create();
        $identity = $user->externalIdentities()->create([
            'provider' => 'zalo', 'app_scope' => 'zalo-miniapp', 'external_subject' => self::SUBJECT,
        ]);
        $oldTimestamp = now()->subMinute()->getTimestampMs();
        $this->postJson(self::WEBHOOK, $this->event($oldTimestamp), $this->signature($oldTimestamp))->assertOk();
        $this->assertModelExists($identity);

        $timestamp = now()->getTimestampMs();
        $this->postJson(self::WEBHOOK, $this->event($timestamp), $this->signature($timestamp))->assertOk();
        $this->assertModelMissing($identity);
        $this->assertModelMissing($user);
    }

    private function event(int $timestamp, string $appId = self::APP_ID): array
    {
        return ['event' => 'user.revoke.consent', 'userId' => self::SUBJECT, 'timestamp' => $timestamp, 'appId' => $appId];
    }

    private function signature(int $timestamp, string $appId = self::APP_ID): array
    {
        return ['X-ZEvent-Signature' => hash('sha256', $appId.'user.revoke.consent'.$timestamp.self::SUBJECT.'test-key')];
    }
}
