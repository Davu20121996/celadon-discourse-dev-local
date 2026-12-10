<?php

use App\Models\BackendAdmin;
use App\Models\ForumAccountRequest;
use App\Models\ForumInteraction;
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
