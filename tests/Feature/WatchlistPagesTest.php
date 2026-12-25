<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\ClearanceMiddleware;
use App\Http\Middleware\Google2FAMiddleware;
use App\Models\Category;
use App\Models\User;
use App\View\Composers\GlobalDataComposer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\CreatesContentTable;
use Tests\TestCase;

class WatchlistPagesTest extends TestCase
{
    use CreatesContentTable;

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
        $this->createReleaseCategoriesTable();
        $property = (new \ReflectionClass(GlobalDataComposer::class))->getProperty('resolvedData');
        $property->setValue(null, null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->withoutMiddleware([Google2FAMiddleware::class, ClearanceMiddleware::class]);
    }

    #[Test]
    public function watchlist_releases_render_inside_a_single_layout(): void
    {
        $html = $this->actingAs($this->member())->get(route('watchlist.releases'))
            ->assertOk()
            ->assertSee('Watchlist')
            ->assertSee('No releases yet')
            ->getContent();

        $this->assertSame(1, substr_count(strtolower((string) $html), '<!doctype html>'), 'The page must not nest a second layout.');
        $this->assertSame(1, substr_count((string) $html, '<header'.' class="app-page-header'), 'Only one page header is rendered.');
    }

    #[Test]
    public function watchlist_lists_followed_shows_without_repeating_the_header_actions(): void
    {
        $member = $this->member();
        DB::table('root_categories')->insert(['id' => Category::TV_ROOT, 'title' => 'TV']);
        DB::table('videos')->insert(['id' => 7, 'title' => 'Severance', 'started' => '2022-02-18']);
        DB::table('tv_info')->insert(['videos_id' => 7, 'summary' => 'Office workers have their memories surgically divided.', 'publisher' => 'Apple TV+', 'image' => 1]);
        DB::table('watchlist_items')->insert(['media_type' => 'tv', 'users_id' => $member->getAuthIdentifier(), 'videos_id' => 7, 'categories' => '', 'created_at' => now()]);

        $html = $this->actingAs($member)->get(route('watchlist'))
            ->assertOk()
            ->assertSee('Severance')
            ->assertSee('aria-label="Edit categories for Severance"', false)
            ->assertSee('Apple TV+ · Since 2022')
            ->assertSee('Office workers have their memories surgically divided.')
            ->assertSee('alt="Severance cover"', false)
            ->assertSee('href="'.route('series').'"', false)
            ->getContent();

        $this->assertSame(1, substr_count((string) $html, 'href="'.route('watchlist.releases').'"'), 'The releases link appears once, in the header.');
        $this->assertStringNotContainsString('max-w-7xl mx-auto', (string) $html);
    }

    #[Test]
    public function adding_a_show_opens_watchlist(): void
    {
        $member = $this->member();
        DB::table('root_categories')->insert(['id' => Category::TV_ROOT, 'title' => 'TV']);
        DB::table('videos')->insert(['id' => 7, 'title' => 'Severance']);
        DB::table('tv_info')->insert(['videos_id' => 7]);

        $this->actingAs($member)
            ->post('/watchlist/tv/7/add', ['from' => '/series/S'])
            ->assertRedirect(route('watchlist'));

        $this->assertSame(1, DB::table('watchlist_items')->where('users_id', $member->getAuthIdentifier())->where('videos_id', 7)->count());
    }

