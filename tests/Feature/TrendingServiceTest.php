<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\TrendingMediaType;
use App\Enums\TrendingRange;
use App\Models\Category;
use App\Models\TrendingDailyStat;
use App\Services\Trending\DTO\TrendingTitle;
use App\Services\Trending\TrendingService;
use App\Services\TvProcessing\Providers\BaseVideoProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesTrendingTables;
use Tests\TestCase;

class TrendingServiceTest extends TestCase
{
    use CreatesTrendingTables;

    private const int LIMIT = 10;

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
    }

    #[Test]
    public function the_24_hour_chart_ranks_by_unique_users_not_by_downloads(): void
    {
        $this->movieWithRelease(1, 'Bulk Grabbed');
        $this->movieWithRelease(2, 'Widely Grabbed');
        $this->trendingDownloads(1, array_fill(0, 20, 100));
        $this->trendingDownloads(2, [200, 300, 400]);

        $chart = $this->service()->top(TrendingMediaType::Movie, TrendingRange::Day, self::LIMIT);

        $this->assertSame(['Widely Grabbed' => 3, 'Bulk Grabbed' => 1], $this->usersByTitle($chart));
        $this->assertSame([1, 2], $chart->pluck('rank')->all());
    }

    #[Test]
    public function the_24_hour_chart_ignores_downloads_older_than_a_day(): void
    {
        $this->movieWithRelease(1, 'Yesterday Morning');
        $this->movieWithRelease(2, 'This Morning');
        $this->trendingDownloads(1, [100, 200], Carbon::parse('2026-11-28 11:59:59'));
        $this->trendingDownloads(2, [100]);

        $chart = $this->service()->top(TrendingMediaType::Movie, TrendingRange::Day, self::LIMIT);

        $this->assertSame(['This Morning' => 1], $this->usersByTitle($chart));
    }

    #[Test]
    public function the_7_day_chart_adds_up_the_stored_totals_of_the_last_seven_days(): void
    {
        $this->movieWithRelease(1, 'Steady');
        $this->movieWithRelease(2, 'One Big Day');
        $this->movieWithRelease(3, 'Last Week');
        TrendingDailyStat::factory()->forTitle(TrendingMediaType::Movie, 1)->on(now())->create(['users' => 2]);
        TrendingDailyStat::factory()->forTitle(TrendingMediaType::Movie, 1)->on(now()->subDays(6))->create(['users' => 5]);
        TrendingDailyStat::factory()->forTitle(TrendingMediaType::Movie, 2)->on(now()->subDay())->create(['users' => 6]);
        TrendingDailyStat::factory()->forTitle(TrendingMediaType::Movie, 3)->on(now()->subDays(7))->create(['users' => 100]);

        $chart = $this->service()->top(TrendingMediaType::Movie, TrendingRange::Week, self::LIMIT);

        $this->assertSame(['Steady' => 7, 'One Big Day' => 6], $this->usersByTitle($chart));
    }

    #[Test]
    public function titles_with_equal_users_are_ordered_by_downloads(): void
    {
        $this->movieWithRelease(1, 'Fewer Downloads');
        $this->movieWithRelease(2, 'More Downloads');
        $this->trendingDownloads(1, [100, 200]);
        $this->trendingDownloads(2, [100, 200, 200]);

        $chart = $this->service()->top(TrendingMediaType::Movie, TrendingRange::Day, self::LIMIT);

        $this->assertSame(['More Downloads', 'Fewer Downloads'], $chart->pluck('title')->all());
    }

    #[Test]
    public function a_title_the_viewer_cannot_open_gives_its_place_to_the_next_one(): void
    {
        $this->movieWithRelease(1, 'Passworded Only', ['passwordstatus' => 1]);
        $this->movieWithRelease(2, 'Excluded Category Only', ['categories_id' => Category::MOVIE_SD]);
        $this->movieWithRelease(3, 'Visible');
        $this->trendingDownloads(1, [100, 200, 300]);
        $this->trendingDownloads(2, [100, 200]);
        $this->trendingDownloads(3, [100]);

        $chart = $this->service()->top(TrendingMediaType::Movie, TrendingRange::Day, 1, [Category::MOVIE_SD]);

        $this->assertSame(['Visible'], $chart->pluck('title')->all());
        $this->assertSame(1, $chart->first()?->rank);
    }

    #[Test]
    public function a_release_still_waiting_for_its_password_check_counts_on_the_site_but_not_in_feeds(): void
    {
        $this->movieWithRelease(1, 'Unchecked', ['passwordstatus' => -1]);
        $this->trendingDownloads(1, [100]);

        $onSite = $this->service()->top(TrendingMediaType::Movie, TrendingRange::Day, self::LIMIT);
        $inFeed = $this->service()->top(TrendingMediaType::Movie, TrendingRange::Day, self::LIMIT, [], true);

        $this->assertSame(['Unchecked'], $onSite->pluck('title')->all());
        $this->assertSame([], $inFeed->pluck('title')->all());
    }

    #[Test]
    public function the_tv_chart_lists_tv_shows_with_their_year_and_country(): void
    {
        $this->trendingShow(1, 'The Institute', ['started' => '2025-07-13 00:00:00', 'countries_id' => 'us']);
        $this->trendingShowRelease(1, 1);
        $this->trendingShow(2, 'Some Anime', ['type' => BaseVideoProvider::TYPE_ANIME]);
        $this->trendingShowRelease(2, 2);
        $this->trendingMovie(3, 'A Movie');
        $this->trendingMovieRelease(3, 3);
        $this->trendingDownloads(1, [100]);
        $this->trendingDownloads(2, [100, 200]);
        $this->trendingDownloads(3, [100, 200, 300]);

        $chart = $this->service()->top(TrendingMediaType::Tv, TrendingRange::Day, self::LIMIT);

        $this->assertSame(['The Institute'], $chart->pluck('title')->all());
        $this->assertSame(['2025', 'US'], [$chart->first()?->year, $chart->first()?->country]);
    }

    #[Test]
    public function a_show_with_a_zero_start_date_has_no_year(): void
    {
        $this->trendingShow(1, 'Undated', ['started' => '0000-00-00 00:00:00']);
        $this->trendingShowRelease(1, 1);
        $this->trendingDownloads(1, [100]);

        $chart = $this->service()->top(TrendingMediaType::Tv, TrendingRange::Day, self::LIMIT);

        $this->assertNull($chart->first()?->year);
    }

    private function service(): TrendingService
    {
        return app(TrendingService::class);
    }

    /**
     * A movie and one release of it sharing the same id.
     *
     * @param  array<string, mixed>  $releaseAttributes
     */
    private function movieWithRelease(int $id, string $title, array $releaseAttributes = []): void
    {
        $this->trendingMovie($id, $title);
        $this->trendingMovieRelease($id, $id, $releaseAttributes);
    }

    /**
     * @param  Collection<int, TrendingTitle>  $chart
     * @return array<string, int>
     */
    private function usersByTitle(Collection $chart): array
    {
        return $chart->mapWithKeys(static fn (TrendingTitle $title): array => [$title->title => $title->users])->all();
    }
}
