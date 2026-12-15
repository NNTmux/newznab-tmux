<?php

declare(strict_types=1);

namespace App\Services;

use App\Facades\Search;
use App\Models\Category;
use App\Models\MovieInfo;
use App\Services\Releases\ReleaseBrowseService;
use App\Support\MovieReleaseFilters;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Service class for movie browsing operations (frontend).
 */
class MovieBrowseService
{
    protected string $showPasswords;

    public function __construct()
    {
        $this->showPasswords = app(ReleaseBrowseService::class)->showPasswords();
    }

    /**
     * Get movie releases with covers for movie browse page.
     *
     * Uses three separate queries instead of GROUP_CONCAT:
     * 1. COUNT query for total results (replaces SQL_CALC_FOUND_ROWS)
     * 2. Paginated movie list with only needed columns
     * 3. Top 2 releases per movie using UNION ALL with LIMIT 2 per imdbid
     *
     * @param  list<int|string>  $cat
     * @param  list<int|string>  $excludedCats
     */
    public function getMovieRange(int $page, array $cat, int $start, int $num, string $orderBy, int $maxAge = -1, array $excludedCats = []): mixed
    {
        $page = max(1, $page);
        $start = max(0, $start);

        // Build effective category filter: merge inclusion and exclusion into a single IN clause
        // to avoid redundant IN + NOT IN predicates and help the optimizer
        $catArray = [];
        if ($cat !== [] && $cat[0] !== -1) {
            $catArray = (array) (Category::getCategorySearch($cat, null, true) ?? []);
            if ($catArray === []) {
                return collect();
            }
        }

        $excluded = array_map('intval', $excludedCats);
        $catFilter = '';
        if ($catArray !== []) {
            $allowed = array_values(array_diff(array_map('intval', $catArray), $excluded));
            if ($allowed === []) {
                return collect();
            }
            sort($allowed);
            $catFilter = ' AND r.categories_id IN ('.implode(',', $allowed).')';
        } elseif ($excluded !== []) {
            sort($excluded);
            $catFilter = ' AND r.categories_id NOT IN ('.implode(',', $excluded).')';
        }

        $order = $this->getMovieOrder($orderBy);
        $expiresAt = now()->addMinutes(config('nntmux.cache_expiry_medium'));
        $whereAge = $maxAge > 0 ? ' AND r.postdate > NOW() - INTERVAL '.$maxAge.' DAY' : '';
        $filters = self::catalogFilters(request());
        $fieldTerms = array_intersect_key($filters, array_flip(['title', 'director', 'actors', 'genre']));
        $identity = [$filters, $catFilter, $this->showPasswords, $maxAge, config('search.default'), config('search.index_generation')];
        $pageKey = 'movie_range_v3:'.md5(serialize([$identity, $order, $start, $num, $page]));

        // The normal page cache is readable without probing the search driver.
        $cached = Cache::get($pageKey);
        if ($cached !== null) {
            return $cached;
        }

        $baseWhere = "m.title != '' AND m.imdbid IS NOT NULL AND m.imdbid != '' "
            ."AND r.passwordstatus {$this->showPasswords} ".$catFilter.$whereAge;
        $bindings = [];
        if ($fieldTerms !== []) {
            if (Search::isAvailable()) {
                $ids = Search::searchMoviesByFields($fieldTerms, 8000)['imdbids'];
                if ($ids === []) {
                    return collect();
                }
                $baseWhere .= ' AND m.imdbid IN ('.implode(',', array_fill(0, count($ids), '?')).')';
                $bindings = array_values($ids);
            } else {
                // A recovered index must never read a SQL substring result.
                $pageKey .= ':sql';
                $cached = Cache::get($pageKey);
                if ($cached !== null) {
                    return $cached;
                }
                foreach ($fieldTerms as $field => $term) {
                    $baseWhere .= ' AND m.'.$field.' LIKE ?';
                    $bindings[] = '%'.$term.'%';
                }
            }
        }
        if (isset($filters['year'])) {
            $baseWhere .= ' AND m.year = ?';
            $bindings[] = $filters['year'];
        }
        if (isset($filters['rating'])) {
            $baseWhere .= ' AND '.$this->ratingExpression().' >= CAST(? AS DECIMAL(4,2))';
            $bindings[] = $filters['rating'];
        }

        // Step 1: Count total distinct movies matching filters.
        // Share counts across pages and sort orders for the same visible selection.
        $countCacheKey = 'movie_count_v3:'.md5(serialize([$baseWhere, $bindings]));
        $totalCount = Cache::get($countCacheKey);

        if ($totalCount === null) {
            $countSql = 'SELECT COUNT(DISTINCT m.imdbid) AS total '
                .'FROM movieinfo m '
                .'INNER JOIN releases r ON r.imdbid = m.imdbid '
                .'WHERE '.$baseWhere;

            $totalResult = DB::select($countSql, $bindings);
            $totalCount = (int) ($totalResult[0]->total ?? 0);

            Cache::put($countCacheKey, $totalCount, now()->addMinutes(30));
        }

        if ($totalCount === 0) {
            return collect();
        }

        // Step 2: Get paginated movie list using two-phase subquery.
        // Inner query aggregates by just imdbid (small temp table, fast filesort on ~53K
        // narrow rows instead of 53K wide rows with TEXT columns like plot/genre/actors).
        // Outer query joins back to movieinfo for full details on only the top N movies.
        $isAggregateOrder = ($order[0] === 'MAX(r.postdate)');

        if ($isAggregateOrder) {
            $innerOrderBy = 'latest_postdate';
            $innerExtraGroupBy = '';
            $outerOrderBy = 'stats.latest_postdate';
        } else {
            // orderField is like 'm.title', 'm.year', 'm.rating'
            $innerOrderBy = $order[0];
            $innerExtraGroupBy = ', '.$order[0];
            $outerOrderBy = $order[0];
        }

        if ($order[0] === 'm.rating') {
            $rating = $this->ratingExpression();
            $innerOrderBy = $outerOrderBy = "($rating IS NULL) ASC, $rating";
        }

        $moviesSql = 'SELECT m.imdbid, m.tmdbid, m.traktid, m.title, m.year, m.rating, m.rtrating, '
            .'m.plot, m.genre, m.director, m.actors, m.cover, '
            .'stats.latest_postdate, stats.total_releases '
            .'FROM ('
            .'SELECT m.imdbid, MAX(r.postdate) AS latest_postdate, COUNT(r.id) AS total_releases '
            .'FROM movieinfo m '
            .'INNER JOIN releases r ON r.imdbid = m.imdbid '
            .'WHERE '.$baseWhere.' '
            .'GROUP BY m.imdbid'.$innerExtraGroupBy.' '
            ."ORDER BY {$innerOrderBy} {$order[1]}, m.imdbid ASC "
            ."LIMIT {$num} OFFSET {$start}"
            .') stats '
            .'INNER JOIN movieinfo m ON m.imdbid = stats.imdbid '
            ."ORDER BY {$outerOrderBy} {$order[1]}, m.imdbid ASC";

        $movies = MovieInfo::fromQuery($moviesSql, $bindings);

        if ($movies->isEmpty()) {
            return collect();
        }

        // Build list of movie IMDB IDs for release query
        $movieImdbIds = $movies->pluck('imdbid')->toArray();

        // Step 3: Get top 2 releases per movie using UNION ALL with LIMIT 2 per imdbid.
        // SQLite requires an outer SELECT around each limited UNION branch.
        $wrapper = DB::connection()->getDriverName() === 'sqlite' ? 'SELECT * FROM ' : '';
        $unionPart = $wrapper.'(SELECT r.id, r.imdbid, r.guid, r.searchname, '
                .'r.size, r.postdate, r.adddate, r.haspreview, r.jpgstatus, r.nfostatus, re.releases_id AS reid '
                .'FROM releases r '
                .'LEFT JOIN video_data re ON re.releases_id = r.id '
                .'WHERE r.imdbid = ? '
                ."AND r.passwordstatus {$this->showPasswords} "
                .$catFilter
                .$whereAge
                .' ORDER BY r.postdate DESC, r.id DESC LIMIT 2)';

        $releasesSql = implode(' UNION ALL ', array_fill(0, count($movieImdbIds), $unionPart));
        $releases = DB::select($releasesSql, $movieImdbIds);

        // Group by imdbid
        $releasesByMovie = [];
        foreach ($releases as $release) {
            $releasesByMovie[$release->imdbid][] = $release;
        }

        // Attach releases to each movie
        foreach ($movies as $movie) {
            $movie->releases = $releasesByMovie[$movie->imdbid] ?? []; // @phpstan-ignore assign.propertyReadOnly
        }

        // Set total count on first item (matches existing pattern used by controllers)
        if ($movies->isNotEmpty()) {
            $movies[0]->_totalcount = $totalCount; // @phpstan-ignore property.notFound
        }

        Cache::put($pageKey, $movies, $expiresAt);

        return $movies;
    }

