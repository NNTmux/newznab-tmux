<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\TrendingMediaType;
use App\Enums\TrendingRange;
use App\Http\Controllers\Api\RSS;
use App\Models\Category;
use App\Models\User;
use App\Services\Api\ApiUsageService;
use App\Services\Api\ApiUserResolver;
use App\Services\Trending\DTO\TrendingTitle;
use App\Services\Trending\TrendingService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

class RssController extends BasePageController
{
    public function __construct(
        private readonly RSS $rss,
        private readonly ApiUsageService $usage,
        private readonly ApiUserResolver $userResolver,
    ) {
        parent::__construct();
    }

    /**
     * @return JsonResponse|Response
     *
     * @throws \Throwable
     */
    public function myMoviesRss(Request $request)
    {
        $user = $this->userCheck($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $outputXML = ! ($request->has('o') && $request->input('o') === 'json');

        $relData = $this->rss->getMyMoviesRss($this->feedItemCount($request), $user['user_id'], User::getCachedCategoryExclusionById($user['user_id']));

        return $this->rss->output($relData, $user['params'], $outputXML, 0, 'rss');
    }

    /**
     * @return JsonResponse|Response
     *
     * @throws \Throwable
     */
    public function myShowsRss(Request $request)
    {
        $user = $this->userCheck($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $userAirDate = $request->has('airdate') && is_numeric($request->input('airdate')) ? abs((int) $request->input('airdate')) : -1;
        $outputXML = ! ($request->has('o') && $request->input('o') === 'json');

        $relData = $this->rss->getShowsRss($this->feedItemCount($request), $user['user_id'], User::getCachedCategoryExclusionById($user['user_id']), $userAirDate);

        return $this->rss->output($relData, $user['params'], $outputXML, 0, 'rss');
    }

    /**
     * @return JsonResponse|Response
     *
     * @throws \Throwable
     */
    public function fullFeedRss(Request $request)
    {
        $user = $this->userCheck($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        [$userShow, $userAnidb, $userAirDate, $itemCount, $outputXML] = $this->parseCommonRssParams($request);

        $relData = $this->rss->getRss([0], $userShow, $userAnidb, $user['user_id'], $userAirDate, $itemCount, User::getCachedCategoryExclusionById($user['user_id']));

        return $this->rss->output($relData, $user['params'], $outputXML, 0, 'rss');
    }

    /**
     * @throws \Exception
     */
    public function showRssDesc(): mixed
    {
        $firstShow = $this->rss->getFirstInstance('videos_id', 'releases', 'id');
        $firstAni = $this->rss->getFirstInstance('anidbid', 'releases', 'id');

        $show = ($firstShow !== null) ? $firstShow->videos_id : 1;
        $anidb = ($firstAni !== null) ? $firstAni->anidbid : 1;

        $catExclusions = $this->userdata->categoryexclusions ?? [];

        $this->viewData = array_merge($this->viewData, [
            'show' => $show,
            'anidb' => $anidb,
            'categorylist' => Category::getCategories(true, $catExclusions),
            'parentcategorylist' => Category::getForMenu($catExclusions),
            'title' => 'Rss Info',
            'meta_title' => 'Rss Nzb Info',
            'meta_keywords' => 'view,nzb,description,details,rss,atom',
            'meta_description' => 'View information about NNTmux RSS Feeds.',
        ]);

        return view('rss.rssdesc', $this->viewData);
    }

    /**
     * @return JsonResponse|Response
     *
     * @throws \Throwable
     */
    public function cartRss(Request $request)
    {
        $user = $this->userCheck($request);
        if ($user instanceof JsonResponse) {
            $user->headers->add($this->cartRssNoCacheHeaders());

            return $user;
        }

        [$userShow, $userAnidb, $userAirDate, $itemCount, $outputXML] = $this->parseCommonRssParams($request);

        $relData = $this->rss->getRss([-2], $userShow, $userAnidb, $user['user_id'], $userAirDate, $itemCount);

        return $this->rss->output($relData, $user['params'], $outputXML, 0, 'rss', $this->cartRssNoCacheHeaders());
    }

    /**
     * Cart RSS must reflect user cart changes immediately and must not be reused by browsers, proxies, or CDNs.
     *
     * @return array<string, string>
     */
    private function cartRssNoCacheHeaders(): array
    {
        return [
            'Cache-Control' => 'no-cache, no-store, must-revalidate, private, max-age=0, s-maxage=0',
            'Pragma' => 'no-cache',
            'Expires' => 'Thu, 01 Jan 1970 00:00:00 GMT',
            'CDN-Cache-Control' => 'no-store',
            'Cloudflare-CDN-Cache-Control' => 'no-store',
        ];
    }

    /**
     * @return JsonResponse|Response
     *
     * @throws \Throwable
     */
    public function categoryFeedRss(Request $request)
    {
        $categoryInput = $this->scalarInput($request, 'id');
        if ($categoryInput === '') {
            return response()->json(['error' => 'Category ID is missing'], 403);
        }

        $user = $this->userCheck($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $categoryId = array_values(array_filter(
            array_map('trim', explode(',', $categoryInput)),
            static fn (string $categoryId): bool => preg_match('/^-?\d+$/', $categoryId) === 1
        ));
        if ($categoryId === []) {
            return response()->json(['error' => 'Category ID is missing'], 403);
        }

        [$userShow, $userAnidb, $userAirDate, $itemCount, $outputXML] = $this->parseCommonRssParams($request);

        $relData = $this->rss->getRss($categoryId, $userShow, $userAnidb, $user['user_id'], $userAirDate, $itemCount, User::getCachedCategoryExclusionById($user['user_id']));

        return $this->rss->output($relData, $user['params'], $outputXML, 0, 'rss');
    }

    /**
     * @return JsonResponse|Response
     *
     * @throws \Throwable
     */
    public function trendingMoviesRss(Request $request, TrendingService $trending)
    {
        $user = $this->userCheck($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $outputXML = ! ($request->has('o') && $request->input('o') === 'json');
        $excludedCategories = User::getCachedCategoryExclusionById($user['user_id']);
        $chart = $trending->top(
            TrendingMediaType::Movie,
            TrendingRange::fromInput($request->query('range')),
            (int) config('nntmux.trending.rss_limit', 15),
            $excludedCategories,
            true
        );
        $imdbIds = $chart->map(static fn (TrendingTitle $title): string => (string) $title->imdbId)->values()->all();
        $relData = $this->rss->getTrendingMoviesRss($imdbIds, $excludedCategories);

        return $this->rss->output($relData, $user['params'], $outputXML, 0, 'rss');
    }

    /**
     * @return JsonResponse|Response
     *
     * @throws \Throwable
     */
    public function trendingShowsRss(Request $request, TrendingService $trending)
    {
        $user = $this->userCheck($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $outputXML = ! ($request->has('o') && $request->input('o') === 'json');
        $excludedCategories = User::getCachedCategoryExclusionById($user['user_id']);
        $chart = $trending->top(
            TrendingMediaType::Tv,
            TrendingRange::fromInput($request->query('range')),
            (int) config('nntmux.trending.rss_limit', 15),
            $excludedCategories,
            true
        );
        $videoIds = $chart->map(static fn (TrendingTitle $title): int => $title->mediaId)->values()->all();
        $relData = $this->rss->getTrendingShowsRss($videoIds, $excludedCategories);

        return $this->rss->output($relData, $user['params'], $outputXML, 0, 'rss');
    }

    /**
     * Parse common RSS request parameters (show, anidb, airdate, item count, outputXML).
     *
     * @return array{int, int, int, int, bool}
     */
    private function parseCommonRssParams(Request $request): array
    {
        $userShow = $userAnidb = -1;
        if ($request->has('show')) {
            $userShow = is_numeric($request->input('show')) && (int) $request->input('show') !== 0 ? (int) $request->input('show') : -1;
        } elseif ($request->has('anidb')) {
            $userAnidb = is_numeric($request->input('anidb')) && (int) $request->input('anidb') !== 0 ? (int) $request->input('anidb') : -1;
        }

        $userAirDate = $request->has('airdate') && is_numeric($request->input('airdate')) ? abs((int) $request->input('airdate')) : -1;
        $outputXML = ! ($request->has('o') && $request->input('o') === 'json');

        return [$userShow, $userAnidb, $userAirDate, $this->feedItemCount($request), $outputXML];
    }

    /**
     * How many items the client wants: `num`, as in newznab, where a feed always
     * starts at the newest release. `limit` is an older NNTmux name for the same thing.
     */
    private function feedItemCount(Request $request): int
    {
        foreach (['num', 'limit'] as $parameter) {
            $value = $request->input($parameter);
            if (is_numeric($value) && (int) $value > 0) {
                return min(RSS::MAX_FEED_ITEMS, (int) $value);
            }
        }

        return RSS::MAX_FEED_ITEMS;
    }

    /**
     * Authenticate the feed's API token and count the request against the user's daily quota.
     *
     * @return JsonResponse|array<string, mixed>
     *
     * @throws \Throwable
     */
    private function userCheck(Request $request): JsonResponse|array
    {
        if ($request->missing('api_token')) {
            return apiJsonError(200, 'Missing parameter (api_token)');
        }

        $user = $this->userResolver->v1((string) $request->input('api_token'));

        if ($user === null) {
            return apiJsonError(100);
        }

        if ($user->is_disabled || $user->hasRole('Disabled')) {
            return apiJsonError(101);
        }

        $maxRequests = (int) $user->role->apirequests;

        try {
            $usedRequests = $this->usage->reserve($user, $request, $maxRequests);
        } catch (LockTimeoutException) {
            return apiJsonError(500, 'Too many concurrent requests, retry shortly');
        }

        if ($usedRequests === null) {
            return apiJsonError(500, 'Request limit reached');
        }

        $statistics = $this->usage->statistics($user->id);

        $params = [
            'dl' => $request->has('dl') && $request->input('dl') === '1' ? '1' : '0',
            'del' => $request->has('del') && $request->input('del') === '1' ? '1' : '0',
            'extended' => 1,
            'uid' => $user->id,
            'token' => $user->api_token,
            'apilimit' => $maxRequests,
            'requests' => $usedRequests,
            'downloadlimit' => $user->role->downloadrequests,
            'grabs' => (int) ($statistics->grab_count ?? 0),
            'oldestapi' => $this->rfc2822($statistics->api_time ?? null),
            'oldestgrab' => $this->rfc2822($statistics->grab_time ?? null),
        ];

        return ['user' => $user, 'user_id' => $user->id, 'rss_token' => $user->api_token, 'max_requests' => $maxRequests, 'params' => $params];
    }

    private function rfc2822(?string $timestamp): string
    {
        return $timestamp !== null && $timestamp !== '' ? Carbon::parse($timestamp)->toRfc2822String() : '';
    }
}
