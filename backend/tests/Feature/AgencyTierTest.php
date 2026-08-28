<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Tier gating is the business model — Basic must not reach what Pro is paid for.
 */
class AgencyTierTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
    }

    private function agencyOn(string $tier): Agency
    {
        $user = User::factory()->agency()->create();

        return Agency::factory()->{$tier}()->create(['user_id' => $user->id]);
    }

    public function test_a_basic_agency_cannot_reach_analytics(): void
    {
        $agency = $this->agencyOn('basic');

        $this->actingAs($agency->user, 'sanctum')
            ->getJson("/api/v1/agencies/{$agency->slug}/analytics")
            ->assertStatus(403)
            ->assertJsonPath('message', 'This feature requires Pro tier');
    }

    public function test_a_pro_agency_reaches_analytics(): void
    {
        $agency = $this->agencyOn('pro');

        $this->actingAs($agency->user, 'sanctum')
            ->getJson("/api/v1/agencies/{$agency->slug}/analytics")
            ->assertOk();
    }

    public function test_premium_satisfies_a_pro_requirement(): void
    {
        $agency = $this->agencyOn('premium');

        $this->actingAs($agency->user, 'sanctum')
            ->getJson("/api/v1/agencies/{$agency->slug}/analytics")
            ->assertOk();
    }

    public function test_a_traveller_cannot_reach_agency_analytics(): void
    {
        $agency = $this->agencyOn('pro');

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson("/api/v1/agencies/{$agency->slug}/analytics")
            ->assertStatus(403)
            ->assertJsonPath('message', 'Agency account required');
    }

    public function test_one_agency_cannot_read_another_agencys_analytics(): void
    {
        $mine = $this->agencyOn('pro');
        $theirs = $this->agencyOn('pro');

        $this->actingAs($mine->user, 'sanctum')
            ->getJson("/api/v1/agencies/{$theirs->slug}/analytics")
            ->assertStatus(403)
            ->assertJsonPath('message', 'Unauthorized');
    }

    public function test_an_agency_account_without_a_profile_is_told_to_finish_registering(): void
    {
        $orphan = User::factory()->agency()->create();
        $someone = $this->agencyOn('pro');

        $this->actingAs($orphan, 'sanctum')
            ->getJson("/api/v1/agencies/{$someone->slug}/analytics")
            ->assertStatus(403)
            ->assertJsonPath('message', 'Agency profile not found. Please complete registration.');
    }

    public function test_tier_ranking_is_ordered_not_just_equal(): void
    {
        $basic = Agency::factory()->create(['tier' => 'basic']);
        $pro = Agency::factory()->create(['tier' => 'pro']);
        $premium = Agency::factory()->create(['tier' => 'premium']);

        $this->assertTrue($basic->hasTier('basic'));
        $this->assertFalse($basic->hasTier('pro'));
        $this->assertFalse($basic->hasTier('premium'));

        $this->assertTrue($pro->hasTier('basic'));
        $this->assertTrue($pro->hasTier('pro'));
        $this->assertFalse($pro->hasTier('premium'));

        $this->assertTrue($premium->hasTier('pro'));
        $this->assertTrue($premium->hasTier('premium'));
    }

    public function test_basic_is_always_active_but_a_paid_tier_expires(): void
    {
        $this->assertTrue(Agency::factory()->create(['tier' => 'basic'])->isSubscriptionActive());
        $this->assertTrue($this->agencyOn('pro')->isSubscriptionActive());
        $this->assertFalse($this->agencyOn('lapsed')->isSubscriptionActive());
    }
}