    /**
     * @param  array<int, int|string>  $excludedCats
     * @return LengthAwarePaginator<int, \stdClass>
     */
    public function getMovieReleases(string $imdbid, array $excludedCats, MovieReleaseFilters $filters, int $page): LengthAwarePaginator
    {
        $query = DB::table('releases as r')
            ->leftJoin('video_data as re', 're.releases_id', '=', 'r.id')
            ->where('r.imdbid', $imdbid)
            ->whereRaw("r.passwordstatus {$this->showPasswords}")
            ->whereNotIn('r.categories_id', array_map('intval', $excludedCats));
        $filters->apply($query);

        return $query->paginate(max(1, (int) config('nntmux.items_per_page')), [
            'r.id', 'r.guid', 'r.searchname', 'r.size', 'r.postdate', 'r.adddate',
            'r.haspreview', 'r.jpgstatus', 'r.nfostatus', 're.releases_id as reid',
        ], 'page', $page)->appends(get_object_vars($filters))->fragment('releases');
    }

    /**
     * Get the order type the user requested on the movies page.
     *
     * @return array{0: string, 1: string}
     */
    protected function getMovieOrder(string $orderBy): array
    {
        $orderArr = explode('_', (($orderBy === '') ? 'MAX(r.postdate)' : $orderBy));
        $orderField = match ($orderArr[0]) {
            'title' => 'm.title',
            'year' => 'm.year',
            'rating' => 'm.rating',
            default => 'MAX(r.postdate)',
        };

        return [$orderField, isset($orderArr[1]) && preg_match('/^(asc|desc)$/i', $orderArr[1]) ? $orderArr[1] : 'desc'];
    }

