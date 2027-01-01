<?php

declare(strict_types=1);

namespace App\Services\Releases;

use App\Enums\SecondarySearchIndex;
use App\Enums\TvLookupStatus;
use App\Facades\Search;
use App\Models\AnidbInfo;
use App\Models\Category;
use App\Models\Release;
use App\Models\UsenetGroup;
use App\Services\Api\V2\ApiReleaseFilters;
use App\Services\Categorization\SecondaryCategories;
use App\Services\Configuration\ConfigurationProvider;
use App\Services\Search\DTO\ReleaseSearchQuery;
use App\Services\Search\DTO\SearchCursor;
use App\Services\Search\Support\ReleaseNameQuery;
use App\Support\ReleaseSearchIndexDocument;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Service for searching releases.
 */
class ReleaseSearchService
{
    /** Legacy advanced-search links use preset IDs instead of megabytes. */
    public const SIZE_BUCKETS_MB = [1 => 100, 200, 500, 1000, 2000, 3000, 4000, 8000, 16000, 32000, 64000];

    private const CACHE_VERSION_KEY = 'releases:cache_version';

    private const SEARCH_INDEX_BUFFER_PAGES = 10;

    private const SEARCH_INDEX_MIN_CANDIDATES = 250;

    private const SEARCH_INDEX_MAX_CANDIDATES = 2000;

    // RAR/ZIP Password indicator.
    public const PASSWD_NONE = 0;

    public const PASSWD_RAR = 1;

    public function __construct() {}

    /**
     * Function for searching on the site (by subject, searchname or advanced).
     *
     * @param  array<int|string, mixed>  $cat  Category IDs (list or associative)
     * @param  array<int, int>  $excludedCats
     * @param  array<string, mixed>  $orderBy
     * @param  array<string, mixed>  $searchArr
     * @return array|Collection|mixed
     */
    public function search(
        array $searchArr,
        mixed $groupName,
        mixed $sizeFrom,
        mixed $sizeTo,
        mixed $daysNew,
        mixed $daysOld,
        int $offset = 0,
        int $limit = 1000,
        array|string $orderBy = '',
        int $maxAge = -1,
        array $excludedCats = [],
        string $type = 'basic',
        array $cat = [-1],
        int $minSize = 0,
        int $maxSize = 0
    ): mixed {
        if (config('app.debug')) {
            Log::debug('ReleaseSearchService::search called', [
                'searchArr' => $searchArr,
                'limit' => $limit,
                'type' => $type,
            ]);
        }

        // Filter out -1 values and empty strings
        $searchFields = Arr::where($searchArr, static function ($value) {
            return $value !== -1 && $value !== '' && $value !== null;
        });

        if ($searchFields === []) {
            return collect();
        }

        $categoryIds = $this->resolveSearchCategoryIds($cat, $excludedCats);
        if ($categoryIds === []) {
            return collect();
        }

        $orderBy = $this->getBrowseOrder($orderBy === '' ? 'posted_desc' : $orderBy);

        $groupId = null;
        if ((string) $groupName !== '' && (string) $groupName !== '-1') {
            $resolved = UsenetGroup::getIDByName((string) $groupName);
            if (! $resolved) {
                return collect();
            }
            $groupId = (int) $resolved;
        }

        if (Search::isAvailable()) {
            [$sizeMinFromRange, $sizeMaxFromRange] = $this->resolveSizeRangeBounds($sizeFrom, $sizeTo);
            $minSizeCriteria = max((int) $minSize, $sizeMinFromRange);
            $maxSizeCriteria = $maxSize > 0 ? $maxSize : $sizeMaxFromRange;
            [$minDateCriteria, $maxDateCriteria] = $this->resolvePostdateBounds($daysNew, $daysOld);

            $criteria = [
                'phrases' => $searchFields,
                'category_ids' => $categoryIds,
                'excluded_category_ids' => $excludedCats,
                'min_size' => $minSizeCriteria,
                'max_size' => $maxSizeCriteria,
                'max_age_days' => $maxAge,
                'min_date' => $minDateCriteria,
                'max_date' => $maxDateCriteria,
                'groups_id' => $groupId,
                'password_allow_rar' => $this->passwordAllowRar(),
                'sort_field' => $this->browseOrderToIndexSortField((string) $orderBy[0]),
                'sort_dir' => $orderBy[1] ?? 'desc',
                'try_fuzzy' => false,
                'partial_release_name' => true,
            ];

            $searchPage = Search::searchReleasePage(ReleaseSearchQuery::fromCriteria($criteria, $limit, $offset));
            $filtered = $searchPage->legacy();

            if ($filtered['ids'] !== []) {
                $ids = array_map(static fn (int|string $id): int => (int) $id, $filtered['ids']);
                $idList = implode(',', $ids);
                $baseSql = $this->buildSearchBaseSql(sprintf('WHERE r.id IN (%s)', $idList));
                $sql = sprintf('SELECT * FROM (%s) r ORDER BY FIELD(r.id, %s)', $baseSql, $idList);
                $cacheKey = md5($this->getCacheVersion().$sql);
                $cachedReleases = Cache::get($cacheKey);
                if ($cachedReleases !== null) {
                    return $cachedReleases;
                }

                $releases = Release::fromQuery($sql);
                if ($releases->isNotEmpty()) {
                    $releases[0]->_totalrows = (int) $filtered['total'];
                }

                $expiresAt = now()->addMinutes(config('nntmux.cache_expiry_medium'));
                Cache::put($cacheKey, $releases, $expiresAt);

                return $releases;
            }

            if (config('nntmux.mysql_search_fallback', false) !== true) {
                return collect();
            }
        }

        if (config('nntmux.mysql_search_fallback', false) !== true) {
            return collect();
        }

        $conditions = $this->searchConditions(
            $this->mysqlSearchQuery($searchFields),
            $groupId, $sizeFrom, $sizeTo, $daysNew, $daysOld,
            $maxAge, $excludedCats, $cat, $minSize, $maxSize
        );
        $whereSql = $conditions->where();
        $baseSql = $this->buildSearchBaseSql($whereSql);

        // Build final SQL with pagination
        $sql = sprintf(
            'SELECT * FROM (%s) r ORDER BY r.%s %s LIMIT %d OFFSET %d',
            $baseSql,
            $orderBy[0],
            $orderBy[1],
            $limit,
            $offset
        );

        // Check cache
        $cacheKey = md5(serialize([$this->getCacheVersion(), $sql, $conditions->bindings]));
        $releases = Cache::get($cacheKey);
        if ($releases !== null) {
            return $releases;
        }

        // Execute query
        $releases = Release::fromQuery($sql, $conditions->bindings);

        // Add total count for pagination
        if ($releases->isNotEmpty()) {
            $releases[0]->_totalrows = $this->getReleasesCountForWhere($whereSql, $conditions->bindings);
        }

        // Cache results
        $expiresAt = now()->addMinutes(config('nntmux.cache_expiry_medium'));
        Cache::put($cacheKey, $releases, $expiresAt);

        return $releases;
    }

