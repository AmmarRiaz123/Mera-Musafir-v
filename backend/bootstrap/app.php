<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Laravel 11 dropped the default API throttle; 'api' is defined in
        // AppServiceProvider. Without it every endpoint — login included — is
        // unlimited.
        $middleware->api(prepend: [
            'throttle:api',
        ]);

        // Suspended accounts are refused on every request, not just at login.
        $middleware->api(append: [
            \App\Http\Middleware\EnsureNotSuspended::class,
        ]);

        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        $middleware->alias([
            'agency.tier' => \App\Http\Middleware\RequireAgencyTier::class,
            'admin'       => \App\Http\Middleware\EnsureAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
