<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\TrendingMediaType;
use App\Models\Category;
use App\Models\TrendingDailyStat;
use App\Services\Trending\TrendingRollupService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesTrendingTables;
use Tests\TestCase;

class TrendingRollupTest extends TestCase
{
    use CreatesTrendingTables;

    private const int MOVIE = 11;

    private const int SHOW = 21;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);

        DB::purge();
        DB::reconnect();
        Cache::flush();

        $this->createTrendingTables();
        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));

        $this->trendingMovie(self::MOVIE, 'Street Fighter');
        $this->trendingMovieRelease(1, self::MOVIE);
        $this->trendingMovieRelease(2, self::MOVIE);
        $this->trendingShow(self::SHOW, 'Slow Horses');
        $this->trendingShowRelease(3, self::SHOW);
    }

    #[Test]
    public function a_user_counts_once_per_title_however_many_releases_they_grab(): void
    {
        $this->trendingDownloads(1, [100, 100, 100, 200]);
        $this->trendingDownloads(2, [100]);
        $this->trendingDownloads(3, [300, 300, 300, 300]);

        app(TrendingRollupService::class)->rollUp();

        $this->assertSame(['users' => 2, 'downloads' => 5], $this->storedTotal(TrendingMediaType::Movie, self::MOVIE, '2026-11-29'));
        $this->assertSame(['users' => 1, 'downloads' => 4], $this->storedTotal(TrendingMediaType::Tv, self::SHOW, '2026-11-29'));
    }

    #[Test]
    public function downloads_outside_the_movie_and_tv_categories_are_not_counted(): void
    {
        $this->trendingMovieRelease(4, self::MOVIE, ['categories_id' => Category::XXX_OTHER]);
        $this->trendingDownloads(4, [100, 200]);

        app(TrendingRollupService::class)->rollUp();

        $this->assertSame(0, TrendingDailyStat::query()->count());
    }

    #[Test]
    public function a_rerun_raises_a_total_but_never_lowers_it_once_the_log_is_pruned(): void
    {
        $yesterday = Carbon::parse('2026-11-28 09:00:00');
        $this->trendingDownloads(1, [100, 200, 300], $yesterday);
        $this->trendingDownloads(1, [100]);
        $rollup = app(TrendingRollupService::class);
        $rollup->rollUp();

        DB::table('user_downloads')->where('timestamp', '<', '2026-11-29 00:00:00')->where('users_id', '!=', 100)->delete();
        $this->trendingDownloads(1, [200]);
        $rollup->rollUp();

        $this->assertSame(['users' => 3, 'downloads' => 3], $this->storedTotal(TrendingMediaType::Movie, self::MOVIE, '2026-11-28'));
        $this->assertSame(['users' => 2, 'downloads' => 2], $this->storedTotal(TrendingMediaType::Movie, self::MOVIE, '2026-11-29'));
    }

    #[Test]
    public function every_day_still_in_the_log_gets_its_own_total(): void
    {
        $this->trendingDownloads(3, [100, 200], Carbon::parse('2026-11-27 23:59:59'));
        $this->trendingDownloads(3, [100], Carbon::parse('2026-11-28 00:00:00'));
        $this->trendingDownloads(3, [100, 200, 300]);

        app(TrendingRollupService::class)->rollUp();

        $this->assertSame(
            ['2026-11-27' => 2, '2026-11-28' => 1, '2026-11-29' => 3],
            DB::table('trending_daily_stats')->orderBy('day')->pluck('users', 'day')->map(static fn ($users): int => (int) $users)->all(),
        );
    }

    #[Test]
    public function the_hourly_cleanup_rolls_up_a_download_before_pruning_it(): void
    {
        Schema::create('user_requests', static function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('users_id');
            $table->dateTime('timestamp');
        });
        $this->trendingDownloads(1, [100], Carbon::parse('2026-11-28 08:00:00'));
        $cleanup = collect(app(Schedule::class)->events())->first(
            static fn ($event): bool => $event->description === 'cleanup-api-request-logs'
        );
        $this->assertNotNull($cleanup);

        $cleanup->run($this->app);

        $this->assertSame(0, DB::table('user_downloads')->count(), 'The day-old download is pruned.');
        $this->assertSame(['users' => 1, 'downloads' => 1], $this->storedTotal(TrendingMediaType::Movie, self::MOVIE, '2026-11-28'));
    }

    #[Test]
    public function totals_older_than_the_retention_period_are_pruned(): void
    {
        config(['nntmux.trending.retention_days' => 35]);
        TrendingDailyStat::factory()->on(now()->subDays(36))->create();
        $kept = TrendingDailyStat::factory()->on(now()->subDays(35))->create();

        (new TrendingDailyStat)->pruneAll();

        $this->assertSame([$kept->id], TrendingDailyStat::query()->pluck('id')->all());
    }

    #[Test]
    public function the_command_rolls_up_the_download_log(): void
    {
        $this->trendingDownloads(1, [100]);

        $this->artisan('nntmux:trending-rollup')->assertSuccessful();

        $this->assertSame(['users' => 1, 'downloads' => 1], $this->storedTotal(TrendingMediaType::Movie, self::MOVIE, '2026-11-29'));
    }

    /**
     * @return array{users: int, downloads: int}|null
     */
    private function storedTotal(TrendingMediaType $type, int $mediaId, string $day): ?array
    {
        $row = DB::table('trending_daily_stats')
            ->where('media_type', $type->value)
            ->where('media_id', $mediaId)
            ->where('day', $day)
            ->first(['users', 'downloads']);

        return $row === null ? null : ['users' => (int) $row->users, 'downloads' => (int) $row->downloads];
    }
}
