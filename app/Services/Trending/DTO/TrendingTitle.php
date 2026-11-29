<?php

declare(strict_types=1);

namespace App\Services\Trending\DTO;

use App\Enums\TrendingMediaType;

/**
 * One entry of a trending chart.
 */
final readonly class TrendingTitle
{
    /**
     * @param  int  $mediaId  `movieinfo.id` for a movie, `videos.id` for a show.
     * @param  int  $users  Users who grabbed the title; on the 7 and 30 day charts a user counts once per day.
     * @param  string|null  $coverPath  Cover below `/covers/` (e.g. `movies/0111161-cover.jpg`), null when there is none.
     *                                  Kept relative because the chart is cached for every host the site answers on.
     * @param  string|null  $imdbId  Movies only.
     */
    public function __construct(
        public TrendingMediaType $type,
        public int $rank,
        public int $mediaId,
        public string $title,
        public int $users,
        public int $downloads,
        public ?string $year = null,
        public ?string $rating = null,
        public ?string $country = null,
        public ?string $coverPath = null,
        public ?string $imdbId = null,
    ) {}
}
