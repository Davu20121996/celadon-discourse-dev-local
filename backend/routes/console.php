<?php

use App\Models\BackendAdmin;
use App\Models\ForumAccountRequest;
use App\Models\ForumInteraction;
use App\Services\DiscourseEmojiCatalog;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('forum:prune-interactions', function (): void {
    $cutoff = now()->subDays(3);
    ForumInteraction::query()->where('finished_at', '<=', $cutoff)->delete();
    ForumAccountRequest::query()->where('finished_at', '<=', $cutoff)->delete();
    DB::table('failed_jobs')->whereIn('queue', [ForumInteraction::QUEUE, ForumAccountRequest::QUEUE])
        ->where('failed_at', '<=', $cutoff)->delete();
})->purpose('Remove finalized forum logs after three days');

Schedule::command('forum:prune-interactions')->hourly()->withoutOverlapping();

Artisan::command('forum:sync-emojis {--if-due}', function (DiscourseEmojiCatalog $catalog): int {
    try {
        $count = $catalog->sync($this->option('if-due'));
    } catch (Throwable $error) {
        $this->error('Đồng bộ emoji thất bại. '.$error->getMessage());

        return 1;
    }
    if ($count !== null) {
        $this->info("Đã đồng bộ {$count} emoji.");
    }

    return 0;
})->purpose('Đồng bộ emoji từ Discourse cho Mini App');

Schedule::command('forum:sync-emojis --if-due')->everyMinute()->withoutOverlapping(2);

Artisan::command('forum:check-review {discourse_user_id : ID of the linked Discourse reviewer}', function (
    \App\Services\DiscourseUserDirectory $directory, \App\Services\DiscoursePublicReader $reader
): int {
    $id = \App\Services\DiscoursePublicReader::id($this->argument('discourse_user_id'));
    if ($id === null) {
        $this->error('Specify a valid Discourse user ID, not a MiniCRM user ID.');
        return 1;
    }
    try {
        $settings = \App\Services\DiscourseMiniAppSettings::current();
        $path = $settings['categories']['review'] ?? null;
        if ($path === null) {
            $this->error('Review category not configured. Check DISCOURSE_MINIAPP_REVIEW_CATEGORY_PATH.');
            return 1;
        }
        $account = $directory->findUser($id);
        if ($account === null || ($account['active'] ?? false) !== true) {
            $this->error('Discourse reviewer not found or inactive.');
            return 1;
        }
        $this->line('Review path: '.$path);
        $this->line('Discourse user ID: '.$id);
        // Use the same actor-scoped reader and category filtering as Zalo.
        $member = $reader->forMember($settings['base_url'], $account, $directory);
        $controller = new \App\Http\Controllers\PublicForumController($member, new \App\Services\PublicForumContent($member));
        $response = $controller->category(\Illuminate\Http\Request::create('/', 'GET'), 'review');
        $count = count($response->getData(true)['topics'] ?? []);
        $this->info('Review category read OK. Visible topics on first page: '.$count.'.');
        $this->line('No content, credentials or permissions were changed.');
        return 0;
    } catch (\App\Exceptions\DiscourseApiAccessDenied $error) {
        $this->error('Discourse directory API denied access. Check directory configuration.');
    } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error) {
        $status = $error->getStatusCode();
        $this->error(in_array($status, [403, 404], true)
            ? 'Review category access denied or path not found. Check the linked reviewer\'s View permission and API scope.'
            : 'Review check failed (HTTP '.$status.'). Check backend connection.');
    } catch (Throwable $error) {
        $this->error('Review check failed. Check backend configuration.');
    }
    return 1;
})->purpose('Check review category access as the selected Discourse user without changing permissions');

