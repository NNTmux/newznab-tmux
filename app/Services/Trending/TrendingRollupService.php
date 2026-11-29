<?php

declare(strict_types=1);

namespace App\Services\Trending;

use App\Enums\TrendingMediaType;
use App\Models\TrendingDailyStat;
use App\Services\TvProcessing\Providers\BaseVideoProvider;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Copies the per-user download log into per-title daily totals (`trending_daily_stats`).
 *
 * `user_downloads` is pruned after one day, so every run recomputes each calendar day that still
 * has raw rows and never lowers a stored total: a day that is being pruned keeps the highest
 * count ever seen for it. It must run before the prune (see the hourly cleanup in routes/console.php).
 */
class TrendingRollupService
{
    private const int UPSERT_CHUNK_SIZE = 500;

    /**
     * Roll up every day still present in the download log.
     *
     * @return int Number of daily totals written.
     */
    public function rollUp(): int
    {
        $oldest = DB::table('user_downloads')->min('timestamp');

        if ($oldest === null) {
            return 0;
        }

        $today = CarbonImmutable::now()->startOfDay();
        $retentionDays = (int) config('nntmux.trending.retention_days', 35);
        $day = CarbonImmutable::parse((string) $oldest)->startOfDay()->max($today->subDays($retentionDays));
        $written = 0;

        while ($day->lessThanOrEqualTo($today)) {
            foreach (TrendingMediaType::cases() as $type) {
                $written += $this->rollUpDay($type, $day);
            }

            $day = $day->addDay();
        }

        return $written;
    }

    /**
     * Downloads per title since `$from` (and before `$before` when given): one row per title
     * with `media_id`, `total_users` (distinct users) and `total_downloads`.
     *
     * Bounds are bound as PHP-computed app-timezone values, the same way the log is written,
     * so the database session timezone never matters.
     */
    public function aggregate(TrendingMediaType $type, CarbonInterface $from, ?CarbonInterface $before = null): Builder
    {
        $query = DB::table('user_downloads as ud')
            ->join('releases as r', 'r.id', '=', 'ud.releases_id')
            ->whereBetween('r.categories_id', $type->categoryRange())
            ->where('ud.timestamp', '>=', $from);

        if ($before !== null) {
            $query->where('ud.timestamp', '<', $before);
        }

        if ($type === TrendingMediaType::Movie) {
            // releases.movieinfo_id can be empty beside a valid imdbid, so imdbid is the link.
            $query->join('movieinfo as t', 't.imdbid', '=', 'r.imdbid')->where('t.imdbid', '!=', '');
        } else {
            $query->join('videos as t', 't.id', '=', 'r.videos_id')->where('t.type', BaseVideoProvider::TYPE_TV);
        }

        return $query
            ->groupBy('t.id')
            ->selectRaw('t.id as media_id, COUNT(DISTINCT ud.users_id) as total_users, COUNT(*) as total_downloads');
    }

    /**
     * @return int Number of totals written for that day.
     */
    private function rollUpDay(TrendingMediaType $type, CarbonImmutable $day): int
    {
        $totals = $this->aggregate($type, $day, $day->addDay())->get();

        if ($totals->isEmpty()) {
            return 0;
        }

        $dayKey = $day->toDateString();
        $stored = DB::table('trending_daily_stats')
            ->where('media_type', $type->value)
            ->where('day', $dayKey)
            ->get(['media_id', 'users', 'downloads'])
            ->keyBy('media_id');

        $rows = [];
        foreach ($totals as $total) {
            $current = $stored->get($total->media_id);
            $users = max((int) $total->total_users, (int) ($current->users ?? 0));
            $downloads = max((int) $total->total_downloads, (int) ($current->downloads ?? 0));

            if ($current !== null && $users === (int) $current->users && $downloads === (int) $current->downloads) {
                continue;
            }

            $rows[] = [
                'media_type' => $type->value,
                'media_id' => (int) $total->media_id,
                'day' => $dayKey,
                'users' => $users,
                'downloads' => $downloads,
            ];
        }

        foreach (array_chunk($rows, self::UPSERT_CHUNK_SIZE) as $chunk) {
            TrendingDailyStat::query()->upsert($chunk, ['media_type', 'day', 'media_id'], ['users', 'downloads']);
        }

        return count($rows);
    }
}
