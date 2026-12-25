<?php

declare(strict_types=1);

namespace App\Services\Trending;

use App\Enums\TrendingMediaType;
use App\Enums\TrendingRange;
use App\Services\Releases\ReleaseBrowseService;
use App\Services\Releases\ReleaseCategoryFilter;
use App\Services\Trending\DTO\TrendingTitle;
use App\Services\TvProcessing\Providers\BaseVideoProvider;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The trending charts: movies and shows ranked by how many users grabbed them.
 *
 * The 24 hour chart counts distinct users in the download log. The 7 and 30 day charts add up
 * the daily totals in `trending_daily_stats`, where a user counts once per title per day.
 */
class TrendingService
{
    /** Candidates fetched per chart slot, so titles hidden from the viewer can be replaced. */
    private const int CANDIDATE_FACTOR = 3;

    public function __construct(
        private readonly TrendingRollupService $rollup,
        private readonly ReleaseBrowseService $releases,
    ) {}

    /**
     * The chart as one viewer may see it: a title is listed only when it has a release outside
     * the viewer's excluded categories that passes the site's password setting.
     *
     * @param  array<int, int|string>  $excludedCategories  Category ids hidden from the viewer.
     * @param  bool  $forFeed  Feeds also leave out releases whose password check is still pending.
     * @return Collection<int, TrendingTitle>
     */
    public function top(TrendingMediaType $type, TrendingRange $range, int $limit, array $excludedCategories = [], bool $forFeed = false): Collection
    {
        $limit = max(1, $limit);
        $excluded = $this->exclusionsInRange($type, $excludedCategories);
        $passwordClause = $forFeed ? $this->releases->showPasswordsForRss() : $this->releases->showPasswords();
        $ttl = max(1, (int) config('nntmux.trending.cache_ttl', 900));
        $cacheKey = implode(':', ['trending', $type->value, $range->value, $limit, md5($passwordClause.'|'.implode(',', $excluded))]);

        /** @var list<TrendingTitle> $titles */
        $titles = Cache::flexible(
            $cacheKey,
            [$ttl, $ttl * 2],
            fn (): array => $this->build($type, $range, $limit, $excluded, $passwordClause)
        );

        return collect($titles);
    }

    /**
     * @param  list<int>  $excluded
     * @return list<TrendingTitle>
     */
    private function build(TrendingMediaType $type, TrendingRange $range, int $limit, array $excluded, string $passwordClause): array
    {
        $ranked = $this->rank($type, $range, $limit * self::CANDIDATE_FACTOR);

        if ($ranked->isEmpty()) {
            return [];
        }

        $mediaIds = $ranked->map(static fn (stdClass $row): int => (int) $row->media_id)->all();
        $visible = $this->visibleTitles($type, $mediaIds, $excluded, $passwordClause);
        $titles = [];

        foreach ($ranked as $row) {
            $details = $visible->get((int) $row->media_id);

            if ($details === null) {
                continue;
            }

            $titles[] = $this->toTitle($type, count($titles) + 1, $details, (int) $row->total_users, (int) $row->total_downloads);

            if (count($titles) === $limit) {
                break;
            }
        }

        return $titles;
    }

    /**
     * Most-grabbed titles first: by users, then downloads, then the newest title.
     *
     * @return Collection<int, stdClass>
     */
    private function rank(TrendingMediaType $type, TrendingRange $range, int $candidates): Collection
    {
        $query = $range === TrendingRange::Day
            ? $this->rollup->aggregate($type, now()->subDay())
            : DB::table('trending_daily_stats')
                ->where('media_type', $type->value)
                ->where('day', '>=', now()->subDays($range->days() - 1)->toDateString())
                ->groupBy('media_id')
                ->selectRaw('media_id, SUM(users) as total_users, SUM(downloads) as total_downloads');

        return $query
            ->orderByDesc('total_users')
            ->orderByDesc('total_downloads')
            ->orderByDesc('media_id')
            ->limit($candidates)
            ->get();
    }

