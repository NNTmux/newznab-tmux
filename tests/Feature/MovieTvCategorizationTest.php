<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ConfigurationDomain;
use App\Models\Category;
use App\Services\Categorization\CategorizationService;
use App\Services\Categorization\SecondaryCategories;
use App\Services\NameFixing\Extractors\ObfuscatedSubjectExtractor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ConfigurationTestBuilder;
use Tests\TestCase;

final class MovieTvCategorizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        ConfigurationTestBuilder::update(ConfigurationDomain::Ingestion, ['categorize_web_dl' => true, 'categorize_foreign' => true]);
        DB::statement('CREATE TABLE usenet_groups (id INTEGER PRIMARY KEY, name TEXT)');
        DB::table('usenet_groups')->insert([
            ['id' => 1, 'name' => 'alt.binaries.misc'],
            ['id' => 2, 'name' => 'alt.binaries.movies'],
            ['id' => 3, 'name' => 'alt.binaries.hdtv.x264'],
            ['id' => 4, 'name' => 'alt.binaries.newznzb.echo'],
        ]);
    }

    /** @return iterable<string,array{string,int,list<int>}> */
    public static function releases(): iterable
    {
        yield 'HDR encode' => ['Hostel.2005.1080p.BluRay.DoVi.HDR10.x265-GeneMige', 2040, [2060, 2090]];
        yield 'UHD source' => ['True.Lies-1994-1080p.UHD.BluRay.OPUS.7.1.SDR.AV1-WhiskeyJack', 2040, [2060]];
        yield 'SD encode' => ['Lorne.2026.480p.BluRay.x264-GANJADOOD', 2030, [2060]];
        yield 'tour prefix' => ['The.Tournament.1974.SP.576p.JPN.BluRay.AC.2.0.x264-DIBG', 2030, [2060]];
        yield 'music tour' => ['Artist.World.Tour.2025.1080p.BluRay.x264', 3020, []];
        yield 'SD film' => ['The.Hurricane.1972.SP.576p.GBR.BluRay.AC.2.0.x264-DIBG', 2030, [2060]];
        yield 'UHD episode' => ['Tulsa.King.S04E03.2160p.PMTP.WEB-DL.H.265', 5045, [5010]];
        yield 'UHD season' => ['The.Sopranos.Season.4.UHD.BluRay.2160p.HEVC', 5045, []];
        yield 'four digit episode' => ['Detective.Conan.S01E1225.1080p.NF.WEB-DL.AAC2.0.H.264-VARYG', 5010, [5040]];
        yield 'separated episode' => ['Le.Bureau.Des.Legendes.S01.EP06.VOF.1080i.Bluray.Remux.AVC-ONLY', 5040, []];
        yield 'real extras' => ['Show.S01.Extras.1080p.BluRay', 5999, []];
        yield 'SD episode' => ['Show.S01.E.03.540p.BluRay.x264', 5030, []];
        yield 'WEB shorthand' => ['The.Advent.Calendar.S01E21.1080p.WEB.H264-CBFM', 5040, []];
        yield 'WEB hyphens' => ['Show.S02E01.1080p-WEB-H265-GRP', 5040, []];
        yield 'movie shorthand' => ['Wedding.Season.2022.HDR.2160p.WEB.h265-BETTY', 2045, []];
        yield 'explicit WEBRip' => ['Show.S01E01.1080p.WEBRip.x265', 5010, [5040, 5090]];
        yield 'secondary resolution' => ['Film.2026.1080p.UHD.BluRay.x265-Tigole', 2090, [2040, 2060]];
        yield 'ambiguous' => ['Film.2026.1080p.2160p.BluRay.x264', 2999, []];
        yield 'apostrophes' => ["L'amore.e.cieco.Italia.S01E02.It's.Always.Been.You.1080p.NF.WEB-DL.H.264-playWEB", 5010, [5040]];
        yield 'episode range' => ["Doc.McStuffins.S02E11-E12.Leilani's.Lu'au.1080p.DSNP.WEB-DL", 5010, [5040]];
        yield 'documentary' => ['Show.S02E12.Documentary.1080p.WEB-DL', 5080, []];
        yield 'foreign' => ['Show.S01E01.German.1080p.WEB-DL', 5020, []];
    }

    /** @param list<int> $secondary */
    #[DataProvider('releases')]
    public function test_pipeline_and_membership_agree(string $raw, int $primary, array $secondary): void
    {
        $service = new CategorizationService;
        foreach ([$raw, (new ObfuscatedSubjectExtractor)->extract($raw) ?? $raw] as $name) {
            $result = $service->determineCategory(1, $name, debug: true);
            self::assertSame($primary, $result['categories_id'], $result['debug']['matched_by']);
            self::assertSame($secondary, SecondaryCategories::resolve($primary, $name, true));
        }
    }

    public function test_web_can_be_disabled_without_losing_resolution(): void
    {
        ConfigurationTestBuilder::update(ConfigurationDomain::Ingestion, ['categorize_web_dl' => false]);
        $service = new CategorizationService;
        self::assertSame(5030, $service->determineCategory(1, 'Show.S02E12.360p.WEB-DL')['categories_id']);
        self::assertSame(2040, $service->determineCategory(1, 'Film.2026.720p.WEBRip')['categories_id']);
    }

    /** @return iterable<string,array{string}> */
    public static function animeEpisodes(): iterable
    {
        yield 'episode 02 WEBRip' => ['[Erai-raws] Star Gate - 02 (CA) [1080p CR WEBRip HEVC AAC][MultiSub][35994262]'];
        yield 'episode 01 WEBRip' => ['[Erai-raws] Star Gate - 01 (CA) [1080p CR WEBRip HEVC AAC][MultiSub][79E59AE4]'];
        yield 'episode 02 WEB-DL' => ['[Erai-raws] Star Gate - 02 (CA) [720p CR WEB-DL AVC AAC][MultiSub][2DCA3FA3]'];
    }

    #[DataProvider('animeEpisodes')]
    public function test_anime_episodes_survive_subject_cleanup_and_movie_settings(string $raw): void
    {
        $clean = (new ObfuscatedSubjectExtractor)->extract($raw);
        self::assertNotNull($clean);
        foreach ([true, false] as $foreign) {
            foreach ([true, false] as $web) {
                ConfigurationTestBuilder::update(ConfigurationDomain::Ingestion, ['categorize_foreign' => $foreign, 'categorize_web_dl' => $web]);
                $service = new CategorizationService;
                foreach ([$raw, $clean] as $name) {
                    $result = $service->determineCategory(4, $name, debug: true);
                    self::assertSame(Category::TV_ANIME, $result['categories_id'], $result['debug']['matched_by']);
                    self::assertSame([], SecondaryCategories::resolve($result['categories_id'], $name, $web));
                    self::assertSame(Category::TV_ANIME, $service->determineImportedCategory(Category::MOVIE_WEBDL, 4, $name, '', ''));
                }
            }
        }
    }

    public function test_fansub_prefix_supplies_episode_evidence_without_a_checksum(): void
    {
        $service = new CategorizationService;
        foreach ([
            '[SubsPlease] Example Show - 123 (1080p)',
            '[New-raws] Example.Show.-.02v2.[720p WEB-DL]',
            '[Erai-raws] Example Show S01E02 [1080p WEBRip]',
        ] as $name) {
            self::assertSame(Category::TV_ANIME, $service->determineCategory(4, $name)['categories_id'], $name);
            self::assertSame(Category::TV_ANIME, $service->determineImportedCategory(Category::MOVIE_HD, 2, $name, '', ''), $name);
            self::assertSame(Category::MOVIE_FOREIGN, $service->determineImportedCategory(Category::MOVIE_FOREIGN, 2, $name, '', ''), $name);
        }
    }

    public function test_movie_tags_and_numbers_alone_are_not_anime_episodes(): void
    {
        $service = new CategorizationService;
        foreach ([
            '[Uploader] Film - 02 [1080p WEB-DL][ABCDEF12]' => Category::MOVIE_WEBDL,
            'Film - 02 [1080p WEBRip HEVC AAC][MultiSub]' => Category::MOVIE_FOREIGN,
            '[Erai-raws] Film - 2026 [1080p WEB-DL][MultiSub][ABCDEF12]' => Category::MOVIE_FOREIGN,
            '[Uploader] Film 2 (2026) [1080p WEBRip][MultiSub][ABCDEF12]' => Category::MOVIE_FOREIGN,
            'Film - 02 (2026) [1080p WEBRip][MultiSub][ABCDEF12]' => Category::MOVIE_FOREIGN,
            '[Erai-raws] Film - 02 (2026) [1080p WEBRip][MultiSub][ABCDEF12]' => Category::MOVIE_FOREIGN,
        ] as $name => $expected) {
            self::assertSame($expected, $service->determineCategory(4, $name)['categories_id'], $name);
            self::assertSame(Category::MOVIE_HD, $service->determineImportedCategory(Category::MOVIE_HD, 2, $name, '', ''), $name);
        }
    }

    public function test_only_an_exact_unique_local_film_breaks_an_hdtv_tie(): void
    {
        DB::statement('CREATE TABLE movieinfo (id INTEGER PRIMARY KEY, title TEXT, year INTEGER, type TEXT)');
        $movie = ['title' => 'The Lone Gun', 'year' => 1954, 'type' => 'Movie'];
        $service = new CategorizationService;
        $name = 'The.Lone.Gun.1954.1080p.HDTV.H264-CBFM';
        self::assertSame(Category::TV_HD, $service->determineCategory(3, $name)['categories_id']);
        DB::table('movieinfo')->insert($movie);
        self::assertSame(Category::MOVIE_HD, $service->determineCategory(3, $name)['categories_id']);
        self::assertSame(Category::TV_HD, $service->determineCategory(3, str_replace('1954', '1955', $name))['categories_id']);
        DB::table('movieinfo')->insert($movie);
        self::assertSame(Category::TV_HD, $service->determineCategory(3, $name)['categories_id']);
    }

    public function test_mixed_hdtv_group_does_not_turn_web_films_into_tv_episodes(): void
    {
        $service = new CategorizationService;
        self::assertSame(2045, $service->determineCategory(3, 'Ibiza.2018.HDR.2160p.WEB.h265-BETTY')['categories_id']);
        self::assertSame(2040, $service->determineCategory(3, 'The.Mirror.2007.720p.WEB.H264-AFO')['categories_id']);
        self::assertSame(2045, $service->determineCategory(1, 'Eloa.the.Hostage.Live.on.TV.2025.HDR.2160p.WEB.H.265-BETTY')['categories_id']);
        self::assertSame(5045, $service->determineCategory(3, 'Show.2025.S01E02.2160p.WEB.H265')['categories_id']);
        self::assertSame(5040, $service->determineCategory(3, 'Show.Christmas.Special.2025.1080p.WEB.H264')['categories_id']);
    }

    public function test_hdtv_specials_and_episodes_never_require_a_movie_lookup(): void
    {
        $service = new CategorizationService;
        foreach (['Ludwig.Christmas.Special.2026', 'Show.S01E01.2025', 'Show.S02.2024', 'Daily.Show.2026.12.12'] as $title) {
            self::assertSame(Category::TV_HD, $service->determineCategory(3, $title.'.1080p.HDTV.H264-GRP')['categories_id']);
        }
    }

    public function test_imports_only_override_clear_technical_conflicts(): void
    {
        $service = new CategorizationService;
        foreach ([
            [2040, 'Detective.Conan.S01E1225.1080p.WEB-DL', 5010],
            [2040, 'Show.S01.EP06.1080i.BluRay', 5040],
            [5040, 'Tulsa.King.S04E03.2160p.WEB-DL', 5045],
            [2045, 'True.Lies.1994.1080p.UHD.BluRay', 2040],
            [2040, 'Film.2026.480p.BluRay.x264', 2030],
            [2040, 'Film.2026.1080p.2160p.BluRay', 2040],
            [2060, 'Film.2026.1080p.BluRay', 2060],
            [2010, 'Show.S01E01.1080p.WEB-DL', 2010],
            [5070, 'Show.S01E01.1080p.WEB-DL', 5070],
            [null, 'Film.2026.1080p.WEB-DL', 2080],
        ] as [$category, $name, $expected]) {
            self::assertSame($expected, $service->determineImportedCategory($category, 2, $name, '', ''), $name);
        }
    }

    public function test_ambiguous_import_is_reported_and_keeps_its_supplied_parent(): void
    {
        config(['nntmux.categorization.log' => true]);
        Log::spy();
        $name = 'The.Avengers.2012.1080p.DSNP.WEB-DL.H.265';
        self::assertSame(5040, (new CategorizationService)->determineImportedCategory(5040, 1, $name, '', ''));
        Log::shouldHaveReceived('info')->once()->with('categorization.nzb_category_conflict', \Mockery::on(
            static fn (array $data): bool => $data['supplied'] === 5040 && $data['detected'] === 2080 && $data['chosen'] === 5040
        ));
    }
}
