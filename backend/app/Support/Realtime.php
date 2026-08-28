<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fire-and-forget realtime delivery.
 *
 * Every broadcast in this app is `ShouldBroadcastNow` — there is no queue
 * worker, so the push to Reverb happens inline, inside the user's request. That
 * meant a Reverb outage surfaced as a 500 on the *action*: a package booking
 * was written to the database, the seat was taken, the agency was notified —
 * and the traveller was told it had failed.
 *
 * Realtime is an enhancement here, never the point of the request. If the
 * socket server can't be reached we log it and carry on; the frontend already
 * polls every 45 seconds as its documented floor (see the Phase 9.5 notes),
 * and this is what makes that promise actually true.
 */
class Realtime
{
    /** Broadcast to everyone on the channel. */
    public static function send(object $event): void
    {
        try {
            broadcast($event);
        } catch (Throwable $e) {
            self::report($event, $e);
        }
    }

    /** Broadcast to everyone except the user who caused it. */
    public static function sendToOthers(object $event): void
    {
        try {
            broadcast($event)->toOthers();
        } catch (Throwable $e) {
            self::report($event, $e);
        }
    }

    private static function report(object $event, Throwable $e): void
    {
        Log::warning('Realtime broadcast failed — clients fall back to polling.', [
            'event' => $event::class,
            'error' => $e->getMessage(),
        ]);
    }
}