    /**
     * Search function for API. ApiReleaseRowCache owns complete API result pages,
     * including their filter-specific totals, visibility and cursor metadata.
     *
     * @param  array<int|string, mixed>  $cat  Category IDs (list or associative)
     * @param  array<int, int>  $excludedCats
     * @return Collection|mixed
     */
    public function apiSearch(mixed $searchName, mixed $groupName, int $offset = 0, int $limit = 1000, int $maxAge = -1, array $excludedCats = [], array $cat = [-1], int $minSize = 0, string $orderBy = 'posted_desc', ?SearchCursor $cursor = null, ?ApiReleaseFilters $filters = null): mixed
    {
        if (config('app.debug')) {
            Log::debug('ReleaseSearchService::apiSearch called', [
                'searchName' => $searchName,
                'groupName' => $groupName,
                'offset' => $offset,
                'limit' => $limit,
            ]);
        }

        $hasText = $searchName !== -1 && $searchName !== '' && $searchName !== null;
        [$orderField, $orderDir] = $this->getBrowseOrder($orderBy);

        if (Search::isAvailable()) {
            $groupId = null;
            if ((int) $groupName !== -1) {
                $resolved = UsenetGroup::getIDByName((string) $groupName);
                if ($resolved) {
                    $groupId = (int) $resolved;
                }
            }

            $categoryIdsRaw = Category::getCategorySearch($cat, null, true);
            $categoryIds = null;
            if (is_array($categoryIdsRaw)) {
                $categoryIds = array_map(static fn ($id): int => (int) $id, $categoryIdsRaw);
            } elseif (is_int($categoryIdsRaw) || (is_string($categoryIdsRaw) && ctype_digit((string) $categoryIdsRaw))) {
                $categoryIds = [(int) $categoryIdsRaw];
            }

            $criteria = [
                ...($filters?->indexCriteria() ?? []),
                'phrases' => $hasText ? $searchName : null,
                'category_ids' => $categoryIds,
                'excluded_category_ids' => $excludedCats,
                'min_size' => $minSize,
                'max_age_days' => $maxAge,
                'groups_id' => $groupId,
                'password_allow_rar' => $this->passwordAllowRar(),
                'sort_field' => $this->browseOrderToIndexSortField($orderField),
                'sort_dir' => $orderDir,
                'try_fuzzy' => false,
                'partial_release_name' => true,
                'include_documents' => true,
            ];

            // The index has no sortable name attribute: let it filter, then order
            // and page the most recent matches by name in SQL (see apiSearchByName).
            if ($orderField === 'searchname') {
                return $this->apiSearchByName($criteria, $offset, $limit, $orderDir);
            }

            $criteria['track_total'] = $cursor === null;
            $searchPage = Search::searchReleasePage(ReleaseSearchQuery::fromCriteria($criteria, $limit, $offset, $cursor));
            $filtered = $searchPage->legacy();

            if ($cursor !== null && $filtered['total'] === 0) {
                $filtered['total'] = $cursor->total;
            }
            if ($searchPage->documents !== []) {
                $releases = collect(array_map(ReleaseSearchIndexDocument::toApiRow(...), $searchPage->documents));
                if ($releases->isNotEmpty()) {
                    $releases[0]->_totalrows = (int) $filtered['total'];
                    $releases[0]->_search_last_sort = $searchPage->lastSortValues;
                    $releases[0]->_search_has_more = $searchPage->hasMore;
                }

                return $releases;
            }
            if ($filtered['ids'] === [] && $hasText && ($filters === null || ($cursor === null && $filtered['total'] === 0)) && config('nntmux.mysql_search_fallback', false) === true) {
                return $this->apiSearchLegacyMysql($searchName, $groupName, $offset, $limit, $maxAge, $excludedCats, $cat, $minSize, $orderBy, $filters);
            }

            if ($filtered['ids'] === []) {
                return collect();
            }

            $ids = array_map(static fn (int|string $id): int => (int) $id, $filtered['ids']);
            $idList = implode(',', $ids);
            $whereSql = 'WHERE r.id IN ('.$idList.')';

            $sql = sprintf(
                'SELECT r.id, '.SecondaryCategories::PROJECTION.", r.searchname, r.guid, r.postdate, r.categories_id, r.size, r.totalpart, r.fromname, r.passwordstatus, r.grabs, r.comments, r.adddate,
                    cp.title AS parent_category, c.title AS sub_category,
                    c.root_categories_id AS parentid, CONCAT(cp.title, ' > ', c.title) AS category_name,
                    g.name AS group_name,
                    m.imdbid, m.tmdbid, m.traktid,
                    v.tvdb, v.trakt, v.tvrage, v.tvmaze, v.imdb, v.tmdb,
                    tve.firstaired, tve.title, tve.series, tve.episode
            FROM releases r
            INNER JOIN categories c ON c.id = r.categories_id
            INNER JOIN root_categories cp ON cp.id = c.root_categories_id
            LEFT JOIN usenet_groups g ON g.id = r.groups_id
            LEFT JOIN videos v ON r.videos_id = v.id AND r.videos_id > 0
            LEFT JOIN tv_episodes tve ON r.tv_episodes_id = tve.id AND r.tv_episodes_id > 0
            LEFT JOIN movieinfo m ON m.id = r.movieinfo_id AND r.movieinfo_id > 0
            %s
            ORDER BY r.%s %s%s",
                $whereSql,
                $orderField,
                $orderDir, $filters === null ? '' : ', r.id DESC'
            );

            $releases = collect(DB::select($sql));

            if ($releases->isNotEmpty()) {
                $releases[0]->_totalrows = $filtered['total'];
                $releases[0]->_search_last_sort = $searchPage->lastSortValues;
                $releases[0]->_search_has_more = $searchPage->hasMore;
            }

            return $releases;
        }

        return $this->apiSearchLegacyMysql($searchName, $groupName, $offset, $limit, $maxAge, $excludedCats, $cat, $minSize, $orderBy, $filters);
    }

    /**
     * Name-ordered API search. Every filter runs in the search index, which returns
     * up to SEARCH_INDEX_MAX_CANDIDATES of the newest matches; SQL then orders those
     * by name and applies the page window. The total is the number of candidates,
     * so clients can never page past what the ordering covers.
     *
     * @param  array<string, mixed>  $criteria
     * @return Collection<int, \stdClass>
     */
    private function apiSearchByName(array $criteria, int $offset, int $limit, string $orderDir): Collection
    {
        $criteria['sort_field'] = 'postdate_ts';
        $criteria['sort_dir'] = 'desc';
        $criteria['include_documents'] = false;
        $criteria['track_total'] = true;

        $candidates = Search::searchReleasePage(ReleaseSearchQuery::fromCriteria($criteria, self::SEARCH_INDEX_MAX_CANDIDATES, 0));
        $total = count($candidates->ids);
        if ($total === 0 || $offset >= $total) {
            return new Collection;
        }

        $sql = sprintf(
            'SELECT r.id, '.SecondaryCategories::PROJECTION.", r.searchname, r.guid, r.postdate, r.categories_id, r.size, r.totalpart, r.fromname, r.passwordstatus, r.grabs, r.comments, r.adddate,
                cp.title AS parent_category, c.title AS sub_category,
                c.root_categories_id AS parentid, CONCAT(cp.title, ' > ', c.title) AS category_name,
                g.name AS group_name,
                m.imdbid, m.tmdbid, m.traktid,
                v.tvdb, v.trakt, v.tvrage, v.tvmaze, v.imdb, v.tmdb,
                tve.firstaired, tve.title, tve.series, tve.episode
            FROM releases r
            INNER JOIN categories c ON c.id = r.categories_id
            INNER JOIN root_categories cp ON cp.id = c.root_categories_id
            LEFT JOIN usenet_groups g ON g.id = r.groups_id
            LEFT JOIN videos v ON r.videos_id = v.id AND r.videos_id > 0
            LEFT JOIN tv_episodes tve ON r.tv_episodes_id = tve.id AND r.tv_episodes_id > 0
            LEFT JOIN movieinfo m ON m.id = r.movieinfo_id AND r.movieinfo_id > 0
            WHERE r.id IN (%s)
            ORDER BY r.searchname %s, r.id %s
            LIMIT %d OFFSET %d",
            implode(',', array_map('intval', $candidates->ids)),
            $orderDir === 'asc' ? 'ASC' : 'DESC',
            $orderDir === 'asc' ? 'ASC' : 'DESC',
            $limit,
            $offset
        );

        $releases = collect(DB::select($sql));
        if ($releases->isNotEmpty()) {
            $releases[0]->_totalrows = $total;
            $releases[0]->_search_last_sort = [];
            $releases[0]->_search_has_more = $offset + $releases->count() < $total;
        }

        return $releases;
    }

    /**
     * SQL fallback with release-name predicates applied before pagination.
     *
     * @param  array<int|string, mixed>  $cat
     * @param  array<int, int>  $excludedCats
     */
    private function apiSearchLegacyMysql(mixed $searchName, mixed $groupName, int $offset, int $limit, int $maxAge, array $excludedCats, array $cat, int $minSize, string $orderBy = 'posted_desc', ?ApiReleaseFilters $filters = null): mixed
    {
        $hasText = $searchName !== -1 && $searchName !== '' && $searchName !== null;
        if ($hasText && config('nntmux.mysql_search_fallback', false) !== true) {
            return collect();
        }

        $conditions = new ReleaseQueryConditions;
        if ($hasText) {
            $conditions->addMatches($this->mysqlSearchQuery(['searchname' => $searchName]));
        }

        return $this->apiSqlPage($conditions, $groupName, $offset, $limit, $maxAge, $excludedCats, $cat, $minSize, $orderBy, $filters);
    }

    /**
     * @param  array<int, int>  $excludedCats
     * @param  array<array-key, mixed>  $cat
     * @return Collection<int, \stdClass>
     */
    private function apiSqlPage(ReleaseQueryConditions $conditions, mixed $groupName, int $offset, int $limit, int $maxAge, array $excludedCats, array $cat, int $minSize, string $orderBy, ?ApiReleaseFilters $filters): Collection
    {
        [$orderField, $orderDir] = $this->getBrowseOrder($orderBy);
        $conditions->add('r.passwordstatus '.$this->showPasswords());
        if ((int) $groupName !== -1) {
            $groupId = UsenetGroup::getIDByName($groupName);
            if ($groupId) {
                $conditions->add('r.groups_id = ?', (int) $groupId);
            }
        }
        $conditions->addCategories($cat, $excludedCats);
        $conditions->addBounds($maxAge, $minSize, $filters);
        $whereSql = $conditions->where();

        $sql = sprintf(
            'SELECT r.id, '.SecondaryCategories::PROJECTION.", r.searchname, r.guid, r.postdate, r.categories_id, r.size, r.totalpart, r.fromname, r.passwordstatus, r.grabs, r.comments, r.adddate,
                    cp.title AS parent_category, c.title AS sub_category,
                    c.root_categories_id AS parentid, CONCAT(cp.title, ' > ', c.title) AS category_name,
                    g.name AS group_name,
                    m.imdbid, m.tmdbid, m.traktid,
                    v.tvdb, v.trakt, v.tvrage, v.tvmaze, v.imdb, v.tmdb,
                    tve.firstaired, tve.title, tve.series, tve.episode
            FROM releases r
            INNER JOIN categories c ON c.id = r.categories_id
            INNER JOIN root_categories cp ON cp.id = c.root_categories_id
            LEFT JOIN usenet_groups g ON g.id = r.groups_id
            LEFT JOIN videos v ON r.videos_id = v.id AND r.videos_id > 0
            LEFT JOIN tv_episodes tve ON r.tv_episodes_id = tve.id AND r.tv_episodes_id > 0
            LEFT JOIN movieinfo m ON m.id = r.movieinfo_id AND r.movieinfo_id > 0
            %s
            ORDER BY r.%s %s%s
            LIMIT %d OFFSET %d",
            $whereSql,
            $orderField,
            $orderDir, $filters === null ? '' : ', r.id DESC',
            $limit,
            $offset
        );

        $releases = collect(DB::select($sql, $conditions->bindings));

        if ($releases->isNotEmpty()) {
            $total = $this->totalFromShortPage($releases->count(), $offset, $limit);
            if ($total === null) {
                $countSql = sprintf('SELECT COUNT(*) as count FROM releases r %s', $whereSql);
                $total = (int) DB::scalar($countSql, $conditions->bindings);
            }
            $releases[0]->_totalrows = $total;
        }

        return $releases;
    }