    #[Test]
    public function the_series_list_marks_followed_shows_and_the_current_letter(): void
    {
        $this->actingAs($this->member());

        $html = view('series.viewserieslist', [
            'serieslist' => ['S' => [
                ['id' => 7, 'title' => 'Severance', 'watchlist_id' => 3, 'publisher' => 'Apple TV+', 'tvmaze' => 44933],
                ['id' => 8, 'title' => 'Shogun', 'watchlist_id' => null],
            ]],
            'seriesrange' => range('A', 'Z'),
            'seriesletter' => 'S',
            'showname' => '',
            'site' => (object) ['dereferrerLink' => ''],
        ])->render();

        $this->assertStringContainsString('2 series', $html);
        $this->assertMatchesRegularExpression('#href="[^"]*/series/S"\s+aria-current="page"#', $html);
        $this->assertStringContainsString('Following', $html);
        $this->assertStringContainsString('aria-label="Remove Severance from Watchlist"', $html);
        $this->assertMatchesRegularExpression('#watchlist/tv/8/add[^"]*"[^>]*>.*?Follow#s', $html);
        $this->assertStringContainsString('tvmaze.com/shows/44933', $html);
        $this->assertSame(1, substr_count($html, 'href="'.route('watchlist.releases').'"'), 'Actions are not repeated below the header.');
    }

    #[Test]
    public function mixed_titles_form_actions_filters_and_legacy_bookmarks(): void
    {
        $user = $this->member();
        $this->actingAs($user);
        DB::table('categories')->insert([
            ['id' => 2040, 'title' => 'HD', 'root_categories_id' => 2000],
            ['id' => 2045, 'title' => 'UHD', 'root_categories_id' => 2000],
            ['id' => 5040, 'title' => 'HD', 'root_categories_id' => 5000],
        ]);
        DB::table('movieinfo')->insert(['imdbid' => '0133093', 'title' => 'The Matrix', 'year' => '1999', 'genre' => 'Action', 'director' => 'Lana Wachowski']);
        DB::table('videos')->insert(['id' => 7, 'title' => 'Severance']);
        $this->get('/watchlist/tv/7/add')->assertOk()->assertSee('Add TV show')->assertSee('Add show')
            ->assertSee('value="5040"', false)->assertDontSee('value="2040"', false);
        $this->post('/watchlist/tv/7/add')->assertRedirect(route('watchlist'));
        $this->post('/watchlist/movie/0133093/add', ['category' => [2045]])->assertRedirect(route('watchlist'));
        $this->post('/watchlist/movie/0133093/add', ['category' => [2040]])->assertRedirect(route('watchlist'));
        $this->assertDatabaseCount('watchlist_items', 2);
        $html = $this->get('/watchlist/movie/0133093/edit')->assertOk()->assertSee('Edit movie')->assertSee('Save categories')->getContent();
        $this->assertMatchesRegularExpression('/value="2045"[^>]*checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/value="2040"[^>]*checked/', $html);
        $this->post('/watchlist/movie/0133093/edit', ['category' => [5040]])->assertSessionHasErrors('category.0');
        $this->post('/watchlist/movie/0133093/edit')->assertRedirect(route('watchlist'));
        $this->assertDatabaseHas('watchlist_items', ['imdbid' => '0133093', 'categories' => null]);

        $this->get('/watchlist')->assertOk()->assertSeeInOrder(['Severance', 'The Matrix'])->assertSee('Action · Directed by Lana Wachowski')
            ->assertSee('All categories')->assertSee('Edit categories for The Matrix')->assertSee('Remove The Matrix from Watchlist')
            ->assertSee('/rss/watchlist')->assertDontSee('/rss/myshows')->assertDontSee('/rss/mymovies');
        $this->get('/watchlist?type=movie')->assertOk()->assertSee('The Matrix')->assertDontSee('Severance');
        $this->get('/watchlist?type=tv')->assertOk()->assertSee('Severance')->assertDontSee('The Matrix');
        $this->get('/myshows')->assertRedirect('/watchlist?type=tv');
        $this->get('/myshows/browse')->assertRedirect('/watchlist/releases?type=tv');
        $this->get('/mymovies')->assertRedirect('/watchlist?type=movie');
        $this->get('/mymovies?id=browse')->assertRedirect('/watchlist/releases?type=movie');
        $this->get('/watchlist/movie/0000000/add')->assertNotFound();
    }

