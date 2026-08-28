<?php

namespace Database\Factories;

use App\Models\Agency;
use App\Models\AgencyPackage;
use App\Models\Destination;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AgencyPackage>
 */
class AgencyPackageFactory extends Factory
{
    protected $model = AgencyPackage::class;

    public function definition(): array
    {
        $title = fake()->sentence(3) . ' ' . fake()->unique()->numberBetween(1, 999999);
        $start = fake()->dateTimeBetween('+2 weeks', '+4 months');

        return [
            'agency_id' => Agency::factory(),
            'destination_id' => Destination::factory(),
            'title' => $title,
            'slug' => Str::slug($title),
            'description' => fake()->paragraph(),
            'price_per_person' => 25000,
            'max_capacity' => 20,
            'booked_count' => 0,
            'start_date' => $start,
            'end_date' => (clone $start)->modify('+5 days'),
            'duration_days' => 5,
            'includes' => ['Transport', 'Hotel', 'Breakfast'],
            'type' => 'extended',
            'status' => 'published',
        ];
    }

    public function draft(): static
    {
        return $this->state(fn () => ['status' => 'draft']);
    }

    public function full(): static
    {
        return $this->state(fn (array $attributes) => [
            'booked_count' => $attributes['max_capacity'] ?? 20,
        ]);
    }

    public function priced(int $perPerson): static
    {
        return $this->state(fn () => ['price_per_person' => $perPerson]);
    }
}
