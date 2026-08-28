<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\WebPushService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Pushes one notification to one user's devices, off the request.
 *
 * Queued deliberately. Web push is an HTTP round trip per device to Google's or
 * Mozilla's servers; doing that inline would add their latency to every action
 * that notifies someone, and would re-create in a new place the bug Phase 12
 * fixed — an outside service being able to slow down or break a write.
 *
 * Needs a queue worker. Production runs one under supervisor (see
 * deploy/supervisor/queue.conf); locally, run `php artisan queue:work` if you
 * want to see pushes arrive.
 */
class SendPushNotification implements ShouldQueue
{
    use Queueable;

    /** Push services have bad days; don't retry into a storm. */
    public $tries = 3;

    public $backoff = [10, 60];

    public function __construct(
        private readonly int $userId,
        private readonly array $payload,
    ) {}

    public function handle(WebPushService $push): void
    {
        $user = User::find($this->userId);

        // Deleted, or suspended since the notification was created — either way
        // there is nobody who should get a buzz on their phone.
        if (! $user || $user->is_blocked) {
            return;
        }

        $push->sendToUser($user, $this->payload);
    }
}
