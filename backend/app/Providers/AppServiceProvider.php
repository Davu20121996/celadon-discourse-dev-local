<?php

namespace App\Providers;

use App\Auth\Zalo\HttpZaloProvider;
use App\Auth\Zalo\ZaloProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ZaloProvider::class, HttpZaloProvider::class);
    }

    public function boot(): void
    {
        if (parse_url((string) config('app.url'), PHP_URL_SCHEME) === 'https') {
            URL::forceHttps();
        }

        RateLimiter::for('zalo-oauth', fn (Request $request) => Limit::perMinute(20)->by($request->ip()));
        RateLimiter::for('miniapp', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));
        RateLimiter::for('miniapp-forum', fn (Request $request) => Limit::perMinute(90)->by($request->route()->uri().'|'.$request->ip()));
        RateLimiter::for('miniapp-enrollment', fn (Request $request) => Limit::perMinute(6)->by($request->route()->uri().'|'.$request->ip()));
    }
}
