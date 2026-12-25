<?php

declare(strict_types=1);

namespace App\Models;

use App\Facades\Search;
use App\Services\Categorization\SecondaryCategories;
use App\Services\Configuration\ConfigurationProvider;
use App\Services\TvProcessing\TvProcessingCandidateQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Pagination\LengthAwarePaginator as PaginatorLengthAware;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Properties from computed columns, joins, and subqueries.
 *
 * @property int|null $relsize From join/computed column
 * @property int|null $_totalrows From subquery count
 * @property string|null $textstring From join
 * @property string|null $episodes From join
 * @property string|null $category_name From join
 * @property int|null $tvrage From join
 * @property int|null $tvmaze From join
 * @property int|null $tvdb From join
 * @property int|null $trakt From join
 * @property int|null $tmdb From join
 * @property int|null $preid From join
 * @property string|null $firstaired From join
 * @property string|null $title From join
 * @property string|null $summary From join
 * @property string|null $sub_category From join
 * @property float|null $size_diff Computed column
 * @property string|null $showtitle From join
 * @property string|null $se_complete From join
 * @property int|null $files_total_size Computed column
 * @property string|null $group_name From join (group relationship)
 * @property int|null $image From join (video.tvInfo relationship)
 * @property int|null $source From join (video relationship)
 * @property string|null $parent_category From join (category.parent relationship)
 * @property string|null $secondary_category_ids Additional subcategory IDs from the SQL projection
 * @property string|null $category_ids Computed from category relationship
 * @property string|null $group_names Computed from releaseGroup relationship
 * @property float|null $release_size Computed column (size in GiB)
 * @property float|null $diff_percent Computed column (difference percentage)
 * @property int|null $releases_id From raw query alias
 * @property int|null $_totalcount From subquery count
 * @property list<int|float|string>|null $_search_last_sort Transient search cursor tuple
 * @property bool|null $_search_has_more Transient search pagination state
 */
class Release extends Model
{
    use HasFactory; // @phpstan-ignore missingType.generics

    protected $dateFormat = false;

    /**
     * @var bool
     */
    public $timestamps = false;

    /**
     * @var array<string>
     */
    protected $guarded = [];

    /**
     * @return BelongsTo<UsenetGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(UsenetGroup::class, 'groups_id');
    }

    /**
     * @return HasMany<UserDownload, $this>
     */
    public function download(): HasMany
    {
        return $this->hasMany(UserDownload::class, 'releases_id');
    }

    /**
     * @return HasMany<UsersRelease, $this>
     */
    public function userRelease(): HasMany
    {
        return $this->hasMany(UsersRelease::class, 'releases_id');
    }

