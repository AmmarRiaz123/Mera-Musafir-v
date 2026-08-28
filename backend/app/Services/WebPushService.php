<?php

namespace App\Services;

use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Throwable;

/**
 * Delivers a notification to a user's devices while the app is closed.
 *
 * The third delivery channel. Reverb is instant but needs the app open; the
 * 45-second poll is the floor but also needs the app open. Only this one turns
 * "someone approved your booking" into something a person actually sees — which
 * for a travel app is the difference between a live account and a dead install.
 */
class WebPushService
{
    public function isConfigured(): bool
    {
        return filled(config('webpush.vapid.public_key'))
            && filled(config('webpush.vapid.private_key'));
    }

    /**
     * Send one payload to every device the user has registered.
     *
     * Returns the number of devices reached. Never throws: push is an
     * enhancement layered on top of a notification that is already saved and
     * already visible in the bell.
     */
    public function sendToUser(User $user, array $payload): int
    {
        if (! $this->isConfigured()) {
            return 0;
        }

        $subscriptions = PushSubscription::where('user_id', $user->id)->get();

        if ($subscriptions->isEmpty()) {
            return 0;
        }

        try {
            $webPush = new WebPush([
                'VAPID' => [
                    'subject' => config('webpush.vapid.subject'),
                    'publicKey' => config('webpush.vapid.public_key'),
                    'privateKey' => config('webpush.vapid.private_key'),
                ],
            ], ['TTL' => config('webpush.ttl')]);
        } catch (Throwable $e) {
            Log::warning('Web push could not start — check the VAPID keys.', ['error' => $e->getMessage()]);

            return 0;
        }

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $byEndpoint = $subscriptions->keyBy('endpoint');

        foreach ($subscriptions as $subscription) {
            $webPush->queueNotification(
                Subscription::create([
                    'endpoint' => $subscription->endpoint,
                    'publicKey' => $subscription->p256dh_key,
                    'authToken' => $subscription->auth_token,
                    'contentEncoding' => 'aesgcm',
                ]),
                $body,
            );
        }

        $delivered = 0;

        try {
            foreach ($webPush->flush() as $report) {
                if ($report->isSuccess()) {
                    $delivered++;

                    continue;
                }

                $this->handleFailure($report, $byEndpoint);
            }
        } catch (Throwable $e) {
            Log::warning('Web push delivery failed.', ['error' => $e->getMessage()]);
        }

        return $delivered;
    }

    /**
     * A 404 or 410 means the browser threw the subscription away — the user
     * cleared site data, uninstalled, or revoked permission. Keeping the row
     * would mean pushing to a dead endpoint forever, so it's deleted. Anything
     * else (a rate limit, a provider hiccup) is logged and left alone.
     */
    private function handleFailure($report, $byEndpoint): void
    {
        $endpoint = $report->getEndpoint();

        if ($report->isSubscriptionExpired()) {
            $byEndpoint->get($endpoint)?->delete();

            return;
        }

        Log::info('Web push not delivered.', [
            'endpoint' => $endpoint,
            'reason' => $report->getReason(),
        ]);
    }
}
