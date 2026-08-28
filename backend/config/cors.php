<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    'paths' => [
    'api/*',
    'sanctum/csrf-cookie',
    'broadcasting/auth',
],

    'allowed_methods' => ['*'],

    /*
     * Auth is Bearer-token only (no cookies), so a permissive origin list isn't
     * the hole it would be for a session app — but there's no reason to answer
     * every site on the internet either. Set CORS_ALLOWED_ORIGINS in production
     * to the app's own origin, comma-separated if you have more than one:
     *
     *   CORS_ALLOWED_ORIGINS=https://mera-musafir.pages.dev
     *
     * Left as '*' when unset, so local dev and the E2E stack keep working.
     */
    'allowed_origins' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', '*'))),
    )),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
