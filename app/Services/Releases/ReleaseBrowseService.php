<?php

declare(strict_types=1);

namespace App\Services\Releases;

use App\Facades\Search;
use App\Models\Category;
use App\Models\Release;
use App\Models\UsenetGroup;
use App\Services\Api\V2\ApiReleaseFilters;
use App\Services\Categorization\SecondaryCategories;
use App\Services\Configuration\ConfigurationProvider;
use App\Services\Search\Support\SearchFailureTracker;
use App\Support\ReleaseSearchIndexDocument;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Service for browsing and ordering releases on the frontend.
 */
class ReleaseBrowseService
{
    private const CACHE_VERSION_KEY = 'releases:cache_version';

    private const API_BROWSE_FRESH_SECONDS = 60;

    private const API_BROWSE_STALE_SECONDS = 300;

    private const API_BROWSE_SEARCH_BLOCK_SIZE = 500;

    private const API_BROWSE_SEARCH_BLOCK_MAX_PAGE_SIZE = 100;

    private const API_BROWSE_SEARCH_BLOCK_START_OFFSET = 100;

    // RAR/ZIP Password indicator.
    public const PASSWD_NONE = 0; // No password.

    public const PASSWD_RAR = 1; // Definitely passworded.

    public function __construct() {}

    /**
     * Used for Browse results on the web frontend with optional search term filtering via search index.
     * Selects only columns needed by the browse/search Blade views.
     *
     * @param  string|null  $searchTerm  Optional search term to filter by (uses search index)
     * @param  array<int, int>  $excludedCats
     * @return Collection|mixed
     */
    public function getBrowseRange(mixed $page, mixed $cat, mixed $start, mixed $num, mixed $orderBy, int $maxAge = -1, array $excludedCats = [], int|string $groupName = -1, int $minSize = 0, ?string $searchTerm = null): mixed
    {
        return $this->executeBrowseQuery('browse', $page, $cat, $start, $num, $orderBy, $maxAge, $excludedCats, $groupName, $minSize, $searchTerm);
    }

    /**
     * Used for API results. Selects additional columns needed by ApiTransformer
     * (movie IDs, TV episode info, external IDs).
     *
     * @param  string|null  $searchTerm  Optional search term to filter by (uses search index)
     * @param  array<int, int>  $excludedCats
     * @return Collection|mixed
     */
    public function getBrowseRangeForApi(mixed $page, mixed $cat, mixed $start, mixed $num, mixed $orderBy, int $maxAge = -1, array $excludedCats = [], int|string $groupName = -1, int $minSize = 0, ?string $searchTerm = null, ?ApiReleaseFilters $filters = null): mixed
    {
        return $this->executeBrowseQuery('api', $page, $cat, $start, $num, $orderBy, $maxAge, $excludedCats, $groupName, $minSize, $searchTerm, $filters);
    }

