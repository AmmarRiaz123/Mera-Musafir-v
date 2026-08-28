<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PushSubscription;
use App\Services\WebPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Where a browser registers the device it wants notifications on.
 */
class PushSubscriptionController extends Controller
{
    public function __construct(private readonly WebPushService $push) {}

    /**
     * GET /push/key — the public VAPID key the browser needs to subscribe.
     *
     * Public by design: it's the half of the pair that's meant to be handed
     * out. `enabled` lets the client hide the whole feature rather than ask for
     * notification permission and then fail — a permission prompt you can't
     * honour is one the user will never grant twice.
     */
    public function key(): JsonResponse
    {
        return response()->json([
            'data' => [
                'enabled' => $this->push->isConfigured(),
                'public_key' => config('webpush.vapid.public_key'),
            ],
        ]);
    }

    /**
     * POST /push/subscriptions — register (or refresh) this device.
     *
     * Keyed on the endpoint: browsers hand back the same one until the user
     * clears site data, so re-subscribing updates the row rather than piling up
     * duplicates that would each get their own buzz.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'string', 'max:500'],
            'keys.p256dh' => ['required', 'string'],
            'keys.auth' => ['required', 'string'],
        ]);

        $subscription = PushSubscription::updateOrCreate(
            ['endpoint' => $validated['endpoint']],
            [
                'user_id' => $request->user()->id,
                'p256dh_key' => $validated['keys']['p256dh'],
                'auth_token' => $validated['keys']['auth'],
                'user_agent' => substr((string) $request->userAgent(), 0, 255),
            ],
        );

        return response()->json([
            'message' => "You'll get notifications on this device.",
            'data' => ['id' => $subscription->id],
        ], 201);
    }

    /**
     * DELETE /push/subscriptions — stop notifying this device.
     *
     * Scoped to the caller so one account can't unsubscribe another's device by
     * guessing an endpoint.
     */
    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'string', 'max:500'],
        ]);

        PushSubscription::where('user_id', $request->user()->id)
            ->where('endpoint', $validated['endpoint'])
            ->delete();

        return response()->json(['message' => 'Notifications off for this device.']);
    }
}