    #[Test]
    public function release_tab_shows_tracked_actions_and_keeps_filter_when_sorting(): void
    {
        $user = $this->member();
        $this->actingAs($user);
        DB::table('root_categories')->insert([['id' => 2000, 'title' => 'Movies'], ['id' => 5000, 'title' => 'TV']]);
        DB::table('categories')->insert([
            ['id' => 2040, 'title' => 'HD', 'root_categories_id' => 2000],
            ['id' => 5040, 'title' => 'HD', 'root_categories_id' => 5000],
        ]);
        DB::table('movieinfo')->insert(['imdbid' => '0133093', 'title' => 'The Matrix', 'year' => '1999', 'genre' => 'Action', 'director' => 'Lana Wachowski']);
        DB::table('videos')->insert(['id' => 7, 'title' => 'Severance', 'started' => '2022-02-18']);
        $this->post('/watchlist/tv/7/add')->assertRedirect(route('watchlist'));
        $this->post('/watchlist/movie/0133093/add', ['category' => [2040]])->assertRedirect(route('watchlist'));
        $attributes = ['size' => 2000000000, 'totalpart' => 98, 'postdate' => now(), 'adddate' => now()];
        DB::table('releases')->insert($attributes + ['categories_id' => 2040, 'searchname' => 'The.Matrix.1999.1080p', 'imdbid' => '0133093', 'guid' => str_repeat('b', 32)]);
        DB::table('releases')->insert($attributes + ['categories_id' => 5040, 'searchname' => 'Severance.S01E01.1080p', 'videos_id' => 7, 'guid' => str_repeat('c', 32)]);

        $this->get('/watchlist/releases')->assertOk()->assertSeeInOrder(['Severance.S01E01', 'The.Matrix.1999'])
            ->assertSee('Edit Watchlist')->assertSee('/watchlist/tv/7/edit')->assertSee('/watchlist/movie/0133093/edit')->assertDontSee('Add to Watchlist');
        $this->get('/watchlist/releases?type=tv')->assertOk()->assertDontSee('The.Matrix.1999')
            ->assertSee('Severance.S01E01')->assertSee('type=tv&amp;ob=', false);
    }

    #[Test]
    public function title_search_filters_the_entire_watchlist_before_pagination(): void
    {
        $this->actingAs($this->member());
        config(['nntmux.items_per_page' => 1]);
        DB::table('movieinfo')->insert([
            ['imdbid' => '0133093', 'title' => 'The Matrix'],
            ['imdbid' => '1234567', 'title' => 'Arrival'],
        ]);
        DB::table('videos')->insert(['id' => 7, 'title' => 'The 100% Club']);
        $this->post('/watchlist/movie/0133093/add')->assertRedirect(route('watchlist'));
        $this->post('/watchlist/movie/1234567/add')->assertRedirect(route('watchlist'));
        $this->post('/watchlist/tv/7/add')->assertRedirect(route('watchlist'));

        $this->get('/watchlist?q=tHe')->assertOk()->assertSee('2 matches')
            ->assertSee('The 100% Club')->assertDontSee('Arrival')->assertDontSee('The Matrix')
            ->assertSee('q=tHe&amp;page=2', false)->assertSee('type=movie&amp;q=tHe', false);
        $this->get('/watchlist?q=tHe&page=2')->assertOk()->assertSee('The Matrix')->assertDontSee('Arrival');
        $this->get('/watchlist?type=movie&q=tHe')->assertOk()->assertSee('1 match')->assertSee('The Matrix')
            ->assertDontSee('The 100% Club')->assertSee('name="type" value="movie"', false)
            ->assertSee('href="'.route('watchlist', ['type' => 'movie']).'"', false);
        $this->get('/watchlist?q=%25')->assertOk()->assertSee('1 match')->assertSee('The 100% Club');
        $this->get('/watchlist?q=0')->assertOk()->assertSee('1 match')->assertSee('The 100% Club');
        $this->get('/watchlist?type=tv&q=matrix')->assertOk()->assertSee('No matching titles')->assertDontSee('No tracked titles');
        $this->get('/watchlist?q=%20%20')->assertOk()->assertSee('Arrival')->assertDontSee('No matching titles');
        $this->get('/watchlist/releases')->assertOk()->assertDontSee('Search tracked titles');
    }