    /**
     * API: music releases linked to rows from the music metadata index.
     *
     * @param  array<int|string, mixed>  $cat
     * @param  array<int, int>  $excludedCats
     */
    public function apiMusicSearch(
        string $q,
        mixed $groupName,
        int $offset,
        int $limit,
        int $maxAge,
        array $excludedCats,
        array $cat,
        int $minSize,
        string $orderBy = 'posted_desc',
        ?ApiReleaseFilters $filters = null,
    ): mixed {
        $q = trim($q);
        if ($filters !== null && $filters->metadata !== []) {
            $musicInfoIds = $filters->metadataIds(SecondarySearchIndex::Music, $q);
        } elseif ($q !== '' && Search::isAvailable()) {
            $musicInfoIds = Search::searchSecondary(SecondarySearchIndex::Music, $q, 2000)['id'];
        } else {
            return collect();
        }

        return $this->apiSearchByMetadataForeignKey($musicInfoIds, 'musicinfo_id', $groupName, $offset, $limit, $maxAge, $excludedCats, $cat, $minSize, $orderBy, $filters);
    }

    /**
     * API: book releases linked to rows from the books metadata index.
     *
     * @param  array<int|string, mixed>  $cat
     * @param  array<int, int>  $excludedCats
     */
    public function apiBookSearch(
        string $q,
        mixed $groupName,
        int $offset,
        int $limit,
        int $maxAge,
        array $excludedCats,
        array $cat,
        int $minSize,
        string $orderBy = 'posted_desc',
        ?ApiReleaseFilters $filters = null,
    ): mixed {
        $q = trim($q);
        if ($filters !== null && $filters->metadata !== []) {
            $bookIds = $filters->metadataIds(SecondarySearchIndex::Books, $q);
        } elseif ($q !== '' && Search::isAvailable()) {
            $bookIds = Search::searchSecondary(SecondarySearchIndex::Books, $q, 2000)['id'];
        } else {
            return collect();
        }

        return $this->apiSearchByMetadataForeignKey($bookIds, 'bookinfo_id', $groupName, $offset, $limit, $maxAge, $excludedCats, $cat, $minSize, $orderBy, $filters);
    }

    /**
     * @param  list<int>  $metadataIds
     * @param  array<int|string, mixed>  $cat
     * @param  array<int, int>  $excludedCats
     */
    private function apiSearchByMetadataForeignKey(
        array $metadataIds,
        string $column,
        mixed $groupName,
        int $offset,
        int $limit,
        int $maxAge,
        array $excludedCats,
        array $cat,
        int $minSize,
        string $orderBy = 'posted_desc',
        ?ApiReleaseFilters $filters = null,
    ): mixed {
        if ($metadataIds === []) {
            return collect();
        }

        if (! in_array($column, ['musicinfo_id', 'bookinfo_id'], true)) {
            return collect();
        }

        $conditions = new ReleaseQueryConditions;
        $conditions->add("r.$column IN (".implode(',', array_map('intval', $metadataIds)).')');

        return $this->apiSqlPage($conditions, $groupName, $offset, $limit, $maxAge, $excludedCats, $cat, $minSize, $orderBy, $filters);
    }

    /**
     * Search for TV shows via API.
     *
     * @param  array<int|string, mixed>  $cat  Category IDs (list or associative)
     * @param  array<int, int>  $excludedCategories
     * @param  array<string, mixed>  $siteIdArr
     * @return array|Collection|mixed
     */
    public function tvSearch(array $siteIdArr = [], string $series = '', string $episode = '', string $airDate = '', int $offset = 0, int $limit = 100, string $name = '', array $cat = [-1], int $maxAge = -1, int $minSize = 0, array $excludedCategories = [], string $orderBy = 'posted_desc'): mixed
    {
        [$orderField, $orderDir] = $this->getBrowseOrder($orderBy);
        $hasStrictTvSelector = $this->hasTvLookupIdentifiers($siteIdArr);
        $searchLimit = $this->determineSearchCandidateLimit($offset, $limit);

        $conditions = new ReleaseQueryConditions;
        $conditions->add('r.passwordstatus '.$this->showPasswords());

        $videoJoinCondition = '';
        $episodeJoinCondition = '';
        $needsEpisodeJoin = false;
        $skipSqlReleaseFilters = false;
        $tryEpisodeMetadata = false;

        // OPTIMIZATION: Try to find releases using search index external IDs first
        $externalIds = [];
        if (! empty($siteIdArr)) {
            foreach ($siteIdArr as $column => $id) {
                $hasValue = $column === 'imdb'
                    ? ($id !== null && $id !== '' && imdb_id_is_valid((string) $id))
                    : ($id > 0);

                if ($hasValue && $column !== 'id') {
                    // Map column names to search index field names
                    $fieldName = match ($column) {
                        'tvdb' => 'tvdb',
                        'trakt' => 'traktid', // Note: in releases index we use traktid
                        'tvmaze' => 'tvmaze',
                        'tvrage' => 'tvrage',
                        'imdb' => 'imdbid',
                        'tmdb' => 'tmdbid',
                        default => null,
                    };
                    if ($fieldName) {
                        $externalIds[$fieldName] = $column === 'imdb' ? (string) $id : (int) $id;
                    }
                }
            }
        }

        // Try to get releases directly from search index using external IDs
        $searchResult = [];
        if (! empty($externalIds)) {
            $searchResult = Search::searchReleasesByExternalId($externalIds, $this->prefilterCandidateLimit());

            if (config('app.debug') && ! empty($searchResult)) {
                Log::debug('tvSearch: Found releases via search index by external IDs', [
                    'externalIds' => $externalIds,
                    'count' => count($searchResult),
                ]);
            }
        }

        // If search index didn't return results, fall back to database lookup
        if (empty($searchResult) && $hasStrictTvSelector) {
            $siteIds = $this->tvSiteIds($siteIdArr);
            if ($siteIds !== []) {
                $siteUsesVideoIdOnly = count($siteIds) === 1 && isset($siteIds['id']);
                $lookup = $this->tvLookupConditions($siteIds, $series, $episode, $airDate);
                $lookupSql = 'SELECT v.id AS video_id, tve.id AS episode_id FROM videos v LEFT JOIN tv_episodes tve ON v.id = tve.videos_id '.$lookup->where();
                $results = collect(DB::select($lookupSql, $lookup->bindings));

                if ($results->isEmpty()) {
                    $this->logStrictExternalLookupMiss('tvSearch database lookup', $siteIdArr, [
                        'series' => $series,
                        'episode' => $episode,
                        'airDate' => $airDate,
                    ]);

                    return collect();
                }

                $videoIds = $results->pluck('video_id')->filter()->unique()->toArray();
                $episodeIds = $results->pluck('episode_id')->filter()->unique()->toArray();

                if (! empty($videoIds)) {
                    $conditions->add(sprintf('r.videos_id IN (%s)', implode(',', array_map('intval', $videoIds))));
                    $videoJoinCondition = sprintf('AND v.id IN (%s)', implode(',', array_map('intval', $videoIds)));
                }

                if (! empty($episodeIds) && ! $siteUsesVideoIdOnly) {
                    $conditions->add(sprintf('r.tv_episodes_id IN (%s)', implode(',', array_map('intval', $episodeIds))));
                    $episodeJoinCondition = sprintf('AND tve.id IN (%s)', implode(',', array_map('intval', $episodeIds)));
                    $needsEpisodeJoin = true;
                }

                if ($siteUsesVideoIdOnly) {
                    $needsEpisodeJoin = false;
                }
            }
        }

        // If search index found releases via external IDs, add them to conditions
        $hasSearchResultFromExternalIds = ! empty($searchResult);
        if ($hasSearchResultFromExternalIds) {
            if (Search::isAvailable()) {
                $skipSqlReleaseFilters = true;
                $searchResult = $this->intersectReleaseIdsWithSearchFilters(
                    $searchResult,
                    $cat,
                    'tv',
                    $maxAge,
                    $minSize,
                    $excludedCategories
                );
                if ($searchResult === []) {
                    return collect();
                }
            }
            $conditions->add(sprintf('r.id IN (%s)', implode(',', array_map('intval', $searchResult))));

            $needsEpisodeJoin = $this->addEpisodeConditions($conditions, $series, $episode, $airDate);
        }

        // Only do name-based search if we don't already have results from external IDs
        if (! $hasSearchResultFromExternalIds && ! $hasStrictTvSelector && ! empty($name)) {
            $searchName = $name;
            $hasValidSiteIds = false;
            foreach ($siteIdArr as $column => $id) {
                if ($id > 0) {
                    $hasValidSiteIds = true;
                    break;
                }
            }

            if (! $hasValidSiteIds) {
                // Build search name with season/episode for the full-text search
                if (! empty($series) && (int) $series < 1900) {
                    $searchName .= sprintf(' S%s', str_pad($series, 2, '0', STR_PAD_LEFT));
                    $seriesNum = (int) preg_replace('/^s0*/i', '', $series);
                    if (! empty($episode) && ! str_contains($episode, '/')) {
                        $searchName .= sprintf('E%s', str_pad($episode, 2, '0', STR_PAD_LEFT));
                        $episodeNum = (int) preg_replace('/^e0*/i', '', $episode);
                    }
                } elseif (! empty($airDate)) {
                    $searchName .= ' '.str_replace(['/', '-', '.', '_'], ' ', $airDate);
                }
            }

            $searchResult = $this->searchReleaseNameIds(['searchname' => $searchName], $this->prefilterCandidateLimit());

            // Fall back to MySQL if search engine failed (only if enabled)
            if (empty($searchResult) && config('nntmux.mysql_search_fallback', false) === true) {
                $searchResult = $this->performMySQLSearch(['searchname' => $searchName], $searchLimit);
            }

            if (empty($searchResult)) {
                return collect();
            }

            if (Search::isAvailable()) {
                $skipSqlReleaseFilters = true;
                $searchResult = $this->intersectReleaseIdsWithSearchFilters(
                    $searchResult,
                    $cat,
                    'tv',
                    $maxAge,
                    $minSize,
                    $excludedCategories
                );
                if ($searchResult === []) {
                    return collect();
                }
            }

            $conditions->add(sprintf('r.id IN (%s)', implode(',', array_map('intval', $searchResult))));

            // Prefer episode metadata when available, then retry without it only if the
            // actual result query finds no episode matches.
            if (! $hasValidSiteIds && (! empty($series) || ! empty($airDate))) {
                $tryEpisodeMetadata = true;
            }
        }

        if (! $skipSqlReleaseFilters) {
            $conditions->addCategories($cat, $excludedCategories, 'tv');
            $conditions->addBounds($maxAge, $minSize);
        }

        $withoutEpisode = null;
        if ($tryEpisodeMetadata) {
            $withoutEpisode = clone $conditions;
            $needsEpisodeJoin = $this->addEpisodeConditions($conditions, $series, $episode, $airDate);
        }
        $whereSql = $conditions->where();
        $sql = $this->buildTvSearchSql(
            $whereSql,
            $needsEpisodeJoin,
            $videoJoinCondition,
            $episodeJoinCondition,
            $orderField,
            $orderDir,
            $limit,
            $offset,
        );
        $releases = collect(DB::select($sql, $conditions->bindings));

        if ($releases->isEmpty() && $withoutEpisode !== null && $needsEpisodeJoin) {
            $shouldFallbackWithoutEpisodeMetadata = $offset === 0;

            if (! $shouldFallbackWithoutEpisodeMetadata) {
                $firstPageSql = $this->buildTvSearchSql(
                    $whereSql,
                    true,
                    $videoJoinCondition,
                    $episodeJoinCondition,
                    $orderField,
                    $orderDir,
                    1,
                    0,
                );
                $shouldFallbackWithoutEpisodeMetadata = DB::selectOne($firstPageSql, $conditions->bindings) === null;
            }

            if ($shouldFallbackWithoutEpisodeMetadata) {
                $conditions = $withoutEpisode;
                $needsEpisodeJoin = false;
                $whereSql = $conditions->where();
                $sql = $this->buildTvSearchSql(
                    $whereSql,
                    false,
                    $videoJoinCondition,
                    $episodeJoinCondition,
                    $orderField,
                    $orderDir,
                    $limit,
                    $offset,
                );
                $releases = collect(DB::select($sql, $conditions->bindings));
            }
        }

        if ($hasStrictTvSelector && $releases->isEmpty()) {
            $this->logStrictExternalLookupMiss('tvSearch release lookup', $siteIdArr, [
                'series' => $series,
                'episode' => $episode,
                'airDate' => $airDate,
            ]);
        }

        if ($releases->isNotEmpty()) {
            $total = $this->totalFromShortPage($releases->count(), $offset, $limit);
            if ($total === null) {
                $countSql = sprintf(
                    'SELECT COUNT(*) as count FROM releases r %s %s %s',
                    (! empty($videoJoinCondition) ? 'LEFT JOIN videos v ON r.videos_id = v.id AND v.type = 0' : ''),
                    ($needsEpisodeJoin ? sprintf('INNER JOIN tv_episodes tve ON r.tv_episodes_id = tve.id %s', $episodeJoinCondition) : ''),
                    $whereSql
                );
                $total = (int) DB::scalar($countSql, $conditions->bindings);
            }
            $releases[0]->_totalrows = $total;
        }

        return $releases;
    }