    /**
     * Shared implementation for browse and API range queries.
     * Builds different SELECT/JOIN clauses depending on the purpose.
     *
     * @param  string  $purpose  'browse' for web views, 'api' for API responses
     * @param  string|null  $searchTerm  Optional search term to filter by (uses search index)
     * @param  array<int, int>  $excludedCats
     * @return Collection|mixed
     */
    private function executeBrowseQuery(string $purpose, mixed $page, mixed $cat, mixed $start, mixed $num, mixed $orderBy, int $maxAge = -1, array $excludedCats = [], int|string $groupName = -1, int $minSize = 0, ?string $searchTerm = null, ?ApiReleaseFilters $filters = null): mixed
    {
        $page = max(1, $page);
        $start = max(0, $start);

        $orderBy = $this->getBrowseOrder($orderBy);

        if ($searchTerm === null && $purpose === 'api' && Search::isAvailable()) {
            $indexSort = $this->browseOrderToIndexSortField($orderBy[0]);
            if ($indexSort !== null) {
                return $this->executeApiBrowseViaSearchIndex(
                    $cat,
                    $start,
                    $num,
                    $orderBy,
                    $maxAge,
                    $excludedCats,
                    $groupName,
                    $minSize,
                    $indexSort, $filters
                );
            }
        }

        // Use search index filtering when a search term is provided
        $searchIndexFilter = '';
        $searchIndexIds = [];
        $searchIndexTotal = null;
        if (! empty($searchTerm) && Search::isAvailable()) {
            $indexSort = $this->browseOrderToIndexSortField($orderBy[0]);
            if ($indexSort !== null) {
                $categoryIdsRaw = Category::getCategorySearch(\is_array($cat) ? $cat : [], null, true);
                $categoryIds = null;
                if (is_array($categoryIdsRaw)) {
                    $categoryIds = array_map(static fn ($id): int => (int) $id, $categoryIdsRaw);
                } elseif (is_int($categoryIdsRaw) || (is_string($categoryIdsRaw) && ctype_digit((string) $categoryIdsRaw))) {
                    $categoryIds = [(int) $categoryIdsRaw];
                }
                $groupId = null;
                if ((int) $groupName !== -1) {
                    $resolved = UsenetGroup::getIDByName((string) $groupName);
                    if ($resolved) {
                        $groupId = (int) $resolved;
                    }
                }
                $filtered = Search::searchReleasesFiltered([
                    'phrases' => ['searchname' => $searchTerm],
                    'category_ids' => $categoryIds,
                    'excluded_category_ids' => $excludedCats,
                    'min_size' => $minSize,
                    'max_age_days' => $maxAge,
                    'groups_id' => $groupId,
                    'password_allow_rar' => $this->passwordAllowRar(),
                    'sort_field' => $indexSort,
                    'sort_dir' => $orderBy[1] ?? 'desc',
                    'try_fuzzy' => true,
                ], (int) $num, (int) $start);
                $searchIndexIds = $filtered['ids'];
                $searchIndexTotal = $filtered['total'];
                if ($searchIndexIds === []) {
                    return [];
                }
                $searchIndexFilter = sprintf(' AND r.id IN (%s)', implode(',', array_map(static fn ($id): int => (int) $id, $searchIndexIds)));
            } else {
                $searchResult = Search::searchReleasesWithFuzzy(['searchname' => $searchTerm], $num * 10);
                $searchIndexIds = $searchResult['ids'] ?? [];

                if (config('app.debug') && ($searchResult['fuzzy'] ?? false)) {
                    Log::debug('getBrowseRange: Using fuzzy search results for browse filtering');
                }

                if ($searchIndexIds === []) {
                    return [];
                }

                $searchIndexFilter = sprintf(' AND r.id IN (%s)', implode(',', array_map(static fn ($id): int => (int) $id, $searchIndexIds)));
            }
        }

        // Build SELECT and JOINs based on purpose
        if ($purpose === 'api') {
            // API needs category-specific fields for ApiTransformer
            $outerSelect = 'SELECT r.id, '.SecondaryCategories::PROJECTION.", r.searchname, r.guid, r.postdate, r.categories_id, r.size, r.totalpart, r.fromname, r.passwordstatus, r.grabs, r.comments, r.adddate, r.videos_id, r.haspreview, r.nfostatus, r.group_name,
				c.root_categories_id AS parentid, CONCAT(cp.title, ' > ', c.title) AS category_name,
				rn.releases_id AS nfoid,
				v.tvdb, v.trakt, v.tvrage, v.tvmaze, v.imdb, v.tmdb,
				m.imdbid, m.tmdbid, m.traktid,
				tve.title, tve.series, tve.episode, tve.firstaired";
            $outerJoins = 'LEFT JOIN categories c ON c.id = r.categories_id
			LEFT JOIN root_categories cp ON cp.id = c.root_categories_id
			LEFT OUTER JOIN videos v ON r.videos_id = v.id
			LEFT OUTER JOIN tv_episodes tve ON r.tv_episodes_id = tve.id
			LEFT OUTER JOIN movieinfo m ON m.id = r.movieinfo_id
			LEFT OUTER JOIN release_nfos rn ON rn.releases_id = r.id';
            $innerSelect = 'SELECT r.id, r.searchname, r.guid, r.postdate, r.groups_id, r.categories_id, r.size, r.totalpart, r.fromname, r.passwordstatus, r.grabs, r.comments, r.adddate, r.videos_id, r.tv_episodes_id, r.haspreview, r.nfostatus, g.name AS group_name, r.movieinfo_id';
        } else {
            // Browse only needs columns used in browse/index.blade.php and search/index.blade.php
            $outerSelect = 'SELECT r.id, '.SecondaryCategories::PROJECTION.", r.searchname, r.guid, r.postdate, r.categories_id, r.size, r.totalpart, r.fromname, r.grabs, r.comments, r.adddate, r.videos_id, r.haspreview, r.jpgstatus, r.nfostatus, r.group_name,
				CONCAT(cp.title, ' > ', c.title) AS category_name,
				MAX(df.failed) AS failed_count,
        COUNT(DISTINCT rr.id) AS total_report_count,
				COUNT(DISTINCT CASE WHEN rr.status IN ('pending', 'reviewed', 'resolved') THEN rr.id ELSE NULL END) AS report_count,
				GROUP_CONCAT(DISTINCT CASE WHEN rr.status IN ('pending', 'reviewed', 'resolved') THEN rr.reason ELSE NULL END SEPARATOR ', ') AS report_reasons,
        GROUP_CONCAT(DISTINCT rr.reason SEPARATOR ', ') AS all_report_reasons,
        SUBSTRING_INDEX(GROUP_CONCAT(rr.reason ORDER BY rr.created_at DESC SEPARATOR ','), ',', 1) AS latest_report_reason,
        SUBSTRING_INDEX(GROUP_CONCAT(COALESCE(NULLIF(rr.description, ''), 'No additional report details were provided.') ORDER BY rr.created_at DESC SEPARATOR ' || '), ' || ', 1) AS latest_report_description,
        COUNT(DISTINCT CASE WHEN rr.response IS NOT NULL AND rr.response != '' AND rr.response_is_public = 1 THEN rr.id ELSE NULL END) AS report_response_count,
        MAX(CASE WHEN rr.response IS NOT NULL AND rr.response != '' AND rr.response_is_public = 1 THEN rr.responded_at ELSE NULL END) AS latest_report_response_at,
				rn.releases_id AS nfoid,
				re.releases_id AS reid,
				m.imdbid";
            $outerJoins = 'LEFT JOIN categories c ON c.id = r.categories_id
			LEFT JOIN root_categories cp ON cp.id = c.root_categories_id
			LEFT OUTER JOIN movieinfo m ON m.id = r.movieinfo_id
			LEFT OUTER JOIN video_data re ON re.releases_id = r.id
			LEFT OUTER JOIN release_nfos rn ON rn.releases_id = r.id
      LEFT OUTER JOIN dnzb_failures df ON df.release_id = r.id
      LEFT OUTER JOIN release_reports rr ON rr.releases_id = r.id';
            $innerSelect = 'SELECT r.id, r.searchname, r.guid, r.postdate, r.groups_id, r.categories_id, r.size, r.totalpart, r.fromname, r.passwordstatus, r.grabs, r.comments, r.adddate, r.videos_id, r.haspreview, r.jpgstatus, r.nfostatus, g.name AS group_name, r.movieinfo_id';
        }

        $conditions = $this->browseConditions($cat, $maxAge, $excludedCats, $groupName, $minSize, $filters);
        $where = $conditions->where().$searchIndexFilter;
        $tieBreak = $filters !== null ? ', r.id DESC' : '';
        $sort = $orderBy[0].' '.$orderBy[1].$tieBreak;
        $limit = $this->buildLimitClause($start, $num);
        $qry = $outerSelect."
            FROM (
                {$innerSelect}
                FROM releases r
                LEFT JOIN usenet_groups g ON g.id = r.groups_id
                {$where}
                ORDER BY {$sort} {$limit}
            ) r
            {$outerJoins}
            GROUP BY r.id
            ORDER BY {$sort}";

        // API callers already cache the completed page in ApiReleaseRowCache.
        if ($purpose === 'browse') {
            $cacheKey = md5(serialize([self::getCacheVersion(), $qry, $conditions->bindings, $page, (int) config('nntmux.max_pager_results', 500000)]));
            $releases = Cache::get($cacheKey);
            if ($releases !== null) {
                return $releases;
            }
        }
        $sql = DB::select($qry, $conditions->bindings);
        if (\count($sql) > 0) {
            // When using search index, use the ID count for total rows
            if (! empty($searchIndexIds)) {
                $sql[0]->_totalcount = $sql[0]->_totalrows = $searchIndexTotal ?? count($searchIndexIds);
            } else {
                $possibleRows = $this->countMatches($conditions, (int) $groupName !== -1);
                $sql[0]->_totalcount = $sql[0]->_totalrows = $possibleRows;
            }
        }
        if (isset($cacheKey)) {
            Cache::put($cacheKey, $sql, now()->addMinutes(config('nntmux.cache_expiry_medium')));
        }

        return $sql;
    }