    /**
     * Order types for movies page.
     *
     * @return array<int, string>
     */
    public function getMovieOrdering(): array
    {
        return ['title_asc', 'title_desc', 'year_asc', 'year_desc', 'rating_asc', 'rating_desc'];
    }

    /** @return array<string, string> */
    public static function catalogFilters(Request $request): array
    {
        $filters = [];
        foreach (['title', 'director', 'actors', 'genre', 'year', 'rating'] as $field) {
            $input = $request->input($field);
            $value = is_scalar($input) ? trim(stripslashes((string) $input)) : '';
            if ($value === '' || ($field === 'year' && ! preg_match('/^(19|20)\d{2}$/D', $value))
                || ($field === 'rating' && ! preg_match('/^[1-9]$/D', $value))) {
                continue;
            }
            $filters[$field] = $value;
        }

        return $filters;
    }

    private function ratingExpression(): string
    {
        // Ratings are varchar, including whole numbers, blank strings and N/A.
        $valid = DB::connection()->getDriverName() === 'sqlite'
            ? "(m.rating GLOB '[0-9]' OR m.rating GLOB '[0-9].[0-9]' OR m.rating GLOB '[0-9].[0-9][0-9]' OR m.rating IN ('10','10.0'))"
            : "m.rating REGEXP '^([0-9]([.][0-9]{1,2})?|10([.]0)?)$'";

        return "CASE WHEN $valid THEN CAST(m.rating AS DECIMAL(4,2)) END";
    }

    /**
     * Get IMDB genres.
     *
     * @return array<int, string>
     */
    public function getGenres(): array
    {
        return [
            'Action',
            'Adventure',
            'Animation',
            'Biography',
            'Comedy',
            'Crime',
            'Documentary',
            'Drama',
            'Family',
            'Fantasy',
            'Film-Noir',
            'Game-Show',
            'History',
            'Horror',
            'Music',
            'Musical',
            'Mystery',
            'News',
            'Reality-TV',
            'Romance',
            'Sci-Fi',
            'Sport',
            'Talk-Show',
            'Thriller',
            'War',
            'Western',
        ];
    }
}