    /**
     * Details of the candidates the viewer may see, keyed by media id.
     *
     * @param  list<int>  $mediaIds
     * @param  list<int>  $excluded
     * @return Collection<int, stdClass>
     */
    private function visibleTitles(TrendingMediaType $type, array $mediaIds, array $excluded, string $passwordClause): Collection
    {
        $hasVisibleRelease = static function (Builder $releases) use ($type, $excluded, $passwordClause): void {
            $releases->selectRaw('1')
                ->from('releases as r')
                ->whereBetween('r.categories_id', $type->categoryRange())
                ->whereRaw('r.passwordstatus '.$passwordClause);

            if ($excluded !== []) {
                $releases->whereRaw(ReleaseCategoryFilter::sql($excluded, true));
            }

            if ($type === TrendingMediaType::Movie) {
                $releases->whereColumn('r.imdbid', 't.imdbid');
            } else {
                $releases->whereColumn('r.videos_id', 't.id');
            }
        };

        if ($type === TrendingMediaType::Movie) {
            $query = DB::table('movieinfo as t')->select(['t.id', 't.imdbid', 't.title', 't.year', 't.rating']);
        } else {
            // A show without tv_info has no page to open, so it is left out.
            $query = DB::table('videos as t')
                ->join('tv_info as ti', 'ti.videos_id', '=', 't.id')
                ->where('t.type', BaseVideoProvider::TYPE_TV)
                ->select(['t.id', 't.title', 't.started', 't.countries_id', 'ti.image']);
        }

        return $query
            ->whereIn('t.id', $mediaIds)
            ->where('t.title', '!=', '')
            ->whereExists($hasVisibleRelease)
            ->get()
            ->keyBy(static fn (stdClass $row): int => (int) $row->id);
    }

    private function toTitle(TrendingMediaType $type, int $rank, stdClass $details, int $users, int $downloads): TrendingTitle
    {
        $mediaId = (int) $details->id;

        if ($type === TrendingMediaType::Movie) {
            $imdbId = (string) $details->imdbid;
            $cover = resolveImageAssetFilename('movies', $imdbId.'-cover');
            $rating = is_numeric($details->rating) && (float) $details->rating > 0 ? (string) $details->rating : null;

            return new TrendingTitle(
                type: $type,
                rank: $rank,
                mediaId: $mediaId,
                title: (string) $details->title,
                users: $users,
                downloads: $downloads,
                year: $this->year((string) $details->year),
                rating: $rating,
                coverPath: $cover === null ? null : 'movies/'.$cover,
                imdbId: $imdbId,
            );
        }

        $cover = (bool) $details->image ? resolveImageAssetFilename('tvshows', (string) $mediaId) : null;
        $country = trim((string) $details->countries_id);

        return new TrendingTitle(
            type: $type,
            rank: $rank,
            mediaId: $mediaId,
            title: (string) $details->title,
            users: $users,
            downloads: $downloads,
            year: $this->year((string) $details->started),
            country: $country === '' ? null : strtoupper($country),
            coverPath: $cover === null ? null : 'tvshows/'.$cover,
        );
    }

    /**
     * Leading four-digit year of a year or date value; null for an empty or zero date.
     */
    private function year(string $value): ?string
    {
        $year = substr($value, 0, 4);

        return strlen($year) === 4 && ctype_digit($year) && (int) $year > 0 ? $year : null;
    }

    /**
     * The viewer's excluded categories that can affect this chart, sorted, so viewers whose
     * other exclusions differ still share one cached chart.
     *
     * @param  array<int, int|string>  $excludedCategories
     * @return list<int>
     */
    private function exclusionsInRange(TrendingMediaType $type, array $excludedCategories): array
    {
        [$lowest, $highest] = $type->categoryRange();
        $excluded = [];

        foreach ($excludedCategories as $categoryId) {
            $categoryId = (int) $categoryId;

            if ($categoryId >= $lowest && $categoryId <= $highest) {
                $excluded[$categoryId] = $categoryId;
            }
        }

        sort($excluded);

        return $excluded;
    }
}
