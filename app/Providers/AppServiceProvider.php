<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Cache\RateLimiting\Limit;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
         RateLimiter::for('webhook', function (Request $request) {
        $id = $request->input('webhook_key');

        $key = $request->ip() . ':' . ($id ?? 'no-id');
    \Log::info('Rate Limit Attempt', [
        'key' => $key,
        'attempts' => RateLimiter::attempts($key),
        'ip' => $request->ip(),
        'webhook_key' => $id
    ]);
        return Limit::perMinute(1)->by($key);
    });
    }
}