    private function buildTvSearchSql(
        string $whereSql,
        bool $needsEpisodeJoin,
        string $videoJoinCondition,
        string $episodeJoinCondition,
        string $orderField,
        string $orderDir,
        int $limit,
        int $offset,
    ): string {
        $joinType = $needsEpisodeJoin ? 'INNER' : 'LEFT';
        $limitClause = $limit > 0 ? sprintf(' LIMIT %d OFFSET %d', $limit, $offset) : '';

        $baseSql = sprintf(
            'SELECT r.id, '.SecondaryCategories::PROJECTION.", r.searchname, r.guid, r.postdate, r.groups_id, r.categories_id,
                    r.size, r.totalpart, r.fromname, r.passwordstatus, r.grabs, r.comments,
                    r.adddate, r.videos_id, r.tv_episodes_id,
                    v.title, v.tvdb, v.trakt, v.imdb, v.tmdb, v.tvmaze, v.tvrage,
                    tve.series, tve.episode, tve.firstaired,
                    cp.title AS parent_category, c.title AS sub_category,
                    c.root_categories_id AS parentid, CONCAT(cp.title, ' > ', c.title) AS category_name,
                    g.name AS group_name
            FROM releases r
            INNER JOIN categories c ON c.id = r.categories_id
            INNER JOIN root_categories cp ON cp.id = c.root_categories_id
            LEFT JOIN videos v ON r.videos_id = v.id AND v.type = 0 %s
            %s JOIN tv_episodes tve ON r.tv_episodes_id = tve.id %s
            LEFT JOIN usenet_groups g ON g.id = r.groups_id
            %s",
            $videoJoinCondition,
            $joinType,
            $episodeJoinCondition,
            $whereSql,
        );

        return sprintf('%s ORDER BY r.%s %s%s', $baseSql, $orderField, $orderDir, $limitClause);
    }

    /**
     * Search TV Shows via APIv2.
     *
     * @param  array<int|string, mixed>  $cat  Category IDs (list or associative)
     * @param  array<int, int>  $excludedCategories
     * @param  array<string, mixed>  $siteIdArr
     * @return Collection|mixed
     */
    public function apiTvSearch(array $siteIdArr = [], string $series = '', string $episode = '', string $airDate = '', int $offset = 0, int $limit = 100, string $name = '', array $cat = [-1], int $maxAge = -1, int $minSize = 0, array $excludedCategories = [], string $orderBy = 'posted_desc', ?ApiReleaseFilters $filters = null): mixed
    {
        [$orderField, $orderDir] = $this->getBrowseOrder($orderBy);
        $searchLimit = $this->determineSearchCandidateLimit($offset, $limit);
        $hasStrictTvSelector = $this->hasTvLookupIdentifiers($siteIdArr);

        // OPTIMIZATION: Try to find releases using search index external IDs first
        $externalIds = [];
        foreach ($siteIdArr as $column => $Id) {
            $hasValue = $column === 'imdb'
                ? ($Id !== null && $Id !== '' && imdb_id_is_valid((string) $Id))
                : ($Id > 0);

            if ($hasValue && $column !== 'id') {
                $fieldName = match ($column) {
                    'tvdb' => 'tvdb',
                    'trakt' => 'traktid',
                    'tvmaze' => 'tvmaze',
                    'tvrage' => 'tvrage',
                    'imdb' => 'imdbid',
                    'tmdb' => 'tmdbid',
                    default => null,
                };
                if ($fieldName) {
                    $externalIds[$fieldName] = $column === 'imdb' ? (string) $Id : (int) $Id;
                }
            }
        }

        // Try to get releases directly from search index using external IDs
        $indexSearchResult = [];
        if (! empty($externalIds)) {
            $indexSearchResult = Search::searchReleasesByExternalId($externalIds, $this->prefilterCandidateLimit());

            if (config('app.debug') && ! empty($indexSearchResult)) {
                Log::debug('apiTvSearch: Found releases via search index by external IDs', [
                    'externalIds' => $externalIds,
                    'count' => count($indexSearchResult),
                ]);
            }
        }

        // Resolve show / episode filters from videos + tv_episodes when the index missed, or
        // when the index hit but the client narrowed by season/episode/airdate (index has no S/E).
        $siteIds = $this->tvSiteIds($siteIdArr);
        $conditions = new ReleaseQueryConditions;
        if ($filters !== null && $siteIds !== []) {
            // V2 combines identifiers and narrows against the linked episode, including S00.
            foreach ($siteIds as $column => $id) {
                $conditions->add("v.$column = ?", $id);
            }
            if ($airDate !== '') {
                $conditions->add('DATE(tve.firstaired) = ?', $airDate);
            } else {
                if ($series !== '') {
                    $seasonNumber = (int) ltrim($series, 'Ss');
                    $seasonSql = 'tve.series = ?';
                    $seasonBindings = [$seasonNumber];
                    if ($episode === '') {
                        // Season packs have a show link but no episode row. Match a complete season token.
                        $pack = TvLookupStatus::SeasonPack->value;
                        $normalized = "CONCAT('.', REPLACE(REPLACE(REPLACE(UPPER(r.searchname), ' ', '.'), '_', '.'), '-', '.'), '.')";
                        $tokens = array_unique([sprintf('S%02d', $seasonNumber), 'S'.$seasonNumber, 'SEASON.'.$seasonNumber, sprintf('SEASON.%02d', $seasonNumber)]);
                        $patterns = array_fill(0, count($tokens), "$normalized LIKE ?");
                        $seasonSql .= ' OR (r.tv_episodes_id = ? AND ('.implode(' OR ', $patterns).'))';
                        $seasonBindings[] = $pack;
                        foreach ($tokens as $token) {
                            $seasonBindings[] = '%.'.$token.'.%';
                        }
                    }
                    $conditions->add('('.$seasonSql.')', ...$seasonBindings);
                }
                if ($episode !== '') {
                    $conditions->add('tve.episode = ?', (int) ltrim($episode, 'Ee'));
                }
            }
        } elseif ($siteIds !== []) {
            $shouldLookupShow = empty($indexSearchResult)
                || $this->tvApiRequestTargetsEpisode($series, $episode, $airDate);
            if ($shouldLookupShow) {
                $strictEpisodeResolution = ! empty($indexSearchResult)
                    && $this->tvApiRequestTargetsEpisode($series, $episode, $airDate);
                $showConditions = $this->lookupApiTvShow(
                    $siteIds,
                    $series,
                    $episode,
                    $airDate,
                    $strictEpisodeResolution
                );
                if ($showConditions === null) {
                    $this->logStrictExternalLookupMiss('apiTvSearch show lookup', $siteIdArr, [
                        'series' => $series,
                        'episode' => $episode,
                        'airDate' => $airDate,
                    ]);

                    return empty($indexSearchResult) ? [] : collect();
                }
                $conditions = $showConditions;
            }
        }
        if (! $hasStrictTvSelector && ! empty($name) && empty($indexSearchResult)) {
            if ($filters !== null && $series === '' && $episode !== '') {
                $conditions->add('tve.episode = ?', (int) $episode);
            }
            if (($filters !== null ? $series !== '' : ! empty($series)) && (int) $series < 1900) {
                $name .= sprintf(' S%s', str_pad($series, 2, '0', STR_PAD_LEFT));
                if (! empty($episode) && ! str_contains($episode, '/')) {
                    $name .= sprintf('E%s', str_pad($episode, 2, '0', STR_PAD_LEFT));
                }
                if (empty($episode)) {
                    $name .= '*';
                }
            } elseif (! empty($airDate)) {
                $name .= sprintf(' %s', str_replace(['/', '-', '.', '_'], ' ', $airDate));
            }
        }
        $searchResult = $indexSearchResult; // Use index search result if we have it
        if (! $hasStrictTvSelector && empty($searchResult) && ! empty($name)) {
            $searchResult = $this->searchReleaseNameIds(['searchname' => $name], $this->prefilterCandidateLimit(), $filters);

            // Fall back to MySQL if search engine failed (only if enabled)
            if (empty($searchResult) && config('nntmux.mysql_search_fallback', false) === true) {
                $searchResult = $this->performMySQLSearch(['searchname' => $name], $searchLimit, $filters);
            }

            if (count($searchResult) === 0) {
                return collect();
            }
        }

        $skipSqlReleaseFilters = false;
        if ($searchResult !== [] && Search::isAvailable()) {
            $searchResult = $this->intersectReleaseIdsWithSearchFilters(
                $searchResult,
                $cat,
                'tv',
                $maxAge,
                $minSize,
                $excludedCategories, $filters
            );
            $skipSqlReleaseFilters = true;
            if ($searchResult === []) {
                return collect();
            }
        }

        $conditions->add('r.passwordstatus '.$this->showPasswords());
        if ($searchResult !== []) {
            $conditions->add('r.id IN ('.implode(',', array_map('intval', $searchResult)).')');
        }
        if (! $skipSqlReleaseFilters) {
            $conditions->addCategories($cat, $excludedCategories, 'tv');
        }
        $conditions->addBounds($maxAge, $minSize, $filters, $skipSqlReleaseFilters);
        $whereSql = $conditions->where();
        $baseSql = sprintf(
            'SELECT '.SecondaryCategories::PROJECTION.", r.searchname, r.guid, r.postdate, r.categories_id, r.size, r.totalpart, r.fromname, r.passwordstatus, r.grabs, r.comments, r.adddate,
                r.tv_episodes_id, v.title, %s v.tvdb, v.trakt, v.imdb, v.tmdb, v.tvmaze, v.tvrage,
                tve.series, tve.episode, tve.firstaired, cp.title AS parent_category, c.title AS sub_category,
                CONCAT(cp.title, ' > ', c.title) AS category_name, g.name AS group_name
            FROM releases r
            LEFT OUTER JOIN videos v ON r.videos_id = v.id AND v.type = 0
            LEFT OUTER JOIN tv_episodes tve ON r.tv_episodes_id = tve.id
            LEFT JOIN categories c ON c.id = r.categories_id
            LEFT JOIN root_categories cp ON cp.id = c.root_categories_id
            LEFT JOIN usenet_groups g ON g.id = r.groups_id
            %s",
            $filters === null ? '' : 'tve.title AS episode_name,',
            $whereSql
        );
        $sql = sprintf('%s ORDER BY r.%s %s%s LIMIT %d OFFSET %d', $baseSql, $orderField, $orderDir, $filters === null ? '' : ', r.id DESC', $limit, $offset);
        $releases = collect(DB::select($sql, $conditions->bindings));
        if ($hasStrictTvSelector && $releases->isEmpty()) {
            $this->logStrictExternalLookupMiss('apiTvSearch release lookup', $siteIdArr, [
                'series' => $series,
                'episode' => $episode,
                'airDate' => $airDate,
            ]);
        }
        if ($releases->isNotEmpty()) {
            $releases[0]->_totalrows = $this->totalFromShortPage($releases->count(), $offset, $limit)
                ?? $this->getPagerCount($filters !== null ? $baseSql :
                    preg_replace('#LEFT(\s+OUTER)?\s+JOIN\s+(?!tv_episodes)\s+.*ON.*=.*\n#i', ' ', $baseSql), $conditions->bindings
                );
        }

        return $releases;
    }

