<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\WatchlistType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * @property int $id
 * @property int $users_id
 * @property WatchlistType $media_type
 * @property string|null $imdbid
 * @property int|null $videos_id
 * @property string|null $categories
 */
class WatchlistItem extends Model
{
    protected $fillable = ['media_type', 'imdbid', 'videos_id', 'categories'];

    protected function casts(): array
    {
        return ['media_type' => WatchlistType::class];
    }

    protected static function booted(): void
    {
        $invalidate = static function (self $item): void {
            Cache::put(self::feedVersionKey($item->users_id), bin2hex(random_bytes(12)), now()->addMinutes((int) config('nntmux.cache_expiry_medium') + 1));
        };
        static::saved($invalidate);
        static::deleted($invalidate);
    }

    public static function feedVersionKey(int $userId): string
    {
        return 'watchlist:version:'.$userId;
    }
}
