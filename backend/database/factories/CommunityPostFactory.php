<?php

namespace Database\Factories;

use App\Models\CommunityPost;
use App\Models\Destination;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CommunityPost>
 */
class CommunityPostFactory extends Factory
{
    protected $model = CommunityPost::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'destination_id' => null,
            'type' => 'story',
            'body' => fake()->paragraph(),
            'likes_count' => 0,
            'comments_count' => 0,
            'is_flagged' => false,
            'is_hidden' => false,
        ];
    }

    public function atDestination(?Destination $destination = null): static
    {
        return $this->state(fn () => [
            'destination_id' => $destination?->id ?? Destination::factory(),
        ]);
    }

    public function ofType(string $type): static
    {
        return $this->state(fn () => ['type' => $type]);
    }

    public function hidden(): static
    {
        return $this->state(fn () => ['is_hidden' => true]);
    }
}
