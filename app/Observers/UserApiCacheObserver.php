<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\User;
use App\Services\Api\ApiUserResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class UserApiCacheObserver
{
    public function updated(User $user): void
    {
        if (! $user->wasChanged(['api_token', 'roles_id', 'rate_limit', 'verified', 'email_verified_at', 'deleted_at'])) {
            return;
        }

        $oldToken = $user->getOriginal('api_token');
        $newToken = $user->api_token;
        // A concurrent lookup can repopulate a forgotten key until the new token is committed.
        DB::afterCommit(function () use ($user, $oldToken, $newToken): void {
            $this->flushTokenCaches($user, $oldToken, $newToken);
        });
    }

    public function deleted(User $user): void
    {
        $this->flushTokenCaches($user, $user->api_token);
    }

    public function restored(User $user): void
    {
        $this->flushTokenCaches($user, $user->api_token);
    }

    public function forceDeleted(User $user): void
    {
        $this->flushTokenCaches($user, $user->api_token);
    }

    private function flushTokenCaches(User $user, ?string ...$tokens): void
    {
        foreach (array_unique($tokens) as $token) {
            if ($token === null || $token === '') {
                continue;
            }
            foreach (ApiUserResolver::cacheKeys($token) as $cacheKey) {
                Cache::forget($cacheKey);
            }
        }
        Cache::forget('api_user_stats:'.$user->id);
        Cache::forget(User::categoryExclusionCacheKey($user->id));
    }
}