    /**
     * Count only as many matches as the numbered pager can display.
     *
     * @param  array<array-key, mixed>  $cat
     * @param  array<int, int>  $excludedCats
     */
    public function getBrowseCount(array $cat, int $maxAge = -1, array $excludedCats = [], int|string $groupName = -1, int $minSize = 0, ?ApiReleaseFilters $filters = null): int
    {
        $conditions = $this->browseConditions($cat, $maxAge, $excludedCats, $groupName, $minSize, $filters);

        return $this->countMatches($conditions, (int) $groupName !== -1);
    }

    /**
     * @param  array<array-key, mixed>  $cat
     * @param  array<int, int>  $excludedCats
     */
    private function browseConditions(array $cat, int $maxAge, array $excludedCats, int|string $groupName, int $minSize, ?ApiReleaseFilters $filters): ReleaseQueryConditions
    {
        $conditions = new ReleaseQueryConditions;
        $conditions->add('r.passwordstatus '.$this->showPasswords());
        $conditions->addCategories($cat, $excludedCats);
        if ((int) $groupName !== -1) {
            $conditions->add('g.name = ?', (string) $groupName);
        }
        $conditions->addBounds($maxAge, $minSize, $filters);

        return $conditions;
    }

    private function countMatches(ReleaseQueryConditions $conditions, bool $joinGroup): int
    {
        $maxResults = (int) config('nntmux.max_pager_results', 500000);
        $cacheExpiry = (int) config('nntmux.cache_expiry_short', 5);
        $from = 'FROM releases r';
        if ($joinGroup) {
            $from .= ' INNER JOIN usenet_groups g ON g.id = r.groups_id';
        }
        $from .= ' '.$conditions->where();
        $query = $maxResults > 0
            ? "SELECT COUNT(*) AS count FROM (SELECT 1 {$from} LIMIT {$maxResults}) AS matches"
            : "SELECT COUNT(*) AS count {$from}";
        $cacheKey = 'browse_count_'.md5(serialize([self::getCacheVersion(), $query, $conditions->bindings]));

        try {
            return (int) BrowseCache::remember($cacheKey, $cacheExpiry * 2, static fn () => DB::scalar($query, $conditions->bindings));
        } catch (\Exception $e) {
            Log::error('getBrowseCount failed', ['error' => $e->getMessage()]);

            return 0;
        }
    }

