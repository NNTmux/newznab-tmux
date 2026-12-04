<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Facades\Search;
use App\Models\Category;
use App\Models\Release;
use App\Services\Releases\ReleaseBrowseService;
use App\Services\Releases\ReleaseSearchService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Class RSS -- contains specific functions for RSS.
 */
class RSS extends ApiController
{
    /** The most items a feed returns, and what it returns when no number is asked for. */
    public const int MAX_FEED_ITEMS = 100;

    /** Releases listed per title in the trending feeds. */
    private const int TRENDING_RELEASES_PER_TITLE = 5;

    private const string RELEASE_COLUMNS = 'r.searchname, r.guid, r.postdate, r.categories_id, r.size, r.totalpart, r.fromname, r.passwordstatus, r.grabs, r.comments, r.adddate, r.videos_id, r.tv_episodes_id, r.nfostatus';

    /**
     * @throws \Exception
     */
    public function __construct(
        ReleaseSearchService $releaseSearchService,
        ReleaseBrowseService $releaseBrowseService
    ) {
        parent::__construct($releaseSearchService, $releaseBrowseService);
    }

    /**
     * The newest releases of the whole site, of some categories, of one show or of the user's cart.
     *
     * Release ids are chosen first, from the search index or from `releases` alone, and only
     * those rows are joined to their metadata. Joining before the `LIMIT` made MariaDB read
     * and sort every release of the requested categories.
     *
     * @param  array<int, int|string>  $cat  Category ids; `[-2]` is the user's cart, `[-1]` and `[0]` every category.
     * @param  int  $limit  Items wanted; anything below 1 means the maximum. A feed always starts at the newest release.
     * @param  array<int, int|string>  $excludedCats  Category ids hidden from the user. The cart ignores them, as the cart page does.
     * @return Collection<int, Release>
     */
    public function getRss(array $cat, int $videosId, int $aniDbID, int $userID = 0, int $airDate = -1, int $limit = self::MAX_FEED_ITEMS, array $excludedCats = []): Collection
    {
        $limit = $this->feedLimit($limit);
        $isCartFeed = $cat !== [] && (int) $cat[0] === -2;
        $catSearch = '';
        if (! $isCartFeed && $cat !== [] && (int) $cat[0] !== -1) {
            $categoryFilter = Category::getCategorySearch($cat);
            $catSearch = is_string($categoryFilter) ? $categoryFilter : '';
        }
        $tvOnly = $catSearch === '' ? 'AND r.categories_id BETWEEN '.Category::TV_ROOT.' AND '.Category::TV_OTHER : '';

        $excludedIds = $isCartFeed ? [] : $this->categoryIds($excludedCats);

        $idSql = sprintf(
            'SELECT r.id FROM releases r %s %s WHERE r.passwordstatus %s %s%s %s %s %s ORDER BY r.postdate DESC LIMIT %d',
            $isCartFeed ? sprintf('INNER JOIN users_releases ur ON ur.users_id = %d AND ur.releases_id = r.id', $userID) : '',
            $airDate > -1 ? 'INNER JOIN tv_episodes tve ON tve.id = r.tv_episodes_id' : '',
            $this->releaseBrowseService->showPasswordsForRss(),
            $catSearch,
            $this->excludedCategoriesClause($excludedIds),
            $videosId > 0 ? sprintf('AND r.videos_id = %d %s', $videosId, $tvOnly) : '',
            $aniDbID > 0 ? sprintf('AND r.anidbid = %d %s', $aniDbID, $tvOnly) : '',
            $airDate > -1 ? sprintf('AND tve.firstaired >= DATE_SUB(CURDATE(), INTERVAL %d DAY)', $airDate) : '',
            $limit
        );

        // The cart has to show a change at once, so it is never cached.
        if ($isCartFeed) {
            return $this->hydrateFeedRows($this->releaseIds($idSql));
        }

        $useSearchIndex = $videosId <= 0 && $aniDbID <= 0 && $airDate <= -1 && Search::isAvailable();

        // The id query names the excluded categories, so users who may see different releases never share rows.
        return $this->rememberFeed($idSql, function () use ($idSql, $useSearchIndex, $cat, $limit, $excludedIds): Collection {
            // An empty answer from the index is not trusted: the drivers also return
            // no ids when their query fails, and the SQL below is one indexed read.
            $ids = $useSearchIndex ? $this->releaseIdsFromSearchIndex($cat, $limit, $excludedIds) : [];

            return $this->hydrateFeedRows($ids !== [] ? $ids : $this->releaseIds($idSql));
        });
    }

