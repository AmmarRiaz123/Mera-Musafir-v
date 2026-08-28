<?php

return [
    /*
    | VAPID identifies this server to the push services (FCM, Mozilla, etc.).
    | Generate a pair once with `php artisan webpush:vapid` and put them in
    | .env — the public key also goes to the frontend as VITE_VAPID_PUBLIC_KEY.
    |
    | Rotating these invalidates every existing subscription: browsers would
    | keep pushing to endpoints signed by a key we no longer hold, so every
    | device has to re-subscribe. Treat them as permanent.
    */
    'vapid' => [
        // mailto: or https: — push services use it to contact you about a
        // misbehaving sender rather than silently blocking you.
        'subject' => env('VAPID_SUBJECT', 'mailto:hello@meramusafir.pk'),
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
    ],

    // Seconds a push service should hold a message for a device that's offline.
    // A day: a trip notification is worth delivering late, but not next week.
    'ttl' => (int) env('WEBPUSH_TTL', 86400),
];
