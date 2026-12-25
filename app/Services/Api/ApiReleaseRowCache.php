<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Exceptions\SearchUnavailableException;
use App\Facades\Search;
use App\Models\Category;
use App\Services\Configuration\ConfigurationProvider;
use App\Services\Search\Support\ReleaseNameQuery;
use App\Services\Search\Support\SearchFailureTracker;
use Countable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ApiReleaseRowCache
{
    /**
     * Cache release rows only. User-specific response fields should be built after this returns.
     *
     * @param  array<string, mixed>  $parameters
     * @param  callable(): mixed  $callback
     */
    public function remember(string $apiVersion, string $scope, array $parameters, callable $callback): mixed
    {
        $cacheKey = $this->cacheKey($apiVersion, $scope, $parameters);

        $entry = Cache::get($cacheKey);
        if ($entry !== null && $entry['fresh_until'] > now()->getTimestamp()) {
            $this->markRequest('hit');
            $this->logCacheEvent('hit', $apiVersion, $scope);

            return $entry['rows'];
        }

        $lock = Cache::lock($cacheKey.':lock', max(1, (int) config('nntmux.api.release_cache_lock_ttl', 15)));
        if ($lock->get()) {
            try {
                $entry = Cache::get($cacheKey);
                if ($entry !== null && $entry['fresh_until'] > now()->getTimestamp()) {
                    $this->markRequest('hit_after_lock');
                    $this->logCacheEvent('hit_after_lock', $apiVersion, $scope);

                    return $entry['rows'];
                }

                $this->logCacheEvent('miss_lock_owner', $apiVersion, $scope);
                $this->markRequest('miss');

                return $this->load($cacheKey, $apiVersion, $callback);
            } finally {
                $lock->release();
            }
        }

        if ($entry !== null) {
            $this->markRequest('stale');
            $this->logCacheEvent('stale_while_refresh', $apiVersion, $scope);

            return $entry['rows'];
        }

        // A concurrent cold miss has no stale rows. Give a fast owner up to 50 ms.
        foreach ([5000, 15000, 30000] as $delay) {
            usleep($delay);
            $entry = Cache::get($cacheKey);
            if ($entry !== null) {
                $this->markRequest('hit_after_wait');

                return $entry['rows'];
            }
        }

        $this->logCacheEvent('miss_lock_contended', $apiVersion, $scope);
        $this->markRequest('miss_contended');

        return $this->load($cacheKey, $apiVersion, $callback);
    }

    /**
     * Run the search and cache its rows, unless a search-engine query failed
     * while it ran: then the rows are returned uncached, and an empty result
     * becomes the last known rows (bounded by the stale TTL) or a retryable 503.
     *
     * @param  callable(): mixed  $callback
     *
     * @throws SearchUnavailableException
     */
    private function load(string $cacheKey, string $apiVersion, callable $callback): mixed
    {
        $failures = app(SearchFailureTracker::class);
        $failuresBefore = $failures->count();

        $rows = $callback();

        if ($failures->count() === $failuresBefore) {
            $this->putCachedValue($cacheKey, $rows);

            return $rows;
        }

        if (! $this->isEmptyResult($rows)) {
            return $rows;
        }

        // Re-read after a slow failure so the stale deadline is still enforced.
        $entry = Cache::get($cacheKey);
        if ($entry !== null) {
            $this->markRequest('stale_after_failure');

            return $entry['rows'];
        }

        throw new SearchUnavailableException($apiVersion, $failures->lastCause());
    }

    private function isEmptyResult(mixed $rows): bool
    {
        return $rows === null
            || $rows === []
            || ($rows instanceof Countable && count($rows) === 0);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function cacheKey(string $apiVersion, string $scope, array $parameters): string
    {
        if ($scope === 'browse') {
            // All browse variants use the same query once their default categories are applied.
            $categories = $parameters['category'];
            $parameters['category'] = in_array($categories, [[], [-1], ['-1']], true)
                ? null
                : Category::getCategorySearch($categories, null, true);
            $parameters['group'] ??= -1;
            unset($parameters['q'], $parameters['id']);
        }

        return 'api_release_rows:3:'.$apiVersion.':'.$scope.':'.md5(serialize([
            'matching' => ReleaseNameQuery::VERSION,
            'driver' => Search::getCurrentDriver(),
            'generation' => config('search.index_generation', '1'),
            'passwords' => $scope !== 'details' && app(ConfigurationProvider::class)->ingestion()->showPasswordedReleases,
            'release_version' => Cache::get('releases:cache_version', 1),
            'parameters' => $this->normalize($parameters),
        ]));
    }

    private function ttlSeconds(): int
    {
        $ttl = max(1, (int) config('nntmux.api.release_cache_ttl', 600));
        $jitter = max(0, (int) config('nntmux.api.release_cache_jitter', 60));

        return $ttl + ($jitter > 0 ? random_int(0, $jitter) : 0);
    }

    private function putCachedValue(string $cacheKey, mixed $value): void
    {
        $ttl = $this->ttlSeconds();
        // The envelope also distinguishes a cached null (missing GUID) from a miss.
        Cache::put($cacheKey, [
            'fresh_until' => now()->getTimestamp() + $ttl,
            'rows' => $value,
        ], max($ttl, (int) config('nntmux.api.release_cache_stale_ttl', 900)));
    }

    /** @param array<string, mixed> $parameters
     * @return array<string, mixed>
     */
    private function normalize(array $parameters): array
    {
        ksort($parameters);
        foreach ($parameters as &$value) {
            if (is_array($value)) {
                $value = array_is_list($value) ? array_values(array_unique($value, SORT_REGULAR)) : $this->normalize($value);
                if (array_is_list($value)) {
                    sort($value);
                }
            } elseif (is_string($value)) {
                $value = trim($value);
            }
        }

        return $parameters;
    }

    private function logCacheEvent(string $event, string $apiVersion, string $scope): void
    {
        if (! config('app.debug')) {
            return;
        }

        Log::debug('API release row cache '.$event, [
            'version' => $apiVersion,
            'scope' => $scope,
        ]);
    }

    private function markRequest(string $status): void
    {
        if (app()->runningInConsole()) {
            return;
        }

        request()->attributes->set('nntmux.api_release_cache', $status);
    }
}
