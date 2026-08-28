<?php

namespace Tests\Unit;

use App\Models\Destination;
use App\Models\Trip;
use App\Models\User;
use App\Services\MatchingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class MatchingServiceTest extends TestCase
{
    use RefreshDatabase;

    private MatchingService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->service = app(MatchingService::class);
    }

    // ── Eligibility ────────────────────────────────────────────────────

    public function test_a_man_is_never_suggested_a_women_only_trip(): void
    {
        $host = User::factory()->female()->create();
        Trip::factory()->womenOnly()->create(['creator_id' => $host->id]);

        $suggestions = $this->service->suggestTrips(User::factory()->male()->create());

        $this->assertSame([], $suggestions);
    }

    public function test_a_woman_is_suggested_both_public_and_women_only_trips(): void
    {
        $host = User::factory()->female()->create();
        Trip::factory()->womenOnly()->create(['creator_id' => $host->id]);
        Trip::factory()->create(['creator_id' => $host->id]);

        $suggestions = $this->service->suggestTrips(User::factory()->female()->create());

        $this->assertCount(2, $suggestions);
    }

    public function test_a_trip_that_turns_women_only_after_caching_is_still_filtered_out(): void
    {
        $host = User::factory()->female()->create();
        $trip = Trip::factory()->create(['creator_id' => $host->id]);
        $man = User::factory()->male()->create();

        // Warm the cache while the trip is still public.
        $this->assertCount(1, $this->service->suggestTrips($man));

        $trip->update(['visibility' => 'women_only']);

        // Eligibility is re-checked against the live trip, not the cached list.
        $this->assertSame([], $this->service->suggestTrips($man));
    }

    public function test_your_own_trips_and_trips_you_are_on_are_not_suggested(): void
    {
        $me = User::factory()->male()->create();
        Trip::factory()->create(['creator_id' => $me->id]);

        $someoneElse = User::factory()->create();
        $joined = Trip::factory()->create(['creator_id' => $someoneElse->id]);
        $this->seatMember($joined, $me);

        $this->assertSame([], $this->service->suggestTrips($me));
    }

    public function test_full_trips_are_not_suggested(): void
    {
        $host = User::factory()->create();
        Trip::factory()->full()->create(['creator_id' => $host->id]);

        $this->assertSame([], $this->service->suggestTrips(User::factory()->male()->create()));
    }

    public function test_invite_only_trips_are_never_suggested(): void
    {
        $host = User::factory()->create();
        Trip::factory()->inviteOnly()->create(['creator_id' => $host->id]);

        $this->assertSame([], $this->service->suggestTrips(User::factory()->female()->create()));
    }

    // ── Scoring ────────────────────────────────────────────────────────

    public function test_a_matching_travel_style_outranks_a_mismatched_one(): void
    {
        $host = User::factory()->create();
        $destination = Destination::factory()->create();

        $match = Trip::factory()->startingIn(3)->create([
            'creator_id' => $host->id,
            'destination_id' => $destination->id,
            'type' => 'adventure',
        ]);
        $mismatch = Trip::factory()->startingIn(3)->create([
            'creator_id' => $host->id,
            'destination_id' => $destination->id,
            'type' => 'luxury',
        ]);

        $user = User::factory()->male()->preferring(['adventure'])->create();

        $ranked = $this->service->suggestTrips($user);

        $this->assertSame($match->id, $ranked[0]['trip']->id);
        $this->assertGreaterThan(
            collect($ranked)->firstWhere('trip.id', $mismatch->id)['score'],
            $ranked[0]['score'],
        );
    }

    public function test_a_sooner_trip_outranks_a_distant_one_all_else_equal(): void
    {
        $host = User::factory()->create();
        $destination = Destination::factory()->create();

        $soon = Trip::factory()->startingIn(3)->create([
            'creator_id' => $host->id, 'destination_id' => $destination->id, 'type' => 'adventure',
        ]);
        Trip::factory()->startingIn(120)->create([
            'creator_id' => $host->id, 'destination_id' => $destination->id, 'type' => 'adventure',
        ]);

        $ranked = $this->service->suggestTrips(User::factory()->male()->preferring(['adventure'])->create());

        $this->assertSame($soon->id, $ranked[0]['trip']->id);
    }

    public function test_a_brand_new_user_with_no_preferences_still_gets_suggestions(): void
    {
        $host = User::factory()->create();
        Trip::factory()->startingIn(5)->create(['creator_id' => $host->id]);

        $ranked = $this->service->suggestTrips(User::factory()->male()->create());

        $this->assertCount(1, $ranked);
        $this->assertGreaterThan(0, $ranked[0]['score']);
    }

    public function test_a_region_the_user_follows_lifts_the_score(): void
    {
        $host = User::factory()->create();

        $wanted = Destination::factory()->inRegion('Northern Areas')->create();
        $other = Destination::factory()->inRegion('Coastal Sindh')->create();

        $inRegion = Trip::factory()->startingIn(10)->create([
            'creator_id' => $host->id, 'destination_id' => $wanted->id, 'type' => 'adventure',
        ]);
        Trip::factory()->startingIn(10)->create([
            'creator_id' => $host->id, 'destination_id' => $other->id, 'type' => 'adventure',
        ]);

        $user = User::factory()->male()->preferring(['adventure'], ['Northern Areas'])->create();

        $this->assertSame($inRegion->id, $this->service->suggestTrips($user)[0]['trip']->id);
    }

    // ── Caching ────────────────────────────────────────────────────────

    public function test_editing_preferences_invalidates_the_cached_suggestions(): void
    {
        $user = User::factory()->male()->create();

        $this->service->suggestTrips($user);
        $this->assertTrue(Cache::has("match:trips:user:{$user->id}"));

        // The User model forgets this cache whenever preferences change.
        $user->update(['preferences' => ['travel_style' => ['budget']]]);

        $this->assertFalse(Cache::has("match:trips:user:{$user->id}"));
    }

    public function test_clearing_the_trip_cache_is_explicit(): void
    {
        $trip = Trip::factory()->create();

        $this->service->suggestTravelers($trip);
        $this->assertTrue(Cache::has("match:travelers:trip:{$trip->id}"));

        $this->service->clearTripCache($trip->id);
        $this->assertFalse(Cache::has("match:travelers:trip:{$trip->id}"));
    }

    // ── Suggesting travellers ──────────────────────────────────────────

    public function test_a_women_only_trip_is_only_suggested_female_travellers(): void
    {
        $host = User::factory()->female()->create();
        $trip = Trip::factory()->womenOnly()->create(['creator_id' => $host->id]);

        User::factory()->male()->count(3)->create();
        $woman = User::factory()->female()->create();

        $suggested = collect($this->service->suggestTravelers($trip))->pluck('user.id');

        $this->assertContains($woman->id, $suggested->all());
        $this->assertCount(1, $suggested->filter(fn ($id) => $id !== $host->id));
    }

    public function test_suspended_accounts_are_never_suggested_as_travellers(): void
    {
        $trip = Trip::factory()->create();
        $suspended = User::factory()->suspended()->create();

        $suggested = collect($this->service->suggestTravelers($trip))->pluck('user.id');

        $this->assertNotContains($suspended->id, $suggested->all());
    }

    public function test_existing_members_are_not_suggested_again(): void
    {
        $host = User::factory()->create();
        $trip = $this->hostedTrip($host);
        $member = User::factory()->create();
        $this->seatMember($trip, $member);

        $suggested = collect($this->service->suggestTravelers($trip))->pluck('user.id');

        $this->assertNotContains($member->id, $suggested->all());
        $this->assertNotContains($host->id, $suggested->all());
    }

    public function test_a_verified_traveller_scores_above_an_identical_unverified_one(): void
    {
        $trip = Trip::factory()->create(['type' => 'adventure']);

        $verified = User::factory()->verified()->create();
        $plain = User::factory()->create();

        $scores = collect($this->service->suggestTravelers($trip))->keyBy(fn ($r) => $r['user']->id);

        $this->assertGreaterThan($scores[$plain->id]['score'], $scores[$verified->id]['score']);
    }
}
