<?php

namespace Database\Factories;

use App\Enums\TrendingMediaType;
use App\Models\TrendingDailyStat;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TrendingDailyStat>
 */
class TrendingDailyStatFactory extends Factory
{
    /**
     * Today's total for a movie.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'media_type' => TrendingMediaType::Movie,
            'media_id' => fake()->unique()->numberBetween(1, 1_000_000),
            'day' => now()->toDateString(),
            'users' => fake()->numberBetween(1, 50),
            'downloads' => fake()->numberBetween(50, 100),
        ];
    }

    /**
     * The total of one movie (`movieinfo.id`) or show (`videos.id`).
     */
    public function forTitle(TrendingMediaType $type, int $mediaId): static
    {
        return $this->state(fn (): array => ['media_type' => $type, 'media_id' => $mediaId]);
    }

    public function on(CarbonInterface $day): static
    {
        return $this->state(fn (): array => ['day' => $day->toDateString()]);
    }
}
