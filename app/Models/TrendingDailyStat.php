<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TrendingMediaType;
use Database\Factories\TrendingDailyStatFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * How many users grabbed one movie or show on one calendar day.
 *
 * @property int $id
 * @property TrendingMediaType $media_type
 * @property int $media_id `movieinfo.id` for a movie, `videos.id` for a show.
 * @property string $day `Y-m-d` in the app timezone. Deliberately not cast to a date: Eloquent
 *                       would then write `Y-m-d 00:00:00` on SQLite and break the unique key.
 * @property int $users Distinct users that day.
 * @property int $downloads
 */
class TrendingDailyStat extends Model
{
    /** @use HasFactory<TrendingDailyStatFactory> */
    use HasFactory;

    use MassPrunable;

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'media_type' => TrendingMediaType::class,
            'media_id' => 'integer',
            'users' => 'integer',
            'downloads' => 'integer',
        ];
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $retentionDays = (int) config('nntmux.trending.retention_days', 35);

        return static::query()->where('day', '<', now()->subDays($retentionDays)->toDateString());
    }
}
