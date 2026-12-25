<?php

declare(strict_types=1);

namespace App\Services;

use App\Facades\Search;
use App\Models\Category;
use App\Models\MovieInfo;
use App\Services\Releases\BrowseCache;
use App\Services\Releases\ReleaseBrowseService;
use App\Support\MovieReleaseFilters;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Service class for movie browsing operations (frontend).
 */
class MovieBrowseService
{
    private const RECENT_RELEASE_LIMIT = 2000;

    private const MOVIE_COLUMNS = 'm.imdbid, m.tmdbid, m.traktid, m.title, m.year, m.rating, m.rtrating, '
        .'m.plot, m.genre, m.director, m.actors, m.cover';

    protected string $showPasswords;

    public function __construct()
    {
        $this->showPasswords = app(ReleaseBrowseService::class)->showPasswords();
    }

    /**
     * Get movie releases with covers for movie browse page.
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
        $whereAge = $maxAge > 0 ? ' AND r.postdate > NOW() - INTERVAL ? DAY' : '';
        $filters = self::catalogFilters(request());
        $fieldTerms = array_intersect_key($filters, array_flip(['title', 'director', 'actors', 'genre']));
        $identity = [ReleaseBrowseService::getCacheVersion(), $filters, $catFilter, $this->showPasswords, $maxAge, config('search.default'), config('search.index_generation')];
        $pageKey = 'movie_range_v4:'.md5(serialize([$identity, $order, $start, $num, $page]));

        // The normal page cache is readable without probing the search driver.
        $cached = Cache::get($pageKey);
        if ($cached !== null) {
            return $cached;
        }

        $movieWhere = "m.title != '' AND m.imdbid IS NOT NULL AND m.imdbid != ''";
        $visibility = "r.passwordstatus {$this->showPasswords}".$catFilter.$whereAge;
        $bindings = [];
        if ($fieldTerms !== []) {
            if (Search::isAvailable()) {
                $ids = Search::searchMoviesByFields($fieldTerms, 8000)['imdbids'];
                if ($ids === []) {
                    return collect();
                }
                $movieWhere .= ' AND m.imdbid IN ('.implode(',', array_fill(0, count($ids), '?')).')';
                $bindings = array_values($ids);
            } else {
                // A recovered index must never read a SQL substring result.
                $pageKey .= ':sql';
                foreach ($fieldTerms as $field => $term) {
                    $movieWhere .= ' AND m.'.$field.' LIKE ?';
                    $bindings[] = '%'.$term.'%';
                }
            }
        }
        if (isset($filters['year'])) {
            $movieWhere .= ' AND m.year = ?';
            $bindings[] = $filters['year'];
        }
        if (isset($filters['rating'])) {
            $movieWhere .= ' AND '.$this->ratingExpression().' >= CAST(? AS DECIMAL(4,2))';
            $bindings[] = $filters['rating'];
        }

        $tryRecent = $filters === [] && $order === ['MAX(r.postdate)', 'desc'] && $maxAge <= 0
            && $num > 0 && $start + $num <= self::RECENT_RELEASE_LIMIT;

        return BrowseCache::remember($pageKey, (int) config('nntmux.cache_expiry_medium'),
            fn () => $this->loadPage($movieWhere, $visibility, $bindings, $maxAge, $order, $start, $num, $tryRecent));
    }

    /**
     * @param  list<mixed>  $bindings
     * @param  array{string, string}  $order
     * @return Collection<int, MovieInfo>
     */
    private function loadPage(string $movieWhere, string $visibility, array $bindings, int $maxAge, array $order, int $start, int $num, bool $tryRecent): Collection
    {
        // movieinfo.imdbid is unique. Stop at the first visible release for each movie.
        if ($maxAge > 0) {
            $bindings[] = $maxAge;
        }
        $countSql = "SELECT COUNT(*) FROM movieinfo m WHERE {$movieWhere}
            AND EXISTS (SELECT 1 FROM releases r WHERE r.imdbid = m.imdbid AND {$visibility})";
        $countKey = 'movie_count_v4:'.md5(serialize([ReleaseBrowseService::getCacheVersion(), $countSql, $bindings]));
        $totalCount = (int) BrowseCache::remember($countKey, 30, static fn () => DB::scalar($countSql, $bindings));
        if ($totalCount === 0) {
            return new Collection;
        }

        $baseWhere = "{$movieWhere} AND {$visibility}";
        $movies = $tryRecent ? $this->recentMovies($baseWhere, $visibility, $start, $num) : null;
        $movies ??= $this->allMovies($baseWhere, $bindings, $order, $start, $num);

        if ($movies->isEmpty()) {
            return $movies;
        }

        // Build list of movie IMDB IDs for release query
        $movieImdbIds = $movies->pluck('imdbid')->toArray();

        // Limit each movie to its two latest visible releases.
        // SQLite requires an outer SELECT around each limited UNION branch.
        $wrapper = DB::connection()->getDriverName() === 'sqlite' ? 'SELECT * FROM ' : '';
        $unionPart = $wrapper.'(SELECT r.id, r.imdbid, r.guid, r.searchname, '
                .'r.size, r.postdate, r.adddate, r.haspreview, r.jpgstatus, r.nfostatus, re.releases_id AS reid '
                .'FROM releases r '
                .'LEFT JOIN video_data re ON re.releases_id = r.id '
                .'WHERE r.imdbid = ? '
                ."AND {$visibility}"
                .' ORDER BY r.postdate DESC, r.id DESC LIMIT 2)';

        $releasesSql = implode(' UNION ALL ', array_fill(0, count($movieImdbIds), $unionPart));
        $releaseBindings = [];
        foreach ($movieImdbIds as $imdbId) {
            $releaseBindings[] = $imdbId;
            if ($maxAge > 0) {
                $releaseBindings[] = $maxAge;
            }
        }
        $releases = DB::select($releasesSql, $releaseBindings);

        // Group by imdbid
        $releasesByMovie = [];
        foreach ($releases as $release) {
            $releasesByMovie[$release->imdbid][] = $release;
        }

        // Attach releases to each movie
        foreach ($movies as $movie) {
            $movie->releases = $releasesByMovie[$movie->imdbid] ?? []; // @phpstan-ignore assign.propertyReadOnly
        }

        $movies[0]->setAttribute('_totalcount', $totalCount);

        return $movies;
    }

