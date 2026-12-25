<?php

namespace Tests\Feature;

use App\Facades\Search;
use App\Http\Controllers\MovieController;
use App\Models\User;
use App\Services\MovieBrowseService;
use App\Services\Releases\ReleaseBrowseService;
use App\Support\MovieReleaseFilters;
use Dom\HTMLDocument;
use Illuminate\Cache\ArrayStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class MovieCoverReleaseToolsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
        ]);
        DB::purge();

        $browse = Mockery::mock(ReleaseBrowseService::class);
        $browse->shouldReceive('showPasswords')->andReturn('<= 0');
        $this->app->instance(ReleaseBrowseService::class, $browse);
        Search::shouldReceive('isAvailable')->andReturn(false)->byDefault();
        Schema::create('root_categories', function (Blueprint $table): void {
            $table->integer('id')->primary();
        });

        Schema::create('movieinfo', function (Blueprint $table): void {
            $table->id();
            foreach (['imdbid', 'tmdbid', 'traktid', 'title', 'year', 'rating', 'rtrating', 'plot', 'genre', 'director', 'actors', 'cover'] as $column) {
                $table->string($column)->nullable();
            }
        });
        Schema::create('releases', function (Blueprint $table): void {
            $table->id();
            $table->string('imdbid');
            $table->string('guid');
            $table->string('searchname');
            $table->bigInteger('size');
            $table->timestamp('postdate');
            $table->timestamp('adddate');
            $table->integer('categories_id')->default(2030);
            $table->integer('passwordstatus')->default(0);
            $table->integer('haspreview')->default(0);
            $table->integer('jpgstatus')->default(0);
            $table->integer('nfostatus')->default(0);
        });
        $this->createReleaseCategoriesTable();
        Schema::create('video_data', function (Blueprint $table): void {
            $table->unsignedBigInteger('releases_id')->primary();
        });
        DB::table('movieinfo')->insert([
            ['imdbid' => '1234567', 'title' => 'First movie', 'rtrating' => '78%'],
            ['imdbid' => '7654321', 'title' => 'Second movie', 'rtrating' => 'N/A'],
        ]);
        foreach ([1, 2, 3, 4] as $id) {
            DB::table('releases')->insert([
                'id' => $id,
                'imdbid' => $id === 4 ? '7654321' : '1234567',
                'guid' => str_repeat((string) $id, 32),
                'searchname' => 'Movie.Release.'.$id,
                'size' => 1073741824,
                'postdate' => sprintf('2026-10-%02d 12:00:00', 13 - $id),
                'adddate' => '2026-10-12 12:00:00',
                'haspreview' => $id === 1 ? 1 : 0,
                'jpgstatus' => $id <= 2 ? 1 : 0,
                'nfostatus' => $id === 1 ? 1 : 0,
            ]);
        }
        DB::table('video_data')->insert([['releases_id' => 1], ['releases_id' => 2]]);

        $user = User::factory()->make();
        $user->setRelation('roles', collect());
        $this->actingAs($user);
    }

    public function test_movie_release_query_renders_only_available_tools_with_their_modal_identifiers(): void
    {
        $releases = (new MovieBrowseService)->getMovieReleases('1234567', [], MovieReleaseFilters::fromRequest(request()), 1)->items();

        $this->assertSame([1, 2, 3], array_column($releases, 'id'));
        $this->assertReleaseTools($releases[0], ['preview-badge', 'sample-badge', 'mediainfo-badge', 'nfo-badge']);
        $this->assertReleaseTools($releases[1], ['sample-badge', 'mediainfo-badge']);
        $this->assertReleaseTools($releases[2], []);
        $this->assertNull($releases[2]->reid);
    }

    public function test_movie_cards_use_secondary_memberships_for_counts_and_visibility(): void
    {
        DB::table('release_categories')->insert(['releases_id' => 1, 'categories_id' => 2050]);
        $service = new MovieBrowseService;
        $movie = $service->getMovieRange(1, [2050], 0, 10, 'title_asc')->first();
        $this->assertSame(1, (int) $movie->total_releases);
        $this->assertSame([1], array_column($movie->releases, 'id'));
        $visible = $service->getMovieRange(1, [2030], 0, 10, 'title_asc', -1, [2050])->first();
        $this->assertSame(2, (int) $visible->total_releases);
        $this->assertSame([2, 3], array_column($visible->releases, 'id'));
    }

    public function test_movie_cover_range_keeps_top_two_releases_and_loads_their_available_tools(): void
    {
        $movies = (new MovieBrowseService)->getMovieRange(1, [], 0, 10, 'title_asc');

        $this->assertCount(2, $movies);
        $this->assertSame(3, (int) $movies[0]->total_releases);
        $this->assertSame('78%', $movies[0]->rtrating, 'Movie cards need the Rotten Tomatoes score');
        $this->assertSame([1, 2], array_column($movies[0]->releases, 'id'));
        $this->assertReleaseTools($movies[0]->releases[0], ['preview-badge', 'sample-badge', 'mediainfo-badge', 'nfo-badge']);
        $this->assertReleaseTools($movies[0]->releases[1], ['sample-badge', 'mediainfo-badge']);
        $this->assertReleaseTools($movies[1]->releases[0], []);
    }

    public function test_recent_page_counts_all_visible_releases_and_reuses_total_across_pages(): void
    {
        $this->addCopiesOfFirstRelease('2026-10-10 10:00:00');
        DB::table('releases')->where('id', 1)->update(['passwordstatus' => 1]);
        DB::table('releases')->where('id', 2)->update(['categories_id' => 2040]);
        DB::table('releases')->where('id', 3)->update(['postdate' => '2026-10-12 12:00:00']);
        DB::enableQueryLog();
        $service = new MovieBrowseService;
        $first = $service->getMovieRange(1, [], 0, 1, '', -1, [2040])->first();
        $this->assertSame('1234567', $first->imdbid);
        $this->assertSame(2, $first->_totalcount);
        $this->assertSame(2001, (int) $first->total_releases);
        $this->assertSame([3, 2004], array_column($first->releases, 'id'));
        $this->assertArrayNotHasKey('cutoff', $first->getAttributes());
        $this->assertCount(3, DB::getQueryLog());
        $this->assertStringContainsString('EXISTS', DB::getQueryLog()[0]['query']);
        $this->assertStringContainsString('AS cutoff', DB::getQueryLog()[1]['query']);

        // Simulate Redis returning the first page's count as a string.
        $store = Cache::getStore();
        $this->assertInstanceOf(ArrayStore::class, $store);
        $countKey = array_find_key($store->all(), static fn ($entry, $key) => str_starts_with($key, 'movie_count_'));
        $this->assertNotNull($countKey);
        Cache::put($countKey, (string) Cache::get($countKey));

        // The second movie is older than every sampled release.
        DB::flushQueryLog();
        $second = $service->getMovieRange(2, [], 1, 1, '', -1, [2040])->first();
        $this->assertSame('7654321', $second->imdbid);
        $this->assertSame(2, $second->_totalcount);
        $this->assertCount(3, DB::getQueryLog());
        $this->assertStringContainsString('AS cutoff', DB::getQueryLog()[0]['query']);
        $this->assertStringContainsString('COUNT(r.id)', DB::getQueryLog()[1]['query']);
        $this->assertEmpty($service->getMovieRange(3, [], 2, 1, '', -1, [2040]));
    }

    public function test_boundary_tie_forces_full_ranking_and_uses_imdb_id_as_tie_breaker(): void
    {
        $date = '2026-10-12 12:00:00';
        $this->addCopiesOfFirstRelease($date);
        DB::table('releases')->where('id', 4)->update(['postdate' => $date]);
        DB::enableQueryLog();
        $movies = (new MovieBrowseService)->getMovieRange(1, [], 0, 1, '');
        $this->assertSame('1234567', $movies->first()->imdbid);
        $this->assertStringContainsString('AS cutoff', DB::getQueryLog()[1]['query']);
        $this->assertStringContainsString('COUNT(r.id)', DB::getQueryLog()[2]['query']);
    }

    private function addCopiesOfFirstRelease(string $date): void
    {
        $row = (array) DB::table('releases')->where('id', 1)->first();
        unset($row['id']);
        $row['postdate'] = $date;
        foreach (array_chunk(array_fill(0, 2000, $row), 50) as $batch) {
            DB::table('releases')->insert($batch);
        }
    }

    public function test_minimum_rating_and_numeric_order_use_all_visible_matches(): void
    {
        $service = new MovieBrowseService;
        DB::table('movieinfo')->where('imdbid', '1234567')->update(['rating' => '7', 'year' => '2025']);
        DB::table('movieinfo')->where('imdbid', '7654321')->update(['rating' => '10', 'year' => '2024']);
        request()->merge(['rating' => '7']);
        $this->assertSame(['10', '7'], $service->getMovieRange(1, [], 0, 10, 'rating_desc')->pluck('rating')->all());
        request()->merge(['rating' => '8']);
        $this->assertSame(['10'], $service->getMovieRange(1, [], 0, 10, 'rating_asc')->pluck('rating')->all());
        request()->merge(['rating' => '7', 'year' => '2025']);
        $this->assertSame(['7'], $service->getMovieRange(1, [], 0, 10, 'title_asc')->pluck('rating')->all());
        DB::table('movieinfo')->where('imdbid', '1234567')->update(['rating' => 'N/A']);
        request()->merge(['rating' => '1', 'year' => '']);
        $this->assertSame(['10'], $service->getMovieRange(1, [], 0, 10, 'rating_desc')->pluck('rating')->all());
    }

    public function test_category_exclusions_cannot_expand_the_selection_or_reuse_other_visibility(): void
    {
        $service = new MovieBrowseService;
        $this->assertCount(2, $service->getMovieRange(1, [2030], 0, 10, ''));
        $this->assertEmpty($service->getMovieRange(1, [2040], 0, 10, '', -1, [2040]));
        $this->assertEmpty($service->getMovieRange(1, [2030], 0, 10, '', -1, [2030]));
        $this->assertEmpty($service->getMovieRange(1, [], 0, 10, '', -1, [2030]));
    }

    public function test_index_cache_hit_skips_search_and_sql_and_is_separate_from_fallback(): void
    {
        request()->merge(['title' => ' movie ']);
        Search::shouldReceive('isAvailable')->twice()->andReturn(false, true);
        Search::shouldReceive('searchMoviesByFields')->once()->with(['title' => 'movie'], 8000)
            ->andReturn(['imdbids' => ['1234567']]);

        $service = new MovieBrowseService;
        $this->assertCount(2, $service->getMovieRange(1, [], 0, 10, ''));
        $this->assertCount(1, $service->getMovieRange(1, [], 0, 10, ''));
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertCount(1, $service->getMovieRange(1, [], 0, 10, ''));
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_release_filters_apply_before_paging_and_preserve_visibility_and_aliases(): void
    {
        config(['nntmux.items_per_page' => 1]);
        DB::table('releases')->where('id', 1)->update(['searchname' => 'Film.4K.Web.DL', 'size' => 10]);
        DB::table('releases')->where('id', 2)->update(['searchname' => 'Film.2160p.WEBDL', 'size' => 20]);
        DB::table('releases')->where('id', 3)->update(['searchname' => 'Film.2160p.WEB-DL', 'passwordstatus' => 1]);
        $filters = MovieReleaseFilters::fromRequest(Request::create('/movie/1234567', 'GET', [
            'q' => 'film', 'source' => 'web-dl', 'resolution' => '2160p', 'sort' => 'size_desc',
        ]));
        $service = new MovieBrowseService;
        $first = $service->getMovieReleases('1234567', [], $filters, 1);
        $this->assertSame(2, $first->total());
        $this->assertSame([2], array_column($first->items(), 'id'));
        $this->assertStringContainsString('resolution=2160p', $first->url(2));
        $this->assertStringEndsWith('#releases', $first->url(2));
        $this->assertSame([1], array_column($service->getMovieReleases('1234567', [], $filters, 2)->items(), 'id'));
        $this->assertSame(0, $service->getMovieReleases('1234567', [2030], $filters, 1)->total());
        $this->assertSame('2160p WEB-DL', MovieReleaseFilters::quality('Film.4K.Web.DL'));
        $this->assertSame('720p Blu-ray', MovieReleaseFilters::quality('Film.720p.BDRip'));
    }

    public function test_catalog_preserves_category_and_filters_in_links_without_mutating_cached_models(): void
    {
        config(['nntmux.items_per_cover_page' => 1]);
        Schema::create('categories', function (Blueprint $table): void {
            $table->integer('id');
            $table->integer('root_categories_id');
            $table->string('title');
        });
        DB::table('root_categories')->insert(['id' => 2000]);
        DB::table('categories')->insert(['id' => 2030, 'root_categories_id' => 2000, 'title' => 'HD']);
        DB::table('movieinfo')->update(['genre' => 'Drama', 'rating' => '8.1']);
        request()->merge(['genre' => 'Drama', 'rating' => '7', 'ob' => 'title_asc']);
        $controller = $this->app->make(MovieController::class);
        $controller->userdata = auth()->user();
        $controller->userdata->categoryexclusions = [];
        $data = $controller->showMovies(request(), 'HD')->getData();
        $this->assertSame(2, $data['results']->total());
        $link = $data['results']->url(2);
        foreach (['genre=Drama', 'rating=7', 't=2030', 'ob=title_asc', 'page=2'] as $part) {
            $this->assertStringContainsString($part, $link);
        }
        $result = $data['results']->first();
        $html = Blade::render('<x-cover-card type="movies" :result="$result" :leading="true" />', compact('result'));
        $this->assertStringContainsString('fetchpriority="high"', $html);
        $this->assertSame(2, substr_count($html, 'class="download-nzb"'));
        $this->assertSame(2, substr_count($html, 'class="catalog-release-name"'));
        $rows = (new MovieBrowseService)->getMovieRange(1, [2030], 0, 1, 'title_asc');
        $this->assertSame('Drama', $rows->first()->genre);
    }

    public function test_legacy_movie_links_redirect_to_the_canonical_details_page(): void
    {
        $controller = $this->app->make(MovieController::class);
        $response = $controller->showMovies(Request::create('/Movies?imdb=tt0123456'));
        $this->assertSame(route('movie.view', ['imdbid' => '0123456']), $response->getTargetUrl());
    }

    /**
     * @param  list<string>  $availableTools
     */
    private function assertReleaseTools(object $release, array $availableTools): void
    {
        $html = view('browse.partials.release-item', ['release' => $release, 'selectable' => false, 'isMovie' => true])->render();
        $document = HTMLDocument::createFromString('<!doctype html><html><head><title>Movie release</title></head><body>'.$html.'</body></html>');

        $this->assertSame(1, $document->querySelectorAll('.catalog-release-name')->length);
        $this->assertStringEndsWith('/details/'.$release->guid, $document->querySelector('.catalog-format .catalog-release-name')->getAttribute('href'));
        $this->assertStringNotContainsString($release->searchname, $document->querySelector('.catalog-inspect')->textContent);

        foreach (['preview-badge', 'sample-badge', 'mediainfo-badge', 'nfo-badge'] as $tool) {
            $control = $document->querySelector('.'.$tool);
            if (! in_array($tool, $availableTools, true)) {
                $this->assertNull($control);

                continue;
            }

            $this->assertNotNull($control);
            $this->assertSame('button', $control->getAttribute('type'));
            if ($tool === 'mediainfo-badge') {
                $this->assertSame((string) $release->id, $control->getAttribute('data-release-id'));
            } else {
                $this->assertSame($release->guid, $control->getAttribute('data-guid'));
            }
        }
        $this->assertStringEndsWith('/getnzb/'.$release->guid, $document->querySelector('.download-nzb')->getAttribute('href'));
        $this->assertSame($release->guid, $document->querySelector('.add-to-cart')->getAttribute('data-guid'));
        $report = $document->querySelector('.release-inspection-actions > .report-trigger');
        $this->assertNotNull($report);
        $this->assertSame((string) $release->id, $report->getAttribute('data-report-release-id'));
    }
}
