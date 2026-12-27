<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MovieInfo;
use App\Services\ReleaseExtraService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\DB;
use Mockery;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReleaseDetailsViewTest extends TestCase
{
    private string $databasePath;

    public function createApplication(): Application
    {
        $this->databasePath = tempnam(sys_get_temp_dir(), 'release-details-');
        new PDO('sqlite:'.$this->databasePath);

        $app = require __DIR__.'/../../bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, function (Application $app): void {
            $app['config']->set([
                'database.default' => 'sqlite',
                'database.connections.sqlite.database' => $this->databasePath,
                'cache.default' => 'array',
                'session.driver' => 'array',
            ]);
        });
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if (isset($this->databasePath) && is_file($this->databasePath)) {
            unlink($this->databasePath);
        }
    }

    private function release(array $overrides = []): object
    {
        return (object) array_merge([
            'id' => 7,
            'guid' => str_repeat('a', 32),
            'searchname' => 'Pixels.2015.1080p.BluRay.x264-SPARKS',
            'category_name' => 'Movies > HD',
            'size' => 45 * 1024 * 1024,
            'totalpart' => 12,
            'grabs' => 3,
            'postdate' => now()->subDays(3)->toDateTimeString(),
            'adddate' => now()->subDays(2)->toDateTimeString(),
            'group_name' => 'alt.binaries.movies',
            'fromname' => 'poster@example.invalid',
            'imdbid' => null,
        ], $overrides);
    }

    #[Test]
    public function rar_contents_are_separate_from_the_posted_file_list(): void
    {
        DB::statement('CREATE TABLE release_files (releases_id INTEGER, name TEXT, size INTEGER, crc32 TEXT)');
        DB::table('release_files')->insert([
            ['releases_id' => 7, 'name' => 'subtitles/<en>.srt', 'size' => 1024, 'crc32' => ''],
            ['releases_id' => 7, 'name' => 'Movie.mkv', 'size' => 1048576, 'crc32' => '0123abcd'],
            ['releases_id' => 7, 'name' => 'Movie.part01.rar', 'size' => 512, 'crc32' => ''],
            ['releases_id' => 7, 'name' => 'Movie.par2', 'size' => 64, 'crc32' => ''],
            ['releases_id' => 8, 'name' => 'Other.mkv', 'size' => 128, 'crc32' => 'fedcba98'],
        ]);

        $release = $this->release();
        $service = new ReleaseExtraService;
        $rarFiles = $service->getRarContents($release->id, 'Movie');
        $this->assertSame(['Movie.mkv', 'subtitles/<en>.srt'], array_column($rarFiles, 'name'));
        $this->assertSame(['Other.mkv'], array_column($service->getRarContents(8, 'obfuscated'), 'name'));
        $this->assertSame([], $service->getRarContents(8, '"Other.zip" yEnc'));

        $actions = view('details.partials.cover-actions', compact('release', 'rarFiles'))->render();
        $this->assertMatchesRegularExpression('/View files\s*<\/button>\s*<button [^>]*data-viewer-tool="rar"/', $actions);
        $this->assertStringContainsString('data-summary="2 files"', $actions);
        $viewer = view('partials.release-modals', compact('rarFiles'))->render();
        $this->assertStringContainsString('subtitles/&lt;en&gt;.srt', $viewer);
        $this->assertStringContainsString('>1 MB</td>', $viewer);
        $this->assertStringNotContainsString('Movie.part01.rar', $viewer);
    }

    #[Test]
    public function raw_files_volumes_and_missing_listings_do_not_offer_rar_contents(): void
    {
        DB::statement('CREATE TABLE release_files (releases_id INTEGER, name TEXT, size INTEGER, crc32 TEXT)');
        DB::table('release_files')->insert([
            ['releases_id' => 7, 'name' => 'Plain.mkv', 'size' => 512, 'crc32' => ''],
            ['releases_id' => 8, 'name' => 'Movie.r00', 'size' => 1024, 'crc32' => ''],
            ['releases_id' => 8, 'name' => 'Movie.sfv', 'size' => 32, 'crc32' => ''],
            ['releases_id' => 10, 'name' => 'Movie.7z.001', 'size' => 1024, 'crc32' => ''],
            ['releases_id' => 10, 'name' => 'Movie.mkv', 'size' => 1024, 'crc32' => '0123abcd'],
        ]);

        $service = new ReleaseExtraService;
        $this->assertSame([], $service->getRarContents(8, 'Movie.rar'));
        $this->assertSame([], $service->getRarContents(9, 'Missing.part01.rar'));
        $this->assertSame([], $service->getRarContents(10, 'Movie'));
        $this->assertCount(1, $service->getRarContents(7, '"Movie.part01.RAR" yEnc'));

        $release = $this->release(['rarinnerfilecount' => 1]);
        $rarFiles = $service->getRarContents($release->id, '"Plain.mkv" yEnc');
        $actions = view('details.partials.cover-actions', compact('release', 'rarFiles'))->render();
        $this->assertStringContainsString('View files', $actions);
        $this->assertStringNotContainsString('data-viewer-tool="rar"', $actions);
        $this->assertStringNotContainsString('aria-label="RAR contents"', view('partials.release-viewer-modal', compact('rarFiles'))->render());
    }

    #[Test]
    public function the_sidebar_links_category_and_group_and_uses_readable_sizes(): void
    {
        $html = view('details.partials.info-sidebar', ['release' => $this->release(), 'site' => (object) ['dereferrerLink' => '']])->render();

        $this->assertStringContainsString('href="'.url('/browse/Movies/HD').'"', $html);
        $this->assertStringContainsString('href="'.route('group', ['g' => 'alt.binaries.movies']).'"', $html);
        $this->assertStringContainsString('>45 MB</dd>', $html);
        $this->assertStringContainsString('3 days ago', $html);
        $this->assertStringNotContainsString('0.04 GB', $html);

        $movie = view('details.partials.info-sidebar', ['release' => $this->release(['imdbid' => '26657236']), 'site' => (object) ['dereferrerLink' => '']])->render();
        $this->assertStringContainsString('href="https://www.imdb.com/title/tt26657236"', $movie);
        $this->assertMatchesRegularExpression('/>\s*View on IMDb <i/', $movie);
        $this->assertDoesNotMatchRegularExpression('/>\s*tt26657236/', $movie, 'The IMDb id is not shown as link text');
    }

    #[Test]
    public function the_sidebar_shows_the_parent_on_each_category_link(): void
    {
        DB::statement('CREATE TABLE categories (id INTEGER PRIMARY KEY, title TEXT)');
        DB::table('categories')->insert(['id' => Category::MOVIE_HD, 'title' => 'HD']);
        $release = $this->release(['category_name' => 'Movies > WEBDL', 'secondary_category_ids' => (string) Category::MOVIE_HD]);

        $this->view('details.partials.info-sidebar', compact('release'))
            ->assertSeeTextInOrder(['Movies > WEBDL', 'Movies > HD'])
            ->assertSee('/browse/Movies/WEBDL')
            ->assertSee('/browse/Movies/HD');
    }

    #[Test]
    public function movie_releases_link_to_the_local_movie_page_with_the_original_imdb_digits(): void
    {
        $viewer = Mockery::mock(Authenticatable::class);
        $viewer->shouldReceive('hasDirectPermission')->with('view movies')->andReturn(true);
        $viewer->shouldReceive('hasRole')->andReturn(false);
        $this->actingAs($viewer);

        foreach (['2120120', '0001234', '26657236'] as $imdbId) {
            $release = $this->release([
                'category' => (object) ['root_categories_id' => Category::MOVIE_ROOT],
                'imdbid' => $imdbId,
            ]);
            $movie = (new MovieInfo)->forceFill(['title' => 'Example', 'imdbid' => $imdbId]);
            $html = view('details.partials.cover-actions', compact('release', 'movie'))->render();

            $this->assertStringContainsString('href="'.url('/movie/'.$imdbId).'"', $html);
            $this->assertStringContainsString('All movie releases', $html);
        }

        $release->category->root_categories_id = Category::TV_ROOT;
        $this->assertStringNotContainsString('All movie releases', view('details.partials.movie-info', compact('release', 'movie'))->render());
    }

    #[Test]
    public function the_movie_link_requires_an_available_movie_and_movie_access(): void
    {
        $release = $this->release(['category' => (object) ['root_categories_id' => Category::MOVIE_ROOT], 'imdbid' => '2120120']);
        $movie = ['title' => 'Pixels', 'imdbid' => '2120120'];
        $viewer = Mockery::mock(Authenticatable::class);
        $viewer->shouldReceive('hasDirectPermission')->with('view movies')->once()->andReturn(false);
        $this->actingAs($viewer);

        foreach ([$movie, null, ['imdbid' => '0000000'], ['imdbid' => 'invalid/123']] as $metadata) {
            $html = view('details.partials.movie-info', ['release' => $release, 'movie' => $metadata])->render();
            $this->assertStringNotContainsString('All movie releases', $html);
        }
    }

    #[Test]
    public function similar_releases_are_listed_with_download_buttons(): void
    {
        $similars = [];
        foreach (range(1, 10) as $index) {
            $similars[] = $this->release(['guid' => str_pad((string) $index, 32, 'b'), 'searchname' => "Pixels.2015.Release.{$index}"]);
        }

        $html = view('details.partials.similar-releases', ['similars' => $similars, 'searchname' => 'Pixels 2015'])->render();

        $this->assertSame(8, substr_count($html, 'href="'.url('/details/')), 'At most eight similar releases are shown');
        $this->assertStringContainsString('See all 10', $html);
        $this->assertStringContainsString('aria-label="Download Pixels.2015.Release.1"', $html);
        $this->assertSame('', trim(view('details.partials.similar-releases', ['similars' => []])->render()));
    }

    #[Test]
    public function releases_without_artwork_skip_the_placeholder_cover(): void
    {
        $html = view('details.partials.cover-actions', ['release' => $this->release(), 'totalReportCount' => 0, 'failed' => 0])->render();

        $this->assertStringNotContainsString('detail-cover-image', $html);
        $this->assertStringContainsString('Add to basket', $html);
        $this->assertStringNotContainsString('<h2', $html, 'The release name is the page heading, not repeated here');

        $page = (string) file_get_contents(resource_path('views/details/index.blade.php'));
        $this->assertStringContainsString(':title="$release->searchname"', $page);
        $this->assertStringContainsString("@include('details.partials.similar-releases')", $page);
    }

    #[Test]
    public function missing_thumbnails_do_not_open_placeholder_images(): void
    {
        $release = $this->release(['guid' => 'missing-thumbnail-fixture', 'haspreview' => 1, 'jpgstatus' => 1]);

        $this->assertSame('', trim(view('details.partials.preview-images', compact('release'))->render()));
    }

    #[Test]
    public function media_information_is_hidden_when_the_release_has_none(): void
    {
        $emptySubtitles = (object) ['subs' => null];
        $blankVideo = ['containerformat' => '', 'videocodec' => null, 'videowidth' => 0];

        $none = view('details.partials.media-metadata', ['reVideo' => $blankVideo, 'reAudio' => [], 'reSubs' => $emptySubtitles])->render();
        $this->assertStringNotContainsString('Media Information', $none);

        $subtitlesOnly = view('details.partials.media-metadata', ['reVideo' => false, 'reAudio' => [['audioformat' => '']], 'reSubs' => (object) ['subs' => 'English, German']])->render();
        $this->assertStringContainsString('Media Information', $subtitlesOnly);
        $this->assertStringContainsString('<span class="movie-meta-chip text-xs">German</span>', $subtitlesOnly);
        $this->assertStringNotContainsString('Video Details', $subtitlesOnly);
        $this->assertStringNotContainsString('Audio Details', $subtitlesOnly);

        $audio = view('details.partials.media-metadata', ['reVideo' => $blankVideo, 'reAudio' => [['audioformat' => 'AAC', 'audiochannels' => 2]], 'reSubs' => $emptySubtitles])->render();
        $this->assertStringContainsString('Audio Details', $audio);
        $this->assertStringNotContainsString('Video Details', $audio);
        $this->assertStringNotContainsString('Subtitles', $audio);
    }

    #[Test]
    public function media_details_are_summarised_on_single_lines(): void
    {
        $html = view('details.partials.media-metadata', [
            'reVideo' => ['containerformat' => 'Matroska', 'videoformat' => 'HEVC', 'videowidth' => 1920, 'videoheight' => 1080, 'videoframerate' => '23.976'],
            'reAudio' => [
                ['audioformat' => 'E-AC-3', 'audiochannels' => 6, 'audiobitrate' => '640 kb/s', 'audiolanguage' => 'English', 'audiosamplerate' => '48.0 kHz'],
                ['audioformat' => 'AAC', 'audiolanguage' => 'Hindi', 'audiosamplerate' => '48000'],
            ],
            'reSubs' => (object) ['subs' => implode(', ', ['English', 'English', 'Arabic', 'Czech', 'Danish', 'German', 'Greek', 'Spanish', 'Finnish', 'French', 'Hebrew', 'Hindi', 'Croatian', 'Italian'])],
        ])->render();

        $this->assertStringContainsString('Matroska · HEVC · 1920×1080 · 23.976 fps', $html);
        $this->assertStringContainsString('<li>English · E-AC-3 · 6 ch · 640 kb/s · 48.0 kHz</li>', $html);
        $this->assertStringContainsString('<li>Hindi · AAC · 48000 Hz</li>', $html);
        $this->assertStringNotContainsString('kHz Hz', $html);
        $this->assertSame(1, substr_count($html, '>English</span>'), 'Duplicate subtitle languages are listed once');
        $this->assertStringContainsString('(13)', $html);
        $this->assertStringContainsString('+1 more', $html);
    }

    #[Test]
    public function metadata_panels_share_a_two_column_grid_and_trailers_open_in_a_new_tab(): void
    {
        $page = (string) file_get_contents(resource_path('views/details/index.blade.php'));
        $this->assertStringContainsString('<div class="detail-info-grid">', $page);
        $this->assertStringNotContainsString("@include('details.partials.preview-images')", $page, 'Thumbnails live next to the cover');
        $this->assertStringContainsString("@include('details.partials.preview-images')", (string) file_get_contents(resource_path('views/details/partials/cover-actions.blade.php')));

        $movie = (new MovieInfo)->forceFill(['title' => 'Pixels', 'year' => '2015', 'genre' => 'Action', 'trailer_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ']);
        $html = view('details.partials.movie-info', ['movie' => $movie, 'site' => (object) ['dereferrerLink' => '']])->render();
        $this->assertMatchesRegularExpression('#<a href="https://www\.youtube\.com/watch\?v=dQw4w9WgXcQ" target="_blank" rel="noopener noreferrer"[^>]*>.*Watch trailer\s*</a>#s', $html);
        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertMatchesRegularExpression('/<dt[^>]*>Genre<\/dt>\s*<dd[^>]*>Action<\/dd>/', $html);
    }
}