    /**
     * A complete page strictly newer than the sample boundary cannot be displaced
     * by an older release. Read the boundary in the same statement as the page.
     *
     * @return Collection<int, MovieInfo>|null
     */
    private function recentMovies(string $baseWhere, string $visibility, int $start, int $num): ?Collection
    {
        $limit = self::RECENT_RELEASE_LIMIT;
        $boundary = $limit - 1;
        $columns = self::MOVIE_COLUMNS;
        $movies = MovieInfo::fromQuery(<<<SQL
            SELECT {$columns}, stats.latest_postdate,
                (SELECT postdate FROM releases ORDER BY postdate DESC LIMIT 1 OFFSET {$boundary}) AS cutoff,
                (SELECT COUNT(*) FROM releases r WHERE r.imdbid = stats.imdbid AND {$visibility}) AS total_releases
            FROM (
                SELECT m.imdbid, MAX(r.postdate) AS latest_postdate
                FROM (
                    SELECT imdbid, categories_id, passwordstatus, postdate
                    FROM releases ORDER BY postdate DESC LIMIT {$limit}
                ) r
                INNER JOIN movieinfo m ON m.imdbid = r.imdbid
                WHERE {$baseWhere}
                GROUP BY m.imdbid
                ORDER BY latest_postdate DESC, m.imdbid ASC
                LIMIT {$num} OFFSET {$start}
            ) stats
            INNER JOIN movieinfo m ON m.imdbid = stats.imdbid
            ORDER BY stats.latest_postdate DESC, m.imdbid ASC
            SQL);

        if ($movies->count() !== $num) {
            return null;
        }
        $last = $movies->last();
        $cutoff = $last->getAttribute('cutoff');
        if ($cutoff !== null && $last->getAttribute('latest_postdate') <= $cutoff) {
            return null;
        }
        foreach ($movies as $movie) {
            $movie->offsetUnset('cutoff');
        }

        return $movies;
    }

    /**
     * @param  list<mixed>  $bindings
     * @param  array{string, string}  $order
     * @return Collection<int, MovieInfo>
     */
    private function allMovies(string $baseWhere, array $bindings, array $order, int $start, int $num): Collection
    {
        // Rank by IMDb ID and the selected sort key before fetching wide metadata.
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

        $moviesSql = 'SELECT '.self::MOVIE_COLUMNS.', '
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

        return MovieInfo::fromQuery($moviesSql, $bindings);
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
