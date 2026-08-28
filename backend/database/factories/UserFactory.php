<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Guard;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'type' => 'traveler',
            'gender' => fake()->randomElement(['male', 'female']),
            'city' => fake()->randomElement(['Lahore', 'Karachi', 'Islamabad', 'Peshawar', 'Quetta']),
            'is_verified' => false,
            'is_blocked' => false,
        ];
    }

    /**
     * Mirror what AuthService/DatabaseSeeder do in real life: the spatie role
     * always matches the account type. Tests that touch role-gated routes
     * would otherwise pass a user the `admin` middleware rejects.
     */
    public function configure(): static
    {
        return $this->afterCreating(function (User $user) {
            // Pin the guard to the User model's own (`web`). Role::findOrCreate
            // otherwise defaults to the *currently active* guard, and actingAs()
            // switches that to `sanctum` — so a role created mid-test would be
            // stored under a guard assignRole() never looks in.
            Role::findOrCreate($user->type, Guard::getDefaultName($user::class));

            // Spatie serves roles from a cached collection. Creating a role
            // mid-test leaves that cache stale, and the very next assignRole()
            // fails with "no role named X" — so drop it before assigning.
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $user->assignRole($user->type);
        });
    }

    public function traveler(): static
    {
        return $this->state(fn () => ['type' => 'traveler']);
    }

    public function agency(): static
    {
        return $this->state(fn () => ['type' => 'agency']);
    }

    public function admin(): static
    {
        return $this->state(fn () => ['type' => 'admin']);
    }

    public function female(): static
    {
        return $this->state(fn () => ['gender' => 'female']);
    }

    public function male(): static
    {
        return $this->state(fn () => ['gender' => 'male']);
    }

    public function verified(): static
    {
        return $this->state(fn () => ['is_verified' => true]);
    }

    /** Suspension is `is_blocked` — see the Phase 11 notes on why it's reused. */
    public function suspended(): static
    {
        return $this->state(fn () => ['is_blocked' => true]);
    }

    /**
     * @param  list<string>  $styles
     * @param  list<string>  $regions
     */
    public function preferring(array $styles = [], array $regions = []): static
    {
        return $this->state(fn () => [
            'preferences' => ['travel_style' => $styles, 'regions' => $regions],
        ]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
