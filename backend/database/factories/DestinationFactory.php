<?php

namespace Database\Factories;

use App\Models\Destination;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Destination>
 */
class DestinationFactory extends Factory
{
    protected $model = Destination::class;

    public function definition(): array
    {
        // Real place names keep failures readable, but `name` and `slug` are
        // both unique columns — so a suffix guarantees a clean run at volume.
        $place = fake()->randomElement([
            'Hunza', 'Skardu', 'Fairy Meadows', 'Naran', 'Swat',
            'Neelum Valley', 'Deosai', 'Attabad Lake', 'Shandur', 'Cholistan',
        ]);
        $name = $place . ' ' . fake()->unique()->numberBetween(1, 999999);

        return [
            'name' => $name,
            'slug' => Str::slug($name),
            'province' => fake()->randomElement(['Punjab', 'Sindh', 'KPK', 'Balochistan', 'Gilgit-Baltistan', 'AJK', 'Islamabad']),
            'region' => fake()->randomElement(['Northern Areas', 'Kashmir', 'Central Punjab', 'Coastal Sindh']),
            'type' => fake()->randomElement(['mountains', 'historical', 'beach', 'desert', 'cultural', 'lakes', 'forests']),
            'description' => fake()->paragraph(),
            'best_season' => fake()->randomElement(['Summer', 'Spring', 'Autumn', 'Winter']),
            'travel_tips' => fake()->sentence(),
            'is_featured' => false,
            'is_active' => true,
        ];
    }

    public function inRegion(string $region): static
    {
        return $this->state(fn () => ['region' => $region]);
    }

    public function featured(): static
    {
        return $this->state(fn () => ['is_featured' => true]);
    }

    public function hidden(): static
    {
        return $this->state(fn () => ['is_active' => false]);
    }
}
