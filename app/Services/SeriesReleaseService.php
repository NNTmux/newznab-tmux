<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Category;
use App\Models\Release;
use App\Services\Releases\ReleaseBrowseService;
use App\Services\Releases\ReleaseCategoryFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

class SeriesReleaseService
{
    private const FALLBACK_SCAN_LIMIT = 500;

    public function __construct(
        private readonly EpisodeHydrationService $episodeHydrationService,
        private readonly ReleaseBrowseService $releaseBrowseService
    ) {}

    /**
     * @param  array<int, int>  $categories
     * @param  array<int, int|string>  $excluded
     * @return array<int, int>
     */
    public function seasonCounts(int $videoId, array $categories, array $excluded = []): array
    {
        $counts = $this->baseReleaseQuery($videoId, $categories, $excluded)
            ->join('tv_episodes as tve', 'r.tv_episodes_id', '=', 'tve.id')
            ->where('tve.videos_id', $videoId)
            ->selectRaw('tve.series as season, COUNT(*) as release_count')
            ->groupBy('tve.series')
            ->orderBy('tve.series')
            ->pluck('release_count', 'season')
            ->mapWithKeys(static fn ($count, $season): array => [(int) $season => (int) $count])
            ->all();

        foreach ($this->fallbackSeasonCounts($videoId, $categories, $excluded) as $season => $count) {
            $counts[$season] = ($counts[$season] ?? 0) + $count;
        }

        ksort($counts);

        return $counts;
    }

    /**
     * @param  array<int, int>  $categories
     * @param  array<int, int|string>  $excluded
     * @return array{releases:EloquentCollection<int, Release>, total:int}
     */
    public function releasesForSeason(int $videoId, int $season, int $offset, int $limit, array $categories, array $excluded = []): array
    {
        $matchedCount = $this->matchedSeasonCount($videoId, $season, $categories, $excluded);
        $fallback = $this->fallbackReleasesForSeason($videoId, $season, $categories, $excluded);
        $fallbackCount = $fallback->count();

        $matchedLimit = $limit;
        $matchedOffset = $offset;
        $fallbackSlice = new EloquentCollection;

        if ($limit > 0) {
            if ($offset >= $matchedCount) {
                $matchedLimit = 0;
                $matchedOffset = 0;
                $fallbackSlice = new EloquentCollection(
                    $fallback->slice($offset - $matchedCount, $limit)->values()->all()
                );
            } elseif (($offset + $limit) > $matchedCount) {
                $matchedLimit = $matchedCount - $offset;
                $fallbackLimit = $limit - $matchedLimit;
                $fallbackSlice = new EloquentCollection($fallback->take($fallbackLimit)->values()->all());
            }
        }

        $matched = $matchedLimit > 0
            ? $this->matchedSeasonReleaseQuery($videoId, $season, $categories, $excluded)
                ->orderByDesc('r.postdate')
                ->limit($matchedLimit)
                ->offset($matchedOffset)
                ->get()
            : new EloquentCollection;

        $releases = new EloquentCollection($matched->concat($fallbackSlice)->values()->all());
        if ($releases->isNotEmpty()) {
            $releases->loadCount('failed');
        }

        return [
            'releases' => $releases,
            'total' => $matchedCount + $fallbackCount,
        ];
    }

    /**
     * @param  array<int, int>  $categories
     * @param  array<int, int|string>  $excluded
     */
    private function matchedSeasonCount(int $videoId, int $season, array $categories, array $excluded): int
    {
        return $this->baseReleaseQuery($videoId, $categories, $excluded)
            ->join('tv_episodes as tve', 'r.tv_episodes_id', '=', 'tve.id')
            ->where('tve.videos_id', $videoId)
            ->where('tve.series', $season)
            ->count();
    }

