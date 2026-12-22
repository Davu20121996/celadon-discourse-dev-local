<?php

namespace App\MiniCrm;

use Illuminate\Support\ServiceProvider;

final class MiniCrmServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Migrations');
        // UI shells live in backend/resources/MiniCrm/views (see ui-routes.php).
        $this->loadViewsFrom(__DIR__.'/../../resources/MiniCrm/views', 'minicrm');
    }
}