    /**
     * Map SQL browse order column to a numeric field stored in the search index.
     */
    private function browseOrderToIndexSortField(string $field): ?string
    {
        return match ($field) {
            'postdate' => 'postdate_ts',
            'adddate' => 'adddate_ts',
            'size' => 'size',
            'totalpart' => 'totalpart',
            'grabs' => 'grabs',
            'categories_id' => 'categories_id',
            default => null,
        };
    }

    /**
     * API browse without text: filter and sort via search engine, hydrate rows from SQL.
     *
     * @param  array<string, mixed>  $cat
     * @param  array<int, int>  $excludedCats
     * @param  array{0: string, 1: string}  $orderBy
     */
    private function executeApiBrowseViaSearchIndex(
        mixed $cat,
        mixed $start,
        mixed $num,
        array $orderBy,
        int $maxAge,
        array $excludedCats,
        int|string $groupName,
        int $minSize,
        string $indexSortField,
        ?ApiReleaseFilters $filters = null,
    ): mixed {
        $cacheVersion = self::getCacheVersion();

        $categoryIdsRaw = Category::getCategorySearch(is_array($cat) ? $cat : [], null, true);
        $categoryIds = null;
        if (is_array($categoryIdsRaw)) {
            $categoryIds = array_map(static fn ($id): int => (int) $id, $categoryIdsRaw);
        } elseif (is_int($categoryIdsRaw) || (is_string($categoryIdsRaw) && ctype_digit((string) $categoryIdsRaw))) {
            $categoryIds = [(int) $categoryIdsRaw];
        }

        $groupId = null;
        if ((int) $groupName !== -1) {
            $resolved = UsenetGroup::getIDByName((string) $groupName);
            if ($resolved) {
                $groupId = (int) $resolved;
            }
        }

        $criteria = [
            ...($filters?->indexCriteria() ?? []),
            'phrases' => null,
            'category_ids' => $categoryIds,
            'excluded_category_ids' => $excludedCats,
            'min_size' => $minSize,
            'max_age_days' => $maxAge,
            'groups_id' => $groupId,
            'password_allow_rar' => $this->passwordAllowRar(),
            'sort_field' => $indexSortField,
            'sort_dir' => $orderBy[1] ?? 'desc',
            'try_fuzzy' => false,
            'include_documents' => true,
        ];

        $requestedLimit = max(1, (int) $num);
        $requestedOffset = max(0, (int) $start);
        $blockOffset = $requestedOffset >= self::API_BROWSE_SEARCH_BLOCK_START_OFFSET
            ? self::API_BROWSE_SEARCH_BLOCK_START_OFFSET
                + intdiv(
                    $requestedOffset - self::API_BROWSE_SEARCH_BLOCK_START_OFFSET,
                    self::API_BROWSE_SEARCH_BLOCK_SIZE
                ) * self::API_BROWSE_SEARCH_BLOCK_SIZE
            : $requestedOffset;
        $sliceOffset = $requestedOffset - $blockOffset;
        $useBlockCache = $requestedLimit <= self::API_BROWSE_SEARCH_BLOCK_MAX_PAGE_SIZE
            && $requestedOffset >= self::API_BROWSE_SEARCH_BLOCK_START_OFFSET
            && $sliceOffset + $requestedLimit <= self::API_BROWSE_SEARCH_BLOCK_SIZE;

        $searchOffset = $useBlockCache ? $blockOffset : $requestedOffset;
        $searchLimit = $useBlockCache ? self::API_BROWSE_SEARCH_BLOCK_SIZE : $requestedLimit;

        $cacheCriteria = $criteria;
        if ($filters !== null) {
            // Cache by the requested age, not a different absolute cutoff every second.
            unset($cacheCriteria['max_date']);
            $cacheCriteria['min_age_days'] = $filters->minAge;
        }
        if (is_array($cacheCriteria['category_ids'])) {
            sort($cacheCriteria['category_ids']);
        }
        sort($cacheCriteria['excluded_category_ids']);

        $searchCacheKey = 'release-api-browse:3:'.md5($cacheVersion.serialize([
            'driver' => config('search.default'),
            'generation' => config('search.index_generation', '1'),
            'criteria' => $cacheCriteria,
            'limit' => $searchLimit,
            'offset' => $searchOffset,
        ]));

        $filteredBlock = $this->browseBlock($searchCacheKey, $criteria, $searchLimit, $searchOffset);

        $filtered = $filteredBlock;
        if ($useBlockCache) {
            $filtered['ids'] = array_slice($filteredBlock['ids'] ?? [], $sliceOffset, $requestedLimit);

            if (is_array($filteredBlock['documents'] ?? null)) {
                $filtered['documents'] = array_slice($filteredBlock['documents'], $sliceOffset, $requestedLimit);
            }
        }

        if ($filtered['ids'] === []) {
            return [];
        }

        if (! empty($filtered['documents'])) {
            $documents = array_map(ReleaseSearchIndexDocument::toApiRow(...), $filtered['documents']);

            if ($documents !== []) {
                $documents[0]->_totalcount = $documents[0]->_totalrows = (int) ($filtered['total'] ?? count($documents));
            }

            return $documents;
        }

        $ids = array_map(static fn (int|string $id): int => (int) $id, $filtered['ids']);
        $idList = implode(',', $ids);
        $fieldOrder = implode(',', $ids);

        $sql = sprintf(
            'SELECT r.id, '.SecondaryCategories::PROJECTION.", r.searchname, r.guid, r.postdate, r.categories_id, r.size, r.totalpart, r.fromname, r.passwordstatus, r.grabs, r.comments, r.adddate, r.videos_id, r.haspreview, r.nfostatus, r.group_name,
				c.root_categories_id AS parentid, CONCAT(cp.title, ' > ', c.title) AS category_name,
				rn.releases_id AS nfoid,
				v.tvdb, v.trakt, v.tvrage, v.tvmaze, v.imdb, v.tmdb,
				m.imdbid, m.tmdbid, m.traktid,
				tve.title, tve.series, tve.episode, tve.firstaired
			FROM (
				SELECT r.id, r.searchname, r.guid, r.postdate, r.groups_id, r.categories_id, r.size, r.totalpart, r.fromname, r.passwordstatus, r.grabs, r.comments, r.adddate, r.videos_id, r.tv_episodes_id, r.haspreview, r.nfostatus, g.name AS group_name, r.movieinfo_id
				FROM releases r
				LEFT JOIN usenet_groups g ON g.id = r.groups_id
				WHERE r.id IN (%s)
			) r
			LEFT JOIN categories c ON c.id = r.categories_id
			LEFT JOIN root_categories cp ON cp.id = c.root_categories_id
			LEFT OUTER JOIN videos v ON r.videos_id = v.id
			LEFT OUTER JOIN tv_episodes tve ON r.tv_episodes_id = tve.id
			LEFT OUTER JOIN movieinfo m ON m.id = r.movieinfo_id
			LEFT OUTER JOIN release_nfos rn ON rn.releases_id = r.id
			GROUP BY r.id
			ORDER BY FIELD(r.id, %s)",
            $idList,
            $fieldOrder
        );

        // Identical ID lists may belong to different filters with different totals.
        $sqlResult = DB::select($sql);
        if (count($sqlResult) > 0) {
            $sqlResult[0]->_totalcount = $sqlResult[0]->_totalrows = $filtered['total'];
        }

        return $sqlResult;
    }

