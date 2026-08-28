<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\AgencyPackage;
use App\Models\CommunityPost;
use App\Models\Destination;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Phase 12's "every endpoint under 300ms" target, and the thing that actually
 * breaks it: N+1 queries. The budget below is generous on purpose — this is a
 * regression tripwire, not a benchmark. What it really guards is the *query
 * count*, which is what stops being constant when someone drops an eager load.
 */
class ResponseTimeAuditTest extends TestCase
{
    use RefreshDatabase;

    private const BUDGET_MS = 300;

    /** A page of list data should cost a fixed number of queries, not one per row. */
    private const QUERY_CEILING = 15;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
        $this->seedVolume();
    }

    private function seedVolume(): void
    {
        $destinations = Destination::factory()->count(10)->create();
        $users = User::factory()->count(30)->create();

        Trip::factory()->count(60)->create([
            'creator_id' => $users->random()->id,
            'destination_id' => $destinations->random()->id,
        ]);

        CommunityPost::factory()->count(60)->create([
            'user_id' => $users->random()->id,
            'destination_id' => $destinations->random()->id,
        ]);

        $agency = Agency::factory()->create();
        AgencyPackage::factory()->count(30)->create([
            'agency_id' => $agency->id,
            'destination_id' => $destinations->random()->id,
        ]);
    }

    /**
     * @return array{ms: float, queries: int}
     */
    private function profile(callable $call): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $start = microtime(true);
        $call();
        $ms = (microtime(true) - $start) * 1000;

        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return ['ms' => $ms, 'queries' => $queries];
    }

    private function assertWithinBudget(string $label, array $profile): void
    {
        $this->assertLessThan(
            self::QUERY_CEILING,
            $profile['queries'],
            sprintf('%s issued %d queries — that reads like an N+1.', $label, $profile['queries']),
        );

        $this->assertLessThan(
            self::BUDGET_MS,
            $profile['ms'],
            sprintf('%s took %.0fms, over the %dms budget.', $label, $profile['ms'], self::BUDGET_MS),
        );
    }

    public function test_browse_trips_is_within_budget(): void
    {
        $user = User::factory()->create();

        $profile = $this->profile(fn () => $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/trips')->assertOk());

        $this->assertWithinBudget('GET /trips', $profile);
    }

    public function test_the_community_feed_is_within_budget(): void
    {
        $user = User::factory()->create();

        $profile = $this->profile(fn () => $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/community/posts')->assertOk());

        $this->assertWithinBudget('GET /community/posts', $profile);
    }

    public function test_browse_packages_is_within_budget(): void
    {
        $user = User::factory()->create();

        $profile = $this->profile(fn () => $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/packages')->assertOk());

        $this->assertWithinBudget('GET /packages', $profile);
    }

    public function test_destinations_listing_is_within_budget(): void
    {
        $profile = $this->profile(fn () => $this->getJson('/api/v1/destinations')->assertOk());

        $this->assertWithinBudget('GET /destinations', $profile);
    }

    public function test_people_discovery_is_within_budget(): void
    {
        $user = User::factory()->create();

        $profile = $this->profile(fn () => $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/users')->assertOk());

        $this->assertWithinBudget('GET /users', $profile);
    }

    public function test_the_admin_dashboard_is_within_budget(): void
    {
        $admin = User::factory()->admin()->create();

        $profile = $this->profile(fn () => $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/dashboard')->assertOk());

        // The dashboard is several aggregates by nature, so it gets more room
        // on query count — but it must still come back inside the budget.
        $this->assertLessThan(30, $profile['queries']);
        $this->assertLessThan(self::BUDGET_MS, $profile['ms']);
    }

    public function test_a_trip_detail_page_does_not_scale_with_its_member_count(): void
    {
        $host = User::factory()->create();
        $trip = $this->hostedTrip($host);

        foreach (User::factory()->count(20)->create() as $member) {
            $this->seatMember($trip, $member);
        }

        $profile = $this->profile(fn () => $this->getJson("/api/v1/trips/{$trip->id}")->assertOk());

        $this->assertWithinBudget('GET /trips/{id} with 21 members', $profile);
    }
}
