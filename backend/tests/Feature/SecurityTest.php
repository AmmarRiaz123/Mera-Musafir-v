<?php

namespace Tests\Feature;

use App\Models\CommunityPost;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
        RateLimiter::clear('login');
    }

    // ── Rate limiting ──────────────────────────────────────────────────

    public function test_repeated_failed_logins_are_throttled(): void
    {
        User::factory()->create(['email' => 'victim@example.com']);

        // Five attempts are allowed; the sixth is refused.
        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/v1/login', [
                'email' => 'victim@example.com',
                'password' => 'wrong-guess',
            ])->assertStatus(422);
        }

        $this->postJson('/api/v1/login', [
            'email' => 'victim@example.com',
            'password' => 'wrong-guess',
        ])->assertStatus(429);
    }

    public function test_successful_logins_are_never_throttled(): void
    {
        User::factory()->create(['email' => 'busy@example.com']);

        // A shared office address signing the same account in repeatedly must
        // not lock itself out — only wrong guesses count.
        foreach (range(1, 12) as $attempt) {
            $this->postJson('/api/v1/login', [
                'email' => 'busy@example.com',
                'password' => 'password',
            ])->assertOk();
        }
    }

    public function test_a_successful_login_clears_earlier_failures(): void
    {
        User::factory()->create(['email' => 'fatfingers@example.com']);

        // Four typos...
        foreach (range(1, 4) as $attempt) {
            $this->postJson('/api/v1/login', ['email' => 'fatfingers@example.com', 'password' => 'oops'])
                ->assertStatus(422);
        }

        // ...then they get it right, which wipes the slate...
        $this->postJson('/api/v1/login', ['email' => 'fatfingers@example.com', 'password' => 'password'])
            ->assertOk();

        // ...so they still have a full allowance afterwards.
        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/v1/login', ['email' => 'fatfingers@example.com', 'password' => 'oops'])
                ->assertStatus(422);
        }
    }

    public function test_the_login_throttle_does_not_leak_across_accounts(): void
    {
        User::factory()->create(['email' => 'one@example.com']);
        User::factory()->create(['email' => 'two@example.com']);

        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/v1/login', ['email' => 'one@example.com', 'password' => 'nope'])
                ->assertStatus(422);
        }

        // A different account from the same address is unaffected — otherwise
        // one attacker could lock every user out of the platform.
        $this->postJson('/api/v1/login', ['email' => 'two@example.com', 'password' => 'password'])
            ->assertOk();
    }

    public function test_a_throttled_response_is_json_not_html(): void
    {
        User::factory()->create(['email' => 'victim@example.com']);

        foreach (range(1, 6) as $attempt) {
            $response = $this->postJson('/api/v1/login', [
                'email' => 'victim@example.com',
                'password' => 'wrong',
            ]);
        }

        $response->assertStatus(429)
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonStructure(['message']);
    }

    public function test_registration_is_rate_limited_per_address(): void
    {
        foreach (range(1, 10) as $n) {
            $this->postJson('/api/v1/register', [
                'name' => "User {$n}",
                'email' => "user{$n}@example.com",
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'type' => 'traveler',
            ])->assertCreated();
        }

        $this->postJson('/api/v1/register', [
            'name' => 'One Too Many',
            'email' => 'spam@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'type' => 'traveler',
        ])->assertStatus(429);
    }

    public function test_reporting_is_rate_limited(): void
    {
        $me = User::factory()->create();
        $targets = User::factory()->count(31)->create();

        $accepted = 0;

        foreach ($targets as $target) {
            $status = $this->actingAs($me, 'sanctum')->postJson('/api/v1/report', [
                'reported_id' => $target->id,
                'reported_type' => 'user',
                'reason' => 'spam',
            ])->getStatusCode();

            if ($status === 429) {
                break;
            }

            $accepted++;
        }

        $this->assertLessThanOrEqual(30, $accepted, 'Reporting must be capped to blunt queue-flooding.');
    }

    // ── Security headers ───────────────────────────────────────────────

    public function test_security_headers_are_present_on_api_responses(): void
    {
        $this->getJson('/api/v1/destinations')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_hsts_is_not_set_over_plain_http(): void
    {
        // Pinning HSTS from a local dev server would break http://localhost.
        $this->getJson('/api/v1/destinations')
            ->assertOk()
            ->assertHeaderMissing('Strict-Transport-Security');
    }

    // ── Injection & mass assignment ────────────────────────────────────

    public function test_a_sql_injection_payload_in_a_filter_is_treated_as_data(): void
    {
        Trip::factory()->create(['title' => 'Real Trip']);

        $this->getJson('/api/v1/trips?search=' . urlencode("'; DROP TABLE trips; --"))
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // The table is still there, and so is the row.
        $this->assertDatabaseHas('trips', ['title' => 'Real Trip']);
    }

    public function test_a_user_cannot_promote_themselves_by_posting_extra_fields(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->putJson("/api/v1/users/{$user->id}", [
                'name' => 'Renamed',
                'type' => 'admin',
                'is_verified' => true,
                'is_blocked' => false,
                'reputation_score' => 9999,
            ]);

        $user->refresh();

        $this->assertSame('traveler', $user->type, 'type must not be mass-assignable by the user.');
        $this->assertFalse((bool) $user->is_verified, 'Verification is granted by an admin, never claimed.');
        $this->assertFalse($user->hasRole('admin'));
    }

    public function test_a_user_cannot_edit_someone_elses_profile(): void
    {
        $me = User::factory()->create();
        $them = User::factory()->create(['name' => 'Untouched']);

        $this->actingAs($me, 'sanctum')
            ->putJson("/api/v1/users/{$them->id}", ['name' => 'Hacked'])
            ->assertForbidden();

        $this->assertSame('Untouched', $them->fresh()->name);
    }

    public function test_a_post_body_is_stored_verbatim_and_not_executed(): void
    {
        $author = User::factory()->create();
        $payload = '<script>alert(1)</script>';

        $this->actingAs($author, 'sanctum')
            ->postJson('/api/v1/community/posts', ['body' => $payload, 'type' => 'story'])
            ->assertCreated();

        // Stored as data. JSON encoding is what keeps it inert on the way out —
        // the API must never return it as executable HTML.
        $post = CommunityPost::latest('id')->first();
        $this->assertSame($payload, $post->body);

        $this->getJson("/api/v1/community/posts/{$post->id}")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json');
    }
}