    /**
     * A failed engine query also returns an empty list. Never store it as a successful
     * empty block or let a failed deferred refresh overwrite a usable stale block.
     *
     * @param  array<string, mixed>  $criteria
     * @return array<string, mixed>
     */
    private function browseBlock(string $key, array $criteria, int $limit, int $offset): array
    {
        $load = static function () use ($key, $criteria, $limit, $offset): array {
            $failures = app(SearchFailureTracker::class);
            $before = $failures->count();
            $result = Search::searchReleasesFiltered($criteria, $limit, $offset);
            if (($result['available'] ?? true) === false && $failures->count() === $before) {
                $failures->record();
            }
            if ($failures->count() === $before) {
                Cache::put($key, [
                    'fresh_until' => now()->getTimestamp() + self::API_BROWSE_FRESH_SECONDS,
                    'result' => $result,
                ], self::API_BROWSE_STALE_SECONDS);
            }

            return $result;
        };

        $entry = Cache::get($key);
        if ($entry === null) {
            return $load();
        }

        if ($entry['fresh_until'] <= now()->getTimestamp()) {
            $deadline = $entry['fresh_until'];
            \Illuminate\Support\defer(static function () use ($key, $load, $deadline): void {
                Cache::lock($key.':refresh', 15)->get(static function () use ($key, $load, $deadline): void {
                    if ((Cache::get($key)['fresh_until'] ?? null) === $deadline) {
                        $load();
                    }
                });
            }, $key);
        }

        return $entry['result'];
    }

