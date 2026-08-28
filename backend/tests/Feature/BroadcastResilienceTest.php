<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\AgencyPackage;
use App\Models\CommunityPost;
use App\Models\User;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Tests\TestCase;

/**
 * A Reverb outage must not break the app.
 *
 * Every broadcast here is ShouldBroadcastNow and there is no queue worker, so
 * the push runs inside the request. Before this was handled, a dead socket
 * server turned every notifying action into a 500 *after* it had already
 * written to the database — the booking existed, the seat was gone, and the
 * traveller was told it had failed.
 *
 * The rest of the suite runs with BROADCAST_CONNECTION=null, where broadcasts
 * are silently discarded, so only a deliberately failing broadcaster like this
 * one can catch the regression.
 */
class BroadcastResilienceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Stand in for a Reverb server that isn't listening.
        Broadcast::extend('exploding', fn () => new class implements Broadcaster
        {
            public function auth($request)
            {
                return true;
            }

            public function validAuthenticationResponse($request, $result)
            {
                return $result;
            }

            public function broadcast(array $channels, $event, array $payload = [])
            {
                throw new BroadcastException('cURL error 7: Failed to connect to localhost:8080');
            }
        });

        config([
            'broadcasting.default' => 'exploding',
            'broadcasting.connections.exploding' => ['driver' => 'exploding'],
        ]);
    }

    public function test_booking_a_package_survives_a_dead_socket_server(): void
    {
        $agencyUser = User::factory()->agency()->create();
        $agency = Agency::factory()->create(['user_id' => $agencyUser->id]);
        $package = AgencyPackage::factory()->create([
            'agency_id' => $agency->id,
            'max_capacity' => 10,
            'price_per_person' => 8000,
        ]);

        $traveller = User::factory()->create();

        $this->actingAs($traveller, 'sanctum')
            ->postJson("/api/v1/packages/{$package->slug}/book", ['travelers_count' => 1])
            ->assertSuccessful();

        $this->assertDatabaseHas('bookings', [
            'user_id' => $traveller->id,
            'agency_package_id' => $package->id,
            'status' => 'pending',
        ]);
    }

    public function test_joining_a_trip_survives_a_dead_socket_server(): void
    {
        $trip = $this->hostedTrip(User::factory()->create());
        $joiner = User::factory()->create();

        $this->actingAs($joiner, 'sanctum')
            ->postJson("/api/v1/trips/{$trip->id}/join")
            ->assertOk();

        $this->assertDatabaseHas('trip_members', [
            'trip_id' => $trip->id,
            'user_id' => $joiner->id,
            'status' => 'joined',
        ]);
    }

    public function test_sending_a_trip_chat_message_survives_a_dead_socket_server(): void
    {
        $host = User::factory()->create();
        $trip = $this->hostedTrip($host);

        $this->actingAs($host, 'sanctum')
            ->postJson("/api/v1/trips/{$trip->id}/chat/messages", ['body' => 'Still delivered'])
            ->assertSuccessful();

        $this->assertDatabaseHas('messages', ['body' => 'Still delivered']);
    }

    public function test_publishing_a_post_survives_a_dead_socket_server(): void
    {
        $author = User::factory()->create();

        $this->actingAs($author, 'sanctum')
            ->postJson('/api/v1/community/posts', ['body' => 'Posted anyway', 'type' => 'story'])
            ->assertCreated();

        $this->assertDatabaseHas('community_posts', ['body' => 'Posted anyway']);
    }

    public function test_liking_a_post_survives_a_dead_socket_server(): void
    {
        $post = CommunityPost::factory()->create();

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson("/api/v1/community/posts/{$post->id}/like")
            ->assertOk()
            ->assertJsonPath('is_liked', true);
    }

    public function test_adding_an_expense_survives_a_dead_socket_server(): void
    {
        $host = User::factory()->create();
        $trip = $this->hostedTrip($host);

        $this->actingAs($host, 'sanctum')
            ->postJson("/api/v1/trips/{$trip->id}/expenses", [
                'amount' => 1200,
                'description' => 'Fuel',
                'paid_by_id' => $host->id,
            ])
            ->assertSuccessful();

        $this->assertDatabaseHas('expenses', ['description' => 'Fuel']);
    }
}
