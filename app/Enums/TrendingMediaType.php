<?php

declare(strict_types=1);

namespace App\Enums;

use App\Models\Category;

/**
 * The two charts on the trending pages. The value is stored in `trending_daily_stats.media_type`.
 */
enum TrendingMediaType: string
{
    case Movie = 'movie';

    case Tv = 'tv';

    /**
     * Lowest and highest `releases.categories_id` that count towards this chart.
     *
     * @return array{0: int, 1: int}
     */
    public function categoryRange(): array
    {
        return match ($this) {
            self::Movie => [Category::MOVIE_ROOT, Category::MOVIE_OTHER],
            self::Tv => [Category::TV_ROOT, Category::TV_OTHER],
        };
    }
}