    /**
     * The newest releases of the shows on the user's "My Shows" list.
     *
     * @param  int  $limit  Items wanted; anything below 1 means the maximum.
     * @param  array<int, int|string>  $excludedCats
     * @return Collection<int, Release>
     */
    public function getShowsRss(int $limit, int $userID = 0, array $excludedCats = [], int $airDate = -1): Collection
    {
        $idSql = sprintf(
            "SELECT DISTINCT r.id, r.postdate FROM releases r INNER JOIN user_series us ON us.videos_id = r.videos_id AND us.users_id = %d %s WHERE (us.categories IS NULL OR us.categories = '' OR us.categories = 'NULL' OR FIND_IN_SET(r.categories_id, REPLACE(us.categories,'|',',')) > 0)%s%s AND r.categories_id BETWEEN %d AND %d AND r.passwordstatus %s ORDER BY r.postdate DESC LIMIT %d",
            $userID,
            $airDate > -1 ? 'INNER JOIN tv_episodes tve ON tve.id = r.tv_episodes_id' : '',
            $this->excludedCategoriesClause($excludedCats),
            $airDate > -1 ? sprintf(' AND tve.firstaired >= DATE_SUB(CURDATE(), INTERVAL %d DAY)', $airDate) : '',
            Category::TV_ROOT,
            Category::TV_OTHER,
            $this->releaseBrowseService->showPasswordsForRss(),
            $this->feedLimit($limit)
        );

        return $this->rememberFeed($idSql, fn (): Collection => $this->hydrateReleases(
            $this->releaseIds($idSql),
            "v.id, v.title, CONCAT(cp.title, '-', c.title) AS category_name",
            'LEFT JOIN videos v ON v.id = r.videos_id'
        ));
    }

    /**
     * The newest releases of the movies on the user's "My Movies" list.
     *
     * @param  int  $limit  Items wanted; anything below 1 means the maximum.
     * @param  array<int, int|string>  $excludedCats
     * @return Collection<int, Release>
     */
    public function getMyMoviesRss(int $limit, int $userID = 0, array $excludedCats = []): Collection
    {
        // A list entry without an imdbid would match every release that has none either.
        $idSql = sprintf(
            "SELECT DISTINCT r.id, r.postdate FROM releases r INNER JOIN user_movies um ON um.imdbid = r.imdbid AND um.users_id = %d WHERE um.imdbid <> '' AND (um.categories IS NULL OR um.categories = '' OR um.categories = 'NULL' OR FIND_IN_SET(r.categories_id, REPLACE(um.categories,'|',',')) > 0)%s AND r.categories_id BETWEEN %d AND %d AND r.passwordstatus %s ORDER BY r.postdate DESC LIMIT %d",
            $userID,
            $this->excludedCategoriesClause($excludedCats),
            Category::MOVIE_ROOT,
            Category::MOVIE_OTHER,
            $this->releaseBrowseService->showPasswordsForRss(),
            $this->feedLimit($limit)
        );

        return $this->rememberFeed($idSql, fn (): Collection => $this->hydrateReleases(
            $this->releaseIds($idSql),
            "mi.title AS releasetitle, CONCAT(cp.title, '-', c.title) AS category_name",
            'LEFT JOIN movieinfo mi ON mi.imdbid = r.imdbid'
        ));
    }

    /**
     * Ids of the newest matching releases according to the search index, newest first.
     *
     * @param  array<int, int|string>  $cat
     * @param  list<int>  $excludedIds
     * @return list<int>
     */
    private function releaseIdsFromSearchIndex(array $cat, int $limit, array $excludedIds): array
    {
        $categoryIdsRaw = Category::getCategorySearch($cat, null, true);
        $categoryIds = null;
        if (is_array($categoryIdsRaw)) {
            $categoryIds = array_map(static fn ($id): int => (int) $id, $categoryIdsRaw);
        } elseif (is_int($categoryIdsRaw) || (is_string($categoryIdsRaw) && ctype_digit((string) $categoryIdsRaw))) {
            $categoryIds = [(int) $categoryIdsRaw];
        }

        try {
            $filtered = Search::searchReleasesFiltered([
                'phrases' => null,
                'category_ids' => $categoryIds,
                'excluded_category_ids' => $excludedIds,
                'min_size' => 0,
                'max_age_days' => 0,
                'groups_id' => null,
                'password_allow_rar' => $this->releaseBrowseService->passwordAllowRar(),
                'password_status_min' => 0,
                'sort_field' => 'postdate_ts',
                'sort_dir' => 'desc',
                'try_fuzzy' => false,
            ], $limit);
        } catch (\Throwable $e) {
            if (config('app.debug')) {
                Log::debug('RSS: search index path failed, falling back to SQL', [
                    'message' => $e->getMessage(),
                ]);
            }

            return [];
        }

        return array_values(array_map(static fn ($id): int => (int) $id, $filtered['ids'] ?? []));
    }

    /**
     * @return list<int>
     */
    private function releaseIds(string $idSql): array
    {
        return array_map(static fn (object $row): int => (int) $row->id, DB::select($idSql));
    }