Artisan::command('forum:check-review-api', function (): int {
    try {
        $settings = \App\Services\DiscourseMiniAppSettings::current();
        if (($settings['categories']['review'] ?? null) !== \App\Services\DiscourseReviewReader::CATEGORY_PATH) {
            $this->error('Review API disabled or incomplete. Check the category path, API key and username.');
            return 1;
        }
        $reader = app(\App\Services\DiscoursePublicReader::class);
        $controller = new \App\Http\Controllers\PublicForumController($reader, new \App\Services\PublicForumContent($reader));
        $response = $controller->category(\Illuminate\Http\Request::create('/', 'GET', ['review_preview' => 1]), 'review');
        $this->info('Review API OK. Visible topics: '.count($response->getData(true)['topics'] ?? []).'.');
        return 0;
    } catch (Throwable) {
        $this->error('Review API failed. Check the dedicated account, API scope and category View permission.');
        return 1;
    }
})->purpose('Check the dedicated MiniApp Review read-only API without printing credentials');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('backend:sync-admin', function (): int {
    if (! config('auth.backend_admin.enabled')) {
        return 0;
    }

    $email = Str::lower(trim((string) config('auth.backend_admin.email')));
    $password = (string) config('auth.backend_admin.password');
    if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254
        || strlen($password) < 16 || strlen($password) > 72) {
        $this->error('Set BACKEND_ADMIN_EMAIL and a 16–72 byte BACKEND_ADMIN_PASSWORD.');

        return 1;
    }

    $admin = BackendAdmin::find(1) ?? new BackendAdmin;
    $admin->id = 1;
    $admin->email = $email;
    if (! $admin->exists || ! Hash::check($password, $admin->password)) {
        $admin->password = $password;
    }

    if ($admin->isDirty()) {
        $admin->save();
    }

    $this->info('Backend administrator is ready.');

    return 0;
})->purpose('Create or synchronize the backend administrator from environment configuration');

Artisan::command('minicrm:sync-glpi', function (): void {
    \App\MiniCrm\Services\ServiceRequests::expireInvitations();
    $this->info('Synced '.\App\MiniCrm\Services\ServiceRequests::sync().' MiniCRM requests.');
})->purpose('Sync MiniCRM service requests to GLPI');
Schedule::command('minicrm:sync-glpi')->everyMinute()->withoutOverlapping(10);

Artisan::command('minicrm:check-glpi', function (): int {
    try {
        $client = \App\Services\GlpiClient::configured();
        $user = $client->authenticatedUserId((int) config('minicrm.glpi_approver_id'));
        $client->getItems('Ticket', 0, 1);
        $this->info('GLPI REST login and Ticket read OK. API user ID: '.$user);
        $this->line('Configured entity ID: '.(int) config('minicrm.glpi_entity_id'));
        $this->line('MiniCRM GLPI enabled: '.(config('minicrm.glpi_enabled') ? 'yes' : 'no'));
        $this->line('No ticket or approval was created.');
        return 0;
    } catch (\App\Services\GlpiApiException $error) {
        $this->error($error->getMessage());
        return 1;
    } catch (Throwable $error) {
        $this->error('GLPI check failed. Check backend configuration.');
        return 1;
    }
})->purpose('Check the configured GLPI token identity and Ticket read access without creating data');

Artisan::command('minicrm:check-glpi-apartments', function (): int {
    $this->line('API mode: '.(config('services.glpi.api_version')==='v2'?'High-Level':'Legacy'));
    $this->line('Configured entity ID: '.(int) config('minicrm.glpi_entity_id'));
    $profile=(string) config('services.glpi.hl_profile_id', '');
    $this->line('Configured High-Level profile: '.($profile===''?'default':(preg_match('/\A[1-9][0-9]{0,9}\z/',$profile)?$profile:'invalid')));
    try {
        $client=\App\Services\GlpiClient::configured();
        $page=$client->apartmentAssetPage(\App\MiniCrm\Services\GlpiAssetSchema::TYPES['apartment'],0,1);
        $this->info('Apartment read OK. Returned '.count($page['rows']).' item(s) without creating or displaying data.');
        return 0;
    } catch (\App\Services\GlpiApiException $error) {
        $this->error($error->getMessage());
        return 1;
    } catch (Throwable) {
        $this->error('GLPI apartment check failed. Check backend configuration.');
        return 1;
    }
})->purpose('Read up to one configured GLPI apartment without importing or displaying resident data');