    /**
     * Search anime releases.
     *
     * @param  array<int|string, mixed>  $cat  Category IDs (list or associative)
     * @param  array<int, int>  $excludedCategories
     * @param  int  $minSize  Minimum release size in bytes; 0 disables the filter
     * @return Collection|mixed
     */
    public function animeSearch(mixed $aniDbID, int $offset = 0, int $limit = 100, string $name = '', array $cat = [-1], int $maxAge = -1, array $excludedCategories = [], int $anilistId = -1, string $orderBy = 'posted_desc', int $minSize = 0, ?ApiReleaseFilters $filters = null): mixed
    {
        [$orderField, $orderDir] = $this->getBrowseOrder($orderBy);
        if ($anilistId > 0) {
            $resolved = AnidbInfo::query()->where('anilist_id', $anilistId)->value('anidbid');
            if ($filters !== null && ($resolved === null || ($aniDbID > 0 && (int) $resolved !== $aniDbID))) {
                return collect();
            }
            if ($resolved !== null) {
                $aniDbID = (int) $resolved;
            } elseif ($name === '' && (int) $aniDbID <= -1) {
                // AniList id was the only selector but nothing in DB maps to it — do not fall through unfiltered.
                return collect();
            }
        }

        $searchLimit = $this->determineSearchCandidateLimit($offset, $limit);
        $searchResult = [];
        $anidbIdFilter = '';
        if ($name !== '' && ($filters === null || $aniDbID <= 0)) {
            if (Search::isAvailable()) {
                $anidbIds = Search::searchAnimeTitle($name, $searchLimit);
                if ($anidbIds === []) {
                    return collect();
                }
                $anidbIdFilter = 'r.anidbid IN ('.implode(',', array_map('intval', $anidbIds)).')';
            } else {
                $searchResult = $this->searchReleaseNameIds(['searchname' => $name], $searchLimit, $filters);

                if (empty($searchResult) && config('nntmux.mysql_search_fallback', false) === true) {
                    $searchResult = $this->performMySQLSearch(['searchname' => $name], $searchLimit, $filters);
                }

                if (count($searchResult) === 0) {
                    return collect();
                }
            }
        }

        $conditions = new ReleaseQueryConditions;
        $conditions->add('r.passwordstatus '.$this->showPasswords());
        if ($aniDbID > -1) {
            $conditions->add('r.anidbid = ?', (int) $aniDbID);
        }
        if ($anidbIdFilter !== '') {
            $conditions->add($anidbIdFilter);
        }
        if ($searchResult !== []) {
            $conditions->add('r.id IN ('.implode(',', array_map('intval', $searchResult)).')');
        }
        $conditions->addCategories($cat, $excludedCategories, 'anime');
        $conditions->addBounds($maxAge, $minSize, $filters);
        $whereSql = $conditions->where();
        $baseSql = sprintf(
            'SELECT r.id, '.SecondaryCategories::PROJECTION.", r.searchname, r.guid, r.postdate, %s r.groups_id, r.categories_id, r.size, r.totalpart, r.fromname, r.passwordstatus, r.grabs, r.comments, r.adddate, r.haspreview, r.jpgstatus,  cp.title AS parent_category, c.title AS sub_category,
				c.root_categories_id AS parentid, CONCAT(cp.title, ' > ', c.title) AS category_name,
				g.name AS group_name,
				rn.releases_id AS nfoid
			FROM releases r
			LEFT JOIN categories c ON c.id = r.categories_id
			LEFT JOIN root_categories cp ON cp.id = c.root_categories_id
			LEFT JOIN usenet_groups g ON g.id = r.groups_id
			LEFT OUTER JOIN release_nfos rn ON rn.releases_id = r.id
			%s",
            $filters === null ? '' : 'r.anidbid,',
            $whereSql
        );
        $sql = sprintf(
            '%s
			ORDER BY r.%s %s%s
			LIMIT %d OFFSET %d',
            $baseSql,
            $orderField,
            $orderDir, $filters === null ? '' : ', r.id DESC',
            $limit,
            $offset
        );
        $releases = collect(DB::select($sql, $conditions->bindings));
        if ($releases->isNotEmpty()) {
            $releases[0]->_totalrows = $this->totalFromShortPage($releases->count(), $offset, $limit)
                ?? $this->getPagerCount($baseSql, $conditions->bindings);
        }

        return $releases;
    }

