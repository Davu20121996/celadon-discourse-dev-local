<?php

namespace Tests\Feature;

use App\Models\BackendAdmin;
use App\Models\DiscourseUserContact;
use App\Models\ExternalIdentity;
use App\Models\ForumAccountRequest;
use App\Models\User;
use App\Support\DiscourseConnectPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class DiscourseUserDirectoryTest extends TestCase
{
    use RefreshDatabase;

    private const FORUM = 'https://forum.example.test';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'bridge.mock_mode' => false,
            'bridge.discourse.callback' => self::FORUM.'/session/sso_login',
            'bridge.discourse.secret' => str_repeat('s', 40),
            'services.discourse.base_url' => self::FORUM,
            'services.discourse.api_key' => 'test-api-key',
            'services.discourse.api_username' => 'test-api-user',
            'auth.backend_admin.enabled' => true,
            'auth.backend_admin.email' => 'admin@example.test',
            'auth.backend_admin.password' => 'test-admin-password',
        ]);
        $this->artisan('backend:sync-admin')->assertSuccessful();
        Http::preventStrayRequests();
    }

    public function test_resident_excel_preview_and_group_submission(): void
    {
        $key = hash('sha256', self::FORUM);
        foreach ([12 => '+84912345678', 13 => '0987654321', 14 => '84987654321'] as $id => $phone) {
            DiscourseUserContact::create(['forum_key' => $key, 'discourse_user_id' => $id, 'phone' => $phone]);
        }
        $temp = tempnam(sys_get_temp_dir(), 'res');
        $zip = new \ZipArchive();
        $zip->open($temp, \ZipArchive::OVERWRITE);
        $zip->addFromString('xl/sharedStrings.xml', '<sst><si><t>SĐT</t></si></sst>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>
            <row r="1"><c r="B1" t="s"><v>0</v></c></row>
            <row r="2"><c r="B2" t="inlineStr"><is><t>0912345678</t></is></c></row>
            <row r="3"><c r="B3"><v>912345678</v></c></row>
            <row r="4"><c r="B4" t="inlineStr"><is><t>+84987654321</t></is></c></row>
            <row r="5"><c r="B5"><v>912345679</v></c></row>
            </sheetData></worksheet>');
        $zip->close();
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('phones.xlsx', file_get_contents($temp));
        unlink($temp);
        $this->actingAs(BackendAdmin::sole(), 'backend_admin');
        $path = '/admin/discourse-admins/residents';
        $this->postJson($path.'/preview', ['file' => $file, 'forum_key' => $key])->assertOk()
            ->assertJsonPath('0.id', '12')->assertJsonPath('1.id', '12')
            ->assertJsonPath('2.error', 'Trùng nhiều tài khoản')->assertJsonPath('3.error', 'Không tìm thấy tài khoản');
        Http::assertNothingSent();
        Http::fake([
            '*/admin/users/list/all.json*' => Http::response([
                ['id' => 12, 'username' => 'minh', 'admin' => false],
                ['id' => 15, 'username' => 'lan', 'admin' => false],
            ]),
            '*/groups/cu-dan.json' => Http::response(['group' => ['id' => 42, 'name' => 'cu-dan']]),
            '*/groups/42/members.json' => Http::response(['usernames' => ['minh', 'lan']]),
        ]);
        config(['services.discourse.resident_api_key' => 'resident-key']);
        $this->get('/admin/discourse-admins?tab=residents')->assertOk()->assertSee('resident-file')->assertDontSee('id="users-query"', false);
        $this->post($path, ['forum_key' => $key, 'residents' => ['12', '15']])->assertSessionHas('status');
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && $request->hasHeader('Api-Key', 'resident-key')
            && $request->url() === self::FORUM.'/groups/42/members.json' && $request['user_ids'] === '12,15');
    }

    public function test_resident_denial_identifies_group_and_key_source_without_exposing_secret(): void
    {
        config(['services.discourse.resident_api_key' => '', 'services.discourse.provisioning_api_key' => 'private-test-key']);
        Http::fake([
            '*/admin/users/list/all.json*' => Http::response([['id' => 12, 'username' => 'minh', 'admin' => false]]),
            '*/groups/cu-dan.json' => Http::response(['group' => ['id' => 42, 'name' => 'cu-dan']]),
            '*/groups/42/members.json' => Http::response([], 403),
        ]);
        $this->actingAs(BackendAdmin::sole(), 'backend_admin')->post('/admin/discourse-admins/residents', [
            'forum_key' => hash('sha256', self::FORUM), 'residents' => ['12'],
        ])->assertSessionHasErrors('residents');
        $message = session('errors')->first('residents');
        $this->assertStringContainsString('DISCOURSE_PROVISION_API_KEY', $message);
        $this->assertStringContainsString('id=42', $message);
        $this->assertStringNotContainsString('private-test-key', $message);
        Http::assertSentCount(3);
    }

    public static function directoryResponseShapes(): array
    {
        return ['wrapped directory list' => [true], 'plain directory list' => [false]];
    }

    #[DataProvider('directoryResponseShapes')]
    public function test_miniapp_syncs_visitor_and_requires_separate_phone_consent(bool $wrappedDirectory): void
    {
        config([
            'bridge.discourse.use_miniapp_zalo_session' => true,
            'services.authentik.provision_users' => true,
            'services.authentik.base_url' => 'https://authentik.example.test',
            'services.authentik.provision_token' => 'test-provision-token',
            'services.zalo.app_id' => 'test-shared-app',
            'services.zalo.app_secret' => 'test-shared-secret',
        ]);
        $phone = '84901234567';
        $masked = '••••••567';
        $avatar = 'https://s120-ava-talk.zadn.vn/test-avatar.jpg';
        $account = null;
        $matchingEmail = null;
        $profiles = [];
        $authentik = [];
        Http::fake([
            'https://authentik.example.test/api/v3/core/users/*' => function (Request $request) use (&$authentik) {
                if ($request->method() === 'POST') {
                    $authentik[] = $request->data() + ['is_active' => true];

                    return Http::response(['pk' => 9, 'is_active' => true], 201);
                }

                return Http::response(['results' => $authentik]);
            },
            'https://graph.zalo.me/v2.0/me?fields=id' => Http::response(['id' => 'verified-zalo-user']),
            'https://graph.zalo.me/v2.0/me?fields=id%2Cname%2Cpicture' => Http::response([
                'id' => 'verified-zalo-user', 'name' => 'Tên cư dân', 'picture' => ['data' => ['url' => $avatar]],
            ]),
            'https://graph.zalo.me/v2.0/me/info' => function (Request $request) use ($phone) {
                $this->assertTrue($request->hasHeader('access_token', 'miniapp-test-token'));
                $this->assertTrue($request->hasHeader('secret_key', 'test-shared-secret'));

                if ($request->hasHeader('code', 'empty-phone-token')) {
                    return Http::response(['data' => []]);
                }
                $this->assertTrue($request->hasHeader('code', 'verified-phone-token'));

                return Http::response(['data' => ['number' => $phone]]);
            },
            self::FORUM.'/session/sso' => Http::response('', 302),
            self::FORUM.'/u/by-external/*' => function () use (&$account) {
                return $account === null ? Http::response([], 404) : Http::response(['user' => $account]);
            },
            self::FORUM.'/groups/visitor.json' => Http::response(['group' => ['id' => 9, 'name' => 'Visitor']]),
            self::FORUM.'/groups/9/members.json' => function (Request $request) use (&$account) {
                $this->assertSame('PUT', $request->method());
                $this->assertSame('42', $request['user_ids']);

                return Http::response(['success' => 'OK', 'usernames' => [$account['username']]]);
            },
            self::FORUM.'/admin/users/list/all.json*' => function (Request $request) use (&$account, &$matchingEmail, $wrappedDirectory) {
                parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
                if (! isset($query['email'])) {
                    return Http::response($account === null ? [] : [$account]);
                }
                $this->assertSame('true', $query['show_emails']);
                $users = [['id' => 7, 'email' => $matchingEmail ?? 'another-resident@example.test']];

                return Http::response($wrappedDirectory ? ['users' => $users] : $users);
            },
            self::FORUM.'/admin/users/sync_sso' => function (Request $request) use (&$profiles, &$account) {
                $this->assertSame(hash_hmac('sha256', $request['sso'], config('bridge.discourse.secret')), $request['sig']);
                parse_str(base64_decode($request['sso'], true), $profile);
                $profiles[] = $profile;
                $account ??= ['id' => 42, 'username' => $profile['username'], 'name' => $profile['name'], 'admin' => false];

                return Http::response($account);
            },
        ]);

        $api = '/api/v1/auth/zalo/miniapp';
        $credentials = ['access_token' => 'miniapp-test-token'];
        $forumLaunch = $credentials + ['return_path' => '/t/42'];
        $this->postJson($api.'/session', $credentials + ['include_forum_profile' => true])
            ->assertOk()->assertExactJson(['verified' => true, 'forum_profile_available' => true, 'forum_profile' => null]);
        $this->postJson($api.'/discourse', $forumLaunch)->assertConflict();
        Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), self::FORUM));
        Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), 'https://authentik.example.test'));

        $identity = User::sole()->externalIdentities()->where('app_scope', config('bridge.zalo.miniapp_app_scope'))->sole();
        $identity->forceFill(['phone_encrypted' => $phone, 'phone_verified_at' => now()])->save();
        $this->postJson($api.'/session', $credentials + ['include_forum_profile' => true])->assertOk()
            ->assertJsonMissingPath('zalo_profile')->assertDontSee($masked);

        $matchingEmail = strtoupper(User::sole()->bridge_subject.'@zalo.invalid');
        $this->postJson($api, $credentials + ['forum_profile' => true])->assertConflict()
            ->assertJsonPath('data.forum_profile_synced', false);
        $this->assertDatabaseEmpty('discourse_user_contacts');
        $this->assertSame([], $profiles);
        $matchingEmail = null;

        $this->postJson($api, $credentials + [
            'forum_profile' => true, 'phone_token' => 'onboarding-phone-token', 'avatar' => 'https://untrusted.test/avatar.jpg',
        ])->assertOk()->assertJsonPath('data.forum_profile_synced', true)->assertJsonPath('data.avatar', $avatar)
            ->assertJsonPath('data.authentik_synced', true)->assertJsonPath('data.phone_verified', false)
            ->assertJsonPath('data.phone_shared', false)->assertJsonPath('data.phone_masked', null)->assertDontSee($phone);
        Http::assertNotSent(fn (Request $request) => $request->url() === 'https://graph.zalo.me/v2.0/me/info');
        $this->assertSame('zalo-'.User::sole()->bridge_subject, $authentik[0]['username']);
        $this->postJson($api.'/session', $credentials + ['include_forum_profile' => true])->assertOk()
            ->assertJsonPath('forum_profile.display_name', 'Tên cư dân')->assertJsonPath('forum_profile.avatar', $avatar)
            ->assertJsonPath('forum_profile.phone_verified', false)->assertJsonPath('forum_profile.phone_masked', null);
        $this->assertDatabaseCount('discourse_user_contacts', 1);
        $this->assertCount(1, $profiles);
        $this->assertSame(User::sole()->bridge_subject, $profiles[0]['external_id']);
        $this->assertSame('visitor', $profiles[0]['add_groups']);
        $this->assertSame('Tên cư dân', $profiles[0]['name']);
        $this->assertSame($avatar, $profiles[0]['avatar_url']);
        $this->assertStringNotContainsString($phone, json_encode($profiles[0]));

        $this->postJson($api, $credentials + ['phone_only' => true, 'share_phone' => true, 'phone_token' => 'empty-phone-token'])
            ->assertUnauthorized()->assertJsonPath('error', 'invalid_credentials');
        $callsBeforePhoneConsent = Http::recorded()->count();
        $this->postJson($api, $credentials + ['phone_only' => true])->assertUnprocessable()->assertJsonValidationErrors('phone_token');
        $this->postJson($api, $credentials + ['phone_only' => true, 'phone_token' => 'verified-phone-token'])
            ->assertUnprocessable()->assertJsonValidationErrors('share_phone');
        $this->postJson($api, $credentials + ['forum_profile' => true, 'phone_only' => true, 'phone_token' => 'verified-phone-token'])
            ->assertUnprocessable()->assertJsonValidationErrors('phone_only');
        $this->postJson($api, $credentials + ['phone_only' => true, 'share_phone' => true, 'phone_token' => 'verified-phone-token'])
            ->assertOk()->assertExactJson(['data' => ['phone_verified' => true, 'phone_shared' => true, 'phone_masked' => $masked]])->assertDontSee($phone);
        $this->assertSame([
            'https://graph.zalo.me/v2.0/me?fields=id',
            'https://graph.zalo.me/v2.0/me/info',
        ], Http::recorded()->slice($callsBeforePhoneConsent)->map(fn (array $exchange) => $exchange[0]->url())->values()->all());
        $this->assertSame('Tên cư dân', User::sole()->name);
        $this->postJson($api.'/session', $credentials + ['include_forum_profile' => true])->assertOk()
            ->assertJsonPath('forum_profile.phone_masked', $masked)->assertDontSee($phone);

        $this->postJson($api, $credentials + ['forum_profile' => true])->assertOk()->assertJsonPath('data.phone_verified', true);
        $this->assertCount(1, $authentik);
        $this->assertSame($profiles[0]['external_id'], $profiles[1]['external_id']);
        $this->assertArrayNotHasKey('add_groups', $profiles[1]);
        $this->assertArrayNotHasKey('groups', $profiles[1]);
        $this->assertArrayNotHasKey('username', $profiles[1]);
        $this->assertDatabaseCount('users', 1);

        $this->assertGuest();
        $launchUrl = $this->postJson($api.'/discourse', $forumLaunch)->assertCreated()->json('launch_url');
        $this->assertCount(2, $profiles);
        $this->post('/auth/discourse/miniapp', ['ticket' => parse_url($launchUrl, PHP_URL_FRAGMENT)])
            ->assertRedirect(self::FORUM.'/session/sso?return_path=%2Ft%2F42');
        $callback = self::FORUM.'/session/sso_login';
        $query = DiscourseConnectPayload::sign(['nonce' => 'topic-nonce', 'return_sso_url' => $callback], config('bridge.discourse.secret'));
        $response = $this->get('/auth/discourse?'.http_build_query($query))->assertRedirect();
        $this->assertStringStartsWith($callback.'?', $response->headers->get('Location'));
        $this->assertAuthenticatedAs(User::sole());

        $contact = DiscourseUserContact::sole();
        $this->assertSame($phone, $contact->zaloIdentity->phone_encrypted);
        $this->assertStringNotContainsString($phone, $contact->zaloIdentity->getRawOriginal('phone_encrypted'));
        $this->get('/admin/discourse-admins')->assertRedirect('/admin/login')->assertDontSee($phone);
        $this->actingAs(BackendAdmin::sole(), 'backend_admin')->get('/admin/discourse-admins')->assertOk()
            ->assertSee('Số Zalo đã xác minh')->assertSee($phone)->assertSee($avatar);

        $contact->zaloIdentity->delete();
        $this->get('/admin/discourse-admins')->assertOk()->assertDontSee($phone)->assertDontSee($avatar);
    }

    public function test_missing_visitor_group_creates_a_default_discourse_account(): void
    {
        config([
            'bridge.discourse.use_miniapp_zalo_session' => true,
            'services.authentik.provision_users' => true,
            'services.authentik.base_url' => 'https://authentik.example.test',
            'services.authentik.provision_token' => 'test-provision-token',
            'services.zalo.app_id' => 'test-shared-app',
            'services.zalo.app_secret' => 'test-shared-secret',
        ]);
        $avatar = 'https://s120-ava-talk.zadn.vn/test-avatar.jpg';
        $authentik = [];
        Http::fake([
            'https://authentik.example.test/api/v3/core/users/*' => function (Request $request) use (&$authentik) {
                if ($request->method() === 'POST') {
                    $authentik[] = $request->data() + ['is_active' => true];

                    return Http::response(['pk' => 9, 'is_active' => true], 201);
                }

                return Http::response(['results' => $authentik]);
            },
            'https://graph.zalo.me/v2.0/me?fields=id' => Http::response(['id' => 'verified-zalo-user']),
            'https://graph.zalo.me/v2.0/me?fields=id%2Cname%2Cpicture' => Http::response([
                'id' => 'verified-zalo-user', 'name' => 'Tên cư dân', 'picture' => ['data' => ['url' => $avatar]],
            ]),
            'https://graph.zalo.me/v2.0/me/info' => fn () => Http::response(['data' => ['number' => '84901234567']]),
            self::FORUM.'/session/sso' => Http::response('', 302),
            self::FORUM.'/u/by-external/*' => fn () => Http::response([], 404),
            self::FORUM.'/groups/visitor.json' => Http::response([], 404),
            self::FORUM.'/admin/users/list/all.json*' => fn () => Http::response([]),
            self::FORUM.'/admin/users/sync_sso' => fn () => Http::response(['id' => 42, 'username' => 'default-zalo-user', 'name' => 'Tên cư dân', 'admin' => false]),
        ]);

        $this->postJson('/api/v1/auth/zalo/miniapp', [
            'access_token' => 'miniapp-test-token',
            'forum_profile' => true,
            'phone_token' => 'onboarding-phone-token',
        ])->assertOk()->assertJsonPath('data.forum_profile_synced', true);

        $sync = Http::recorded(fn (Request $request) => $request->url() === self::FORUM.'/admin/users/sync_sso')->sole()[0];
        parse_str(base64_decode($sync['sso'], true), $profile);
        $this->assertArrayNotHasKey('add_groups', $profile);
    }

    public function test_directory_reads_all_user_pages_with_search_and_uses_saved_api_credentials(): void
    {
        $users = array_map(fn (int $id) => ['id' => $id, 'username' => 'resident-'.$id, 'admin' => $id === 1], range(1, 100));
        $laterUsers = [
            ['id' => 101, 'username' => 'another-resident', 'name' => 'Hiếu Trần', 'admin' => false, 'email' => 'private@example.test', 'active' => false],
            ['id' => -1, 'username' => 'system', 'admin' => true],
        ];
        Http::fake([self::FORUM.'/admin/users/list/all.json*' => fn (Request $request) => Http::response(
            $request['page'] === 1 ? $users : $laterUsers,
        )]);

        $this->get('/admin/discourse-admins')->assertRedirect('/admin/login');
        Http::assertNothingSent();
        $this->actingAs(BackendAdmin::sole(), 'backend_admin');
        $this->get('/admin/discourse-admins')->assertOk()->assertSee('102 tài khoản')->assertSee('Trang sau')
            ->assertDontSee('resident-file')->assertSee('Ghi chú quyền thao tác')->assertSee('của nhóm trong từng chuyên mục')
            ->assertSee('@resident-25')->assertDontSee('@resident-26');
        $this->get('/admin/discourse-admins?users_page=5')->assertOk()
            ->assertSee('Cấp quyền Admin cho another-resident')->assertSee('Trang trước')->assertDontSee('private@example.test')
            ->assertSee('@system')->assertSee('Chỉ xem')->assertDontSee('contact-phone--1');
        $this->get('/admin/discourse-admins?users_query=Hieu%20Tran')->assertOk()
            ->assertSee('1 tài khoản')->assertSee('Hiếu Trần')->assertSee('@another-resident')->assertSee('Chưa kích hoạt')
            ->assertDontSee('@resident-1')->assertDontSee('private@example.test');
        $this->get('/admin/discourse-admins?users_query=%40another-resident')->assertOk()->assertSee('Hiếu Trần');

        Http::assertSent(fn (Request $request) => $request['page'] === 2 && ! isset($request['filter'])
            && $request['show_emails'] === 'false' && $request->hasHeader('Api-Key', 'test-api-key')
            && $request->hasHeader('Api-Username', 'test-api-user'));
    }

    public function test_an_admin_can_queue_a_refresh_for_a_consented_zalo_account(): void
    {
        config(['bridge.discourse.provision_via_api' => true]);
        Http::fake([
            self::FORUM.'/admin/users/42.json' => Http::response($this->resident()),
            self::FORUM.'/admin/users/list/all.json*' => Http::response([$this->resident()]),
        ]);
        $user = User::factory()->create();
        $identity = ExternalIdentity::create(['user_id' => $user->id, 'provider' => 'zalo',
            'app_scope' => config('bridge.zalo.miniapp_app_scope'), 'external_subject' => 'resident-zalo']);
        $forumKey = hash('sha256', self::FORUM);
        DiscourseUserContact::create(['forum_key' => $forumKey, 'discourse_user_id' => '42', 'zalo_identity_id' => $identity->id]);
        $path = '/admin/discourse-admins/users/42/sync-profile';
        $form = ['forum_key' => $forumKey, 'username' => 'resident'];

        $this->post($path, $form)->assertRedirect('/admin/login');
        $this->actingAs(BackendAdmin::sole(), 'backend_admin');
        $this->post($path, $form)->assertSessionHasErrors('directory_user');
        $this->assertDatabaseEmpty('jobs');
        $identity->forceFill(['forum_profile_synced_at' => now()])->save();
        $this->get('/admin/discourse-admins')->assertOk()->assertSee('Đồng bộ tên và ảnh');
        $this->post($path, $form)->assertSessionHas('status');
        $this->post($path, $form)->assertSessionHas('status');
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseHas('jobs', ['queue' => ForumAccountRequest::QUEUE]);
        $this->assertDatabaseHas('forum_account_requests', ['external_identity_id' => $identity->id, 'forum_key' => $forumKey]);
    }

    public function test_a_contact_phone_is_encrypted_and_cannot_be_saved_to_a_stale_target(): void
    {
        Http::fake([
            self::FORUM.'/admin/users/42.json' => Http::response($this->resident(true)),
            self::FORUM.'/admin/users/list/all.json*' => Http::response([$this->resident(true)]),
        ]);
        $route = '/admin/discourse-admins/users/42/phone';
        $data = $this->target() + ['discourse_contact_phone' => '+84 900 000 123'];
        $this->post($route, $data)->assertRedirect('/admin/login');

        $this->actingAs(BackendAdmin::sole(), 'backend_admin');
        $this->post($route, ['forum_key' => hash('sha256', 'https://wrong.example.test')] + $data)
            ->assertSessionHasErrors('directory_user');
        Http::assertNothingSent();
        $this->post($route, ['username' => 'changed-user'] + $data)->assertSessionHasErrors('directory_user');
        $this->assertDatabaseEmpty('discourse_user_contacts');

        $this->post($route, $data)->assertSessionHas('status', 'Đã lưu số điện thoại liên hệ.');
        $this->assertSame('+84900000123', DiscourseUserContact::sole()->phone);
        $this->assertNotSame('+84900000123', DB::table('discourse_user_contacts')->value('phone'));
        $this->get('/admin/discourse-admins')->assertOk()->assertSee('Sửa số điện thoại')->assertSee('+84900000123');
        $this->assertDatabaseEmpty('external_identities');
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET' || str_contains($request->url(), '900000123'));

        $this->post($route, ['discourse_contact_phone' => ''] + $data)->assertSessionHas('status', 'Đã xóa số điện thoại liên hệ.');
        $this->assertDatabaseEmpty('discourse_user_contacts');
    }

    public function test_native_grant_respects_confirmation_and_checks_real_admin_status(): void
    {
        Http::fake([
            self::FORUM.'/admin/users/42.json' => Http::sequence()
                ->push($this->resident())->push($this->resident())->push($this->resident())->push($this->resident(true)),
            self::FORUM.'/admin/users/42/grant_admin.json' => Http::sequence()
                ->push(['success' => 'OK', 'email_confirmation_required' => true])
                ->push(['second_factor_challenge_nonce' => 'test-challenge'], 403)->push(['success' => 'OK']),
        ]);
        $route = '/admin/discourse-admins/users/42/grant';
        $this->actingAs(BackendAdmin::sole(), 'backend_admin');
        $this->post($route, $this->target())->assertSessionHas('status', 'Discourse yêu cầu quản trị viên xác nhận qua email trước khi cấp quyền.');
        $this->post($route, $this->target())->assertSessionHas('status', 'Discourse yêu cầu xác minh hai bước. Mở hồ sơ quản trị tài khoản trên diễn đàn để hoàn tất.');
        $this->post($route, $this->target())->assertSessionHas('status', 'Đã cấp quyền Quản trị viên trên Discourse.');
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && $request->url() === self::FORUM.'/admin/users/42/grant_admin.json');
    }

    public function test_a_zalo_web_account_is_granted_via_the_existing_authentik_policy(): void
    {
        config([
            'services.authentik.base_url' => 'https://authentik.example.test',
            'services.authentik.provision_users' => true,
            'services.authentik.web.enabled' => true,
            'services.authentik.web.client_id' => 'test-client',
            'services.authentik.web.client_secret' => 'test-client-secret',
            'services.authentik.web.signing_key' => base64_encode('test-public-key'),
        ]);
        $member = User::factory()->create(['bridge_subject' => (string) Str::uuid()]);
        $member->externalIdentities()->create([
            'provider' => 'zalo', 'app_scope' => config('bridge.zalo.web_app_scope'), 'external_subject' => 'web-resident',
        ]);
        Http::fake([self::FORUM.'/admin/users/42.json' => Http::response($this->resident() + [
            'single_sign_on_record' => ['external_id' => $member->bridge_subject],
        ])]);

        $this->actingAs(BackendAdmin::sole(), 'backend_admin');
        $this->post('/admin/discourse-admins/users/42/grant', $this->target())->assertSessionHas('status');
        $this->assertDatabaseHas('discourse_admin_roles', [
            'user_id' => $member->id, 'forum_callback' => self::FORUM.'/session/sso_login', 'enabled' => true,
        ]);
        Http::assertSentCount(1);
    }

    public function test_admin_provisions_an_existing_authentik_zalo_identity_once_without_granting_admin(): void
    {
        config([
            'services.authentik.base_url' => 'https://authentik.example.test',
            'services.authentik.provision_token' => 'authentik-api-token',
        ]);
        $subject = (string) Str::uuid();
        $username = 'zalo_'.substr(hash('sha256', $subject), 0, 14);
        $member = User::factory()->unverified()->create(['bridge_subject' => $subject, 'name' => 'Hiếu Trần']);
        $member->externalIdentities()->create([
            'provider' => 'zalo', 'app_scope' => config('bridge.zalo.miniapp_app_scope'), 'external_subject' => 'miniapp-resident',
        ]);
        $authentikAccount = [
            'username' => 'zalo-'.$subject, 'is_active' => true, 'attributes' => ['zalo_bridge_sub' => $subject],
        ];
        Http::fake([
            'https://authentik.example.test/api/v3/core/users/*' => Http::sequence()
                ->push(['results' => [['is_active' => false] + $authentikAccount]])
                ->push(['results' => [$authentikAccount]])->push(['results' => [$authentikAccount]]),
            self::FORUM.'/u/by-external/'.$subject.'.json' => Http::sequence()
                ->push([], 404)->push(['user' => ['username' => $username]]),
            self::FORUM.'/admin/users/list/all.json*' => Http::response([]),
            self::FORUM.'/admin/users/sync_sso' => Http::response(['id' => 101, 'username' => $username]),
        ]);
        $route = '/admin/discourse-admins/provision';
        $input = ['authentik_account' => $authentikAccount['username']];

        $this->post($route, $input)->assertRedirect('/admin/login');
        Http::assertNothingSent();
        $this->actingAs(BackendAdmin::sole(), 'backend_admin');
        $this->post($route, $input)->assertSessionHasErrors('authentik_account');
        Http::assertSentCount(1);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->post($route, $input)->assertRedirect(route('admin.discourse-admins', ['users_query' => '@'.$username]))
                ->assertSessionHas('status', 'Tài khoản diễn đàn đã sẵn sàng.');
        }

        $sync = Http::recorded(fn (Request $request) => $request->url() === self::FORUM.'/admin/users/sync_sso')->sole()[0];
        $this->assertTrue($sync->hasHeader('Api-Key', 'test-api-key'));
        $this->assertSame(hash_hmac('sha256', $sync['sso'], str_repeat('s', 40)), $sync['sig']);
        parse_str(base64_decode($sync['sso'], true), $profile);
        $this->assertSame([
            'external_id' => $subject, 'email' => $subject.'@zalo.invalid', 'name' => 'Hiếu Trần',
            'require_activation' => 'false', 'username' => $username,
        ], $profile);
        $this->assertDatabaseEmpty('discourse_admin_roles');
    }

    private function target(): array
    {
        return ['forum_key' => hash('sha256', self::FORUM), 'username' => 'resident'];
    }

    private function resident(bool $admin = false): array
    {
        return ['id' => 42, 'username' => 'resident', 'admin' => $admin, 'can_grant_admin' => true];
    }
}
