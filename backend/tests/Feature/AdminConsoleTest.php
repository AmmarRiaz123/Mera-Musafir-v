<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Destination;
use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Phase 11 gates the console in three layers; this covers the one that actually
 * matters — the API. A traveller who guesses the URL must get nothing.
 */
class AdminConsoleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
    }

    public static function adminEndpoints(): array
    {
        return [
            'dashboard' => ['/api/v1/admin/dashboard'],
            'revenue' => ['/api/v1/admin/revenue'],
            'users' => ['/api/v1/admin/users'],
            'agencies' => ['/api/v1/admin/agencies'],
            'reports' => ['/api/v1/admin/reports'],
            'destinations' => ['/api/v1/admin/destinations'],
        ];
    }

    #[DataProvider('adminEndpoints')]
    public function test_a_traveller_is_refused_every_admin_endpoint(string $url): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson($url)
            ->assertStatus(403)
            ->assertJsonPath('message', 'Admin access required.');
    }

    #[DataProvider('adminEndpoints')]
    public function test_an_admin_reaches_every_admin_endpoint(string $url): void
    {
        $this->actingAs(User::factory()->admin()->create(), 'sanctum')
            ->getJson($url)
            ->assertOk();
    }

    public function test_an_agency_account_is_also_refused_the_console(): void
    {
        $this->actingAs(User::factory()->agency()->create(), 'sanctum')
            ->getJson('/api/v1/admin/dashboard')
            ->assertStatus(403);
    }

    public function test_admin_routes_reject_anonymous_callers(): void
    {
        $this->getJson('/api/v1/admin/dashboard')->assertUnauthorized();
    }

    // ── Users ──────────────────────────────────────────────────────────

    public function test_an_admin_can_suspend_and_reinstate_a_traveller(): void
    {
        $admin = User::factory()->admin()->create();
        $target = User::factory()->create();

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/users/{$target->id}/suspend")
            ->assertOk()
            ->assertJsonPath('is_suspended', true);

        $this->assertTrue($target->fresh()->is_blocked);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/users/{$target->id}/suspend")
            ->assertOk()
            ->assertJsonPath('is_suspended', false);

        $this->assertFalse($target->fresh()->is_blocked);
    }

    public function test_an_admin_cannot_be_suspended(): void
    {
        $admin = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/users/{$other->id}/suspend")
            ->assertStatus(422)
            ->assertJsonPath('message', "You can't suspend an admin.");

        $this->assertFalse($other->fresh()->is_blocked);
    }

    // ── Agencies ───────────────────────────────────────────────────────

    public function test_an_admin_can_verify_and_unverify_an_agency(): void
    {
        $admin = User::factory()->admin()->create();
        $agency = Agency::factory()->create();

        $this->assertFalse($agency->is_verified);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/agencies/{$agency->id}/verify")
            ->assertOk();

        $this->assertTrue($agency->fresh()->is_verified);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/agencies/{$agency->id}/verify")
            ->assertOk();

        $this->assertFalse($agency->fresh()->is_verified);
    }

    // ── Reports ────────────────────────────────────────────────────────

    public function test_actioning_a_report_can_suspend_the_person_behind_it(): void
    {
        $admin = User::factory()->admin()->create();
        $reporter = User::factory()->create();
        $offender = User::factory()->create();

        $report = Report::create([
            'reporter_id' => $reporter->id,
            'reported_id' => $offender->id,
            'reported_type' => User::class,
            'reason' => 'harassment',
            'status' => 'pending',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/reports/{$report->id}/resolve", [
                'status' => 'actioned',
                'suspend' => true,
                'note' => 'Repeated harassment.',
            ])
            ->assertOk();

        $this->assertTrue($offender->fresh()->is_blocked);
        $this->assertSame('actioned', $report->fresh()->status);
        $this->assertNotNull($report->fresh()->actioned_at);
    }

    public function test_a_report_cannot_be_used_to_suspend_an_admin(): void
    {
        $admin = User::factory()->admin()->create();
        $otherAdmin = User::factory()->admin()->create();

        $report = Report::create([
            'reporter_id' => User::factory()->create()->id,
            'reported_id' => $otherAdmin->id,
            'reported_type' => User::class,
            'reason' => 'spam',
            'status' => 'pending',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/reports/{$report->id}/resolve", [
                'status' => 'actioned',
                'suspend' => true,
            ])
            ->assertStatus(422);

        $this->assertFalse($otherAdmin->fresh()->is_blocked);
        $this->assertSame('pending', $report->fresh()->status);
    }

    public function test_dismissing_a_report_closes_it_without_suspending_anyone(): void
    {
        $admin = User::factory()->admin()->create();
        $offender = User::factory()->create();

        $report = Report::create([
            'reporter_id' => User::factory()->create()->id,
            'reported_id' => $offender->id,
            'reported_type' => User::class,
            'reason' => 'spam',
            'status' => 'pending',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/reports/{$report->id}/resolve", ['status' => 'dismissed'])
            ->assertOk();

        $this->assertSame('dismissed', $report->fresh()->status);
        $this->assertFalse($offender->fresh()->is_blocked);
    }

    // ── Destinations ───────────────────────────────────────────────────

    public function test_hiding_a_destination_drops_it_from_the_public_catalogue(): void
    {
        $admin = User::factory()->admin()->create();
        $destination = Destination::factory()->create();

        $this->getJson('/api/v1/destinations')
            ->assertOk()
            ->assertJsonFragment(['slug' => $destination->slug]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/destinations/{$destination->id}/active")
            ->assertOk();

        $this->assertFalse($destination->fresh()->is_active);

        $this->getJson('/api/v1/destinations')
            ->assertOk()
            ->assertJsonMissing(['slug' => $destination->slug]);
    }
}
