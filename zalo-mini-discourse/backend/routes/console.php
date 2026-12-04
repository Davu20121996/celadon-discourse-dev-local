<?php

use App\Models\BackendAdmin;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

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
