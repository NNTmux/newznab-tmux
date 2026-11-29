<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\TrendingMediaType;
use App\Http\Controllers\Api\RSS;
use App\Http\Middleware\ClearanceMiddleware;
use App\Http\Middleware\Google2FAMiddleware;
use App\Models\Category;
use App\Models\TrendingDailyStat;
use App\Models\User;
use App\View\Composers\GlobalDataComposer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\CreatesContentTable;
use Tests\Support\CreatesTrendingTables;
use Tests\TestCase;

class TrendingPagesTest extends TestCase
{
    use CreatesContentTable;
    use CreatesTrendingTables;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
        ]);

        DB::purge();
        DB::reconnect();
        Cache::flush();
        Queue::fake();

        $this->createSchema();
        $property = (new \ReflectionClass(GlobalDataComposer::class))->getProperty('resolvedData');
        $property->setValue(null, null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->withoutMiddleware([Google2FAMiddleware::class, ClearanceMiddleware::class]);
        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));
    }

    #[Test]
    public function the_movie_chart_lists_movies_most_users_first_and_links_each_to_its_page(): void
    {
        $this->movieWithRelease(1, 'Bulk Grabbed');
        $this->movieWithRelease(2, 'Widely Grabbed');
        $this->trendingDownloads(1, array_fill(0, 20, 100));
        $this->trendingDownloads(2, [200, 300, 400]);

        $this->actingAs($this->member())->get(route('trending-movies'))
            ->assertOk()
            ->assertSeeInOrder(['#1', 'Widely Grabbed', '#2', 'Bulk Grabbed'])
            ->assertSee('Grabbed by 3 users')
            ->assertSee('href="'.route('movie.view', ['imdbid' => $this->trendingImdbId(2)]).'"', false);
    }

    #[Test]
    public function the_tv_chart_lists_shows_and_links_each_to_its_page(): void
    {
        $this->trendingShow(7, 'The Institute', ['started' => '2025-07-13 00:00:00', 'countries_id' => 'us']);
        $this->trendingShowRelease(1, 7);
        $this->trendingDownloads(1, [100]);

        $this->actingAs($this->member())->get(route('trending-tv'))
            ->assertOk()
            ->assertSee('The Institute')
            ->assertSee('2025 · US')
            ->assertSee('Grabbed by 1 user"', false)
            ->assertSee('href="'.route('series', ['id' => 7]).'"', false);
    }

    #[Test]
    public function the_range_in_the_url_selects_the_chart_and_marks_its_tab(): void
    {
        $this->movieWithRelease(1, 'Grabbed Three Days Ago');
        TrendingDailyStat::factory()->forTitle(TrendingMediaType::Movie, 1)->on(now()->subDays(3))->create();

        $html = (string) $this->actingAs($this->member())->get(route('trending-movies', ['range' => '7d']))
            ->assertOk()
            ->assertSee('Grabbed Three Days Ago')
            ->getContent();

        $this->assertSame(['7 days'], $this->currentRangeTabs($html));
    }

    #[Test]
    public function an_unknown_range_shows_the_24_hour_chart(): void
    {
        $this->movieWithRelease(1, 'Grabbed Three Days Ago');
        TrendingDailyStat::factory()->forTitle(TrendingMediaType::Movie, 1)->on(now()->subDays(3))->create();

        $html = (string) $this->actingAs($this->member())->get(route('trending-movies', ['range' => 'forever']))
            ->assertOk()
            ->assertDontSee('Grabbed Three Days Ago')
            ->getContent();

        $this->assertSame(['24 hours'], $this->currentRangeTabs($html));
    }

    #[Test]
    public function the_feed_link_follows_the_selected_range(): void
    {
        $this->actingAs($this->member())->get(route('trending-tv', ['range' => '30d']))
            ->assertOk()
            ->assertSee('/rss/trending-shows?dl=1&range=30d&api_token=');
    }

    #[Test]
    public function an_empty_chart_says_nothing_was_grabbed_in_the_range(): void
    {
        $this->actingAs($this->member())->get(route('trending-movies'))
            ->assertOk()
            ->assertSee('No trending movies yet')
            ->assertSee('Nothing was grabbed in the last 24 hours.');
    }

    #[Test]
    public function a_movie_only_available_in_a_category_the_viewer_excluded_is_left_out(): void
    {
        $member = $this->member();
        Permission::query()->create(['name' => 'view movies', 'guard_name' => 'web']);
        $member->givePermissionTo('view movies');
        DB::table('categories')->insert(['id' => Category::MOVIE_SD, 'title' => 'SD', 'root_categories_id' => Category::MOVIE_ROOT]);
        DB::table('user_excluded_categories')->insert(['users_id' => $member->id, 'categories_id' => Category::MOVIE_SD]);
        $this->movieWithRelease(1, 'Standard Definition Only', ['categories_id' => Category::MOVIE_SD]);
        $this->movieWithRelease(2, 'High Definition');
        $this->trendingDownloads(1, [200, 300]);
        $this->trendingDownloads(2, [200]);

        $this->actingAs($member)->get(route('trending-movies'))
            ->assertOk()
            ->assertSee('High Definition')
            ->assertDontSee('Standard Definition Only');
    }

    #[Test]
    public function the_movie_feed_lists_the_movies_of_the_requested_range_best_first(): void
    {
        $member = $this->member();
        $this->movieWithRelease(1, 'Fewer Users');
        $this->movieWithRelease(2, 'More Users');
        TrendingDailyStat::factory()->forTitle(TrendingMediaType::Movie, 1)->on(now()->subDays(3))->create(['users' => 2]);
        TrendingDailyStat::factory()->forTitle(TrendingMediaType::Movie, 2)->on(now()->subDays(3))->create(['users' => 9]);
        $feed = $this->fakeFeed();

        $this->get('/rss/trending-movies?range=7d&api_token='.$member->api_token)->assertOk();

        $this->assertSame([[$this->trendingImdbId(2), $this->trendingImdbId(1)]], $feed->movieRequests);
    }

    #[Test]
    public function the_tv_feed_lists_the_shows_of_the_last_24_hours_when_no_range_is_given(): void
    {
        $member = $this->member();
        $this->trendingShow(7, 'Grabbed Today');
        $this->trendingShowRelease(1, 7);
        $this->trendingShow(8, 'Grabbed Last Week');
        $this->trendingShowRelease(2, 8);
        $this->trendingDownloads(1, [100]);
        TrendingDailyStat::factory()->forTitle(TrendingMediaType::Tv, 8)->on(now()->subDays(3))->create();
        $feed = $this->fakeFeed();

        $this->get('/rss/trending-shows?api_token='.$member->api_token)->assertOk();

        $this->assertSame([[7]], $feed->showRequests);
    }

    /**
     * Replaces the feed writer, whose release listing is MySQL-only SQL, with one that records
     * which titles each trending feed asked for.
     */
    private function fakeFeed(): RSS
    {
        $feed = new class extends RSS
        {
            /** @var list<list<string>> */
            public array $movieRequests = [];

            /** @var list<list<int>> */
            public array $showRequests = [];

            public function __construct() {}

            public function getTrendingMoviesRss(array $imdbIds, array $excludedCategories = [])
            {
                $this->movieRequests[] = $imdbIds;

                return collect();
            }

            public function getTrendingShowsRss(array $videoIds, array $excludedCategories = [])
            {
                $this->showRequests[] = $videoIds;

                return collect();
            }

            public function output(mixed $data, array $params, bool $xml, int $offset, string $type = '', array $headers = [])
            {
                return response('<rss></rss>', 200, ['Content-type' => 'text/xml']);
            }
        };
        $this->app->instance(RSS::class, $feed);

        return $feed;
    }

    /**
     * Labels of the range tabs marked as the current page.
     *
     * @return list<string>
     */
    private function currentRangeTabs(string $html): array
    {
        preg_match_all('#<a href="[^"]*"\s+aria-current="page"[^>]*>([^<]+)</a>#', $html, $matches);

        return array_map(trim(...), $matches[1]);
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

    private function member(): User
    {
        $role = Role::query()->firstOrCreate(['name' => 'User', 'guard_name' => 'web'], ['rate_limit' => 60]);

        /** @var User $user */
        $user = User::query()->create([
            'username' => 'member',
            'email' => 'member@example.test',
            'password' => bcrypt('password'),
            'roles_id' => $role->id,
            'api_token' => str_repeat('a', 32),
            'verified' => true,
            'email_verified_at' => now(),
            'lastlogin' => now(),
        ]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->fresh() ?? $user;
    }

    /**
     * The tables the layout and the signed-in user need, then the trending tables.
     */
    private function createSchema(): void
    {
        Schema::create('roles', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->string('guard_name');
            $table->integer('rate_limit')->default(60);
            $table->integer('apirequests')->default(100);
            $table->integer('downloadrequests')->default(10);
            $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('username');
            $table->string('email')->unique();
            $table->string('password');
            $table->unsignedInteger('roles_id')->default(1);
            $table->string('api_token')->nullable();
            $table->boolean('verified')->default(true);
            $table->boolean('can_post')->default(true);
            $table->integer('rate_limit')->default(60);
            $table->string('theme_preference', 10)->default('light');
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('lastlogin')->nullable();
            $table->timestamp('apiaccess')->nullable();
            $table->string('host')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedInteger('role_id');
            $table->string('model_type');
            $table->unsignedInteger('model_id');
            $table->primary(['role_id', 'model_id', 'model_type']);
        });
        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedInteger('permission_id');
            $table->string('model_type');
            $table->unsignedInteger('model_id');
            $table->primary(['permission_id', 'model_id', 'model_type']);
        });
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedInteger('permission_id');
            $table->unsignedInteger('role_id');
            $table->primary(['permission_id', 'role_id']);
        });
        Schema::create('categories', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title')->default('');
            $table->unsignedInteger('root_categories_id')->nullable();
            $table->integer('status')->default(1);
        });
        Schema::create('root_categories', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title')->default('');
            $table->integer('status')->default(1);
        });
        Schema::create('users_releases', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('users_id');
            $table->unsignedInteger('releases_id');
            $table->timestamps();
        });
        Schema::create('user_excluded_categories', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('users_id');
            $table->unsignedInteger('categories_id');
        });
        Schema::create('user_activities', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('username');
            $table->string('activity_type', 50);
            $table->text('description');
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('user_requests', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('users_id');
            $table->text('request')->nullable();
            $table->timestamp('timestamp')->nullable();
        });
        $this->createContentTable();
        $this->createTrendingTables();
    }
}
