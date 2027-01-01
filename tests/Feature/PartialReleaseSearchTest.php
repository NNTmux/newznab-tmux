<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\SearchController;
use App\Services\Api\ApiReleaseRowCache;
use App\Services\Api\V2\ApiReleaseFilters;
use App\Services\Releases\ReleaseBrowseService;
use App\Services\Releases\ReleaseSearchService;
use App\Services\Search\DTO\ReleaseSearchQuery;
use App\Services\Search\DTO\SearchPage;
use App\Services\Search\SearchService;
use App\Support\Configuration\IngestionConfigurationData;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Pdo\Sqlite;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Unit\ReleaseNameQueryTest;

final class PartialReleaseSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'testing',
            'database.connections.testing.database' => ':memory:',
            'nntmux.mysql_search_fallback' => true,
            'search.drivers.manticore.fuzzy.enabled' => true,
            'search.drivers.elasticsearch.fuzzy.enabled' => true,
        ]);
        DB::purge();
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        $pdo = DB::connection()->getPdo();
        self::assertInstanceOf(Sqlite::class, $pdo);
        $pdo->createFunction('CONCAT', static fn (...$values): string => implode('', $values));
        $pdo->createFunction('regexp', static fn (string $pattern, string $value): int => (int) preg_match('~'.$pattern.'~u', $value));
        Cache::flush();
        $this->createSchema();
        $this->createReleaseCategoriesTable();
        foreach (ReleaseNameQueryTest::NAMES as $id => $name) {
            DB::table('releases')->insert($this->release($id, $name));
        }
    }

    /** @return array<string, array{string, list<int>}> */
    public static function fallbackQueries(): array
    {
        return [
            'packs and episodes' => ['The.Legend.of.Hanuman.S07', [9, 8, 7, 3, 2, 1]],
            'season before quality' => ['The Legend of Hanuman S07 1080p', [9, 8, 7, 3, 2, 1]],
            'season before quality and source' => ['The Legend of Hanuman S07 1080p HS', [9, 8, 7, 3, 2, 1]],
            'complete name' => [ReleaseNameQueryTest::NAMES[2], [2]],
            'partial title' => ['The Legend of Hanum', [9, 8, 7, 5, 4, 3, 2, 1]],
            'miss stays empty with fuzzy enabled' => ['The.Legend.of.Hanuman.S08', []],
        ];
    }

    /** @param list<int> $expected */
    #[DataProvider('fallbackQueries')]
    public function test_api_sql_fallback_matches_release_names_before_paging(string $query, array $expected): void
    {
        $this->unavailableSearch();
        $rows = (new ReleaseSearchService)->apiSearch($query, -1, cat: [5030]);
        self::assertSame($expected, $rows->pluck('id')->all());
        if ($expected !== []) {
            self::assertSame(count($expected), (int) $rows[0]->_totalrows);
        }
    }

    public function test_site_passes_encoded_caret_to_the_release_search_driver(): void
    {
        config(['nntmux.mysql_search_fallback' => false]);
        $engine = Mockery::mock(SearchService::class, [$this->app]);
        $engine->shouldReceive('isAvailable')->andReturnTrue();
        $engine->shouldReceive('isAutocompleteEnabled', 'isSuggestEnabled')->andReturnFalse();
        $engine->shouldReceive('searchReleasePage')->once()->withArgs(function (ReleaseSearchQuery $query): bool {
            self::assertSame(['searchname' => '^it'], $query->phrases);
            self::assertTrue($query->partialReleaseName);
            self::assertFalse($query->tryFuzzy);

            return true;
        })->andReturn(new SearchPage([], 0, false, 'manticore'));
        $this->app->instance(SearchService::class, $engine);
        $controller = new SearchController($engine, new ReleaseSearchService, new ReleaseBrowseService);
        $data = $controller->search(Request::create('/search?search=%5Eit&t='))->getData();
        self::assertSame('^it', $data['filters']['search']);
    }

    public function test_sql_fallback_matches_only_the_first_word_for_anchored_searches(): void
    {
        $this->unavailableSearch();
        DB::table('releases')->insert([
            $this->release(10, 'It.Follows.2014'),
            $this->release(11, 'Let.It.Follow.2014'),
            $this->release(12, 'Italian.2014'),
            $this->release(13, '[IT].Chapter.Two.2019'),
        ]);
        $service = new ReleaseSearchService;
        self::assertSame([13, 10], $service->apiSearch('^it', -1)->pluck('id')->all());
        self::assertSame([13, 12, 10], $service->apiSearch('^it*', -1)->pluck('id')->all());
        self::assertSame([10], $service->apiSearch('^it 2014', -1)->pluck('id')->all());
        self::assertSame([10], $service->apiSearch('^"it follows"', -1)->pluck('id')->all());
    }

    public function test_sql_fallback_cannot_drop_native_manticore_constraints(): void
    {
        config(['search.default' => 'manticore']);
        $this->unavailableSearch();
        $service = new ReleaseSearchService;
        foreach (['Hanuman$', 'Hanuman << Legend', 'Hanu?an', '"The Legend"~2', '@filename Hanuman'] as $expression) {
            self::assertSame([], $service->apiSearch($expression, -1)->pluck('id')->all(), $expression);
        }
    }

    public function test_sql_filters_totals_and_pagination_use_the_same_matches(): void
    {
        $this->unavailableSearch();
        DB::table('releases')->insert([
            $this->release(10, ReleaseNameQueryTest::NAMES[2], ['categories_id' => 5040]),
            $this->release(11, ReleaseNameQueryTest::NAMES[2], ['passwordstatus' => 2]),
        ]);
        $rows = (new ReleaseSearchService)->apiSearch('The.Legend.of.Hanuman.S07', -1, 1, 2, excludedCats: [5040], cat: [5000], minSize: 2500);
        self::assertSame([8, 7], $rows->pluck('id')->all());
        self::assertSame([5000, 5000], $rows->pluck('parentid')->all());
        self::assertSame(4, (int) $rows[0]->_totalrows);
    }

    public function test_secondary_category_sql_search_pages_each_release_once(): void
    {
        $this->unavailableSearch();
        DB::table('release_categories')->insert([
            ['releases_id' => 8, 'categories_id' => 5090],
            ['releases_id' => 8, 'categories_id' => 5010],
            ['releases_id' => 7, 'categories_id' => 5090],
        ]);
        $service = new ReleaseSearchService;
        $first = $service->apiSearch('The.Legend.of.Hanuman.S07', -1, 0, 1, cat: [5090, 5010]);
        $second = $service->apiSearch('The.Legend.of.Hanuman.S07', -1, 1, 1, cat: [5090, 5010]);
        self::assertSame(2, (int) $first[0]->_totalrows);
        self::assertSame([8], $first->pluck('id')->all());
        self::assertSame([7], $second->pluck('id')->all());
        $visible = $service->apiSearch('The.Legend.of.Hanuman.S07', -1, 0, 2, excludedCats: [5010], cat: [5090]);
        self::assertSame([7], $visible->pluck('id')->all());
    }

    public function test_release_bounds_use_the_same_instant_and_keep_the_clock_out_of_the_page_key(): void
    {
        $this->freezeTime();
        $reference = now()->toImmutable();
        $filters = new ApiReleaseFilters(2, 4294967296, []);
        $this->travel(5)->seconds();

        self::assertSame(['', []], (new ApiReleaseFilters(0, 0, []))->sqlPredicate(-1));
        self::assertSame(['r.size <= ?', [4294967296]], (new ApiReleaseFilters(0, 4294967296, []))->sqlPredicate(0));
        self::assertSame([
            'r.size <= ? AND r.postdate <= ? AND r.postdate >= ?',
            [4294967296, $reference->subSeconds(172800)->toDateTimeString(), $reference->subSeconds(259200)->toDateTimeString()],
        ], $filters->sqlPredicate(3));
        self::assertSame($reference->timestamp - 172800, $filters->indexCriteria()['max_date']);
        self::assertSame($filters->cacheKey(), (new ApiReleaseFilters(2, 4294967296, []))->cacheKey());
    }

    public function test_sql_fallback_binds_the_name_subquery_before_inclusive_size_and_age_bounds(): void
    {
        $this->unavailableSearch();
        $this->freezeTime();
        $cutoff = now()->subSeconds(172800)->toDateTimeString();
        DB::table('releases')->insert([
            $this->release(42, "O'Brien.Show.1080p", ['postdate' => $cutoff, 'size' => 4294967296]),
            $this->release(43, "O'Brien.Show.720p", ['postdate' => $cutoff, 'size' => 150]),
            $this->release(44, "O'Brien.Show.480p", ['postdate' => $cutoff, 'size' => 149]),
        ]);

        DB::enableQueryLog();
        $rows = (new ReleaseSearchService)->apiSearch("O'Brien.Sh*", -1, limit: 1, maxAge: 2, minSize: 150, filters: new ApiReleaseFilters(2, 4294967296, []));
        self::assertSame([43], $rows->pluck('id')->all());
        self::assertSame(2, (int) $rows[0]->_totalrows);

        $queries = array_values(array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains($query['query'], 'REGEXP ?')));
        self::assertCount(2, $queries);
        self::assertSame($queries[0]['bindings'], $queries[1]['bindings']);
        self::assertSame([150, 4294967296, $cutoff, $cutoff], array_slice($queries[0]['bindings'], -4));
        self::assertStringNotContainsString('4294967296', $queries[0]['query']);
    }

    public function test_acronis_search_matches_the_name_and_embedded_terms(): void
    {
        $this->unavailableSearch();
        DB::table('releases')->insert([
            $this->release(20, 'Acronis True Image 41393 Incl Patch - [09/35] - "Acronis True Image 41393 Incl Patch.part07.rar"'),
            $this->release(21, 'Boot.MyAcronisTools.2026'),
            $this->release(22, 'Wondershare Recoverit 14.0.21.3'),
        ]);
        $rows = (new ReleaseSearchService)->apiSearch('acronis', -1, cat: [5030]);
        self::assertSame([21, 20], $rows->pluck('id')->all());
        self::assertSame(2, (int) $rows[0]->_totalrows);
    }

    public function test_sql_fallback_can_page_beyond_the_previous_candidate_cap(): void
    {
        $this->unavailableSearch();
        foreach (array_chunk(range(100, 2350), 250) as $ids) {
            DB::table('releases')->insert(array_map(fn (int $id): array => $this->release($id, 'Unique.Show.S07E01.1080p.WEB-DL.x264-TEST'), $ids));
        }
        $rows = (new ReleaseSearchService)->apiSearch('Unique.Show.S07', -1, 2200, 25, cat: [5030]);
        self::assertCount(25, $rows);
        self::assertSame(2251, (int) $rows[0]->_totalrows);
    }

    public function test_sql_fallback_matches_file_names_through_release_files(): void
    {
        Schema::create('release_files', function (Blueprint $table): void {
            $table->integer('releases_id');
            $table->string('name');
        });
        DB::table('releases')->insert($this->release(30, 'Obfuscated.Upload.2026'));
        DB::table('release_files')->insert([
            ['releases_id' => 30, 'name' => 'a1b2c3d4e5f6g7h8.part01.rar'],
            ['releases_id' => 30, 'name' => 'a1b2c3d4e5f6g7h8.part02.rar'],
            ['releases_id' => 1, 'name' => 'unrelated.nfo'],
        ]);
        $performMySQLSearch = new \ReflectionMethod(ReleaseSearchService::class, 'performMySQLSearch');

        self::assertSame([30], $performMySQLSearch->invoke(new ReleaseSearchService, ['filename' => 'a1b2c3d4e5f6g7h8.part01.rar'], 50));
        self::assertSame([30], $performMySQLSearch->invoke(new ReleaseSearchService, ['filename' => 'a1b2c3d4e5f6g7h8.part01.rar'], 50, new ApiReleaseFilters(0, 30000, [])));
        self::assertSame([], $performMySQLSearch->invoke(new ReleaseSearchService, ['filename' => 'a1b2c3d4e5f6g7h8.part01.rar'], 50, new ApiReleaseFilters(0, 29999, [])));
        self::assertSame([], $performMySQLSearch->invoke(new ReleaseSearchService, ['filename' => 'missing.part01.rar'], 50));
    }

    /** @return array<string, array{bool}> */
    public static function callers(): array
    {
        return ['site' => [false], 'api' => [true]];
    }

    #[DataProvider('callers')]
    public function test_site_and_api_request_strict_partial_searches_with_filters(bool $api): void
    {
        config(['nntmux.mysql_search_fallback' => false]);
        $mock = Mockery::mock(SearchService::class, [$this->app]);
        $mock->shouldReceive('isAvailable')->andReturn(true);
        $mock->shouldNotReceive('searchReleasesWithFuzzy');
        $mock->shouldReceive('searchReleasePage')->once()->withArgs(function (ReleaseSearchQuery $query) use ($api): bool {
            self::assertTrue($query->partialReleaseName);
            self::assertFalse($query->tryFuzzy);
            self::assertSame($api ? 'Hanuman S07' : ['searchname' => 'Hanuman S07'], $query->phrases);
            self::assertSame([5030], $query->categoryIds);
            self::assertSame(25, $query->limit);
            self::assertSame(50, $query->offset);
            self::assertSame(100, $query->minSize);

            return true;
        })->andReturn(new SearchPage([], 0, false, 'manticore'));
        $this->app->instance(SearchService::class, $mock);

        $service = new ReleaseSearchService;
        $rows = $api
            ? $service->apiSearch('Hanuman S07', -1, 50, 25, cat: [5030], minSize: 100)
            : $service->search(['searchname' => 'Hanuman S07'], -1, -1, -1, -1, -1, 50, 25, cat: [5030], minSize: 100);
        self::assertCount(0, $rows);
    }

    public function test_basic_search_ignores_inactive_filters_and_keeps_the_category_and_order(): void
    {
        $engine = Mockery::mock(SearchService::class, [$this->app]);
        $engine->shouldReceive('isAutocompleteEnabled', 'isSuggestEnabled')->andReturnFalse();
        $service = Mockery::mock(ReleaseSearchService::class);
        $service->shouldReceive('search')->once()->withArgs(function (...$arguments): bool {
            self::assertSame(['searchname' => 'Fire & Ice'], $arguments[0]);
            self::assertSame(-1, $arguments[1]);
            self::assertSame('posted_asc', $arguments[8]);
            self::assertSame([5030], $arguments[12]);
            self::assertSame(0, $arguments[13]);

            return true;
        })->andReturn(collect([(object) ['_totalrows' => 53]]));
        $controller = new SearchController($engine, $service, new ReleaseBrowseService);
        $request = Request::create('/search', 'GET', [
            'search' => 'Fire & Ice', 't' => '5030', 'ob' => 'posted_asc', 'minsize' => '300',
            'group' => 'alt.binaries.test', 'searchadvfilename' => 'episode.mkv',
        ]);
        $data = $controller->search($request)->getData();
        self::assertFalse($data['advanced']);
        self::assertSame('5030', $data['selectedCategory']);
        self::assertSame(53, $data['results']->total());
        self::assertSame('', $data['filters']['minsize']);
    }

    public function test_unknown_web_search_group_never_returns_unfiltered_results(): void
    {
        $results = (new ReleaseSearchService)->search(['searchname' => 'Hanuman'], 'alt.binaries.unknown', -1, -1, -1, -1);

        self::assertCount(0, $results);
    }

    public function test_advanced_web_search_uses_literal_megabytes_and_all_search_fields(): void
    {
        config(['nntmux.mysql_search_fallback' => false, 'nntmux.items_per_page' => 25]);
        $engine = Mockery::mock(SearchService::class, [$this->app]);
        $engine->shouldReceive('isAvailable', 'isAutocompleteEnabled')->andReturnTrue();
        $engine->shouldReceive('searchReleasePage')->once()->withArgs(function (ReleaseSearchQuery $query): bool {
            self::assertSame(['name' => 'Broadcast', 'filename' => 'episode.mkv', 'fromname' => 'someone'], $query->phrases);
            self::assertSame(250 * 1048576, $query->minSize);
            self::assertSame(3000 * 1048576, $query->maxSize);
            self::assertSame(1, $query->groupId);
            self::assertSame([5030], $query->categoryIds);
            self::assertSame(25, $query->offset);
            self::assertSame('size', $query->sortField);

            return true;
        })->andReturn(new SearchPage([], 0, false, 'manticore'));
        $this->app->instance(SearchService::class, $engine);
        $controller = new SearchController($engine, new ReleaseSearchService, new ReleaseBrowseService);
        $request = Request::create('/search', 'GET', [
            'search_type' => 'adv', 'searchadvsubject' => 'Broadcast', 'searchadvfilename' => 'episode.mkv',
            'searchadvposter' => 'someone', 'group' => 'alt.binaries.test', 't' => '5030',
            'minsize' => '250', 'maxsize' => '3000', 'page' => '2', 'ob' => 'size_desc',
        ]);

        $data = $controller->search($request)->getData();
        self::assertTrue($data['advanced']);
        self::assertNull($data['filterError']);
        self::assertStringContainsString('minsize=250', $data['results']->url(1));
    }

    public function test_invalid_ranges_and_missing_terms_do_not_run_a_search(): void
    {
        $engine = Mockery::mock(SearchService::class, [$this->app]);
        $engine->shouldReceive('isAutocompleteEnabled')->andReturnFalse();
        $service = Mockery::mock(ReleaseSearchService::class);
        $service->shouldNotReceive('search');
        $controller = new SearchController($engine, $service, new ReleaseBrowseService);
        foreach ([
            ['group' => 'alt.binaries.test'],
            ['search' => 'Show', 'minage' => '15', 'maxage' => '5'],
            ['searchadvfilename' => 'Show.mkv', 'minsize' => '300', 'maxsize' => '150'],
            ['search' => 'Show', 'maxsize' => 'abc'],
        ] as $filters) {
            $data = $controller->search(Request::create('/search', 'GET', ['search_type' => 'adv'] + $filters))->getData();
            self::assertNotEmpty($data['filterError']);
            self::assertNull($data['results']);
        }

        $legacy = $controller->search(Request::create('/search?search_type=adv&searchadvsizefrom=2&searchadvsizeto=4'))->getData();
        self::assertSame('200', $legacy['filters']['minsize']);
        self::assertSame('1000', $legacy['filters']['maxsize']);
    }

    public function test_previous_api_cache_entries_are_not_reused(): void
    {
        $mock = $this->unavailableSearch();
        $mock->shouldReceive('getCurrentDriver')->andReturn('manticore');
        $parameters = ['id' => 'Hanuman S07'];
        foreach ([[], ['matching' => 'partial-release-v1']] as $oldMatching) {
            $oldKey = 'api_release_rows:v2:search:'.md5(serialize([
                ...$oldMatching, 'driver' => 'manticore', 'release_version' => 1, 'parameters' => $parameters,
            ]));
            Cache::put($oldKey, ['wrong-season']);
        }
        $calls = 0;
        $cache = app(ApiReleaseRowCache::class);
        foreach (range(1, 2) as $_) {
            $result = $cache->remember('v2', 'search', $parameters, function () use (&$calls): array {
                $calls++;

                return ['correct-season'];
            });
            self::assertSame(['correct-season'], $result);
        }
        self::assertSame(1, $calls);
    }

    /** @return array<string, array{bool}> */
    public static function passwordSettings(): array
    {
        return ['hide passworded releases' => [false], 'show passworded releases' => [true]];
    }

    #[DataProvider('passwordSettings')]
    public function test_media_name_search_preserves_the_password_visibility_setting(bool $allowPasswords): void
    {
        Schema::create('ingestion_configurations', function (Blueprint $table): void {
            $table->integer('id')->primary();
        });
        Cache::put('configuration:ingestion', new IngestionConfigurationData(...array_replace(
            IngestionConfigurationData::defaults()->toArray(), ['showPasswordedReleases' => $allowPasswords],
        )));
        $mock = $this->unavailableSearch();
        $mock->shouldReceive('searchReleasesFiltered')->once()->withArgs(function (array $criteria) use ($allowPasswords): bool {
            self::assertSame($allowPasswords, $criteria['password_allow_rar']);
            self::assertTrue($criteria['partial_release_name']);
            self::assertFalse($criteria['try_fuzzy']);

            return true;
        })->andReturn(['ids' => []]);

        self::assertCount(0, (new ReleaseSearchService)->moviesSearch(name: 'Hanuman S07'));
    }

    private function unavailableSearch(): mixed
    {
        $mock = Mockery::mock(SearchService::class, [$this->app]);
        $mock->shouldReceive('isAvailable')->andReturn(false);
        $mock->shouldNotReceive('searchReleasesWithFuzzy');
        $this->app->instance(SearchService::class, $mock);

        return $mock;
    }

    /** @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function release(int $id, string $name, array $overrides = []): array
    {
        return array_replace([
            'id' => $id, 'searchname' => $name, 'guid' => 'partial-'.$id,
            'postdate' => sprintf('2026-10-23 00:%02d:%02d', intdiv($id, 60), $id % 60),
            'adddate' => '2026-10-23 00:00:00', 'categories_id' => 5030,
            'groups_id' => 1, 'size' => $id * 1000, 'passwordstatus' => 0,
        ], $overrides);
    }

    private function createSchema(): void
    {
        Schema::create('root_categories', function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->string('title');
            $table->integer('status')->default(1);
        });
        Schema::create('categories', function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->integer('root_categories_id');
            $table->string('title');
            $table->integer('status')->default(1);
        });
        Schema::create('usenet_groups', function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->string('name');
        });
        foreach (['movieinfo', 'videos'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->integer('id')->primary();
                foreach (['imdbid', 'tmdbid', 'traktid', 'tvdb', 'trakt', 'tvrage', 'tvmaze', 'imdb', 'tmdb'] as $field) {
                    $table->string($field)->nullable();
                }
            });
        }
        Schema::create('tv_episodes', function (Blueprint $table): void {
            $table->integer('id')->primary();
            foreach (['firstaired', 'title', 'series', 'episode'] as $field) {
                $table->string($field)->nullable();
            }
        });
        Schema::create('releases', function (Blueprint $table): void {
            $table->integer('id')->primary();
            foreach (['searchname', 'guid', 'postdate', 'adddate', 'fromname'] as $field) {
                $table->string($field)->nullable();
            }
            foreach (['categories_id', 'groups_id', 'size', 'passwordstatus', 'totalpart', 'grabs', 'comments', 'movieinfo_id', 'videos_id', 'tv_episodes_id'] as $field) {
                $table->integer($field)->default(0);
            }
        });
        DB::table('root_categories')->insert(['id' => 5000, 'title' => 'TV']);
        DB::table('categories')->insert([
            ['id' => 5030, 'root_categories_id' => 5000, 'title' => 'HD'],
            ['id' => 5040, 'root_categories_id' => 5000, 'title' => 'SD'],
        ]);
        DB::table('usenet_groups')->insert(['id' => 1, 'name' => 'alt.binaries.test']);
    }
}
