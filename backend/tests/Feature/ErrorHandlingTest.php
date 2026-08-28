<?php

namespace Tests\Feature;

use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Every API failure must be JSON with a `message`, and must carry the status
 * code the client branches on. An HTML error page or a bare 500 reaches the Vue
 * app as an unparseable blob and surfaces as "something went wrong".
 */
class ErrorHandlingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
    }

    public function test_a_missing_record_is_a_json_404(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/v1/trips/999999')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonStructure(['message']);
    }

    public function test_an_unknown_route_is_a_json_404(): void
    {
        $this->getJson('/api/v1/there-is-no-such-thing')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json');
    }

    public function test_an_unauthenticated_request_is_a_json_401(): void
    {
        $this->getJson('/api/v1/user')
            ->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonStructure(['message']);
    }

    public function test_a_forbidden_request_is_a_json_403(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/v1/admin/dashboard')
            ->assertForbidden()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonStructure(['message']);
    }

    public function test_validation_failures_are_422_with_a_field_map(): void
    {
        $this->postJson('/api/v1/register', ['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonStructure(['message', 'errors' => ['name', 'email', 'password', 'type']]);
    }

    public function test_a_wrong_method_is_a_json_405(): void
    {
        $this->json('DELETE', '/api/v1/login')
            ->assertStatus(405)
            ->assertHeader('Content-Type', 'application/json');
    }

    /**
     * Domain refusals carry a machine-readable `code` next to the prose, so the
     * frontend can pick a tone per case instead of showing one red box. The
     * codes are the contract with frontend/src/utils/notify.js.
     */
    public function test_domain_refusals_carry_a_stable_code(): void
    {
        $host = User::factory()->female()->create();
        $trip = $this->hostedTrip($host, ['visibility' => 'women_only']);

        $this->actingAs(User::factory()->male()->create(), 'sanctum')
            ->postJson("/api/v1/trips/{$trip->id}/join")
            ->assertStatus(403)
            ->assertJsonStructure(['message', 'code'])
            ->assertJsonPath('code', 'women_only');
    }

    public function test_every_message_code_resolves_to_copy_and_a_sane_status(): void
    {
        foreach (\App\Support\Messages::CATALOG as $code => $definition) {
            $this->assertNotSame(
                'Something went wrong.',
                \App\Support\Messages::text($code),
                "Message code [{$code}] has no copy.",
            );

            $status = \App\Support\Messages::status($code);
            $this->assertGreaterThanOrEqual(400, $status, "Code [{$code}] is not an error status.");
            $this->assertLessThan(500, $status, "Code [{$code}] should be a client error, not a server one.");
        }
    }

    public function test_an_unknown_message_code_degrades_rather_than_throwing(): void
    {
        $this->assertSame('Something went wrong.', \App\Support\Messages::text('no_such_code'));
        $this->assertSame(400, \App\Support\Messages::status('no_such_code'));
    }

    public function test_a_soft_deleted_trip_is_gone_rather_than_erroring(): void
    {
        $trip = Trip::factory()->create();
        $trip->delete();

        $this->getJson("/api/v1/trips/{$trip->id}")->assertNotFound();
    }

    public function test_pagination_parameters_cannot_be_abused(): void
    {
        Trip::factory()->count(3)->create();

        // Negative, zero and absurd page sizes must all resolve to something sane.
        foreach ([-5, 0, 99999] as $perPage) {
            $response = $this->getJson("/api/v1/trips?per_page={$perPage}")->assertOk();

            $this->assertLessThanOrEqual(24, $response->json('meta.per_page'));
            $this->assertGreaterThanOrEqual(1, $response->json('meta.per_page'));
        }
    }
}
