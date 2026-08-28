<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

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
        $this->configureRateLimiting();
    }

    /**
     * Rate limits.
     *
     * Laravel 11 stopped applying a throttle to API routes by default, and this
     * app never added one back — every endpoint, including login, was unlimited.
     * The limiters below are deliberately generous for normal use and tight on
     * the two things worth attacking: guessing passwords and mass-posting.
     */
    private function configureRateLimiting(): void
    {
        // Signed-in users are limited per account, so one busy office behind a
        // single NAT address doesn't throttle everyone in it.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)
            ->by($request->user()?->id ?: $request->ip()));

        // Login is limited inside LoginRequest instead of here, so that a
        // successful sign-in doesn't count against the limit. See the note
        // there — a shared office address would otherwise lock out its own
        // users after five legitimate logins.

        // Account creation is per-IP and per-hour: a real person signs up once.
        RateLimiter::for('register', fn (Request $request) => Limit::perHour(10)->by($request->ip()));

        // Anything that creates content other people see, or costs us storage.
        RateLimiter::for('writes', fn (Request $request) => Limit::perMinute(20)
            ->by($request->user()?->id ?: $request->ip()));

        // Uploads are the expensive one — a 50MB video per request.
        RateLimiter::for('uploads', fn (Request $request) => Limit::perMinute(10)
            ->by($request->user()?->id ?: $request->ip()));

        // Reporting and message requests are abuse vectors in themselves.
        RateLimiter::for('flags', fn (Request $request) => Limit::perHour(30)
            ->by($request->user()?->id ?: $request->ip()));
    }
}
