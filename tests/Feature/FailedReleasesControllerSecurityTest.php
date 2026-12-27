<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Facades\Search;
use App\Models\User;
use App\Services\Nzb\NzbService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FailedReleasesControllerSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'cache.default' => 'array',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'session.driver' => 'array',
        ]);
        DB::purge();
        DB::reconnect();
        $this->createSchema();
        $this->createReleaseCategoriesTable();
        $this->seedRoles();
        $this->app->instance(PreventRequestForgery::class, new class(app(), app('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
    }

    public function test_failed_callback_rejects_userid_without_session_or_api_token(): void
    {
        $this->createUser(1, 'rss-token');
        Search::shouldReceive('searchReleasesFiltered')->never();
        $this->get(route('failed', [
            'guid' => 'failed-guid',
            'userid' => 1,
        ]))->assertStatus(405);
    }

    #[DataProvider('downloaderMethods')]
    public function test_failed_callback_uses_api_token_user_and_preserves_token_for_alternate_download(string $method, bool $withSession): void
    {
        $this->createUser(1, 'rss-token');
        $this->createUser(999, 'other-token');
        $this->createRelease(10, 'failed-guid', 'Show.Name.S01E02.1080p.WEB-DL-GROUP', 5000, '2026-06-11 00:00:00');
        $this->createRelease(20, 'alternate-guid', 'Show.Name.S01E02.1080p.PROPER-GROUP', 5000, '2026-06-12 00:00:00');
        Search::shouldReceive('searchReleasesFiltered')
            ->once()
            ->andReturn(['ids' => [20]]);
        $this->mock(NzbService::class)->shouldReceive('nzbPath')->once()->with('alternate-guid')->andReturn('file.nzb.gz');
        if ($withSession) {
            $this->actingAs(User::findOrFail(999));
        }
        $response = $this->{$method}(route('failed', [
            'guid' => 'failed-guid',
            'userid' => 999,
            'api_token' => 'rss-token',
        ]));
        $response->assertStatus(303);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertSame(
            url('/getnzb').'?id=alternate-guid&r=rss-token',
            $response->headers->get('Location'),
        );
        $this->assertDatabaseHas('dnzb_failures', [
            'release_id' => 10,
            'users_id' => 1,
            'failed' => 1,
        ]);
        $this->assertDatabaseMissing('dnzb_failures', [
            'release_id' => 10,
            'users_id' => 999,
        ]);
    }

    /** @return array<string, array{string, bool}> */
    public static function downloaderMethods(): array
    {
        return [
            'GET without session' => ['get', false],
            'POST without session' => ['post', false],
            'GET with another user session' => ['get', true],
            'POST with another user session' => ['post', true],
        ];
    }

    public function test_browser_get_cannot_record_a_failure_even_when_signed_in(): void
    {
        $this->createUser(1, 'rss-token');
        $this->createRelease(10, 'failed-guid', 'Show.Name.S01E02.1080p.WEB-DL-GROUP', 5000, '2026-06-11 00:00:00');
        $this->actingAs(User::findOrFail(1))
            ->get(route('failed', ['guid' => 'failed-guid']))->assertStatus(405);
        $this->assertDatabaseCount('dnzb_failures', 0);
    }

    public function test_browser_post_requires_csrf_before_recording_a_failure(): void
    {
        $this->createUser(1, 'rss-token');
        $this->createRelease(10, 'failed-guid', 'Show.Name.S01E02.1080p.WEB-DL-GROUP', 5000, '2026-06-11 00:00:00');
        $this->actingAs(User::findOrFail(1))->withSession(['_token' => 'csrf-token']);
        $this->post(route('failed'), ['guid' => 'failed-guid'])->assertStatus(419);
        $this->assertDatabaseCount('dnzb_failures', 0);
        $this->post(route('failed'), ['guid' => 'failed-guid', '_token' => 'wrong-token'])->assertStatus(419);
        $this->assertDatabaseCount('dnzb_failures', 0);

        Search::shouldReceive('searchReleasesFiltered')->once()->andReturn(['ids' => []]);
        $this->post(route('failed'), ['guid' => 'failed-guid', '_token' => 'csrf-token'])
            ->assertStatus(404);
        $this->assertDatabaseHas('dnzb_failures', ['release_id' => 10, 'users_id' => 1, 'failed' => 1]);
    }

    #[DataProvider('invalidTokens')]
    public function test_invalid_api_tokens_cannot_fall_back_to_a_browser_session(mixed $token): void
    {
        $this->createUser(1, 'rss-token');
        $this->createRelease(10, 'failed-guid', 'Show.Name.S01E02.1080p.WEB-DL-GROUP', 5000, '2026-06-11 00:00:00');
        $this->actingAs(User::findOrFail(1))->post(route('failed'), [
            'guid' => 'failed-guid', 'api_token' => $token,
        ])->assertStatus(401);
        $this->assertDatabaseCount('dnzb_failures', 0);
    }

    /** @return array<string, array{mixed}> */
    public static function invalidTokens(): array
    {
        return ['invalid' => ['invalid'], 'empty' => [''], 'array' => [['rss-token']]];
    }

    public function test_malformed_and_unknown_guids_never_record_failures_or_search(): void
    {
        $this->createUser(1, 'rss-token');
        Search::shouldReceive('searchReleasesFiltered')->never();
        $this->get(route('failed', ['guid' => ['bad'], 'api_token' => 'rss-token']))
            ->assertBadRequest()->assertHeader('X-DNZB-RCode', '400');
        $this->get(route('failed', ['guid' => 'missing', 'api_token' => 'rss-token']))
            ->assertNotFound()->assertHeaderMissing('Location');
        $this->assertDatabaseCount('dnzb_failures', 0);
    }

    public function test_sql_fallback_preserves_the_original_title_prefix_and_skips_missing_files(): void
    {
        $this->createUser(1, 'rss-token');
        $this->createRelease(1, 'failed', 'The.Movie.2022.1080p-A', 2040, '2026-01-01');
        $this->createRelease(2, 'missing', 'The.Movie.2022.1080p.REPACK-B', 2080, '2026-01-02');
        $this->createRelease(3, 'working', 'The_Movie_2022_1080p-C', 2040, '2026-01-02');
        Search::shouldReceive('searchReleasesFiltered')->once()->andThrow(new \RuntimeException('offline'));
        $files = $this->mock(NzbService::class);
        $files->shouldReceive('nzbPath')->once()->with('missing')->ordered()->andReturnFalse();
        $files->shouldReceive('nzbPath')->once()->with('working')->ordered()->andReturn('working.nzb.gz');

        $this->get(route('failed', ['guid' => 'failed', 'api_token' => 'rss-token']))
            ->assertStatus(303)->assertRedirect(url('/getnzb?id=working&r=rss-token'));
    }

    public function test_selection_checks_visibility_reports_and_files_beyond_the_first_ten_hits(): void
    {
        $this->createUser(1, 'rss-token');
        Cache::put(User::categoryExclusionCacheKey(1), [5045, 5090]);
        for ($i = 1; $i <= 18; $i++) {
            $this->createRelease($i, 'guid-'.$i, 'Show.S02E05.1080p.WEB-DL-G'.$i, 5040, '2026-06-11 00:00:00');
        }
        // Every ineligible hit would beat the selected release on quality.
        DB::table('releases')->whereBetween('id', [2, 13])->update(['completion' => 100]);
        DB::table('releases')->whereBetween('id', [2, 9])->update(['passwordstatus' => 1]);
        DB::table('releases')->where('id', 10)->update(['nzbstatus' => 0]);
        DB::table('releases')->where('id', 11)->update(['categories_id' => 5045]);
        DB::table('release_categories')->insert(['releases_id' => 12, 'categories_id' => 5090]);
        DB::table('releases')->where('id', 13)->update(['categories_id' => 5070]);
        DB::table('releases')->where('id', 14)->update(['categories_id' => 5010]);
        DB::table('dnzb_failures')->insert([
            ['release_id' => 15, 'users_id' => 1],
            ['release_id' => 16, 'users_id' => 2],
            ['release_id' => 16, 'users_id' => 3],
            ['release_id' => 17, 'users_id' => 2],
        ]);

        Search::shouldReceive('searchReleasesFiltered')->twice()->withArgs(
            static fn (array $criteria, int $limit): bool => $limit === 100 && ! $criteria['try_fuzzy']
                && $criteria['phrases']['searchname'] === 'show s02e05'
        )->andReturn(['ids' => [...range(1, 18), 14, 999]]);
        $this->mock(NzbService::class)->shouldReceive('nzbPath')->andReturnUsing(
            static fn (string $guid): string|false => $guid === 'guid-18' ? false : 'file.nzb.gz'
        );

        $url = route('failed', ['guid' => 'guid-1', 'api_token' => 'rss-token']);
        $this->get($url)->assertRedirect(url('/getnzb?id=guid-14&r=rss-token'));
        $this->get($url)->assertRedirect(url('/getnzb?id=guid-14&r=rss-token'));
        $this->assertDatabaseCount('dnzb_failures', 5);
    }

    public function test_one_other_report_is_a_last_resort_but_two_exclude_the_release(): void
    {
        $this->createUser(1, 'rss-token');
        $this->createRelease(1, 'failed', 'Film.2022.1080p', 2040, '2026-01-01');
        $this->createRelease(2, 'other', 'Film.2022.1080p.REPACK', 2040, '2026-01-02');
        $this->createRelease(3, 'clean', 'Film.2022.1080p', 2040, '2026-01-01');
        DB::table('dnzb_failures')->insert(['release_id' => 2, 'users_id' => 2]);
        Search::shouldReceive('searchReleasesFiltered')->times(3)->andReturn(['ids' => [2]]);
        $this->mock(NzbService::class)->shouldReceive('nzbPath')->andReturn('file.nzb.gz');
        $url = route('failed', ['guid' => 'failed', 'api_token' => 'rss-token']);
        $this->get($url)->assertRedirect(url('/getnzb?id=clean&r=rss-token'));
        DB::table('dnzb_failures')->insert(['release_id' => 3, 'users_id' => 1]);
        $this->get($url)->assertRedirect(url('/getnzb?id=other&r=rss-token'));
        DB::table('dnzb_failures')->insert(['release_id' => 2, 'users_id' => 3]);
        $this->get($url)->assertNotFound();
    }

    public function test_session_redirect_uses_local_movie_ids_when_index_is_down_and_omits_token(): void
    {
        $this->createUser(1, 'rss-token');
        $this->createRelease(1, 'failed', 'Movie.2022.1080p', 2040, '2026-01-01');
        $this->createRelease(2, 'other', 'Film.2022.1080p.REPACK', 2080, '2026-01-02');
        DB::table('releases')->update(['imdbid' => '0133093']);
        Search::shouldReceive('searchReleasesFiltered')->once()->andReturn(['ids' => [], 'available' => false]);
        $this->mock(NzbService::class)->shouldReceive('nzbPath')->with('other')->andReturn('file.nzb.gz');
        $this->actingAs(User::findOrFail(1))->withSession(['_token' => 'csrf-token'])
            ->post(route('failed'), ['guid' => 'failed', '_token' => 'csrf-token'])
            ->assertStatus(303)->assertRedirect(url('/getnzb?id=other'));
    }

    private function createSchema(): void
    {
        Schema::create('roles', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->unsignedInteger('downloadrequests')->default(0);
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('username');
            $table->string('email')->unique();
            $table->string('password');
            $table->unsignedInteger('roles_id')->default(1);
            $table->string('api_token')->nullable();
            $table->boolean('verified')->default(true);
            $table->timestamp('email_verified_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('releases', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('guid')->unique();
            $table->string('searchname');
            $table->unsignedInteger('categories_id');
            $table->timestamp('postdate')->nullable();
            $table->integer('nzbstatus')->default(1);
            $table->integer('passwordstatus')->default(0);
            $table->integer('size')->default(100);
            $table->integer('completion')->default(0);
            $table->string('imdbid')->nullable();
            foreach (['videos_id', 'tv_episodes_id', 'anidbid', 'predb_id'] as $column) {
                $table->integer($column)->default(0);
            }
        });
        Schema::create('dnzb_failures', function (Blueprint $table): void {
            $table->primary(['release_id', 'users_id']);
            $table->unsignedInteger('release_id');
            $table->unsignedInteger('users_id');
            $table->boolean('failed')->default(true);
        });
    }

    private function seedRoles(): void
    {
        DB::table('roles')->insert([
            'id' => 1,
            'name' => 'User',
            'downloadrequests' => 10,
        ]);
    }

    private function createUser(int $id, string $apiToken): void
    {
        Cache::put(User::categoryExclusionCacheKey($id), []);
        DB::table('users')->insert([
            'id' => $id,
            'username' => 'user'.$id,
            'email' => 'user'.$id.'@example.test',
            'password' => 'unused',
            'roles_id' => 1,
            'api_token' => $apiToken,
            'verified' => true,
            'email_verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createRelease(int $id, string $guid, string $searchName, int $categoryId, string $postDate): void
    {
        DB::table('releases')->insert([
            'id' => $id,
            'guid' => $guid,
            'searchname' => $searchName,
            'categories_id' => $categoryId,
            'postdate' => $postDate,
        ]);
    }
}
