<?php

declare(strict_types=1);

namespace App\Services\Releases;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

final class BrowseCache
{
    /**
     * Recheck the cache after acquiring the lock so concurrent misses share one query.
     *
     * @template T
     *
     * @param  Closure(): T  $load
     * @return T
     */
    public static function remember(string $key, int $minutes, Closure $load): mixed
    {
        $cached = Cache::get($key);
        if ($cached !== null) {
            return $cached;
        }

        $resolve = static fn () => Cache::remember($key, now()->addMinutes($minutes), $load);
        $lock = Cache::lock($key.':lock', 15);
        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            // A stalled worker must not prevent browsing.
            return $resolve();
        }

        try {
            return $resolve();
        } finally {
            $lock->release();
        }
    }
}
