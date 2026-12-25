<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Data\Api\DetailsData;
use App\Data\Api\ReleaseData;
use App\Exceptions\SearchUnavailableException;
use App\Facades\Search;
use App\Models\Release;
use App\Models\User;
use App\Services\Api\ApiReleaseRowCache;
use App\Services\Api\V1\ReleaseItemPayloadBuilder;
use App\Services\Search\Support\SearchFailureTracker;
use App\Support\Configuration\IngestionConfigurationData;
use App\Support\ReleaseSearchIndexDocument;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ApiPerformanceHelpersTest extends TestCase
{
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
    }

    public function test_release_row_cache_reuses_cached_null_values(): void
    {
        Search::shouldReceive('getCurrentDriver')->andReturn('testing');

        $calls = 0;
        $cache = new ApiReleaseRowCache;

        $first = $cache->remember('v2', 'details', ['guid' => 'missing'], function () use (&$calls): mixed {
            $calls++;

            return null;
        });
        $second = $cache->remember('v2', 'details', ['guid' => 'missing'], function () use (&$calls): mixed {
            $calls++;

            return null;
        });

        $this->assertNull($first);
        $this->assertNull($second);
        $this->assertSame(1, $calls);
    }

    public function test_release_row_cache_canonicalizes_equivalent_parameters(): void
    {
        Search::shouldReceive('getCurrentDriver')->twice()->andReturn('testing');

        $calls = 0;
        $cache = new ApiReleaseRowCache;
        $first = $cache->remember('v2', 'search', [
            'category' => [5030, 5040, 5030],
            'id' => ' ubuntu ',
        ], function () use (&$calls): array {
            $calls++;

            return ['result'];
        });
        $second = $cache->remember('v2', 'search', [
            'id' => 'ubuntu',
            'category' => [5040, 5030],
        ], function () use (&$calls): array {
            $calls++;

            return ['different'];
        });

        $this->assertSame(['result'], $first);
        $this->assertSame(['result'], $second);
        $this->assertSame(1, $calls);
    }

    public function test_browse_cache_expands_roots_and_keeps_visibility_and_generation_separate(): void
    {
        $this->createReleaseDetailsSchema();
        DB::table('root_categories')->insert(['id' => 5000, 'title' => 'TV']);
        DB::table('categories')->insert(['id' => 5030, 'title' => 'SD', 'root_categories_id' => 5000]);
        Search::shouldReceive('getCurrentDriver')->andReturn('manticore');
        $cache = new ApiReleaseRowCache;
        $fetch = static fn (array $parameters, int $result) => $cache->remember('v1', 'browse', $parameters, static fn () => [$result]);

        $this->assertSame([1], $fetch(['category' => ['5000']], 1));
        $this->assertSame([1], $fetch(['category' => ['5030'], 'group' => -1], 2));
        $this->assertSame([3], $fetch(['category' => ['5030'], 'excluded' => [5030]], 3));
        config(['search.index_generation' => 'new']);
        $this->assertSame([4], $fetch(['category' => ['5030']], 4));
        Cache::put('releases:cache_version', 2);
        $this->assertSame([5], $fetch(['category' => ['5030']], 5));
        $defaults = IngestionConfigurationData::defaults();
        Cache::put('configuration:ingestion', new IngestionConfigurationData(...array_replace(
            $defaults->toArray(), ['showPasswordedReleases' => ! $defaults->showPasswordedReleases],
        )));
        $this->assertSame([6], $fetch(['category' => ['5030']], 6));
    }

    public function test_one_cache_entry_serves_stale_rows_only_until_the_deadline(): void
    {
        Search::shouldReceive('getCurrentDriver')->andReturn('manticore');
        config(['nntmux.api.release_cache_ttl' => 2, 'nntmux.api.release_cache_jitter' => 0, 'nntmux.api.release_cache_stale_ttl' => 10]);
        $cache = new ApiReleaseRowCache;
        $writes = [];
        Event::listen(KeyWritten::class, static function (KeyWritten $event) use (&$writes): void {
            if (str_starts_with($event->key, 'api_release_rows:')) {
                $writes[] = $event->key;
            }
        });
        $cache->remember('v1', 'search', [], static fn () => ['first']);
        $this->assertCount(1, $writes);
        $lock = Cache::lock($writes[0].':lock', 30);
        $this->assertTrue($lock->get());
        $this->travel(3)->seconds();
        $this->assertSame(['first'], $cache->remember('v1', 'search', [], static fn () => ['unexpected']));
        $lock->release();
        $this->travel(8)->seconds();
        $this->expectException(SearchUnavailableException::class);
        $cache->remember('v1', 'search', [], static function (): array {
            app(SearchFailureTracker::class)->record();

            return [];
        });
    }

    public function test_unavailable_search_carries_the_search_engines_own_error(): void
    {
        Search::shouldReceive('getCurrentDriver')->andReturn('manticore');
        $engineError = new \RuntimeException('connection refused');

        try {
            (new ApiReleaseRowCache)->remember('v1', 'search', [], static function () use ($engineError): array {
                app(SearchFailureTracker::class)->record($engineError);

                return [];
            });
            $this->fail('An empty result after a failed query must not be served.');
        } catch (SearchUnavailableException $e) {
            $this->assertSame($engineError, $e->getPrevious());
        }
    }

    public function test_unavailable_search_is_reported_once_a_minute(): void
    {
        $reported = 0;
        app(ExceptionHandler::class)->reportable(static function (SearchUnavailableException $e) use (&$reported): bool {
            $reported++;

            return false;
        });

        report(new SearchUnavailableException('v1'));
        report(new SearchUnavailableException('v2'));
        $this->assertSame(1, $reported);

        $this->travel(61)->seconds();
        report(new SearchUnavailableException('v1'));
        $this->assertSame(2, $reported);
    }

    public function test_contended_cold_request_reuses_the_owners_result(): void
    {
        Search::shouldReceive('getCurrentDriver')->andReturn('manticore');
        $cache = new ApiReleaseRowCache;
        // Publish just after the initial miss, while the other request still holds its lock.
        Event::listen(CacheMissed::class, static function (CacheMissed $event): void {
            if (str_starts_with($event->key, 'api_release_rows:')) {
                Cache::lock($event->key.':lock', 10)->get();
                Cache::put($event->key, ['fresh_until' => now()->addMinute()->timestamp, 'rows' => ['owner']], 60);
            }
        });

        $this->assertSame(['owner'], $cache->remember('v1', 'search', [], static fn () => ['duplicate']));
    }

    public function test_get_by_guid_for_api_returns_plain_row_without_model_hydration(): void
    {
        $this->createReleaseDetailsSchema();

        DB::table('root_categories')->insert([
            'id' => 5000,
            'title' => 'TV',
        ]);
        DB::table('categories')->insert([
            'id' => 5030,
            'title' => 'SD',
            'root_categories_id' => 5000,
        ]);
        DB::table('usenet_groups')->insert([
            'id' => 1,
            'name' => 'alt.binaries.test',
        ]);
        DB::table('releases')->insert([
            'id' => 1,
            'searchname' => 'Ubuntu.Release',
            'guid' => 'release-guid',
            'postdate' => '2026-01-02 00:00:00',
            'categories_id' => 5030,
            'size' => 123456,
            'totalpart' => 10,
            'fromname' => 'poster',
            'passwordstatus' => 0,
            'grabs' => 2,
            'comments' => 1,
            'adddate' => '2026-01-03 00:00:00',
            'videos_id' => 0,
            'tv_episodes_id' => 0,
            'haspreview' => 0,
            'nfostatus' => 0,
            'movieinfo_id' => 0,
            'musicinfo_id' => 0,
            'consoleinfo_id' => 0,
            'groups_id' => 1,
        ]);

        $row = Release::getByGuidForApi('release-guid');

        $this->assertInstanceOf(\stdClass::class, $row);
        $this->assertSame('release-guid', $row->guid);
        $this->assertSame('TV > SD', $row->category_name);
        $this->assertSame('alt.binaries.test', $row->group_name);
    }

    public function test_compact_index_rows_match_both_api_presenters(): void
    {
        $user = new User;
        $user->api_token = 'example';
        $builder = new ReleaseItemPayloadBuilder(['extended' => 1, 'token' => 'example'], ['server' => ['url' => 'https://example.test']]);
        foreach ([5030 => 5000, 2040 => 2000] as $category => $parentId) {
            $doc = ReleaseSearchIndexDocument::normalize([
                'parentid' => $parentId,
                'id' => 123, 'guid' => 'my-guid', 'categories_id' => $category, 'category_name' => 'TV > SD',
                'searchname' => 'Release', 'size' => 4200000000, 'postdate' => '2026-01-01 00:00:00',
                'adddate' => '2026-01-02 00:00:00', 'firstaired' => '2025-10-01 00:00:00',
                'totalpart' => 30, 'videos_id' => 45, 'episode_title' => 'Pilot', 'series' => 2,
                'episode' => 3, 'tvdb' => 12, 'trakt' => 23, 'tmdb' => 34, 'imdb' => '0133093',
                'tvmaze' => 56, 'tvrage' => 67, 'imdbid' => '0133093', 'tmdbid' => 78, 'traktid' => 89,
                'anidbid' => 11, 'nfostatus' => 1, 'passwordstatus' => -1, 'group_name' => 'example',
                'comments' => 3, 'grabs' => 10, 'filename' => 'private.mkv',
            ]);
            $full = (object) ReleaseSearchIndexDocument::toReleaseRow($doc);
            $full->title = $full->episode_title;
            $full->firstaired = date('Y-m-d H:i:s', $full->firstaired_ts);
            $compact = ReleaseSearchIndexDocument::toApiRow(array_intersect_key($doc, array_flip(ReleaseSearchIndexDocument::API_FIELDS)) + ['id' => 123]);
            $this->assertSame($parentId, $compact->parentid);
            $this->assertSame($builder->build($full), $builder->build($compact));
            $this->assertSame(ReleaseData::toArrayFromRelease($full, $user), ReleaseData::toArrayFromRelease($compact, $user));
            $this->assertLessThan(strlen(serialize($full)), strlen(serialize($compact)));
        }
    }

    public function test_v2_details_query_omits_v1_compatibility_fields(): void
    {
        $this->createReleaseDetailsSchema();

        DB::table('root_categories')->insert(['id' => 5000, 'title' => 'TV']);
        DB::table('categories')->insert(['id' => 5030, 'title' => 'SD', 'root_categories_id' => 5000]);
        DB::table('releases')->insert([
            'id' => 1,
            'searchname' => 'Ubuntu.Release',
            'guid' => 'release-guid',
            'postdate' => '2026-01-02 00:00:00',
            'categories_id' => 5030,
            'size' => 123456,
            'totalpart' => 10,
            'passwordstatus' => 0,
            'grabs' => 2,
            'comments' => 1,
            'adddate' => '2026-01-03 00:00:00',
            'videos_id' => 0,
            'tv_episodes_id' => 0,
            'haspreview' => 0,
            'nfostatus' => 0,
            'movieinfo_id' => 0,
            'musicinfo_id' => 0,
            'consoleinfo_id' => 0,
        ]);

        $row = Release::getByGuidForApi('release-guid', false);

        $this->assertInstanceOf(\stdClass::class, $row);
        $this->assertSame('TV > SD', $row->category_name);
        $this->assertObjectHasProperty('group_name', $row);
        $this->assertObjectNotHasProperty('haspreview', $row);
        $this->assertObjectNotHasProperty('nfostatus', $row);
    }

    public function test_release_data_fast_array_matches_existing_data_output(): void
    {
        $release = (object) [
            'searchname' => 'Ubuntu.Release',
            'guid' => 'release-guid',
            'categories_id' => 5030,
            'category_name' => 'TV > SD',
            'adddate' => '2026-01-03 00:00:00',
            'size' => 123456,
            'totalpart' => 10,
            'grabs' => 0,
            'comments' => 0,
            'passwordstatus' => 0,
            'postdate' => '2026-01-02 00:00:00',
            'imdb' => '1234567',
            'tmdb' => 234,
            'trakt' => 345,
            'title' => 'Pilot',
            'series' => '1',
            'episode' => '1',
            'firstaired' => '2026-01-01',
            'tvdb' => 456,
            'tvrage' => 567,
            'tvmaze' => 678,
        ];
        $user = new User;
        $user->api_token = 'api-token';

        $this->assertSame(
            ReleaseData::fromRelease($release, $user)->toArray(),
            ReleaseData::toArrayFromRelease($release, $user, url('/details').'/', url('/getnzb'))
        );
    }

    public function test_details_data_fast_array_matches_existing_data_output(): void
    {
        $release = (object) [
            'searchname' => 'Ubuntu.Release',
            'guid' => 'release-guid',
            'categories_id' => 5030,
            'category_name' => 'TV > SD',
            'adddate' => '2026-01-03 00:00:00',
            'size' => 123456,
            'totalpart' => 10,
            'grabs' => 2,
            'comments' => 1,
            'passwordstatus' => 0,
            'postdate' => '2026-01-02 00:00:00',
            'imdb' => '1234567',
            'tmdb' => 234,
            'trakt' => 345,
            'firstaired' => '2026-01-01',
            'tvdb' => 456,
            'tvrage' => 567,
            'tvmaze' => 678,
        ];
        $user = new User;
        $user->api_token = 'api-token';

        $this->assertSame(
            DetailsData::fromRelease($release, $user)->toArray(),
            DetailsData::toArrayFromRelease($release, $user, url('/details').'/', url('/getnzb'))
        );
    }

    private function createReleaseDetailsSchema(): void
    {
        Schema::create('root_categories', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('title');
        });
        Schema::create('categories', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('title');
            $table->unsignedInteger('root_categories_id')->nullable();
        });
        Schema::create('usenet_groups', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('name');
        });
        Schema::create('videos', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('tvdb')->nullable();
            $table->unsignedInteger('trakt')->nullable();
            $table->unsignedInteger('tvrage')->nullable();
            $table->unsignedInteger('tvmaze')->nullable();
            $table->string('imdb')->nullable();
            $table->unsignedInteger('tmdb')->nullable();
        });
        Schema::create('tv_episodes', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('title')->nullable();
            $table->string('series')->nullable();
            $table->string('episode')->nullable();
            $table->date('firstaired')->nullable();
        });
        Schema::create('movieinfo', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('imdbid')->nullable();
            $table->unsignedInteger('tmdbid')->nullable();
            $table->unsignedInteger('traktid')->nullable();
        });
        Schema::create('releases', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('searchname');
            $table->string('guid')->index();
            $table->dateTime('postdate');
            $table->unsignedInteger('categories_id');
            $table->unsignedBigInteger('size');
            $table->unsignedInteger('totalpart');
            $table->string('fromname')->nullable();
            $table->integer('passwordstatus')->default(0);
            $table->unsignedInteger('grabs')->default(0);
            $table->unsignedInteger('comments')->default(0);
            $table->dateTime('adddate');
            $table->unsignedInteger('videos_id')->default(0);
            $table->unsignedInteger('tv_episodes_id')->default(0);
            $table->integer('haspreview')->default(0);
            $table->integer('nfostatus')->default(0);
            $table->integer('anidbid')->default(0);
            $table->unsignedInteger('movieinfo_id')->default(0);
            $table->unsignedInteger('musicinfo_id')->default(0);
            $table->unsignedInteger('consoleinfo_id')->default(0);
            $table->unsignedInteger('groups_id')->nullable();
        });
        $this->createReleaseCategoriesTable();
    }
}
