<?php

declare(strict_types=1);

namespace App\Enums;

use App\Models\Category;

enum WatchlistType: string
{
    case Movie = 'movie';
    case Tv = 'tv';

    public function column(): string
    {
        return $this === self::Movie ? 'imdbid' : 'videos_id';
    }

    public function root(): int
    {
        return $this === self::Movie ? Category::MOVIE_ROOT : Category::TV_ROOT;
    }

    public function permission(): string
    {
        return $this === self::Movie ? 'view movies' : 'view tv';
    }
}
