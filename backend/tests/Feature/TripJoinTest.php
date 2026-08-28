<?php

namespace Tests\Feature;

use App\Models\BlockedUser;
use App\Models\Trip;
use App\Models\TripMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The join gate is the busiest branch in the app — visibility, approval,
 * capacity, gender, blocking and prior removal all meet in one method.
 */
class TripJoinTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_open_trip_joins_instantly_and_takes_a_seat(): void
    {
        $host = User::factory()->create();
        $trip = $this->hostedTrip($host);
        $joiner = User::factory()->create();

        $this->actingAs($joiner, 'sanctum')
            ->postJson("/api/v1/trips/{$trip->id}/join")
            ->assertOk()
            ->assertJsonPath('message', 'You have joined the trip');

        $this->assertDatabaseHas('trip_members', [
            'trip_id' => $trip->id,
            'user_id' => $joiner->id,
            'status' => 'joined',
            'role' => 'member',
        ]);

        // Host seat + joiner seat.
        $this->assertSame(2, $trip->fresh()->current_count);
    }

    public function test_a_requires_approval_trip_lands_pending_and_takes_no_seat(): void
    {
        $host = User::factory()->create();
        $trip = $this->hostedTrip($host, ['requires_approval' => true]);
        $joiner = User::factory()->create();

        $this->actingAs($joiner, 'sanctum')
            ->postJson("/api/v1/trips/{$trip->id}/join")
            ->assertOk()
            ->assertJsonPath('message', 'Join request sent — waiting for host approval');

        $this->assertDatabaseHas('trip_members', [
            'trip_id' => $trip->id,
            'user_id' => $joiner->id,
            'status' => 'pending',
        ]);

        // Still just the host — a pending request holds no seat.
        $this->assertSame(1, $trip->fresh()->current_count);
    }

    public function test_an_invite_only_trip_always_needs_approval(): void
    {
        $host = User::factory()->create();
        $trip = $this->hostedTrip($host, ['visibility' => 'invite_only']);
        $joiner = User::factory()->create();

        $this->actingAs($joiner, 'sanctum')
            ->postJson("/api/v1/trips/{$trip->id}/join")
            ->assertOk();

        $this->assertDatabaseHas('trip_members', [
            'trip_id' => $trip->id,
            'user_id' => $joiner->id,
            'status' => 'pending',
        ]);
    }

    public function test_a_second_request_tells_you_it_is_already_in(): void
    {
        $host = User::factory()->create();
        $trip = $this->hostedTrip($host, ['requires_approval' => true]);
        $joiner = User::factory()->create();

        $this->actingAs($joiner, 'sanctum')->postJson("/api/v1/trips/{$trip->id}/join")->assertOk();

        $this->actingAs($joiner, 'sanctum')
            ->postJson("/api/v1/trips/{$trip->id}/join")
            ->assertStatus(422)
            ->assertJsonPath('code', 'join_pending');
    }

    public function test_joining_twice_says_you_are_already_on_the_trip(): void
    {
        $host = User::factory()->create();
        $trip = $this->hostedTrip($host);
        $joiner = User::factory()->create();

        $this->actingAs($joiner, 'sanctum')->postJson("/api/v1/trips/{$trip->id}/join")->assertOk();

        $this->actingAs($joiner, 'sanctum')
            ->postJson("/api/v1/trips/{$trip->id}/join")
            ->assertStatus(422)
            ->assertJsonPath('code', 'already_joined');
    }

    public function test_a_man_cannot_join_a_women_only_trip(): void
    {
        $host = User::factory()->female()->create();
        $trip = $this->hostedTrip($host, ['visibility' => 'women_only']);
        $man = User::factory()->male()->create();

        $this->actingAs($man, 'sanctum')
            ->postJson("/api/v1/trips/{$trip->id}/join")
            ->assertStatus(403)
            ->assertJsonPath('code', 'women_only');

        $this->assertDatabaseMissing('trip_members', [
            'trip_id' => $trip->id,
            'user_id' => $man->id,
        ]);
    }

    public function test_a_woman_can_join_a_women_only_trip(): void
    {
        $host = User::factory()->female()->create();
        $trip = $this->hostedTrip($host, ['visibility' => 'women_only']);
        $woman = User::factory()->female()->create();

        $this->actingAs($woman, 'sanctum')
            ->postJson("/api/v1/trips/{$trip->id}/join")
            ->assertOk();

        $this->assertDatabaseHas('trip_members', [
            'trip_id' => $trip->id,
            'user_id' => $woman->id,
            'status' => 'joined',
        ]);
    }

    public function test_a_full_trip_refuses_new_members(): void
    {
        $host = User::factory()->create();
        $trip = $this->hostedTrip($host, ['max_travelers' => 2]);
        $this->seatMember($trip, User::factory()->create());

        $this->assertTrue($trip->fresh()->isFull());

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson("/api/v1/trips/{$trip->id}/join")
            ->assertStatus(422)
            ->assertJsonPath('code', 'trip_full');
    }

    public function test_an_agency_account_cannot_join_a_travellers_trip(): void
    {
        $host = User::factory()->create();
        $trip = $this->hostedTrip($host);
        $agencyUser = User::factory()->agency()->create();

        $this->actingAs($agencyUser, 'sanctum')
            ->postJson("/api/v1/trips/{$trip->id}/join")
            ->assertStatus(403)
            ->assertJsonPath('code', 'agency_cannot_join');
    }

    public function test_a_block_in_either_direction_hides_the_trip_from_joining(): void
    {
        $host = User::factory()->create();
        $trip = $this->hostedTrip($host);
        $blocked = User::factory()->create();

        BlockedUser::create(['blocker_id' => $host->id, 'blocked_id' => $blocked->id]);

        $this->actingAs($blocked, 'sanctum')
            ->postJson("/api/v1/trips/{$trip->id}/join")
            ->assertStatus(403)
            ->assertJsonPath('code', 'join_blocked');
    }

    public function test_a_removed_member_must_be_approved_again_even_on_an_open_trip(): void
    {
        $host = User::factory()->create();
        $trip = $this->hostedTrip($host);
        $member = User::factory()->create();

        // Join, then get removed by the host.
        $this->actingAs($member, 'sanctum')->postJson("/api/v1/trips/{$trip->id}/join")->assertOk();
        $this->actingAs($host, 'sanctum')
            ->postJson("/api/v1/trips/{$trip->id}/members/{$member->id}/remove")
            ->assertOk();

        $this->assertSame('removed', TripMember::where('trip_id', $trip->id)->where('user_id', $member->id)->sole()->status);

        // A kick is sticky: rejoining an *open* trip still needs approval.
        $this->actingAs($member, 'sanctum')
            ->postJson("/api/v1/trips/{$trip->id}/join")
            ->assertOk()
            ->assertJsonPath('message', 'Request sent — the host removed you before, so they need to approve you back in.');

        $this->assertSame('pending', TripMember::where('trip_id', $trip->id)->where('user_id', $member->id)->sole()->status);
    }

    public function test_someone_who_left_voluntarily_can_rejoin_instantly(): void
    {
        $host = User::factory()->create();
        $trip = $this->hostedTrip($host);
        $member = User::factory()->create();

        $this->actingAs($member, 'sanctum')->postJson("/api/v1/trips/{$trip->id}/join")->assertOk();
        $this->actingAs($member, 'sanctum')->postJson("/api/v1/trips/{$trip->id}/leave")->assertOk();

        $this->assertSame(1, $trip->fresh()->current_count);

        // Leaving is not a kick — an open trip lets them straight back in.
        $this->actingAs($member, 'sanctum')
            ->postJson("/api/v1/trips/{$trip->id}/join")
            ->assertOk()
            ->assertJsonPath('message', 'You have joined the trip');

        $this->assertSame(2, $trip->fresh()->current_count);
    }

    public function test_a_host_cannot_leave_their_own_trip(): void
    {
        $host = User::factory()->create();
        $trip = $this->hostedTrip($host);

        $this->actingAs($host, 'sanctum')
            ->postJson("/api/v1/trips/{$trip->id}/leave")
            ->assertStatus(422)
            ->assertJsonPath('code', 'host_cannot_leave');
    }

    public function test_leaving_a_trip_you_are_not_on_is_refused(): void
    {
        $trip = $this->hostedTrip(User::factory()->create());

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson("/api/v1/trips/{$trip->id}/leave")
            ->assertStatus(422)
            ->assertJsonPath('code', 'not_in_trip');
    }

    public function test_joining_requires_authentication(): void
    {
        $trip = $this->hostedTrip(User::factory()->create());

        $this->postJson("/api/v1/trips/{$trip->id}/join")->assertUnauthorized();
    }

    public function test_browse_hides_invite_only_trips_and_suspended_hosts(): void
    {
        $visible = $this->hostedTrip(User::factory()->create(), ['title' => 'Visible Trip']);
        $this->hostedTrip(User::factory()->create(), ['title' => 'Secret Trip', 'visibility' => 'invite_only']);
        $this->hostedTrip(User::factory()->suspended()->create(), ['title' => 'Suspended Host Trip']);

        $response = $this->getJson('/api/v1/trips')->assertOk();

        $titles = collect($response->json('data'))->pluck('title');

        $this->assertContains('Visible Trip', $titles->all());
        $this->assertNotContains('Secret Trip', $titles->all());
        $this->assertNotContains('Suspended Host Trip', $titles->all());
        $this->assertSame($visible->id, $response->json('data.0.id'));
    }
}