    /**
     * @return HasMany<ReleaseFile, $this>
     */
    public function file(): HasMany
    {
        return $this->hasMany(ReleaseFile::class, 'releases_id');
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'categories_id');
    }

    /**
     * @return BelongsTo<Predb, $this>
     */
    public function predb(): BelongsTo
    {
        return $this->belongsTo(Predb::class, 'predb_id');
    }

    /**
     * @return HasMany<DnzbFailure, $this>
     */
    public function failed(): HasMany
    {
        return $this->hasMany(DnzbFailure::class, 'release_id');
    }

    /**
     * @return HasOne<ReleaseNfo, $this>
     */
    public function nfo(): HasOne
    {
        return $this->hasOne(ReleaseNfo::class, 'releases_id');
    }

    /** @return HasOne<ReleaseNzbPassword, $this> */
    public function nzbPassword(): HasOne
    {
        return $this->hasOne(ReleaseNzbPassword::class, 'releases_id');
    }

    /** @return HasOne<ReleaseNzbCreationFailure, $this> */
    public function nzbCreationFailure(): HasOne
    {
        return $this->hasOne(ReleaseNzbCreationFailure::class, 'releases_id');
    }

    /**
     * @return HasMany<ReleaseComment, $this>
     */
    public function comment(): HasMany
    {
        return $this->hasMany(ReleaseComment::class, 'releases_id');
    }

    /**
     * @return HasMany<ReleaseReport, $this>
     */
    public function reports(): HasMany
    {
        return $this->hasMany(ReleaseReport::class, 'releases_id');
    }

    /**
     * @return HasMany<ReleasesGroups, $this>
     */
    public function releaseGroup(): HasMany
    {
        return $this->hasMany(ReleasesGroups::class, 'releases_id');
    }

    /**
     * @return BelongsTo<Video, $this>
     */
    public function video(): BelongsTo
    {
        return $this->belongsTo(Video::class, 'videos_id');
    }

    /**
     * @return HasOne<VideoData, $this>
     */
    public function videoData(): HasOne
    {
        return $this->hasOne(VideoData::class, 'releases_id');
    }

    /**
     * @return BelongsTo<TvEpisode, $this>
     */
    public function episode(): BelongsTo
    {
        return $this->belongsTo(TvEpisode::class, 'tv_episodes_id');
    }

    /**
     * Insert a single release returning the ID on success or false on failure.
     *
     * @param  array<string, mixed>  $parameters  Insert parameters, must be escaped if string.
     * @return bool|int
     *
     * @throws \Exception
     */
    public static function insertRelease(array $parameters = [])
    {
        $passwordStatus = $parameters['passwordstatus'] ?? (config('nntmux_settings.check_passworded_rars') === true ? -1 : 0);

        return DB::transaction(function () use ($parameters, $passwordStatus): int {
            $id = self::query()
                ->insertGetId(
                    [
                        'name' => $parameters['name'],
                        'searchname' => $parameters['searchname'],
                        'totalpart' => $parameters['totalpart'],
                        'groups_id' => $parameters['groups_id'],
                        'adddate' => now(),
                        'guid' => $parameters['guid'],
                        'leftguid' => $parameters['guid'][0],
                        'postdate' => $parameters['postdate'],
                        'fromname' => $parameters['fromname'],
                        'size' => $parameters['size'],
                        'passwordstatus' => $passwordStatus,
                        'haspreview' => -1,
                        'categories_id' => $parameters['categories_id'],
                        'nfostatus' => -1,
                        'nzbstatus' => $parameters['nzbstatus'],
                        'isrenamed' => $parameters['isrenamed'],
                        'iscategorized' => 1,
                        'predb_id' => $parameters['predb_id'],
                    ]
                );

            SecondaryCategories::sync($id, (int) $parameters['categories_id'], (string) $parameters['searchname'], true);
            self::syncSearchIndexAfterCommit($id);

            return $id;
        });
    }

    /**
     * @throws \Exception
     */
    public static function updateRelease(mixed $id, mixed $name, mixed $searchName, mixed $fromName, mixed $categoryId, mixed $parts, mixed $grabs, mixed $size, mixed $postedDate, mixed $addedDate, mixed $videoId, mixed $episodeId, mixed $imDbId, mixed $aniDbId): void
    {
        $movieInfoId = null;
        if (! empty($imDbId)) {
            $movieInfoId = MovieInfo::whereImdbid($imDbId)->first(['id']);
        }
        SecondaryCategories::update(self::query()->whereKey($id),
            [
                'name' => $name,
                'searchname' => $searchName,
                'fromname' => $fromName,
                'categories_id' => $categoryId,
                'totalpart' => $parts,
                'grabs' => $grabs,
                'size' => $size,
                'postdate' => $postedDate,
                'adddate' => $addedDate,
                'videos_id' => $videoId,
                'tv_episodes_id' => $episodeId,
                'imdbid' => $imDbId,
                'anidbid' => $aniDbId,
                'movieinfo_id' => $movieInfoId !== null ? $movieInfoId->id : $movieInfoId,
            ]
        );

        self::syncSearchIndexAfterCommit((int) $id);
    }

    /**
     * @throws \Exception
     */
    public static function updateGrab(string $guid, ?int $releaseId = null): void
    {
        $updateGrabs = ((int) app(ConfigurationProvider::class)->ingestion()->grabStatus !== 0);
        if ($updateGrabs) {
            $id = $releaseId ?? self::whereGuid($guid)->value('id');
            self::whereGuid($guid)->increment('grabs');
            if ($id !== null) {
                self::syncSearchIndexAfterCommit((int) $id);
            }
        }
    }

    /**
     * Increment grabs for multiple releases by guid (single query).
     *
     * @param  list<string>  $guids
     *
     * @throws \Exception
     */
    public static function updateGrabsByGuids(array $guids): void
    {
        if ($guids === []) {
            return;
        }
        $updateGrabs = ((int) app(ConfigurationProvider::class)->ingestion()->grabStatus !== 0);
        if ($updateGrabs) {
            $ids = self::query()->whereIn('guid', $guids)->pluck('id');
            self::query()->whereIn('guid', $guids)->increment('grabs');
            foreach ($ids as $id) {
                self::syncSearchIndexAfterCommit((int) $id);
            }
        }
    }

    /**
     * @return Model|null|static
     */
    public static function getCatByRelId(mixed $id)
    {
        return self::whereId($id)->first(['categories_id']);
    }

    public static function removeVideoIdFromReleases(mixed $videoId): int
    {
        $ids = self::whereVideosId($videoId)->pluck('id');
        $updated = self::whereVideosId($videoId)->update(TvProcessingCandidateQuery::resetColumns());
        foreach ($ids as $id) {
            self::syncSearchIndexAfterCommit((int) $id);
        }

        return $updated;
    }

    public static function removeAnidbIdFromReleases(mixed $anidbID): int
    {
        return self::whereAnidbid($anidbID)->update(['anidbid' => -1]);
    }

    private static function syncSearchIndexAfterCommit(int $releaseId): void
    {
        if ($releaseId <= 0) {
            return;
        }

        DB::afterCommit(function () use ($releaseId): void {
            Search::updateRelease($releaseId);
        });
    }

    public static function getTopDownloads(): mixed
    {
        $expiresAt = now()->addMinutes(config('nntmux.cache_expiry_long'));
        $releases = Cache::get(md5('topDownloads'));
        if ($releases !== null) {
            return $releases;
        }
        $releases = self::query()
            ->where('grabs', '>', 0)
            ->select(['id', 'searchname', 'guid', 'adddate'])
            ->selectRaw('SUM(grabs) as grabs')
            ->groupBy('id', 'searchname', 'adddate')
            ->havingRaw('SUM(grabs) > 0')
            ->orderByDesc('grabs')
            ->limit(10)
            ->get();

        Cache::put(md5('topDownloads'), $releases, $expiresAt);

        return $releases;
    }

    public static function getTopComments(): mixed
    {
        $expiresAt = now()->addMinutes(config('nntmux.cache_expiry_long'));
        $releases = Cache::get(md5('topComments'));
        if ($releases !== null) {
            return $releases;
        }
        $releases = self::query()
            ->where('comments', '>', 0)
            ->select(['id', 'guid', 'searchname'])
            ->selectRaw('SUM(comments) AS comments')
            ->groupBy('id', 'searchname', 'adddate')
            ->havingRaw('SUM(comments) > 0')
            ->orderByDesc('comments')
            ->limit(10)
            ->get();

        Cache::put(md5('topComments'), $releases, $expiresAt);

        return $releases;
    }

    /**
     * @return Builder[]|\Illuminate\Database\Eloquent\Collection|\Illuminate\Database\Query\Builder[]|Collection|mixed
     */
    public static function getReleases()
    {
        $expiresAt = now()->addMinutes(config('nntmux.cache_expiry_long'));
        $releases = Cache::get(md5('releases'));
        if ($releases !== null) {
            return $releases;
        }

        $releases = self::query()
            ->select(['releases.*', 'g.name as group_name', 'c.title as category_name'])
            ->leftJoin('categories as c', 'c.id', '=', 'releases.categories_id')
            ->leftJoin('usenet_groups as g', 'g.id', '=', 'releases.groups_id')
            ->get();

        Cache::put(md5('releases'), $releases, $expiresAt);

        return $releases;
    }

    /**
     * Used for admin page release-list.
     *
     * @param  int  $page  The page number to retrieve
     * @return LengthAwarePaginator|mixed
     */
    public static function getReleasesRange(int $page = 1, ?string $search = null, ?int $categoryId = null): mixed
    {
        $search = $search !== null && $search !== '' ? $search : null;

        if ($search !== null && Search::isAvailable()) {
            return self::getReleasesRangeFromSearchIndex($page, $search, $categoryId);
        }

        $cacheable = $search === null;
        $cacheKey = null;

        if ($cacheable) {
            $expiresAt = now()->addMinutes(config('nntmux.cache_expiry_long'));
            $version = Cache::get('adminReleasesRangeVersion', 1);
            $cacheKey = md5('releasesRange_'.$version.'_'.$page.'_'.($categoryId ?? 'all'));
            $releases = Cache::get($cacheKey);
            if ($releases !== null) {
                return $releases;
            }
        }

        $query = self::adminReleaseListQuery();

        if ($search !== null) {
            $query->where('releases.searchname', 'like', '%'.$search.'%');
        }

        if ($categoryId !== null) {
            $query->where('releases.categories_id', $categoryId);
        }

        $releases = $query->paginate(config('nntmux.items_per_page'), ['*'], 'page', $page);

        if ($cacheable && $cacheKey !== null) {
            Cache::put($cacheKey, $releases, $expiresAt);
        }

        return $releases;
    }

    /**
     * @return PaginatorLengthAware<int, mixed>
     */
    private static function getReleasesRangeFromSearchIndex(int $page, string $search, ?int $categoryId): PaginatorLengthAware
    {
        $perPage = (int) config('nntmux.items_per_page');
        $offset = ($page - 1) * $perPage;

        $criteria = [
            'phrases' => ['searchname' => $search],
            'category_ids' => $categoryId !== null ? [$categoryId] : null,
            'primary_category_only' => true,
            'sort_field' => 'postdate_ts',
            'sort_dir' => 'desc',
            'try_fuzzy' => true,
        ];

        $filtered = Search::searchReleasesFiltered($criteria, $perPage, $offset);
        $ids = array_map(static fn (int|string $id): int => (int) $id, $filtered['ids'] ?? []);
        $total = (int) ($filtered['total'] ?? 0);

        if ($ids === []) {
            return new PaginatorLengthAware([], 0, $perPage, $page, [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => 'page',
            ]);
        }

        $idList = implode(',', $ids);
        $rows = self::adminReleaseListQuery()
            ->whereIn('releases.id', $ids)
            ->orderByRaw('FIELD(releases.id, '.$idList.')')
            ->get();

        return new PaginatorLengthAware($rows, $total, $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => 'page',
        ]);
    }

    /**
     * Clear cached admin release-list pages after bulk updates.
     */
    public static function clearAdminReleasesRangeCache(int $maxPages = 25): void
    {
        Cache::forever('adminReleasesRangeVersion', ((int) Cache::get('adminReleasesRangeVersion', 1)) + 1);

        for ($page = 1; $page <= $maxPages; $page++) {
            Cache::forget(md5('releasesRange_'.$page));
        }
    }

    /**
     * @return Builder<Release>
     */
    private static function adminReleaseListQuery(): Builder
    {
        return self::query()
            ->select(
                [
                    'releases.id',
                    'releases.name',
                    'releases.searchname',
                    'releases.size',
                    'releases.guid',
                    'releases.totalpart',
                    'releases.postdate',
                    'releases.adddate',
                    'releases.grabs',
                    'cp.title as parent_category',
                    'c.title as sub_category',
                    DB::raw('CONCAT(cp.title, \' > \', c.title) AS category_name'),
                ]
            )
            ->leftJoin('categories as c', 'c.id', '=', 'releases.categories_id')
            ->leftJoin('root_categories as cp', 'cp.id', '=', 'c.root_categories_id')
            ->orderByDesc('releases.postdate');
    }

    public static function getByGuid(mixed $guid): mixed
    {
        $query = self::query()->select('releases.*')->selectRaw(SecondaryCategories::RELEASE_PROJECTION)->with([
            'group:id,name',
            'category:id,title,root_categories_id',
            'category.parent:id,title',
            'video:id,title,tvdb,trakt,tvrage,tvmaze,source',
            'video.tvInfo:videos_id,summary,image',
            'episode:id,title,firstaired,se_complete',
            'releaseGroup:releases_id,groups_id',
            'releaseGroup.group:id,name',
        ]);

        if (is_array($guid)) {
            $query->whereIn('guid', $guid);
        } else {
            $query->where('guid', $guid);
        }

        $releases = $query->get();

        $releases->each(function ($release) {
            $release->group_name = $release->group->name ?? null;
            $release->showtitle = $release->video->title ?? null;
            $release->tvdb = $release->video->tvdb ?? null;
            $release->trakt = $release->video->trakt ?? null;
            $release->tvrage = $release->video->tvrage ?? null;
            $release->tvmaze = $release->video->tvmaze ?? null;
            $release->source = $release->video->source ?? null;
            $release->summary = $release->video->tvInfo->summary ?? null;
            $release->image = $release->video->tvInfo->image ?? null;
            $release->title = $release->episode->title ?? null;
            $release->firstaired = $release->episode->firstaired ?? null;
            $release->se_complete = $release->episode->se_complete ?? null;
            $release->parent_category = $release->category->parent->title ?? null;
            $release->sub_category = $release->category->title ?? null;
            $release->category_name = $release->parent_category.' > '.$release->sub_category;
            $release->category_ids = $release->category ? implode(',', [
                $release->category->root_categories_id, $release->category->id, ...SecondaryCategories::ids($release->secondary_category_ids),
            ]) : '';

            $release->group_names = $release->releaseGroup->map(function ($relGroup) {
                return $relGroup->group ? $relGroup->group->name : null;
            })->implode(',');
        });

        return is_array($guid) ? $releases : $releases->first();
    }

    /**
     * The release fields an NZB download needs (file name and X-DNZB headers), in one query.
     */
    public static function getForNzbDownload(string $guid): ?self
    {
        $release = self::query()
            ->select([
                'releases.id',
                'releases.guid',
                'releases.searchname',
                'releases.imdbid',
                'releases.nfostatus',
                'v.tvdb',
                'cp.title as parent_category',
                'c.title as sub_category',
            ])
            ->leftJoin('categories as c', 'c.id', '=', 'releases.categories_id')
            ->leftJoin('root_categories as cp', 'cp.id', '=', 'c.root_categories_id')
            ->leftJoin('videos as v', 'v.id', '=', 'releases.videos_id')
            ->where('releases.guid', $guid)
            ->first();

        if ($release !== null) {
            $release->category_name = $release->parent_category.' > '.$release->sub_category;
        }

        return $release;
    }

    /**
     * Lighter version of getByGuid() optimized for API details responses.
     * Skips video.tvInfo, releaseGroup, and fields not used by DetailsTransformer/XML_Response.
     */
    public static function getByGuidForApi(mixed $guid, bool $includeV1CompatibilityFields = true): mixed
    {
        $categoryNameExpression = DB::connection()->getDriverName() === 'sqlite'
            ? "cp.title || ' > ' || c.title AS category_name"
            : "CONCAT(cp.title, ' > ', c.title) AS category_name";

        $columns = [
            'releases.id',
            'releases.searchname',
            'releases.guid',
            ...($includeV1CompatibilityFields ? [] : ['releases.anidbid']),
            'g.name as group_name',
            'releases.tv_episodes_id',
            'releases.postdate',
            'releases.categories_id',
            'releases.size',
            'releases.totalpart',
            'releases.fromname',
            'releases.passwordstatus',
            'releases.grabs',
            'releases.comments',
            'releases.adddate',
            DB::raw($categoryNameExpression),
            DB::raw(SecondaryCategories::RELEASE_PROJECTION),
            'v.tvdb',
            'v.trakt',
            'v.tvrage',
            'v.tvmaze',
            'v.imdb',
            'v.tmdb',
            'm.imdbid',
            'm.tmdbid',
            'm.traktid',
            'tve.title',
            'tve.series',
            'tve.episode',
            'tve.firstaired',
        ];

        if ($includeV1CompatibilityFields) {
            array_push($columns,
                'releases.videos_id',
                'releases.haspreview',
                'releases.nfostatus',
                'releases.movieinfo_id',
                'releases.musicinfo_id',
                'releases.consoleinfo_id',
                'c.root_categories_id as parentid',
                'cp.title as parent_category',
                'c.title as sub_category',
            );
        }

        $query = DB::table('releases')
            ->select($columns)
            ->leftJoin('categories as c', 'c.id', '=', 'releases.categories_id')
            ->leftJoin('root_categories as cp', 'cp.id', '=', 'c.root_categories_id')
            ->leftJoin('videos as v', function ($join): void {
                $join->on('releases.videos_id', '=', 'v.id')
                    ->where('releases.videos_id', '>', 0);
            })
            ->leftJoin('tv_episodes as tve', function ($join): void {
                $join->on('releases.tv_episodes_id', '=', 'tve.id')
                    ->where('releases.tv_episodes_id', '>', 0);
            })
            ->leftJoin('movieinfo as m', function ($join): void {
                $join->on('m.id', '=', 'releases.movieinfo_id')
                    ->where('releases.movieinfo_id', '>', 0);
            });

        $query->leftJoin('usenet_groups as g', 'g.id', '=', 'releases.groups_id');

        if (is_array($guid)) {
            $query->whereIn('releases.guid', $guid);
        } else {
            $query->where('releases.guid', $guid);
        }

        $releases = $query->get();

        return is_array($guid) ? $releases : $releases->first();
    }

    /**
     * Get a range of releases. used in admin manage list.
     */
    public static function getFailedRange(): LengthAwarePaginator // @phpstan-ignore missingType.generics
    {
        $failedList = self::query()
            ->select(['name', 'searchname', 'size', 'guid', 'totalpart', 'postdate', 'adddate', 'grabs', 'cp.title as parent_category', 'c.title as sub_category', DB::raw("CONCAT(cp.title, ' > ', c.title) AS category_name")])
            ->rightJoin('dnzb_failures', 'dnzb_failures.release_id', '=', 'releases.id')
            ->leftJoin('categories as c', 'c.id', '=', 'releases.categories_id')
            ->leftJoin('root_categories as cp', 'cp.id', '=', 'c.root_categories_id')
            ->orderByDesc('postdate');

        return $failedList->paginate(config('nntmux.items_per_page'));
    }

    /**
     * @return Release|false|Builder|Model|\Illuminate\Database\Query\Builder|object|null
     */
    public static function getAlternate(string $guid, int $userid)
    {
        $rel = self::whereGuid($guid)->first(['id', 'searchname', 'categories_id']);

        if ($rel === null) {
            return false;
        }
        DnzbFailure::insertOrIgnore(['release_id' => $rel['id'], 'users_id' => $userid, 'failed' => 1]);

        preg_match('/(^\w+[-_. ].+?\.(\d+p)).+/i', $rel['searchname'], $similar);

        if (! empty($similar)) {
            $searchResult = Search::searchReleases($similar[1], 10);

            if (empty($searchResult)) {
                return false;
            }

            return self::query()
                ->leftJoin('dnzb_failures as df', 'df.release_id', '=', 'releases.id')
                ->whereIn('releases.id', $searchResult)
                ->whereNull('df.release_id')
                ->where('releases.categories_id', $rel['categories_id'])
                ->where('releases.id', '<>', $rel['id'])
                ->orderByDesc('releases.postdate')
                ->first(['releases.guid']);
        }

        return false;
    }

    public static function checkGuidForApi(mixed $guid): bool
    {
        return self::whereGuid($guid)->exists();
    }
}
