<?php

namespace Database\Factories;

use App\Models\Agency;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Agency>
 */
class AgencyFactory extends Factory
{
    protected $model = Agency::class;

    public function definition(): array
    {
        $name = fake()->company() . ' ' . fake()->unique()->numberBetween(1, 999999);

        return [
            // An agency's owner must be an agency-type account, or the tier
            // middleware rejects it before the tier is even checked.
            'user_id' => User::factory()->agency(),
            'business_name' => $name,
            'slug' => Str::slug($name),
            'description' => fake()->paragraph(),
            'tier' => 'basic',
            'is_verified' => false,
            'license_number' => fake()->bothify('LIC-####-????'),
            'contact_phone' => '030012345678',
            'contact_email' => fake()->unique()->companyEmail(),
        ];
    }

    /** The default tier — spelled out so callers can name it explicitly. */
    public function basic(): static
    {
        return $this->state(fn () => ['tier' => 'basic', 'subscription_expires_at' => null]);
    }

    public function pro(): static
    {
        return $this->state(fn () => [
            'tier' => 'pro',
            'subscription_expires_at' => now()->addMonth(),
        ]);
    }

    public function premium(): static
    {
        return $this->state(fn () => [
            'tier' => 'premium',
            'subscription_expires_at' => now()->addMonth(),
        ]);
    }

    public function verified(): static
    {
        return $this->state(fn () => [
            'is_verified' => true,
            'verified_at' => now(),
        ]);
    }

    /** A paid tier whose term has run out — tier says pro, subscription doesn't. */
    public function lapsed(): static
    {
        return $this->state(fn () => [
            'tier' => 'pro',
            'subscription_expires_at' => now()->subDay(),
        ]);
    }
}