    /**
     * @param  array<int, int>  $categories
     * @param  array<int, int|string>  $excluded
     * @return Builder<Release>
     */
    private function matchedSeasonReleaseQuery(int $videoId, int $season, array $categories, array $excluded): Builder
    {
        return $this->baseReleaseQuery($videoId, $categories, $excluded)
            ->join('tv_episodes as tve', 'r.tv_episodes_id', '=', 'tve.id')
            ->where('tve.videos_id', $videoId)
            ->where('tve.series', $season)
            ->select([
                'r.id',
                'r.searchname',
                'r.guid',
                'r.postdate',
                'r.groups_id',
                'r.categories_id',
                'r.size',
                'r.totalpart',
                'r.fromname',
                'r.passwordstatus',
                'r.grabs',
                'r.comments',
                'r.adddate',
                'r.videos_id',
                'r.tv_episodes_id',
                'tve.series',
                'tve.episode',
                'tve.firstaired',
            ]);
    }

    /**
     * @param  array<int, int>  $categories
     * @param  array<int, int|string>  $excluded
     * @return Builder<Release>
     */
    private function baseReleaseQuery(int $videoId, array $categories, array $excluded): Builder
    {
        $query = Release::query()
            ->from('releases as r')
            ->where('r.videos_id', $videoId)
            ->whereRaw('r.passwordstatus '.$this->releaseBrowseService->showPasswords());

        if ($categories !== []) {
            $query->whereRaw(ReleaseCategoryFilter::sql($categories));
        }
        if ($excluded !== []) {
            $query->whereRaw(ReleaseCategoryFilter::sql($excluded, true));
        }

        return $query;
    }

    /**
     * @param  array<int, int>  $categories
     * @param  array<int, int|string>  $excluded
     * @return array<int, int>
     */
    private function fallbackSeasonCounts(int $videoId, array $categories, array $excluded): array
    {
        return $this->fallbackCandidates($videoId, $categories, $excluded)
            ->groupBy(static fn (Release $release): int => (int) $release->getAttribute('series'))
            ->map(static fn (Collection $releases): int => $releases->count())
            ->all();
    }

    /**
     * @param  array<int, int>  $categories
     * @param  array<int, int|string>  $excluded
     * @return EloquentCollection<int, Release>
     */
    private function fallbackReleasesForSeason(int $videoId, int $season, array $categories, array $excluded): EloquentCollection
    {
        return new EloquentCollection(
            $this->fallbackCandidates($videoId, $categories, $excluded)
                ->filter(static fn (Release $release): bool => (int) $release->getAttribute('series') === $season)
                ->values()
                ->all()
        );
    }

    /**
     * @param  array<int, int>  $categories
     * @param  array<int, int|string>  $excluded
     * @return Collection<int, Release>
     */
    private function fallbackCandidates(int $videoId, array $categories, array $excluded): Collection
    {
        $candidates = $this->baseReleaseQuery($videoId, $categories, $excluded)
            ->where(static function (Builder $query): void {
                $query->whereNull('r.tv_episodes_id')
                    ->orWhere('r.tv_episodes_id', '<=', 0);
            })
            ->select([
                'r.id',
                'r.searchname',
                'r.guid',
                'r.postdate',
                'r.groups_id',
                'r.categories_id',
                'r.size',
                'r.totalpart',
                'r.fromname',
                'r.passwordstatus',
                'r.grabs',
                'r.comments',
                'r.adddate',
                'r.videos_id',
                'r.tv_episodes_id',
            ])
            ->orderByDesc('r.postdate')
            ->limit(self::FALLBACK_SCAN_LIMIT)
            ->get();

        $this->episodeHydrationService->hydrateEpisodeMetadata($candidates);

        return $candidates
            ->filter(static fn (Release $release): bool => $release->getAttribute('series') !== null && $release->getAttribute('series') !== '' && ! empty($release->getAttribute('episode')))
            ->values();
    }

    /**
     * @param  array<int, int|string>  $categoryInput
     * @return array<int, int>
     */
    public function categoryIds(array $categoryInput): array
    {
        $categories = Category::getCategorySearch($categoryInput, 'tv', true);

        return $categories === null ? [] : array_values(array_map('intval', $categories));
    }
}