Artisan::command('minicrm:reconcile-glpi {reference} {--ticket=} {--approval=} {--retry : Confirm manually no remote item was created}', function (): int {
    $q = \App\MiniCrm\Services\Crm::table('service_requests')->where('reference',$this->argument('reference'));
    $row = $q->first();
    if (!$row || !in_array($row->sync_status,['working','uncertain_create_ticket','uncertain_create_approval','failed_create_ticket','failed_create_approval'],true)) {
        $this->error('Request is not awaiting reconciliation.');
        return 1;
    }
    if (\App\MiniCrm\Services\ServiceRequests::isLocalMembershipRequest($row)) {
        $this->error('Membership invitation/addition is now local only. No GLPI reconciliation.');
        return 1;
    }
    $client = \App\Services\GlpiClient::configured();
    $changes = [];
    if ($this->option('ticket')) {
        $id = (int) $this->option('ticket');
        $ticket = $client->getItem('Ticket',$id);
        if (($ticket['name'] ?? '') !== \App\MiniCrm\Services\ServiceRequests::title($row) || ($row->ticket_id && $row->ticket_id != $id)) {
            $this->error('Ticket does not match request reference.');
            return 1;
        }
        $changes['ticket_id'] = $id;
    }
    if ($this->option('approval')) {
        $id = (int) $this->option('approval');
        $approval = $client->getItem('TicketValidation',$id);
        $approver = (int) config('minicrm.glpi_approver_id') ?: $client->authenticatedUserId();
        if ((int)($approval['tickets_id'] ?? 0) !== (int)($changes['ticket_id'] ?? $row->ticket_id) || (int)($approval['items_id_target'] ?? $approval['users_id_validate'] ?? 0) !== $approver) {
            $this->error('Approval does not match ticket and approver.');
            return 1;
        }
        $changes['approval_id'] = $id;
    }
    if ($row->sync_status === 'uncertain_create_approval' && !isset($changes['approval_id']) && !$this->option('retry')) {
        $this->error('Specify the existing approval ID or confirm manually that GLPI did not create it.');
        return 1;
    }
    if (!$changes && !$this->option('retry')) {
        $this->error('Specify existing remote IDs or --retry only after checking GLPI manually.');
        return 1;
    }
    $q->where('sync_status',$row->sync_status)->update($changes + ['sync_status'=>'queued','sync_error'=>null,'updated_at'=>now()]);
    $this->info('Request queued for synchronization.');
    return 0;
})->purpose('Reconcile a GLPI request after an ambiguous remote POST');

Artisan::command('helpdesk:sync-glpi {--limit=20}', function (): int {
    if (!config('helpdesk.enabled')) { $this->warn('Helpdesk disabled.'); return 0; }
    $client = \App\Services\GlpiClient::configured();
    try { $client->check(); }
    catch (\App\Services\GlpiApiException $e) { $this->error($e->getMessage()); return 1; }
    $rows = \Illuminate\Support\Facades\DB::table('helpdesk_tickets')
        ->whereNull('deleted_at')
        ->where(function ($q) {
            $q->whereNotNull('glpi_id')->orWhere(function ($q) {
                $q->whereIn('sync_state',['working','uncertain'])->where('updated_at','<',now()->subMinutes(2));
            });
        })->orderByRaw('CASE WHEN checked_at IS NULL THEN 0 ELSE 1 END')
        ->orderBy('checked_at')->orderBy('updated_at')->limit(max(1,min(100,(int)$this->option('limit'))))->get();
    $count = 0;
    foreach ($rows as $row) {
        if (\App\Helpdesk\Controller::refresh($row,$client)) $count++;
        // Rotate failures too; this is a read-only reconciliation, never POST again.
        \Illuminate\Support\Facades\DB::table('helpdesk_tickets')->where('id',$row->id)->update(['checked_at'=>now()]);
    }
    $this->info("Refreshed {$count} Helpdesk tickets.");
    $business=\App\Helpdesk\RequestFeed::refreshBusinessSla($client,max(1,min(100,(int)$this->option('limit'))));
    $this->info("Refreshed SLA for {$business} business requests.");
    return 0;
})->purpose('Read GLPI ticket state and reconcile uncertain creates without issuing new tickets');

\Illuminate\Support\Facades\Schedule::command('helpdesk:sync-glpi')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('helpdesk:check-glpi {--subject= : Exact local bridge_subject for a provisioned resident}', function (): int {
    $client = \App\Services\GlpiClient::configured();
    try {
        $client->check();
        $this->info('GLPI connection OK.');
        foreach (['incident','request'] as $kind) {
            foreach (\App\Helpdesk\Categories::all($kind) as $entry) {
                if (!$entry['is_active']) continue;
                $id=$entry['glpi_id']; $label=$entry['label'];
                if (!$id) { $this->info("$kind local category: $label (GLPI general)"); continue; }
                $category = $client->getItem('ITILCategory',(int)$id);
                $flag = $kind === 'incident' ? 'is_incident' : 'is_request';
                if (empty($category[$flag])) { $this->error("Category #$id is not available for $kind."); return 1; }
                $this->info("$kind category #$id: ".($category['completename'] ?? $label));
            }
        }
        if ($subject = $this->option('subject')) {
            if (!preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/',$subject) || !$client->helpdeskRequester('zalo-'.$subject)) {
                $this->error('No unique active GLPI identity.'); return 1;
            }
            $this->info('Resident GLPI identity verified.');
        }
        return 0;
    } catch (\App\Services\GlpiApiException $e) { $this->error($e->getMessage()); return 1; }
})->purpose('Read-only Helpdesk connection, catalog and identity check');