    /**
     * Get the passworded releases clause.
     */
    public function showPasswords(): string
    {
        $show = (int) app(ConfigurationProvider::class)->ingestion()->showPasswordedReleases;
        $setting = $show;

        return match ($setting) {
            1 => '<= '.self::PASSWD_RAR,
            default => '<= '.self::PASSWD_NONE,
        };
    }

    /**
     * When true, search/browse includes RAR-passworded releases (passwordstatus <= 1).
     */
    public function passwordAllowRar(): bool
    {
        return (int) app(ConfigurationProvider::class)->ingestion()->showPasswordedReleases === 1;
    }

    /**
     * Password clause for RSS/feed SQL: excludes untested backlog (passwordstatus = -1).
     * Site search and browse use {@see showPasswords()} which includes -1 until post-processing.
     */
    public function showPasswordsForRss(): string
    {
        return $this->passwordAllowRar()
            ? 'BETWEEN '.self::PASSWD_NONE.' AND '.self::PASSWD_RAR
            : '= '.self::PASSWD_NONE;
    }

    /**
     * Use to order releases on site.
     *
     * @param  array<string, mixed>  $orderBy
     * @return array{string, string}
     */
    public function getBrowseOrder(array|string $orderBy): array
    {
        $orderArr = explode('_', ($orderBy === '' ? 'posted_desc' : $orderBy));
        $orderField = match ($orderArr[0]) {
            'cat' => 'categories_id',
            'name' => 'searchname',
            'size' => 'size',
            'files' => 'totalpart',
            'stats' => 'grabs',
            'added' => 'adddate',
            default => 'postdate',
        };

        return [$orderField, isset($orderArr[1]) && preg_match('/^(asc|desc)$/i', $orderArr[1]) ? $orderArr[1] : 'desc'];
    }