    /**
     * The rows of the main, category and cart feeds, with the metadata their items print.
     *
     * @param  list<int>  $ids  Release ids in feed order.
     * @return Collection<int, Release>
     */
    private function hydrateFeedRows(array $ids): Collection
    {
        return $this->hydrateReleases(
            $ids,
            "r.musicinfo_id, r.consoleinfo_id, r.bookinfo_id,
                m.cover, m.imdbid, m.rating, m.plot, m.year, m.genre, m.director, m.actors,
                CONCAT(cp.title, ' > ', c.title) AS category_name,
                mu.title AS mu_title, mu.url AS mu_url, mu.artist AS mu_artist,
                mu.publisher AS mu_publisher, mu.releasedate AS mu_releasedate,
                mu.review AS mu_review, mu.tracks AS mu_tracks, mu.cover AS mu_cover,
                mug.title AS mu_genre, co.title AS co_title, co.url AS co_url,
                co.publisher AS co_publisher, co.releasedate AS co_releasedate,
                co.review AS co_review, co.cover AS co_cover, cog.title AS co_genre,
                bo.cover AS bo_cover",
            'LEFT JOIN musicinfo mu ON mu.id = r.musicinfo_id
                LEFT JOIN genres mug ON mug.id = mu.genres_id
                LEFT JOIN consoleinfo co ON co.id = r.consoleinfo_id
                LEFT JOIN movieinfo m ON m.id = r.movieinfo_id
                LEFT JOIN genres cog ON cog.id = co.genres_id
                LEFT JOIN bookinfo bo ON bo.id = r.bookinfo_id'
        );
    }

    /**
     * Load the given releases, in the given order, with their group and category.
     *
     * @param  list<int>  $ids  Release ids in feed order.
     * @param  string  $columns  Extra select columns; must alias `category_name`.
     * @param  string  $joins  Joins those columns need (`r`, `c`, `cp` and `g` are joined already).
     * @return Collection<int, Release>
     */
    private function hydrateReleases(array $ids, string $columns, string $joins): Collection
    {
        if ($ids === []) {
            return new Collection;
        }

        $idList = implode(',', $ids);

        return Release::fromQuery(sprintf(
            'SELECT %s, %s, g.name AS group_name, COALESCE(cp.id,0) AS parentid
                FROM releases r
                LEFT JOIN categories c ON c.id = r.categories_id
                INNER JOIN root_categories cp ON cp.id = c.root_categories_id
                LEFT JOIN usenet_groups g ON g.id = r.groups_id
                %s
                WHERE r.id IN (%s)
                ORDER BY FIELD(r.id, %s)',
            self::RELEASE_COLUMNS,
            $columns,
            $joins,
            $idList,
            $idList
        ));
    }

    /**
     * Feeds expire by time only. Tying them to the release cache version would
     * rebuild every feed each time any release changes.
     *
     * @param  \Closure(): Collection<int, Release>  $rows
     * @return Collection<int, Release>
     */
    private function rememberFeed(string $idSql, \Closure $rows): Collection
    {
        return Cache::remember(
            'rss:'.md5($idSql),
            now()->addMinutes((int) config('nntmux.cache_expiry_medium')),
            $rows
        );
    }

    private function feedLimit(int $limit): int
    {
        return $limit < 1 ? self::MAX_FEED_ITEMS : min($limit, self::MAX_FEED_ITEMS);
    }

    /**
     * @param  array<int, int|string>  $excludedCategories
     */
    private function excludedCategoriesClause(array $excludedCategories): string
    {
        $categoryIds = $this->categoryIds($excludedCategories);

        return $categoryIds === [] ? '' : ' AND r.categories_id NOT IN ('.implode(',', $categoryIds).')';
    }

    /**
     * Distinct ids in ascending order, so the same set always builds the same SQL and cache key.
     *
     * @param  array<int, int|string>  $categoryIds
     * @return list<int>
     */
    private function categoryIds(array $categoryIds): array
    {
        $ids = array_values(array_unique(array_map(intval(...), $categoryIds)));
        sort($ids);

        return $ids;
    }

