<?php

namespace App\QaCenter;

use Illuminate\Support\ServiceProvider;

final class QaServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Migrations');
        $this->loadViewsFrom(resource_path('QaCenter/views'), 'qa');
    }
}
