<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\TvProviderException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

final class AniListRateLimiter
{
    private const int REQUESTS_PER_MINUTE = 20;

    private const string REQUESTS = 'anilist:requests';

    private const string PAUSED_UNTIL = 'anilist:paused_until';

    public static function remainingSeconds(): int
    {
        $requests = Cache::get(self::REQUESTS, []);
        $nextSlot = count($requests) >= self::REQUESTS_PER_MINUTE ? $requests[0] + 60 : 0;

        return max(0, max($nextSlot, (int) Cache::get(self::PAUSED_UNTIL)) - now()->timestamp);
    }

    /**
     * Reserve before sending so even concurrent or unsuccessful requests count.
     * Only standalone bulk imports may wait for the local quota.
     */
    public static function reserve(bool $waitForQuota): void
    {
        while (($wait = self::withLock(self::reserveSlot(...))) > 0) {
            if (! $waitForQuota) {
                throw new TvProviderException('anilist', "AniList request budget exhausted for {$wait}s.", retryAfterSeconds: $wait);
            }

            sleep($wait);
        }
    }

    private static function reserveSlot(): int
    {
        $now = now()->timestamp;
        $pause = (int) Cache::get(self::PAUSED_UNTIL) - $now;
        if ($pause > 0) {
            throw new TvProviderException('anilist', "AniList paused for {$pause}s.", retryAfterSeconds: $pause);
        }

        $requests = array_values(array_filter(Cache::get(self::REQUESTS, []), static fn (int $at): bool => $at > $now - 60));
        if (count($requests) >= self::REQUESTS_PER_MINUTE) {
            return $requests[0] + 60 - $now;
        }

        $requests[] = $now;
        Cache::put(self::REQUESTS, $requests, 60);

        return 0;
    }

    public static function pause(int $seconds): void
    {
        // Concurrent responses can arrive out of order. Keep the longest cooldown.
        self::withLock(static function () use ($seconds): void {
            $until = now()->timestamp + $seconds;
            if ($until > (int) Cache::get(self::PAUSED_UNTIL)) {
                Cache::put(self::PAUSED_UNTIL, $until, $seconds);
            }
        });
    }

    private static function withLock(callable $callback): mixed
    {
        try {
            return Cache::lock('anilist:quota', 5)->block(2, $callback);
        } catch (LockTimeoutException $e) {
            throw new TvProviderException('anilist', 'AniList quota is busy.', previous: $e);
        }
    }
}
