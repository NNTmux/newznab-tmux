<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\NzbUploadException;
use App\Facades\Search;
use App\Http\Controllers\BasePageController;
use App\Http\Controllers\GetNzbController;
use App\Models\Category;
use App\Models\Release;
use App\Models\User;
use App\Services\Api\ApiCapabilitiesService;
use App\Services\Api\ApiInputCanonicalizer;
use App\Services\Api\ApiQueryParameters;
use App\Services\Api\ApiReleaseRowCache;
use App\Services\Api\ApiUsageService;
use App\Services\Api\ApiUserResolver;
use App\Services\Api\V2\ApiReleaseFilters;
use App\Services\Api\V2\ApiV2Contract;
use App\Services\Api\V2\ApiV2Presenter;
use App\Services\Nzb\NzbUploadStagingService;
use App\Services\Releases\ReleaseBrowseService;
use App\Services\Releases\ReleaseSearchService;
use App\Services\Search\DTO\SearchCursor;
use App\Services\Search\SearchCursorCodec;
use App\Services\Search\Support\ReleaseNameQuery;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use STS\ZipStream\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ApiV2Controller extends BasePageController
{
    private ReleaseSearchService $releaseSearchService;

    private ReleaseBrowseService $releaseBrowseService;

    private ApiReleaseRowCache $releaseRowCache;

    private ApiQueryParameters $queryParameters;

    private ApiUsageService $usageService;

    private ApiUserResolver $userResolver;

    private ApiV2Presenter $presenter;

    private ApiCapabilitiesService $capabilitiesService;

    private SearchCursorCodec $cursorCodec;

    private NzbUploadStagingService $nzbUploadStagingService;

    private ApiInputCanonicalizer $inputCanonicalizer;

    /** @var array{enabled: bool, offset: int, limit: int, query_hash: string, cursor: SearchCursor|null} */
    private array $paginationContext = ['enabled' => false, 'offset' => 0, 'limit' => 0, 'query_hash' => '', 'cursor' => null];

    private int $reservedRequests = 0;

    public function __construct(
        ReleaseSearchService $releaseSearchService,
        ReleaseBrowseService $releaseBrowseService,
        ?ApiReleaseRowCache $releaseRowCache = null,
        ?ApiQueryParameters $queryParameters = null,
        ?ApiUsageService $usageService = null,
        ?ApiUserResolver $userResolver = null,
        ?ApiV2Presenter $presenter = null,
        ?ApiCapabilitiesService $capabilitiesService = null,
        ?SearchCursorCodec $cursorCodec = null,
        ?NzbUploadStagingService $nzbUploadStagingService = null,
        ?ApiInputCanonicalizer $inputCanonicalizer = null,
    ) {
        $this->releaseSearchService = $releaseSearchService;
        $this->releaseBrowseService = $releaseBrowseService;
        $this->releaseRowCache = $releaseRowCache ?? app(ApiReleaseRowCache::class);
        $this->queryParameters = $queryParameters ?? app(ApiQueryParameters::class);
        $this->usageService = $usageService ?? app(ApiUsageService::class);
        $this->userResolver = $userResolver ?? app(ApiUserResolver::class);
        $this->presenter = $presenter ?? app(ApiV2Presenter::class);
        $this->capabilitiesService = $capabilitiesService ?? app(ApiCapabilitiesService::class);
        $this->cursorCodec = $cursorCodec ?? app(SearchCursorCodec::class);
        $this->nzbUploadStagingService = $nzbUploadStagingService ?? app(NzbUploadStagingService::class);
        $this->inputCanonicalizer = $inputCanonicalizer ?? app(ApiInputCanonicalizer::class);
    }

    /**
     * Validate API token and return cached user, or a normalized JSON API error on failure.
     * Caches user lookup for 5 minutes to reduce DB hits.
     *
     * With $enforceRequestLimit, every authenticated request is checked against the
     * rolling daily quota and recorded in one atomic step, whether or not its
     * parameters later turn out to be invalid.
     */
    private function resolveUser(Request $request, bool $enforceRequestLimit = true): User|JsonResponse
    {
        $apiToken = $request->bearerToken() ?? $request->input('api_token');
        if (! is_string($apiToken) || trim($apiToken) === '') {
            return apiJsonError(200, 'Missing parameter (api_token)');
        }

        $resolved = $request->attributes->get('nntmux.api_user');
        $user = $resolved instanceof User ? $resolved : $this->userResolver->v2((string) $apiToken);

        if (! $user || ! $user->hasVerifiedEmail()) {
            return apiJsonError(100);
        }

        if ($user->is_disabled || $user->hasRole('Disabled')) {
            return apiJsonError(101);
        }

        $user->loadMissing('role');

        if ($enforceRequestLimit) {
            try {
                $used = $this->usageService->reserve($user, $request, (int) $user->role->apirequests);
            } catch (LockTimeoutException) {
                return apiJsonError(500, 'Too many concurrent requests, retry shortly');
            }

            if ($used === null) {
                return apiJsonError(500, 'Request limit reached');
            }

            $this->reservedRequests = $used;
        }

        return $user;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function jsonResponse(array $data, int $status = 200): JsonResponse
    {
        return $this->presenter->json($data, $status);
    }

    /** @param list<object> $rows */
    private function buildSearchResponse(array $rows, User $user, int $total, Request $request): JsonResponse
    {
        $context = $this->paginationContext;
        $cursor = $context['cursor'];
        $offset = $cursor->offset ?? $context['offset'];
        $nextOffset = $offset + count($rows);
        $hasMore = $rows !== [] && ($rows[0]->_search_has_more ?? ($nextOffset < $total && count($rows) === $context['limit']));
        $nextCursor = null;
        if ($context['enabled']) {
            $lastSort = $rows[0]->_search_last_sort ?? [];
            $cursorPosition = is_array($lastSort) && count($lastSort) === 2 ? array_values($lastSort) : [$nextOffset];
            $nextCursor = $hasMore ? $this->cursorCodec->encode(new SearchCursor(
                sortValues: $cursorPosition,
                total: $total,
                queryHash: $this->paginationContext['query_hash'],
                driver: Search::getCurrentDriver(),
                indexGeneration: (string) config('search.index_generation', '1'),
                offset: $nextOffset,
                expiresAt: time() + ((int) config('search.cursor_ttl_minutes', 15) * 60),
            )) : null;
        }
        $pagination = [
            'total' => $total, 'offset' => $offset, 'limit' => $context['limit'], 'returned' => count($rows),
            'has_more' => $hasMore, 'next_offset' => ! $context['enabled'] && $hasMore ? $nextOffset : null, 'next_cursor' => $nextCursor,
        ];

        // Read display statistics only for responses that actually include them.
        $usage = $this->presenter->usage($user, $this->usageService->statistics($user->id), $this->reservedRequests);

        return $this->presenter->search($rows, $user, $usage, $pagination, (string) $request->input('include'));
    }

    private function cursorCacheKey(): ?string
    {
        $cursor = $this->paginationContext['cursor'];
        if ($cursor === null) {
            return null;
        }

        // Encryption randomizes each token. Hash the validated position before cache
        // normalization can sort or deduplicate the ordered search_after tuple.
        return hash('sha256', serialize([
            $cursor->queryHash, $cursor->driver, $cursor->indexGeneration, $cursor->sortValues, $cursor->total,
        ]));
    }

    private function resolvePaginationOffset(Request $request, int $limit): int|JsonResponse
    {
        if ($request->has('offset') && ! $this->isNonNegativeInteger($request->input('offset'))) {
            return $this->jsonResponse(['error' => 'Incorrect parameter (offset must be a non-negative integer)'], 400);
        }
        $offset = $this->queryParameters->offset($request);
        if (! $request->has('cursor')) {
            $this->paginationContext = ['enabled' => false, 'offset' => $offset, 'limit' => $limit, 'query_hash' => '', 'cursor' => null];

            return $offset;
        }
        if ($offset > 0) {
            return $this->jsonResponse(['error' => 'cursor cannot be combined with a nonzero offset'], 400);
        }

        $queryHash = $this->cursorQueryHash($request);
        $token = trim((string) $request->input('cursor', ''));
        $cursor = null;
        if ($token !== '') {
            try {
                $cursor = $this->cursorCodec->decode($token);
            } catch (\InvalidArgumentException $e) {
                return $this->jsonResponse(['error' => $e->getMessage()], 400);
            }
            if ($cursor->queryHash !== $queryHash
                || $cursor->driver !== Search::getCurrentDriver()
                || $cursor->indexGeneration !== (string) config('search.index_generation', '1')) {
                return $this->jsonResponse(['error' => 'Search cursor does not match this query or index generation.'], 400);
            }
            $offset = count($cursor->sortValues) === 1 ? max(0, (int) $cursor->sortValues[0]) : 0;
        }

        $this->paginationContext = ['enabled' => true, 'offset' => $offset, 'limit' => $limit, 'query_hash' => $queryHash, 'cursor' => $cursor];

        return $offset;
    }

    /**
     * Bind cursors to the endpoint and the canonical effective input (URL and
     * body), so GET and QUERY with the same filters share cursors while any
     * other filter set, sort, or endpoint is rejected.
     */
    private function cursorQueryHash(Request $request): string
    {
        return hash('sha256', json_encode([
            'matching' => ReleaseNameQuery::VERSION,
            'endpoint' => $request->path(),
            'params' => $this->inputCanonicalizer->canonicalize($request->except(['api_token', 'apikey', 'cursor', 'offset'])),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Page size: a positive integer, capped at the maximum advertised in capabilities.
     */
    private function parseLimit(Request $request): int|JsonResponse
    {
        if ($request->has('limit')
            && (! $this->isNonNegativeInteger($request->input('limit')) || (int) $request->input('limit') < 1)) {
            return $this->jsonResponse(['error' => 'Incorrect parameter (limit must be a positive integer, at most '.$this->queryParameters->maxLimit().' results are returned)'], 400);
        }

        return $this->queryParameters->limit($request);
    }

    private function isNonNegativeInteger(mixed $value): bool
    {
        return (is_int($value) && $value >= 0)
            || (is_string($value) && preg_match('/^\d{1,9}$/', trim($value)) === 1);
    }

    private function parseMaxAge(Request $request): int|JsonResponse
    {
        if (! $request->has('maxage')) {
            return -1;
        }
        if ($request->isNotFilled('maxage')) {
            return $this->jsonResponse(['error' => 'Incorrect parameter (maxage must not be empty)'], 400);
        }
        if (! is_numeric($request->input('maxage'))) {
            return $this->jsonResponse(['error' => 'Incorrect parameter (maxage must be numeric)'], 400);
        }

        return (int) $request->input('maxage');
    }

    private function parseSort(Request $request): string|JsonResponse
    {
        if (! $request->has('sort')) {
            return 'posted_desc';
        }

        $sort = strtolower(trim((string) $request->input('sort')));
        if ($sort === '') {
            return $this->jsonResponse(['error' => 'Incorrect parameter (sort must not be empty)'], 400);
        }
        if (! preg_match('/^(cat|name|size|files|stats|posted)_(asc|desc)$/', $sort)) {
            return $this->jsonResponse(['error' => 'Incorrect parameter (sort must be one of: cat_asc/desc, name_asc/desc, size_asc/desc, files_asc/desc, stats_asc/desc, posted_asc/desc)'], 400);
        }

        return $sort;
    }

    public function capabilities(Request $request): JsonResponse
    {
        $response = $this->jsonResponse($this->capabilitiesService->v2());
        $response->setPublic();
        $response->setMaxAge(300);
        $response->setEtag(hash('sha256', (string) $response->getContent()));
        $response->isNotModified($request);

        return $response;
    }

    public function movie(Request $request): JsonResponse
    {
        return $this->search($request, 'movies');
    }

    public function audio(Request $request): JsonResponse
    {
        return $this->search($request, 'audio');
    }

    public function books(Request $request): JsonResponse
    {
        return $this->search($request, 'books');
    }

    public function anime(Request $request): JsonResponse
    {
        return $this->search($request, 'anime');
    }

    public function apiSearch(Request $request): JsonResponse
    {
        return $this->search($request, 'search');
    }

    public function tv(Request $request): JsonResponse
    {
        return $this->search($request, 'tv');
    }

    private function search(Request $request, string $endpoint): JsonResponse
    {
        $user = $this->resolveUser($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }
        $limit = $this->parseLimit($request);
        if (! is_int($limit)) {
            return $limit;
        }
        $maxAge = $this->parseMaxAge($request);
        if (! is_int($maxAge)) {
            return $maxAge;
        }
        $sort = $this->parseSort($request);
        if (! is_string($sort)) {
            return $sort;
        }
        $filters = ApiReleaseFilters::fromRequest($request, $endpoint);
        $error = $this->validateFilters($request, $endpoint, $filters);
        if ($error !== null) {
            return $error;
        }
        $offset = $this->resolvePaginationOffset($request, $limit);
        if (! is_int($offset)) {
            return $offset;
        }
        $name = $request->input('id');
        $category = $this->queryParameters->categories($request);
        $group = in_array($endpoint, ['search', 'audio', 'books'], true) ? $this->queryParameters->group($request) : -1;
        $minSize = $this->queryParameters->minimumSize($request);
        $excluded = User::getCachedCategoryExclusionById($user->id);
        $ids = $request->only(ApiV2Contract::SEARCHES[$endpoint][1]);
        if (isset($ids['imdbid'])) {
            $ids['imdbid'] = preg_replace('/^tt/i', '', $ids['imdbid']);
        }
        $season = ltrim((string) $request->input('season'), 'Ss');
        $episode = ltrim((string) $request->input('ep'), 'Ee');
        $airdate = (string) $request->input('airdate');
        if ($endpoint === 'tv' && preg_match('/^(19|20)\d{2}$/', $season) && str_contains($episode, '/')) {
            $airdate = $season.'-'.str_replace('/', '-', $episode);
        }

        $browse = ! $request->filled('id') && $ids === [] && $filters->metadata === [];
        if ($endpoint === 'search') {
            $browse = ! $request->has('id');
        }
        if ($browse && $endpoint === 'anime') {
            return apiJsonError(200, 'Specify id (query), anidbid, or anilistid');
        }
        if ($browse && $endpoint === 'tv' && ($season !== '' || $episode !== '' || $airdate !== '')) {
            return apiJsonError(200, 'Specify query or a show identifier for episode filters');
        }
        if ($browse && $request->has('id')) {
            return apiJsonError(201, 'Incorrect parameter (id must not be empty)');
        }
        if ($browse && ($category === [-1] || $category === ['-1'])) {
            $category = match ($endpoint) {
                'tv' => [Category::TV_ROOT], 'movies' => [Category::MOVIE_ROOT],
                'audio' => [Category::MUSIC_ROOT], 'books' => [Category::BOOKS_ROOT], default => [-1],
            };
        }

        $scope = $browse ? 'browse' : $endpoint;
        $key = [
            'id' => $name, 'site_ids' => $ids, 'season' => $season, 'episode' => $episode, 'air_date' => $airdate,
            'category' => $category, 'group' => $group, 'max_age' => $maxAge, 'min_size' => $minSize,
            'filters' => $filters->cacheKey(), 'excluded' => $excluded, 'sort' => $sort, 'limit' => $limit,
        ];
        $load = function (int $start, ?SearchCursor $cursor) use ($scope, $limit, $category, $sort, $maxAge, $excluded, $group, $minSize, $filters, $ids, $name, $season, $episode, $airdate) {
            return match ($scope) {
                'browse' => $this->releaseBrowseService->getBrowseRangeForApi(1, $category, $start, $limit, $sort, $maxAge, $excluded, $group, $minSize, null, $filters),
                'search' => $this->releaseSearchService->apiSearch($name, $group, $start, $limit, $maxAge, $excluded, $category, $minSize, $sort, $cursor, $filters),
                'audio' => $this->releaseSearchService->apiMusicSearch((string) $name, $group, $start, $limit, $maxAge, $excluded, $category, $minSize, $sort, $filters),
                'books' => $this->releaseSearchService->apiBookSearch((string) $name, $group, $start, $limit, $maxAge, $excluded, $category, $minSize, $sort, $filters),
                'anime' => $this->releaseSearchService->animeSearch((int) ($ids['anidbid'] ?? -1), $start, $limit, (string) $name, $category, $maxAge, $excluded, (int) ($ids['anilistid'] ?? -1), $sort, $minSize, $filters),
                'movies' => $this->releaseSearchService->moviesSearch($ids['imdbid'] ?? '', (int) ($ids['tmdbid'] ?? -1), (int) ($ids['traktid'] ?? -1), $start, $limit, (string) $name, $category, $maxAge, $minSize, $excluded, $sort, $filters),
                'tv' => $this->releaseSearchService->apiTvSearch([
                    'id' => $ids['vid'] ?? null,
                    'tvdb' => $ids['tvdbid'] ?? null,
                    'trakt' => $ids['traktid'] ?? null,
                    'tvrage' => $ids['rid'] ?? null,
                    'tvmaze' => $ids['tvmazeid'] ?? null,
                    'imdb' => $ids['imdbid'] ?? null,
                    'tmdb' => $ids['tmdbid'] ?? null,
                ], $season, $episode, $airdate, $start, $limit, (string) $name, $category, $maxAge, $minSize, $excluded, $sort, $filters),
                default => throw new \LogicException('Unsupported search scope'),
            };
        };

        $cursor = $this->paginationContext['cursor'];
        $rows = $this->releaseRowCache->remember('v2', $scope, $key + ['offset' => $offset, 'cursor' => $this->cursorCacheKey()], fn () => $load($offset, $cursor));
        $rows = is_array($rows) ? array_values($rows) : iterator_to_array($rows, false);
        $total = (int) ($rows[0]->_totalrows ?? $cursor->total ?? count($rows));
        // Some SQL and index paths attach totals to the first row. Recover the count
        // from the shared first page only for an out-of-range offset.
        if ($rows === [] && $offset > 0 && $cursor === null) {
            $first = $this->releaseRowCache->remember('v2', $scope, $key + ['offset' => 0, 'cursor' => null], fn () => $load(0, null));
            $total = (int) ($first[0]->_totalrows ?? count($first));
        }

        return $this->buildSearchResponse($rows, $user, $total, $request);
    }

    private function validateFilters(Request $request, string $endpoint, ApiReleaseFilters $filters): ?JsonResponse
    {
        foreach (['minsize', 'maxsize', 'minage', 'maxage'] as $key) {
            if (! $request->has($key) || ($key === 'maxage' && (string) $request->input($key) === '-1')) {
                continue;
            }
            $max = str_ends_with($key, 'age') ? 100000 : PHP_INT_MAX;
            if (filter_var($request->input($key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => $max]]) === false) {
                return $this->invalid($key);
            }
        }
        if ($filters->maxSize > 0 && $filters->maxSize < $this->queryParameters->minimumSize($request)) {
            return $this->invalid('minsize', 'minsize cannot exceed maxsize');
        }
        if ((int) $request->input('maxage') > 0 && $filters->minAge > (int) $request->input('maxage')) {
            return $this->invalid('minage', 'minage cannot exceed maxage');
        }
        foreach (ApiV2Contract::SEARCHES[$endpoint][1] as $key) {
            if ($request->has($key) && ! preg_match($key === 'imdbid' ? '/^(?:tt)?0*[1-9]\d*$/iD' : '/^0*[1-9]\d*$/D', (string) $request->input($key))) {
                return $this->invalid($key);
            }
        }
        if (isset($filters->metadata['year']) && ! preg_match('/^[1-9]\d{3}$/D', $filters->metadata['year'])) {
            return $this->invalid('year');
        }
        if ($endpoint === 'tv') {
            if ($request->has('season') && ! preg_match('/^s?[0-9]{1,4}$/iD', (string) $request->input('season'))) {
                return $this->invalid('season');
            }
            if ($request->has('ep') && ! preg_match('/^e?[0-9]{1,5}$/iD', (string) $request->input('ep'))) {
                if (! preg_match('~^(\d{2})/(\d{2})$~D', (string) $request->input('ep'), $parts)
                    || ! preg_match('/^(19|20)\d{2}$/D', (string) $request->input('season'))
                    || ! checkdate((int) $parts[1], (int) $parts[2], (int) $request->input('season'))) {
                    return $this->invalid('episode');
                }
            }
            if ($request->has('airdate')) {
                $date = (string) $request->input('airdate');
                if ($request->hasAny(['season', 'ep']) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts) || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                    return $this->invalid('airdate');
                }
            }
        }

        return $this->validateIncludes($request);
    }

    private function validateIncludes(Request $request): ?JsonResponse
    {
        $include = $request->filled('include') ? explode(',', (string) $request->input('include')) : [];
        if (array_diff($include, ApiV2Contract::INCLUDES)) {
            return $this->invalid('include');
        }

        return null;
    }

    private function invalid(string $parameter, ?string $message = null): JsonResponse
    {
        return $this->jsonResponse(['error' => $message ?? "Incorrect parameter ($parameter)", 'parameter' => $parameter], 400);
    }

    /**
     * Stream a single NZB. Errors from the download path (missing file, exhausted
     * download allowance) are rendered as JSON like every other v2 error.
     */
    public function getNzb(Request $request): JsonResponse|Response|StreamedResponse|Builder
    {
        $user = $this->resolveUser($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $guid = $this->scalarInput($request, 'id');
        if ($guid === '') {
            return apiJsonError(200, 'Missing parameter (id)');
        }

        $release = Release::getForNzbDownload(str_ireplace('.nzb', '', $guid));
        if ($release === null) {
            return $this->jsonResponse(['error' => 'No such item (the guid you provided has no release in our database)'], 404);
        }

        $request->attributes->set(GetNzbController::REQUEST_RELEASE_ATTRIBUTE, $release);
        $request->attributes->set(GetNzbController::REQUEST_USER_ATTRIBUTE, $user);
        $request->attributes->set(GetNzbController::JSON_ERRORS_ATTRIBUTE, true);

        return app(GetNzbController::class)->getNzb($request);
    }

    public function nzbAdd(Request $request): JsonResponse
    {
        $user = $this->resolveUser($request, false);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        if (! $user->can_post) {
            return $this->jsonResponse(['error' => 'Insufficient privileges/not authorized'], 403);
        }

        $nzb = $request->file('nzb');
        if (! $nzb instanceof UploadedFile) {
            return $this->jsonResponse(['error' => 'Missing parameter (nzb file is required)'], 400);
        }

        $nfo = $request->file('nfo');
        if ($nfo !== null && ! $nfo instanceof UploadedFile) {
            return $this->jsonResponse(['error' => 'Invalid nfo upload'], 400);
        }

        try {
            $staged = $this->nzbUploadStagingService->stage($nzb, $nfo);
        } catch (NzbUploadException $exception) {
            return $this->jsonResponse(['error' => $exception->getMessage()], $exception->status);
        }

        return $this->jsonResponse([
            'success' => true,
            'status' => 'staged',
            'name' => $staged['name'],
            'category' => $request->input('cat'),
            'files' => $staged['files'],
        ], 201);
    }

    public function details(Request $request): JsonResponse
    {
        $user = $this->resolveUser($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }
        if (! $request->filled('id')) {
            return $this->jsonResponse(['error' => 'Missing parameter (guid is required for single release details)'], 400);
        }

        if (($error = $this->validateIncludes($request)) !== null) {
            return $error;
        }
        $guid = $request->input('id');
        $relData = $this->releaseRowCache->remember('v2', 'details', [
            'guid' => $guid,
            'projection' => 2,
        ], fn () => Release::getByGuidForApi($guid, false));

        if ($relData === null) {
            return $this->jsonResponse(['error' => 'No such item'], 404);
        }

        return $this->presenter->details($relData, $user, (string) $request->input('include'));
    }
}
