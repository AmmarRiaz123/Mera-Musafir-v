<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Response hardening headers.
 *
 * This API only ever answers with JSON, which limits the blast radius of most
 * browser-side attacks — but an uploaded file served back from /storage is a
 * different matter, and a stray HTML error page shouldn't be framable either.
 * These are cheap and belong on every response.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Stop browsers guessing that an uploaded .jpg is really HTML/JS —
        // the classic way user uploads turn into stored XSS.
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        // Nothing here is meant to be embedded in someone else's page.
        $response->headers->set('X-Frame-Options', 'DENY');

        // Don't leak our URLs (which contain ids) to third-party sites.
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        // This is a JSON API; it never needs the camera, mic or geolocation.
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        // HSTS only over real TLS. Setting it in local dev would pin the
        // browser to https://localhost and break the dev server.
        if ($request->secure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }
}