    /**
     * The newest releases of each trending movie, in chart order.
     *
     * @param  list<string>  $imdbIds  The chart's movies, best first (see TrendingService).
     * @param  array<int, int|string>  $excludedCategories  Category ids hidden from the user.
     * @return \Illuminate\Support\Collection<int, mixed>
     */
    public function getTrendingMoviesRss(array $imdbIds, array $excludedCategories = [])
    {
        if ($imdbIds === []) {
            return collect([]);
        }

        $placeholders = implode(',', array_fill(0, count($imdbIds), '?'));
        $sql = sprintf(
            "SELECT * FROM (
                SELECT
                    r.searchname, r.guid, r.postdate, r.categories_id, r.size,
                    r.totalpart, r.fromname, r.passwordstatus, r.grabs, r.comments,
                    r.adddate, r.imdbid,
                    m.title, m.year, m.rating, m.plot, m.genre, m.cover, m.tmdbid, m.traktid,
                    g.name AS group_name,
                    CONCAT(cp.title, ' > ', c.title) AS category_name,
                    COALESCE(cp.id,0) AS parentid,
                    ROW_NUMBER() OVER (PARTITION BY r.imdbid ORDER BY r.postdate DESC) as rn
                FROM releases r
                INNER JOIN movieinfo m ON m.imdbid = r.imdbid
                LEFT JOIN categories c ON c.id = r.categories_id
                INNER JOIN root_categories cp ON cp.id = c.root_categories_id
                LEFT JOIN usenet_groups g ON g.id = r.groups_id
                WHERE r.imdbid IN (%s)
                    AND r.categories_id BETWEEN %d AND %d
                    AND r.passwordstatus %s
                    %s
            ) AS ranked
            WHERE rn <= %d
            ORDER BY FIELD(imdbid, %s), postdate DESC",
            $placeholders,
            Category::MOVIE_ROOT,
            Category::MOVIE_OTHER,
            $this->releaseBrowseService->showPasswordsForRss(),
            $this->excludedCategoriesClause($excludedCategories),
            self::TRENDING_RELEASES_PER_TITLE,
            $placeholders
        );

        return $this->rememberTrendingReleases($sql, [...$imdbIds, ...$imdbIds]);
    }

    /**
     * The newest releases of each trending TV show, in chart order.
     *
     * @param  list<int>  $videoIds  The chart's shows, best first (see TrendingService).
     * @param  array<int, int|string>  $excludedCategories  Category ids hidden from the user.
     * @return \Illuminate\Support\Collection<int, mixed>
     */
    public function getTrendingShowsRss(array $videoIds, array $excludedCategories = [])
    {
        if ($videoIds === []) {
            return collect([]);
        }

        $placeholders = implode(',', array_fill(0, count($videoIds), '?'));
        $sql = sprintf(
            "SELECT * FROM (
                SELECT
                    r.searchname, r.guid, r.postdate, r.categories_id, r.size,
                    r.totalpart, r.fromname, r.passwordstatus, r.grabs, r.comments,
                    r.adddate, r.videos_id, r.tv_episodes_id,
                    v.title, v.started, v.tvdb, v.tvmaze, v.trakt, v.tmdb, v.countries_id,
                    ti.summary, ti.image,
                    g.name AS group_name,
                    CONCAT(cp.title, ' > ', c.title) AS category_name,
                    COALESCE(cp.id,0) AS parentid,
                    ROW_NUMBER() OVER (PARTITION BY r.videos_id ORDER BY r.postdate DESC) as rn
                FROM releases r
                INNER JOIN videos v ON v.id = r.videos_id
                INNER JOIN tv_info ti ON ti.videos_id = v.id
                LEFT JOIN categories c ON c.id = r.categories_id
                INNER JOIN root_categories cp ON cp.id = c.root_categories_id
                LEFT JOIN usenet_groups g ON g.id = r.groups_id
                WHERE r.videos_id IN (%s)
                    AND r.categories_id BETWEEN %d AND %d
                    AND r.passwordstatus %s
                    %s
            ) AS ranked
            WHERE rn <= %d
            ORDER BY FIELD(videos_id, %s), postdate DESC",
            $placeholders,
            Category::TV_ROOT,
            Category::TV_OTHER,
            $this->releaseBrowseService->showPasswordsForRss(),
            $this->excludedCategoriesClause($excludedCategories),
            self::TRENDING_RELEASES_PER_TITLE,
            $placeholders
        );

        return $this->rememberTrendingReleases($sql, [...$videoIds, ...$videoIds]);
    }

    /**
     * @param  list<int|string>  $bindings
     * @return \Illuminate\Support\Collection<int, mixed>
     */
    private function rememberTrendingReleases(string $sql, array $bindings)
    {
        return Cache::remember(
            'rss_trending:'.md5($sql.'|'.implode(',', $bindings)),
            max(1, (int) config('nntmux.trending.cache_ttl', 900)),
            static fn () => Release::fromQuery($sql, $bindings)
        );
    }

    /**
     * Get the first instance of a column from a table where the column is greater than 0, ordered by a specified column.
     *
     * @param  string  $column  The column to select and check
     * @param  string  $table  The table to query
     * @param  string  $order  The column to order by
     * @return object|null The first instance found or null if none found
     */
    public function getFirstInstance(string $column, string $table, string $order)
    {
        return DB::table($table)
            ->select([$column])
            ->where($column, '>', 0)
            ->orderBy($order)
            ->first();
    }
}