    /**
     * Movies search through API and site.
     *
     * @param  array<int|string, mixed>  $cat  Category IDs (list or associative)
     * @param  array<int, int>  $excludedCategories
     * @return Collection|mixed
     */
    public function moviesSearch(string $imDbId = '', int $tmDbId = -1, int $traktId = -1, int $offset = 0, int $limit = 100, string $name = '', array $cat = [-1], int $maxAge = -1, int $minSize = 0, array $excludedCategories = [], string $orderBy = 'posted_desc', ?ApiReleaseFilters $filters = null): mixed
    {
        [$orderField, $orderDir] = $this->getBrowseOrder($orderBy);
        $searchLimit = $this->determineSearchCandidateLimit($offset, $limit);
        $searchResult = [];

        // OPTIMIZATION: If we have external IDs, use the search index to find releases directly
        // This avoids expensive database JOINs by using indexed external ID fields in releases_rt
        $externalIds = [];
        if ($imDbId !== '' && imdb_id_is_valid($imDbId)) {
            $externalIds['imdbid'] = $imDbId;
        }
        if ($tmDbId !== -1 && $tmDbId > 0) {
            $externalIds['tmdbid'] = $tmDbId;
        }
        if ($traktId !== -1 && $traktId > 0) {
            $externalIds['traktid'] = $traktId;
        }
        $hasExternalIds = $externalIds !== [];

        // Use search index for external ID lookups (much faster than database JOINs)
        if ($hasExternalIds) {
            $searchResult = Search::searchReleasesByExternalId($externalIds, $this->prefilterCandidateLimit());

            if (config('app.debug') && ! empty($searchResult)) {
                Log::debug('moviesSearch: Found releases via search index by external IDs', [
                    'externalIds' => $externalIds,
                    'count' => count($searchResult),
                ]);
            }
        }

        // Only perform name searches when the request does not already target a specific external ID.
        if (! $hasExternalIds && ! empty($name)) {
            $searchResult = $this->searchReleaseNameIds(['searchname' => $name], $this->prefilterCandidateLimit(), $filters);

            // Fall back to MySQL if search engine returned no results (only if enabled)
            if (empty($searchResult) && config('nntmux.mysql_search_fallback', false) === true) {
                $searchResult = $this->performMySQLSearch(['searchname' => $name], $searchLimit, $filters);
            }

            // Only return empty if we were specifically searching by name but found nothing
            if (empty($searchResult)) {
                return collect();
            }
        }

        $skipSqlReleaseFilters = ! empty($searchResult) && Search::isAvailable();
        if ($skipSqlReleaseFilters) {
            $searchResult = $this->intersectReleaseIdsWithSearchFilters(
                $searchResult,
                $cat,
                'movies',
                $maxAge,
                $minSize,
                $excludedCategories, $filters
            );
            if ($searchResult === []) {
                return collect();
            }
        }

        $conditions = new ReleaseQueryConditions;
        $conditions->add('r.passwordstatus '.$this->showPasswords());
        if (! empty($searchResult)) {
            $conditions->add('r.id IN ('.implode(',', array_map('intval', $searchResult)).')');
        }

        // When we have external IDs but no index results, fall back to database query
        // This handles the case where the index might be empty/out of sync
        $needsMovieJoin = empty($searchResult) && $hasExternalIds;
        if ($needsMovieJoin) {
            foreach ($externalIds as $column => $value) {
                $conditions->add($column === 'imdbid' ? 'r.imdbid = ?' : "m.$column = ?", $value);
            }
        }
        if (! $skipSqlReleaseFilters) {
            $conditions->addCategories($cat, $excludedCategories, 'movies');
        }
        $conditions->addBounds($maxAge, $minSize, $filters, $skipSqlReleaseFilters);
        if (isset($filters->metadata['year'])) {
            $conditions->add('m.year = ?', (int) $filters->metadata['year']);
        }
        if ($filters !== null && ! $needsMovieJoin && count($externalIds) > 1) {
            foreach ($externalIds as $column => $value) {
                $conditions->add("m.$column = ?", (int) $value);
            }
        }
        $whereSql = $conditions->where();

        // Only join movieinfo if we need to filter by tmdbid/traktid (database fallback)
        // When using search index, we already have the release IDs and don't need the join
        $joinSql = $needsMovieJoin ? 'INNER JOIN movieinfo m ON m.imdbid = r.imdbid' : 'LEFT JOIN movieinfo m ON m.id = r.movieinfo_id';

        // Select only fields required by XML/API transformers
        $baseSql = sprintf(
            'SELECT r.id, '.SecondaryCategories::PROJECTION.", r.searchname, r.guid, r.postdate, r.categories_id,
                    r.size, r.totalpart, r.fromname, r.passwordstatus, r.grabs, r.comments,
                    r.adddate,
                    %s
                    cp.title AS parent_category, c.title AS sub_category,
                    c.root_categories_id AS parentid, CONCAT(cp.title, ' > ', c.title) AS category_name,
                    g.name AS group_name
             FROM releases r
             INNER JOIN categories c ON c.id = r.categories_id
             INNER JOIN root_categories cp ON cp.id = c.root_categories_id
             %s
             LEFT JOIN usenet_groups g ON g.id = r.groups_id
             %s",
            'm.imdbid, m.tmdbid, m.traktid,',
            $joinSql,
            $whereSql
        );

        $sql = sprintf('%s ORDER BY r.%s %s%s LIMIT %d OFFSET %d', $baseSql, $orderField, $orderDir, $filters === null ? '' : ', r.id DESC', $limit, $offset);
        $releases = collect(DB::select($sql, $conditions->bindings));

        if ($hasExternalIds && $releases->isEmpty()) {
            $this->logStrictExternalLookupMiss('moviesSearch release lookup', $externalIds, [
                'name' => $name,
            ]);
        }

        if ($releases->isNotEmpty()) {
            $total = $this->totalFromShortPage($releases->count(), $offset, $limit);
            if ($total === null) {
                // Optimize: Execute count query using same WHERE clause
                $countSql = sprintf(
                    'SELECT COUNT(*) as count FROM releases r %s %s',
                    ($needsMovieJoin || isset($filters->metadata['year']) || ($filters !== null && count($externalIds) > 1)) ? $joinSql : '',
                    $whereSql
                );
                $total = (int) DB::scalar($countSql, $conditions->bindings);
            }
            $releases[0]->_totalrows = $total;
        }

        return $releases;
    }

    /**
     * @param  array<int, int>  $excludedCats
     * @return array<string, mixed>
     */
    public function searchSimilar(mixed $currentID, mixed $name, array $excludedCats = []): bool|array
    {
        // Get the category for the parent of this release.
        $ret = false;
        $currRow = Release::getCatByRelId($currentID);
        if ($currRow !== null) {
            $catRow = Category::find($currRow['categories_id']);
            $parentCat = $catRow !== null ? $catRow['root_categories_id'] : null;

            if ($parentCat === null) {
                return $ret;
            }

            $results = $this->search(['searchname' => getSimilarName($name)], -1, '', '', -1, -1, 0, (int) config('nntmux.items_per_page'), '', -1, $excludedCats, 'basic', [$parentCat]);
            if (! $results) {
                return $ret;
            }

            $ret = [];
            foreach ($results as $res) {
                if ((int) $res->id !== (int) $currentID && (int) ($res->categoryparentid ?? 0) === (int) $parentCat) {
                    $ret[] = $res;
                }
            }
        }

        return $ret;
    }

    /**
     * @param  array<string, mixed>  $searchFields
     * @return list<int>
     */
    private function searchReleaseNameIds(array $searchFields, int $limit, ?ApiReleaseFilters $filters = null): array
    {
        $result = Search::searchReleasesFiltered([
            ...($filters?->indexCriteria() ?? []),
            'phrases' => $searchFields,
            'try_fuzzy' => false,
            'partial_release_name' => true,
            'password_allow_rar' => $this->passwordAllowRar(),
        ], $limit);

        return $result['ids'];
    }