    /**
     * LIMIT/OFFSET for the browse query; a non-positive limit means no limit.
     */
    private function buildLimitClause(mixed $start, mixed $num): string
    {
        $limit = (int) $num;
        if ($limit <= 0) {
            return '';
        }

        return sprintf(' LIMIT %d OFFSET %d', $limit, max(0, (int) $start));
    }

    /**
     * Return ordering types usable on site.
     *
     * @return array<int, string>
     */
    public function getBrowseOrdering(): array
    {
        return [
            'name_asc',
            'name_desc',
            'cat_asc',
            'cat_desc',
            'posted_asc',
            'posted_desc',
            'added_asc',
            'added_desc',
            'size_asc',
            'size_desc',
            'files_asc',
            'files_desc',
            'stats_asc',
            'stats_desc',
        ];
    }

    /**
     * Invalidate every cached release result. With $minIntervalSeconds, bumps inside that
     * window after the last accepted one are dropped, so frequent callers cannot keep the
     * caches cold; a dropped change shows once the cached entries expire.
     */
    public static function bumpCacheVersion(int $minIntervalSeconds = 0): void
    {
        if ($minIntervalSeconds > 0 && ! Cache::add(self::CACHE_VERSION_KEY.':bump_guard', true, $minIntervalSeconds)) {
            return;
        }

        $current = (int) Cache::get(self::CACHE_VERSION_KEY, 1);
        Cache::forever(self::CACHE_VERSION_KEY, $current + 1);
    }

    public static function getCacheVersion(): int
    {
        return (int) Cache::get(self::CACHE_VERSION_KEY, 1);
    }

    /**
     * Search releases using the search index with category filtering.
     * This method pre-filters results via the search index before hitting the database,
     * significantly improving performance for searches with text terms.
     *
     * @param  string  $searchTerm  Search term to match
     * @param  array<string, mixed>  $categories  Category IDs to filter by (optional)
     * @param  int  $limit  Maximum number of results
     * @return array<string, mixed> Array of release IDs matching the search criteria
     */
    public function searchByIndexWithCategories(string $searchTerm, array $categories = [], int $limit = 1000): array
    {
        if (empty($searchTerm) || ! Search::isAvailable()) {
            return [];
        }

        $searchResult = Search::searchReleasesWithFuzzy(['searchname' => $searchTerm], $limit);
        $releaseIds = $searchResult['ids'] ?? [];

        if (empty($releaseIds)) {
            return [];
        }

        // If categories are specified, filter the results by querying the database for just the IDs
        if (! empty($categories) && ! in_array(-1, $categories, true)) {
            $filteredIds = Release::query()
                ->from('releases as r')->select('r.id')
                ->whereIn('r.id', $releaseIds)
                ->whereRaw(ReleaseCategoryFilter::sql($categories))
                ->pluck('id')
                ->toArray();

            return $filteredIds;
        }

        return $releaseIds;
    }

    /**
     * Get releases by external media ID using search index.
     * Useful for movie/TV browse pages that need to find all releases for a specific movie/show.
     *
     * @param  array<string, mixed>  $externalIds  Associative array of external IDs (e.g., ['imdbid' => 123456])
     * @param  int  $limit  Maximum number of results
     * @return array<string, mixed> Array of release IDs
     */
    public function getReleasesByExternalId(array $externalIds, int $limit = 100): array
    {
        if (empty($externalIds) || ! Search::isAvailable()) {
            return [];
        }

        return Search::searchReleasesByExternalId($externalIds, $limit);
    }
}
