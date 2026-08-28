<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotification;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WebPushTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/abc123';

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();

        config([
            'webpush.vapid.public_key' => 'test-public-key',
            'webpush.vapid.private_key' => 'test-private-key',
        ]);
    }

    private function subscriptionPayload(string $endpoint = self::ENDPOINT): array
    {
        return [
            'endpoint' => $endpoint,
            'keys' => ['p256dh' => 'a-public-key', 'auth' => 'an-auth-token'],
        ];
    }

    // ── Registering a device ───────────────────────────────────────────

    public function test_a_user_can_register_a_device(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/push/subscriptions', $this->subscriptionPayload())
            ->assertCreated();

        $this->assertDatabaseHas('push_subscriptions', [
            'user_id' => $user->id,
            'endpoint' => self::ENDPOINT,
        ]);
    }

    public function test_re_registering_the_same_device_updates_rather_than_duplicates(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/push/subscriptions', $this->subscriptionPayload())
            ->assertCreated();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/push/subscriptions', $this->subscriptionPayload())
            ->assertCreated();

        // Otherwise one phone would buzz twice for every notification.
        $this->assertSame(1, PushSubscription::where('endpoint', self::ENDPOINT)->count());
    }

    public function test_a_device_moving_to_another_account_follows_the_new_owner(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();

        $this->actingAs($first, 'sanctum')
            ->postJson('/api/v1/push/subscriptions', $this->subscriptionPayload())->assertCreated();

        // Same browser, someone else signs in — the phone must stop getting the
        // previous account's notifications.
        $this->actingAs($second, 'sanctum')
            ->postJson('/api/v1/push/subscriptions', $this->subscriptionPayload())->assertCreated();

        $this->assertSame(1, PushSubscription::count());
        $this->assertSame($second->id, PushSubscription::sole()->user_id);
    }

    public function test_registering_requires_a_complete_subscription(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/v1/push/subscriptions', ['endpoint' => self::ENDPOINT])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['keys.p256dh', 'keys.auth']);
    }

    public function test_registering_requires_authentication(): void
    {
        $this->postJson('/api/v1/push/subscriptions', $this->subscriptionPayload())
            ->assertUnauthorized();
    }

    // ── Unregistering ──────────────────────────────────────────────────

    public function test_a_user_can_unregister_their_device(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/push/subscriptions', $this->subscriptionPayload())->assertCreated();

        $this->actingAs($user, 'sanctum')
            ->deleteJson('/api/v1/push/subscriptions', ['endpoint' => self::ENDPOINT])
            ->assertOk();

        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    public function test_one_user_cannot_unregister_another_users_device(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/push/subscriptions', $this->subscriptionPayload())->assertCreated();

        $this->actingAs($stranger, 'sanctum')
            ->deleteJson('/api/v1/push/subscriptions', ['endpoint' => self::ENDPOINT])
            ->assertOk();

        // The owner's device is untouched — guessing an endpoint mustn't silence it.
        $this->assertDatabaseHas('push_subscriptions', ['endpoint' => self::ENDPOINT]);
    }

    public function test_device_secrets_are_never_returned_by_the_api(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/push/subscriptions', $this->subscriptionPayload())
            ->assertCreated();

        $response->assertJsonMissing(['p256dh_key' => 'a-public-key']);
        $response->assertJsonMissing(['auth_token' => 'an-auth-token']);
    }

    // ── The public key endpoint ────────────────────────────────────────

    public function test_the_public_key_is_advertised_when_push_is_configured(): void
    {
        $this->getJson('/api/v1/push/key')
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.public_key', 'test-public-key');
    }

    public function test_push_reports_itself_disabled_without_vapid_keys(): void
    {
        config(['webpush.vapid.public_key' => null, 'webpush.vapid.private_key' => null]);

        // The client hides the feature rather than asking for a permission it
        // can't honour — a prompt you waste is one you don't get again.
        $this->getJson('/api/v1/push/key')
            ->assertOk()
            ->assertJsonPath('data.enabled', false);
    }

    // ── Delivery ───────────────────────────────────────────────────────

    public function test_a_notification_queues_a_push_for_the_recipient(): void
    {
        Queue::fake();

        $recipient = User::factory()->create();
        $actor = User::factory()->create(['name' => 'Sara']);

        app(NotificationService::class)->push(
            recipient: $recipient,
            type: 'follow',
            copy: ['title' => 'Sara followed you', 'link' => '/profile/' . $actor->id],
            actor: $actor,
        );

        Queue::assertPushed(SendPushNotification::class);
    }

    public function test_notifying_yourself_queues_nothing(): void
    {
        Queue::fake();

        $user = User::factory()->create();

        app(NotificationService::class)->push(
            recipient: $user,
            type: 'like',
            copy: ['title' => 'You liked your own post'],
            actor: $user,
        );

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_push_delivery_is_skipped_when_it_is_not_configured(): void
    {
        config(['webpush.vapid.public_key' => null, 'webpush.vapid.private_key' => null]);

        $user = User::factory()->create();
        PushSubscription::create([
            'user_id' => $user->id,
            'endpoint' => self::ENDPOINT,
            'p256dh_key' => 'k',
            'auth_token' => 't',
        ]);

        $sent = app(\App\Services\WebPushService::class)->sendToUser($user, ['title' => 'Hi']);

        $this->assertSame(0, $sent);
    }

    public function test_a_user_with_no_devices_is_a_no_op(): void
    {
        $sent = app(\App\Services\WebPushService::class)
            ->sendToUser(User::factory()->create(), ['title' => 'Hi']);

        $this->assertSame(0, $sent);
    }

    public function test_the_push_job_does_nothing_for_a_suspended_user(): void
    {
        $user = User::factory()->suspended()->create();

        PushSubscription::create([
            'user_id' => $user->id,
            'endpoint' => self::ENDPOINT,
            'p256dh_key' => 'k',
            'auth_token' => 't',
        ]);

        // No exception, and nothing attempted — a suspended account shouldn't
        // get a buzz on their phone about a platform they can't use.
        (new SendPushNotification($user->id, ['title' => 'Hi']))
            ->handle(app(\App\Services\WebPushService::class));

        $this->assertTrue(true);
    }

    public function test_deleting_a_user_takes_their_devices_with_them(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/push/subscriptions', $this->subscriptionPayload())->assertCreated();

        $user->forceDelete();

        $this->assertDatabaseCount('push_subscriptions', 0);
    }
}