    /** Return whether the predicates require the episode join. */
    private function addEpisodeConditions(ReleaseQueryConditions $conditions, string $series, string $episode, string $airDate): bool
    {
        if (! empty($series) && (int) $series < 1900) {
            $conditions->add('tve.series = ?', (int) preg_replace('/^s0*/i', '', $series));
            if (! empty($episode) && ! str_contains($episode, '/')) {
                $conditions->add('tve.episode = ?', (int) preg_replace('/^e0*/i', '', $episode));
            }
        } elseif (! empty($airDate)) {
            $conditions->add('DATE(tve.firstaired) = ?', $airDate);
        } else {
            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $siteIdArr
     * @return array<string, int>
     */
    private function tvSiteIds(array $siteIdArr): array
    {
        $ids = [];
        foreach (['id', 'tvdb', 'trakt', 'tvrage', 'tvmaze', 'imdb', 'tmdb'] as $column) {
            if (($siteIdArr[$column] ?? 0) > 0) {
                $ids[$column] = (int) $siteIdArr[$column];
            }
        }

        return $ids;
    }

    /** @param array<string, int> $siteIds */
    private function tvLookupConditions(array $siteIds, string $series, string $episode, string $airDate): ReleaseQueryConditions
    {
        $lookup = new ReleaseQueryConditions;
        $predicates = array_map(static fn (string $column): string => "v.$column = ?", array_keys($siteIds));
        $lookup->add('('.implode(' OR ', $predicates).')', ...array_values($siteIds));
        if ($series !== '') {
            $lookup->add('tve.series = ?', (int) preg_replace('/^s0*/i', '', $series));
        }
        if ($episode !== '') {
            $lookup->add('tve.episode = ?', (int) preg_replace('/^e0*/i', '', $episode));
        }
        if ($airDate !== '') {
            $lookup->add('DATE(tve.firstaired) = ?', $airDate);
        }

        return $lookup;
    }

    private function tvApiRequestTargetsEpisode(string $series, string $episode, string $airDate): bool
    {
        if ($airDate !== '') {
            return true;
        }
        if ($series !== '' && (int) $series < 1900) {
            return true;
        }
        if ($episode !== '' && ! str_contains($episode, '/')) {
            return true;
        }

        return false;
    }

    /** @param array<string, int> $siteIds */
    private function lookupApiTvShow(
        array $siteIds,
        string $series,
        string $episode,
        string $airDate,
        bool $strictEpisodeResolution
    ): ?ReleaseQueryConditions {
        $lookup = $this->tvLookupConditions($siteIds, $series, $episode, $airDate);
        $show = DB::selectOne(
            'SELECT v.id AS video, GROUP_CONCAT(tve.id) AS episodes FROM videos v LEFT JOIN tv_episodes tve ON v.id = tve.videos_id '
            .$lookup->where().' GROUP BY v.id LIMIT 1',
            $lookup->bindings
        );
        if ($show === null || ($strictEpisodeResolution && empty($show->episodes))) {
            return null;
        }

        $conditions = new ReleaseQueryConditions;
        if (! empty($episode) || ! empty($series)) {
            if (empty($show->episodes)) {
                return null;
            }
            $ids = array_map('intval', explode(',', $show->episodes));
            $conditions->add('r.tv_episodes_id IN ('.implode(',', $ids).')');
            if (! empty($series)) {
                $conditions->add('tve.series = ?', (int) preg_replace('/^s0*/i', '', $series));
            }
        }
        if ((int) ($show->video ?? 0) > 0) {
            $conditions->add('r.videos_id = ?', (int) $show->video);
        }

        return $conditions;
    }

    /**
     * Candidate cap for index lookups whose IDs are filtered by category, age and
     * size afterwards. Capping before those filters would drop valid matches (and
     * shrink totals) whenever many unrelated releases match, so fetch as many IDs
     * as the engine returns for one query.
     */
    private function prefilterCandidateLimit(): int
    {
        $maxMatches = (int) config('search.drivers.'.config('search.default', 'manticore').'.max_matches', 10000);

        return max(self::SEARCH_INDEX_MAX_CANDIDATES, $maxMatches);
    }

    /** Buffer candidates for SQL filtering and ordering after the index lookup. */
    private function determineSearchCandidateLimit(int $offset, int $limit): int
    {
        $pageSize = max(1, $limit);
        $requestedRows = max($pageSize, $offset + $pageSize);
        $bufferedRows = max(
            $requestedRows,
            $offset + ($pageSize * self::SEARCH_INDEX_BUFFER_PAGES),
            self::SEARCH_INDEX_MIN_CANDIDATES
        );

        return min($bufferedRows, self::SEARCH_INDEX_MAX_CANDIDATES);
    }

    /**
     * Narrow release IDs using the search index (category, age, size, password).
     *
     * @param  array<int, int>  $releaseIds
     * @param  array<int|string, mixed>  $cat
     * @param  array<int|string, mixed>  $excludedCategories
     * @return list<int>
     */
    private function intersectReleaseIdsWithSearchFilters(
        array $releaseIds,
        array $cat,
        ?string $categorySearchType,
        int $maxAge,
        int $minSize,
        array $excludedCategories,
        ?ApiReleaseFilters $filters = null,
    ): array {
        $unique = array_values(array_unique(array_filter(
            array_map(static fn ($id): int => (int) $id, $releaseIds),
            static fn (int $id): bool => $id > 0
        )));

        if ($unique === []) {
            return [];
        }

        $categoryIdsRaw = Category::getCategorySearch($cat, $categorySearchType, true);
        $categoryIds = null;
        if (is_array($categoryIdsRaw)) {
            $categoryIds = array_map(static fn ($id): int => (int) $id, $categoryIdsRaw);
        } elseif (is_int($categoryIdsRaw) || (is_string($categoryIdsRaw) && ctype_digit((string) $categoryIdsRaw))) {
            $categoryIds = [(int) $categoryIdsRaw];
        }

        // Do not send a candidate list back to the engine if no category can survive.
        if ($categoryIds !== null && $categoryIds !== [] && array_diff($categoryIds, $excludedCategories) === []) {
            return [];
        }

        $maxMatches = (int) config('search.drivers.manticore.max_matches', 10000);
        $intersectLimit = min(max(count($unique), 1), max(1000, $maxMatches));

        $filtered = Search::searchReleasesFiltered([
            ...($filters?->indexCriteria() ?? []),
            'phrases' => null,
            'release_ids' => $unique,
            'category_ids' => $categoryIds,
            'excluded_category_ids' => array_map(static fn ($id): int => (int) $id, $excludedCategories),
            'min_size' => $minSize,
            'max_age_days' => $maxAge,
            'password_allow_rar' => $this->passwordAllowRar(),
            'sort_field' => 'postdate_ts',
            'sort_dir' => 'desc',
            'try_fuzzy' => false,
        ], $intersectLimit, 0);

        return $filtered['ids'];
    }

    /**
     * Fallback MySQL search when full-text search engines are unavailable
     *
     * @param  array<string, mixed>  $searchFields
     * @return array<string, mixed>
     */
    private function performMySQLSearch(array $searchFields, int $limit, ?ApiReleaseFilters $filters = null): array
    {
        try {
            $query = $this->mysqlSearchQuery($searchFields);
            $filters?->applyTo($query, -1);

            $results = $query->limit($limit)->pluck('id')->toArray();

            if (config('app.debug')) {
                Log::debug('performMySQLSearch: MySQL fallback result count', ['count' => count($results)]);
            }

            return $results;
        } catch (\Throwable $e) {
            Log::error('performMySQLSearch: MySQL fallback failed', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * @param  array<string, mixed>  $searchFields
     * @return Builder<Release>
     */
    private function mysqlSearchQuery(array $searchFields): Builder
    {
        $query = Release::query()->select('id');
        $hasField = false;
        foreach ($searchFields as $field => $value) {
            if (! in_array($field, ['searchname', 'name', 'fromname', 'filename'], true)
                || ! is_string($value) || $value === '' || $value === '-1') {
                continue;
            }
            $hasField = true;
            if ($field === 'searchname') {
                // A native miss must not turn into a less restrictive SQL search.
                if (config('search.default') === 'manticore' && ReleaseNameQuery::requiresManticore($value)) {
                    return $query->whereRaw('0 = 1');
                }
                [$predicate, $bindings] = ReleaseNameQuery::fromString($value)->sqlPredicate('searchname');
                $query->whereRaw($predicate, $bindings);

                // Retain the SQL fallback's title-prefix protection for multi-word input.
                if (preg_match('/\s/u', trim($value)) === 1 && ! ReleaseNameQuery::hasOperators($value)) {
                    $phrase = preg_replace('/\.(?:mkv|mp4|avi|nzb|nfo|rar|zip)$/i', '', trim($value)) ?? $value;
                    $phrase = mb_strtolower(preg_replace('/[\s._-]+/u', ' ', $phrase) ?? '');
                    $phrase = trim(preg_replace('/(?:^| )s\d{1,3}(?:e\d+)?(?: .*|$)/i', '', $phrase) ?? '');
                    if ($phrase !== '') {
                        $query->whereRaw(
                            "LOWER(REPLACE(REPLACE(REPLACE(searchname, '.', ' '), '-', ' '), '_', ' ')) LIKE ?",
                            [addcslashes($phrase, '%_\\').'%'],
                        );
                    }
                }
            } elseif ($field === 'filename') {
                // File names live in release_files, not on the releases table.
                $query->whereExists(function ($files) use ($value): void {
                    $files->selectRaw('1')
                        ->from('release_files')
                        ->whereColumn('release_files.releases_id', 'releases.id');
                    foreach (preg_split('/\s+/u', trim($value)) ?: [] as $term) {
                        $files->where('release_files.name', 'LIKE', '%'.addcslashes($term, '%_\\').'%');
                    }
                });
            } else {
                foreach (preg_split('/\s+/u', trim($value)) ?: [] as $term) {
                    $query->where($field, 'LIKE', '%'.addcslashes($term, '%_\\').'%');
                }
            }
        }

        return $hasField ? $query : $query->whereRaw('0 = 1');
    }

    /**
     * @param  array<string, mixed>  $siteIdArr
     */
    private function hasTvLookupIdentifiers(array $siteIdArr): bool
    {
        foreach ($siteIdArr as $column => $id) {
            if ($column === 'imdb' && imdb_id_is_valid((string) $id)) {
                return true;
            }

            if ((int) $id > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $identifiers
     * @param  array<string, mixed>  $context
     */
    private function logStrictExternalLookupMiss(string $operation, array $identifiers, array $context = []): void
    {
        if (! config('app.debug')) {
            return;
        }

        Log::debug($operation.' returned no releases', array_merge([
            'identifiers' => $identifiers,
        ], $context));
    }

    /**
     * @param  Builder<Release>  $matches
     * @param  array<array-key, mixed>  $cat
     * @param  array<int, int>  $excludedCats
     */
    private function searchConditions(
        Builder $matches,
        ?int $groupId,
        mixed $sizeFrom,
        mixed $sizeTo,
        mixed $daysNew,
        mixed $daysOld,
        int $maxAge,
        array $excludedCats,
        array $cat,
        int $minSize,
        int $maxSize
    ): ReleaseQueryConditions {
        $conditions = new ReleaseQueryConditions;
        $conditions->add('r.passwordstatus '.$this->showPasswords());
        $conditions->addMatches($matches);
        if ($groupId !== null) {
            $conditions->add('r.groups_id = ?', $groupId);
        }

        [$sizeMin, $sizeMax] = $this->resolveSizeRangeBounds($sizeFrom, $sizeTo);
        if ($sizeMin > 0) {
            $conditions->add('r.size > ?', $sizeMin);
        }
        if ($sizeMax > 0) {
            $conditions->add('r.size < ?', $sizeMax);
        }
        $conditions->addBounds($maxAge, $minSize);
        if ($maxSize > 0) {
            $conditions->add('r.size <= ?', $maxSize);
        }
        $conditions->addCategories($cat, $excludedCats);
        if ((int) $daysNew !== -1) {
            $conditions->add('r.postdate < (NOW() - INTERVAL ? DAY)', (int) $daysNew);
        }
        if ((int) $daysOld !== -1) {
            $conditions->add('r.postdate > (NOW() - INTERVAL ? DAY)', (int) $daysOld);
        }

        return $conditions;
    }

    /**
     * Resolve UI size bucket inputs into byte bounds used by SQL/index filters.
     *
     * @return array{0:int,1:int}
     */
    private function resolveSizeRangeBounds(mixed $sizeFrom, mixed $sizeTo): array
    {
        return [
            (self::SIZE_BUCKETS_MB[$sizeFrom] ?? 0) * 1048576,
            (self::SIZE_BUCKETS_MB[$sizeTo] ?? 0) * 1048576,
        ];
    }

    /**
     * Resolve day-based age inputs to unix timestamps used by indexed filtering.
     *
     * @return array{0:int,1:int}
     */
    private function resolvePostdateBounds(mixed $daysNew, mixed $daysOld): array
    {
        $minDate = 0;
        $maxDate = 0;

        if ((int) $daysOld !== -1 && (int) $daysOld >= 0) {
            $minDate = time() - ((int) $daysOld * 86400);
        }
        if ((int) $daysNew !== -1 && (int) $daysNew >= 0) {
            $maxDate = time() - ((int) $daysNew * 86400);
        }

        return [$minDate, $maxDate];
    }

    /**
     * Resolve leaf category IDs for search/browse filters (expands root categories).
     *
     * @param  array<int|string, mixed>  $cat
     * @param  array<int|string, mixed>  $excludedCats
     * @return array<int>|null null = no category filter; [] = filter matches nothing
     */
    private function resolveSearchCategoryIds(array $cat, array $excludedCats): ?array
    {
        $categoryIdsRaw = Category::getCategorySearch($cat, null, true);

        $categoryIds = null;
        if (is_array($categoryIdsRaw)) {
            $categoryIds = array_values(array_filter(
                array_map(static fn ($id): int => (int) $id, $categoryIdsRaw),
                static fn (int $id): bool => $id > 0
            ));
        } elseif (is_int($categoryIdsRaw) || (is_string($categoryIdsRaw) && ctype_digit((string) $categoryIdsRaw))) {
            $categoryIds = [(int) $categoryIdsRaw];
        }

        if (! is_array($categoryIds) || $categoryIds === []) {
            return $categoryIds;
        }

        if ($excludedCats === []) {
            return $categoryIds;
        }

        $excluded = array_map(static fn ($id): int => (int) $id, $excludedCats);

        return array_values(array_diff($categoryIds, $excluded));
    }

    /**
     * Build base SQL for web search query.
     * Selects only columns needed by search/index.blade.php and browse/index.blade.php views.
     */
    private function buildSearchBaseSql(string $whereSql): string
    {
        return sprintf(
            'SELECT r.id, '.SecondaryCategories::PROJECTION.", r.searchname, r.guid, r.postdate, r.categories_id, r.size,
                    r.totalpart, r.fromname, r.grabs, r.comments, r.adddate,
                    r.videos_id, r.haspreview, r.jpgstatus, r.nfostatus,
                    cp.id AS categoryparentid,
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
                    g.name AS group_name,
                    rn.releases_id AS nfoid,
                    re.releases_id AS reid,
                    m.imdbid
            FROM releases r
            LEFT OUTER JOIN video_data re ON re.releases_id = r.id
            LEFT OUTER JOIN movieinfo m ON m.id = r.movieinfo_id
            LEFT OUTER JOIN release_nfos rn ON rn.releases_id = r.id
            LEFT JOIN usenet_groups g ON g.id = r.groups_id
            LEFT JOIN categories c ON c.id = r.categories_id
            LEFT JOIN root_categories cp ON cp.id = c.root_categories_id
            LEFT OUTER JOIN dnzb_failures df ON df.release_id = r.id
            LEFT OUTER JOIN release_reports rr ON rr.releases_id = r.id
            %s
            GROUP BY r.id",
            $whereSql
        );
    }

    /**
     * Build the lightweight paged ID query used by compatibility tests and targeted callers.
     *
     * @param  array{0: string, 1: string}  $orderBy
     */
    protected function buildSearchPageIdsSql(string $whereSql, array $orderBy, int $limit, int $offset): string
    {
        return sprintf(
            'SELECT r.id FROM releases r %s ORDER BY r.%s %s LIMIT %d OFFSET %d',
            $whereSql,
            $orderBy[0],
            $orderBy[1],
            $limit,
            $offset,
        );
    }

    /**
     * @param  list<mixed>  $bindings
     */
    protected function getReleasesCountForWhere(string $whereSql, array $bindings = []): int
    {
        return $this->getPagerCount(sprintf('SELECT COUNT(*) as count FROM releases r %s', $whereSql), $bindings);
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
    private function passwordAllowRar(): bool
    {
        return (int) app(ConfigurationProvider::class)->ingestion()->showPasswordedReleases === 1;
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

    private function browseOrderToIndexSortField(string $orderField): string
    {
        return match ($orderField) {
            'postdate' => 'postdate_ts',
            'adddate' => 'adddate_ts',
            'categories_id' => 'categories_id',
            'searchname' => 'searchname',
            'size' => 'size',
            'totalpart' => 'totalpart',
            'grabs' => 'grabs',
            default => 'postdate_ts',
        };
    }

    private function getCacheVersion(): string
    {
        return ReleaseNameQuery::VERSION.':'.(int) Cache::get(self::CACHE_VERSION_KEY, 1).':';
    }

    /**
     * A non-empty page shorter than its limit is the last page, so the total is
     * known exactly and the COUNT query can be skipped.
     */
    private function totalFromShortPage(int $rowCount, int $offset, int $limit): ?int
    {
        return $rowCount > 0 && $limit > 0 && $rowCount < $limit ? $offset + $rowCount : null;
    }

    /**
     * Get the count of releases for pager.
     *
     * @param  string  $query  The query to get the count from.
     * @param  list<mixed>  $bindings
     */
    protected function getPagerCount(string $query, array $bindings = []): int
    {
        $maxResults = (int) config('nntmux.max_pager_results');
        $cacheExpiry = config('nntmux.cache_expiry_short');

        // Generate cache key from original query
        $cacheKey = 'pager_count_'.md5(serialize([$this->getCacheVersion(), $query, $bindings, $maxResults]));

        // Check cache first
        $count = Cache::get($cacheKey);
        if ($count !== null) {
            return (int) $count;
        }

        // Check if this is already a COUNT query
        if (preg_match('/SELECT\s+COUNT\s*\(/is', $query)) {
            // It's already a COUNT query, just execute it
            try {
                $result = DB::select($query, $bindings);
                if (isset($result[0])) {
                    // Handle different possible column names
                    $count = $result[0]->count ?? $result[0]->total ?? 0;
                    // Check for COUNT(*) result without alias
                    if ($count === 0) {
                        foreach ($result[0] as $value) {
                            $count = (int) $value;
                            break;
                        }
                    }
                } else {
                    $count = 0;
                }

                // Cap the count at max results to prevent extremely large pagers
                if ($maxResults > 0 && $count > $maxResults) {
                    $count = $maxResults;
                }

                // Cache the result
                Cache::put($cacheKey, $count, now()->addMinutes($cacheExpiry));

                return $count;
            } catch (\Exception $e) {
                return 0;
            }
        }

        // For regular SELECT queries, optimize for counting
        $countQuery = $query;

        // Remove ORDER BY clause (not needed for COUNT)
        $countQuery = preg_replace('/ORDER\s+BY\s+[^)]+$/is', '', $countQuery);

        $hadGroupBy = preg_match('/GROUP\s+BY/is', $countQuery);

        // Remove GROUP BY if it's only grouping by r.id
        $countQuery = preg_replace('/GROUP\s+BY\s+r\.id\s*$/is', '', $countQuery);

        // Check if query has DISTINCT in SELECT
        $hasDistinct = preg_match('/SELECT\s+DISTINCT/is', $countQuery);

        // Replace SELECT clause with COUNT
        if ($hasDistinct || $hadGroupBy || preg_match('/GROUP\s+BY/is', $countQuery)) {
            // For queries with DISTINCT or GROUP BY, count distinct r.id
            $countQuery = preg_replace(
                '/SELECT\s+.+?\s+FROM/is',
                'SELECT COUNT(DISTINCT r.id) as count FROM',
                $countQuery
            );
        } else {
            // For simple queries, use COUNT(*)
            $countQuery = preg_replace(
                '/SELECT\s+.+?\s+FROM/is',
                'SELECT COUNT(*) as count FROM',
                $countQuery
            );
        }

        // Remove LIMIT/OFFSET from the count query
        $countQuery = preg_replace('/LIMIT\s+\d+(\s+OFFSET\s+\d+)?$/is', '', $countQuery);

        try {
            // Execute the count query directly
            $result = DB::select($countQuery, $bindings);
            $count = isset($result[0]) ? (int) $result[0]->count : 0;

            // Cap the count at max results to prevent extremely large pagers
            if ($maxResults > 0 && $count > $maxResults) {
                $count = $maxResults;
            }

            // Cache the result
            Cache::put($cacheKey, $count, now()->addMinutes($cacheExpiry));

            return $count;
        } catch (\Exception $e) {
            // If optimization fails, try a simpler approach
            try {
                // Extract the core table and WHERE conditions
                if (preg_match('/FROM\s+releases\s+r\s+(.+?)(?:ORDER\s+BY|LIMIT|$)/is', $query, $matches)) {
                    $conditions = $matches[1];
                    // Remove JOINs but keep WHERE
                    $conditions = preg_replace('/(?:LEFT\s+|INNER\s+)?(?:OUTER\s+)?JOIN\s+.+?(?=WHERE|LEFT|INNER|JOIN|$)/is', '', $conditions);

                    $fallbackQuery = sprintf('SELECT COUNT(*) as count FROM releases r %s', trim($conditions));

                    $result = DB::select($fallbackQuery, $bindings);
                    $count = isset($result[0]) ? (int) $result[0]->count : 0;

                    // Cap the count at max results
                    if ($maxResults > 0 && $count > $maxResults) {
                        $count = $maxResults;
                    }

                    Cache::put($cacheKey, $count, now()->addMinutes($cacheExpiry));

                    return $count;
                }
            } catch (\Exception $fallbackException) {
                // Log the error for debugging
                Log::error('getPagerCount failed', [
                    'query' => $query,
                    'error' => $fallbackException->getMessage(),
                ]);
            }

            return 0;
        }
    }
}