    #[Test]
    public function mutations_are_scoped_to_the_current_member_and_permitted_media(): void
    {
        $user = $this->member();
        $this->actingAs($user);
        DB::table('users')->insert(['id' => 2, 'username' => 'second', 'email' => 'second@example.test', 'password' => 'unused']);
        foreach ([1, 2] as $owner) {
            DB::table('watchlist_items')->insert(['users_id' => $owner, 'media_type' => 'tv', 'videos_id' => 7]);
            DB::table('watchlist_items')->insert(['users_id' => $owner, 'media_type' => 'movie', 'imdbid' => '0133093']);
        }
        foreach (['tv/7', 'movie/0133093'] as $target) {
            $this->post('/watchlist/'.$target.'/remove')->assertRedirect(route('watchlist'));
            $this->post('/watchlist/'.$target.'/edit')->assertNotFound();
        }
        $this->assertDatabaseCount('watchlist_items', 2);
        $this->assertDatabaseMissing('watchlist_items', ['users_id' => 1]);
        DB::table('model_has_permissions')->where('permission_id', 1)->delete();
        $this->get('/watchlist')->assertOk()->assertDontSee('Browse movies');
        $this->get('/watchlist?type=movie')->assertForbidden();
        $this->post('/watchlist/movie/0133093/remove')->assertForbidden();
        $this->get('/watchlist/releases?type=movie')->assertForbidden();
    }

    private function member(): Authenticatable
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

        foreach (['view movies', 'view tv'] as $permission) {
            $id = DB::table('permissions')->insertGetId(['name' => $permission, 'guard_name' => 'web']);
            DB::table('model_has_permissions')->insert(['model_type' => User::class, 'model_id' => $user->id, 'permission_id' => $id]);
        }

        return $user->fresh();
    }

    private function createSchema(): void
    {
        Schema::create('roles', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->string('guard_name');
            $table->integer('rate_limit')->default(60);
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
        $this->createContentTable();
        Schema::create('user_activities', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('username');
            $table->string('activity_type', 50);
            $table->text('description');
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('videos', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title');
            $table->date('started')->nullable();
        });
        Schema::create('tv_info', function (Blueprint $table): void {
            $table->unsignedInteger('videos_id')->primary();
            $table->text('summary')->nullable();
            $table->string('publisher')->nullable();
            $table->boolean('image')->default(false);
        });
        DB::statement('CREATE TABLE movieinfo (id INTEGER PRIMARY KEY, imdbid TEXT, title TEXT, year TEXT, genre TEXT, director TEXT, cover INTEGER, plot TEXT)');
        DB::statement('CREATE TABLE releases (id INTEGER PRIMARY KEY, imdbid TEXT, videos_id INTEGER, categories_id INTEGER, passwordstatus INTEGER DEFAULT 0,
            guid TEXT, groups_id INTEGER, searchname TEXT, postdate DATETIME, adddate DATETIME, size INTEGER, totalpart INTEGER, fromname TEXT,
            grabs INTEGER, comments INTEGER, haspreview INTEGER, jpgstatus INTEGER, nfostatus INTEGER)');
        DB::statement('CREATE TABLE usenet_groups (id INTEGER PRIMARY KEY, name TEXT)');
        DB::connection()->getPdo()->createFunction('CONCAT', static fn (...$values): string => implode('', $values));
        DB::connection()->getPdo()->createFunction('FIND_IN_SET', static fn ($id, $set): int => (int) in_array((string) $id, explode(',', (string) $set), true));
        (require database_path('migrations/2026_12_16_113022_create_watchlist_items_table.php'))->up();
    }
}
