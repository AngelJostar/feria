<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        RateLimiter::for('feria-access', function (Request $request): array {
            $username = $request->input('username');
            $identity = is_string($username) ? strtolower(ltrim(trim($username), '@')) : '';

            return [
                Limit::perMinute(30)->by('ip:'.$request->ip()),
                Limit::perMinutes(10, 10)->by('account:'.hash('sha256', $identity.'|'.$request->ip())),
            ];
        });
    }
}
