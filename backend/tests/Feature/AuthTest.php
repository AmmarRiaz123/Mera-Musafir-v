<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_traveller_can_register_and_receives_a_token(): void
    {
        $response = $this->postJson('/api/v1/register', [
            'name' => 'Ammar Riaz',
            'email' => 'ammar@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'type' => 'traveler',
            'gender' => 'male',
            'city' => 'Lahore',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.user.email', 'ammar@example.com')
            ->assertJsonStructure(['message', 'data' => ['user' => ['id', 'name', 'email'], 'token']]);

        $this->assertDatabaseHas('users', ['email' => 'ammar@example.com', 'type' => 'traveler']);

        // The role, not just the type column — route gating reads the role.
        $this->assertTrue(User::whereEmail('ammar@example.com')->sole()->hasRole('traveler'));
    }

    public function test_registration_requires_a_confirmed_password_of_at_least_eight_characters(): void
    {
        $this->postJson('/api/v1/register', [
            'name' => 'Short Password',
            'email' => 'short@example.com',
            'password' => 'abc',
            'password_confirmation' => 'xyz',
            'type' => 'traveler',
        ])->assertStatus(422)->assertJsonValidationErrors('password');

        $this->assertDatabaseMissing('users', ['email' => 'short@example.com']);
    }

    public function test_registration_rejects_a_duplicate_email(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $this->postJson('/api/v1/register', [
            'name' => 'Impostor',
            'email' => 'taken@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'type' => 'traveler',
        ])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_nobody_can_register_themselves_as_an_admin(): void
    {
        $this->postJson('/api/v1/register', [
            'name' => 'Would-be Admin',
            'email' => 'sneaky@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'type' => 'admin',
        ])->assertStatus(422)->assertJsonValidationErrors('type');

        $this->assertDatabaseMissing('users', ['email' => 'sneaky@example.com']);
    }

    public function test_a_user_can_log_in_with_correct_credentials(): void
    {
        User::factory()->create(['email' => 'known@example.com']);

        $this->postJson('/api/v1/login', [
            'email' => 'known@example.com',
            'password' => 'password',
        ])->assertOk()->assertJsonPath('data.user.email', 'known@example.com');
    }

    public function test_a_wrong_password_is_refused(): void
    {
        User::factory()->create(['email' => 'known@example.com']);

        $this->postJson('/api/v1/login', [
            'email' => 'known@example.com',
            'password' => 'not-the-password',
        ])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_a_suspended_account_cannot_log_in(): void
    {
        User::factory()->suspended()->create(['email' => 'suspended@example.com']);

        $this->postJson('/api/v1/login', [
            'email' => 'suspended@example.com',
            'password' => 'password',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email')
            // The copy matters — "suspended", not "blocked". See the QA fix log.
            ->assertJsonPath('errors.email.0', 'Your account has been suspended.');
    }

    public function test_suspension_bites_an_already_signed_in_session(): void
    {
        $user = User::factory()->create();

        // Signed in and working normally...
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/user')->assertOk();

        $user->update(['is_blocked' => true]);

        // ...and refused on the very next request, without waiting for a re-login.
        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/user')
            ->assertStatus(403)
            ->assertJsonPath('code', 'account_suspended');
    }

    public function test_the_authenticated_user_endpoint_requires_a_token(): void
    {
        $this->getJson('/api/v1/user')->assertUnauthorized();
    }

    public function test_logging_out_revokes_only_the_current_token(): void
    {
        $user = User::factory()->create();
        $keep = $user->createToken('other_device')->plainTextToken;
        $revoke = $user->createToken('this_device')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer ' . $revoke)
            ->postJson('/api/v1/logout')
            ->assertOk();

        $this->assertSame(1, $user->tokens()->count());

        // The guard caches the user it resolved for the first request, so a
        // second request in the same test would sail through on a stale
        // identity rather than re-reading the (now deleted) token.
        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', 'Bearer ' . $revoke)
            ->getJson('/api/v1/user')
            ->assertUnauthorized();

        $this->app['auth']->forgetGuards();

        // The other device stays signed in.
        $this->withHeader('Authorization', 'Bearer ' . $keep)
            ->getJson('/api/v1/user')
            ->assertOk();
    }
}
