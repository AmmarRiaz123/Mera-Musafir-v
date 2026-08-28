<?php

namespace Database\Factories;

use App\Models\Destination;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Trip>
 */
class TripFactory extends Factory
{
    protected $model = Trip::class;

    public function definition(): array
    {
        $start = fake()->dateTimeBetween('+1 week', '+3 months');

        return [
            'creator_id' => User::factory(),
            'destination_id' => Destination::factory(),
            'title' => fake()->sentence(3),
            'description' => fake()->paragraph(),
            'start_date' => $start,
            'end_date' => (clone $start)->modify('+4 days'),
            'max_travelers' => 8,
            // Callers that want a host seated should use hostedBy(), which adds
            // the TripMember row and this count together.
            'current_count' => 0,
            'budget_min' => 15000,
            'budget_max' => 40000,
            'type' => 'adventure',
            'visibility' => 'public',
            'requires_approval' => false,
            'status' => 'planning',
        ];
    }

    public function womenOnly(): static
    {
        return $this->state(fn () => ['visibility' => 'women_only']);
    }

    public function inviteOnly(): static
    {
        return $this->state(fn () => ['visibility' => 'invite_only']);
    }

    public function requiringApproval(): static
    {
        return $this->state(fn () => ['requires_approval' => true]);
    }

    /** Every seat taken, so join() must refuse. */
    public function full(): static
    {
        return $this->state(fn (array $attributes) => [
            'current_count' => $attributes['max_travelers'] ?? 8,
        ]);
    }

    public function completed(): static
    {
        return $this->state(fn () => ['status' => 'completed']);
    }

    public function startingIn(int $days): static
    {
        return $this->state(fn () => [
            'start_date' => now()->addDays($days),
            'end_date' => now()->addDays($days + 3),
        ]);
    }
}
