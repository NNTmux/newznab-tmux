<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\UserStatsService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class UserActivityStat extends Model
{
    use HasFactory; // @phpstan-ignore missingType.generics

    protected $guarded = [];

    protected $casts = [
        'stat_date' => 'date',
    ];

    /**
     * Collect and store user activity stats for a specific date
     * This rolls up the retained hourly aggregates so the result cannot shrink
     * after the raw user_downloads and user_requests rows are pruned.
     */
    public static function collectDailyStats(?string $date = null): void
    {
        $statDate = $date ? Carbon::parse($date)->format('Y-m-d') : Carbon::yesterday()->format('Y-m-d');
        $dayStart = Carbon::parse($statDate)->startOfDay();
        $dayEnd = $dayStart->copy()->addDay();

        $totals = DB::table('user_activity_stats_hourly')
            ->where('stat_hour', '>=', $dayStart->format('Y-m-d H:00:00'))
            ->where('stat_hour', '<', $dayEnd->format('Y-m-d H:00:00'))
            ->selectRaw('COALESCE(SUM(downloads_count), 0) as downloads, COALESCE(SUM(api_hits_count), 0) as api_hits')
            ->first();

        $values = [
            'downloads_count' => (int) ($totals->downloads ?? 0),
            'api_hits_count' => (int) ($totals->api_hits ?? 0),
            'updated_at' => now(),
        ];

        if (! DB::table('user_activity_stats')->where('stat_date', $statDate)->exists()) {
            $values['created_at'] = now();
        }

        DB::table('user_activity_stats')->updateOrInsert(
            ['stat_date' => $statDate],
            $values,
        );
    }

    /**
     * Get download stats for the last N days
     *
     * @return array<string, mixed>
     */
    public static function getDownloadsPerDay(int $days = 30): array
    {
        $startDate = Carbon::now()->subDays($days - 1)->format('Y-m-d');

        $stats = self::query()
            ->select('stat_date', 'downloads_count')
            ->where('stat_date', '>=', $startDate)
            ->orderBy('stat_date', 'asc')
            ->get()
            ->keyBy('stat_date');

        // Fill in missing days with zero counts
        $result = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = Carbon::now()->subDays($i)->format('Y-m-d');
            $stat = $stats->get($date);
            $result[] = [
                'date' => Carbon::parse($date)->format('M d'),
                'count' => $stat ? $stat->downloads_count : 0,
            ];
        }

        return $result;
    }

    /**
     * Get API hits stats for the last N days
     *
     * @return list<array<string, int|string>>
     */
    public static function getApiHitsPerDay(int $days = 30): array
    {
        $startDate = Carbon::now()->subDays($days - 1)->format('Y-m-d');

        $stats = self::query()
            ->select('stat_date', 'api_hits_count')
            ->where('stat_date', '>=', $startDate)
            ->orderBy('stat_date', 'asc')
            ->get()
            ->keyBy('stat_date');

        // Fill in missing days with zero counts
        $result = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = Carbon::now()->subDays($i)->format('Y-m-d');
            $stat = $stats->get($date);
            $result[] = [
                'date' => Carbon::parse($date)->format('M d'),
                'count' => $stat ? $stat->api_hits_count : 0,
            ];
        }

        return $result;
    }

    /**
     * Get total downloads across the last N days inclusive of today.
     *
     * Sums closed hours from `user_activity_stats_hourly`. The current
     * in-progress hour is not included here — callers needing live totals use
     * {@see UserStatsService::getSummaryStats()} which layers
     * the live tables on top.
     */
    public static function getTotalDownloads(int $days = 7): int
    {
        return self::sumLastNDays($days, 'downloads_count');
    }

    /**
     * Get total API hits across the last N days inclusive of today.
     *
     * @see self::getTotalDownloads() for source-layering notes.
     */
    public static function getTotalApiHits(int $days = 7): int
    {
        return self::sumLastNDays($days, 'api_hits_count');
    }

    private static function sumLastNDays(int $days, string $column): int
    {
        $weekStart = Carbon::now()->subDays($days - 1)->startOfDay();
        $currentHour = Carbon::now()->startOfHour();

        return (int) DB::table('user_activity_stats_hourly')
            ->where('stat_hour', '>=', $weekStart->format('Y-m-d H:00:00'))
            ->where('stat_hour', '<', $currentHour->format('Y-m-d H:00:00'))
            ->sum($column);
    }

    /**
     * Cleanup old stats (keep last N days)
     */
    public static function cleanupOldStats(int $keepDays = 90): int
    {
        $cutoffDate = Carbon::now()->subDays($keepDays)->format('Y-m-d');

        return self::query()
            ->where('stat_date', '<', $cutoffDate)
            ->delete();
    }

    /**
     * Collect and store hourly user activity stats for a specific hour
     * This aggregates data from user_downloads and user_requests tables
     */
    public static function collectHourlyStats(?string $hour = null): void
    {
        $statHour = $hour ? Carbon::parse($hour)->format('Y-m-d H:00:00') : Carbon::now()->subHour()->startOfHour()->format('Y-m-d H:00:00');

        // Count downloads for the hour
        $downloadsCount = UserDownload::query()
            ->where('timestamp', '>=', $statHour)
            ->where('timestamp', '<', Carbon::parse($statHour)->addHour()->format('Y-m-d H:00:00'))
            ->count();

        // Count API hits for the hour
        $apiHitsCount = UserRequest::query()
            ->where('timestamp', '>=', $statHour)
            ->where('timestamp', '<', Carbon::parse($statHour)->addHour()->format('Y-m-d H:00:00'))
            ->count();

        // Store in hourly stats table
        DB::table('user_activity_stats_hourly')->updateOrInsert(
            ['stat_hour' => $statHour],
            [
                'downloads_count' => $downloadsCount,
                'api_hits_count' => $apiHitsCount,
                'updated_at' => now(),
                'created_at' => DB::raw('COALESCE(created_at, NOW())'),
            ]
        );
    }

    /** @return list<array{time: string, count: int}> */
    public static function getDownloadsPerHour(int $hours = 168): array
    {
        return array_map(static fn (array $row): array => [
            'time' => $row['time'], 'count' => $row['downloads'],
        ], self::hourlySeries(Carbon::now()->startOfHour(), $hours));
    }

    /** @return list<array{time: string, count: int}> */
    public static function getApiHitsPerHour(int $hours = 168): array
    {
        return array_map(static fn (array $row): array => [
            'time' => $row['time'], 'count' => $row['api_hits'],
        ], self::hourlySeries(Carbon::now()->startOfHour(), $hours));
    }

    /** @return list<array{hour: string, time: string, downloads: int, api_hits: int}> */
    public static function hourlySeries(Carbon $currentHour, int $hours): array
    {
        // stat_hour is a local DATETIME with one row per wall-clock hour. Stepping a
        // zoned clock across the autumn transition would count the same row twice.
        $currentHour = $currentHour->copy()->shiftTimezone('UTC');
        $yesterday = $currentHour->copy()->subDay();
        $stats = DB::table('user_activity_stats_hourly')
            ->select('stat_hour', 'downloads_count', 'api_hits_count')
            ->whereBetween('stat_hour', [$currentHour->copy()->subHours($hours - 1), $currentHour])
            ->get()
            ->keyBy('stat_hour');

        $result = [];
        for ($i = $hours - 1; $i >= 0; $i--) {
            $time = $currentHour->copy()->subHours($i);
            $hour = $time->format('Y-m-d H:00:00');
            $stat = $stats->get($hour);
            $label = match (true) {
                $time->isSameDay($currentHour) => $time->format('H:i'),
                $time->isSameDay($yesterday) => 'Yesterday '.$time->format('H:i'),
                $time->diffInDays($currentHour) < 7 => $time->format('D H:i'),
                default => $time->format('M d H:i'),
            };
            $result[] = [
                'hour' => $hour,
                'time' => $label,
                'downloads' => (int) ($stat->downloads_count ?? 0),
                'api_hits' => (int) ($stat->api_hits_count ?? 0),
            ];
        }

        return $result;
    }

    /**
     * Cleanup old hourly stats (keep last N days)
     */
    public static function cleanupOldHourlyStats(int $keepDays = 30): int
    {
        $cutoffHour = Carbon::now()->subDays($keepDays)->startOfHour()->format('Y-m-d H:00:00');

        return DB::table('user_activity_stats_hourly')
            ->where('stat_hour', '<', $cutoffHour)
            ->delete();
    }
}
