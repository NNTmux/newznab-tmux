<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\ReleaseNameFixed;
use App\Facades\Search;
use App\Listeners\RecategorizeReleaseAfterNameFix;
use App\Models\Category;
use App\Services\Categorization\CategorizationPipeline;
use App\Services\Categorization\CategorizationService;
use App\Services\Categorization\Categorizers\MiscCategorizer;
use App\Services\Categorization\MiscReview;
use App\Services\Categorization\ReleaseContext;
use App\Services\Releases\ReleaseBrowseService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ConfigurationTestBuilder;
use Tests\TestCase;

final class RepairMiscTest extends TestCase
{
    private const string GUID = '46a1504e-8206-4b86-bdf7-f80db30b98f6';

    private const string ADULT = 'alt.binaries.erotica.erotica';

    protected function setUp(): void
    {
        parent::setUp();
        ConfigurationTestBuilder::installDefaults();
        DB::statement('CREATE TABLE usenet_groups (id INTEGER PRIMARY KEY, name TEXT)');
        DB::statement('CREATE TABLE release_files (releases_id INTEGER, name TEXT)');
        DB::statement('CREATE TABLE releases (id INTEGER PRIMARY KEY, guid TEXT, name TEXT, searchname TEXT, fromname TEXT, categories_id INTEGER, groups_id INTEGER, iscategorized INTEGER DEFAULT 1, isrenamed INTEGER DEFAULT 1, predb_id INTEGER DEFAULT 42, movieinfo_id INTEGER DEFAULT 123, additional_pp_claim_token TEXT, additional_pp_claimed_at TEXT, passwordstatus INTEGER DEFAULT 0, rarinnerfilecount INTEGER DEFAULT 0, size, postdate, adddate, totalpart, grabs, comments, nzbstatus, nfostatus, haspreview, jpgstatus, videos_id, tv_episodes_id, imdbid, anidbid)');
        $this->createReleaseCategoriesTable();
        DB::statement('CREATE TABLE categories (id, title, root_categories_id)');
        DB::statement('CREATE TABLE root_categories (id, title)');
        DB::statement('CREATE TABLE movieinfo (id, tmdbid, traktid)');
        DB::statement('CREATE TABLE videos (id, tvdb, tvmaze, tvrage, trakt, imdb, tmdb)');
        DB::statement('CREATE TABLE tv_episodes (id, title, series, episode, firstaired)');
        DB::statement('CREATE TABLE release_nfos (releases_id)');
        DB::statement('CREATE TABLE video_data (releases_id, containerformat, videoformat, videocodec, videowidth, videoheight)');
        DB::statement('CREATE TABLE media_infos (id, releases_id, movie_name, file_name, unique_id)');
        DB::statement('CREATE TABLE audio_data (releases_id, audioformat, audiochannels, audiolanguage)');
        DB::statement('CREATE TABLE release_subtitles (releases_id, subslanguage)');
        DB::table('usenet_groups')->insert([['id' => 1, 'name' => self::ADULT], ['id' => 2, 'name' => 'alt.binaries.misc']]);
    }

    private function release(int $id, string $name = 'MN.032.404p', int $category = 20, int $group = 1): void
    {
        DB::table('releases')->insert(['id' => $id, 'guid' => $id === 1 ? self::GUID : "release-$id", 'name' => '[1/5] - "'.$name.'.par2" yEnc',
            'searchname' => $name, 'categories_id' => $category, 'groups_id' => $group]);
        DB::table('release_files')->insert(['releases_id' => $id, 'name' => $name.'.mp4']);
    }

    public function test_jav_codes_survive_both_forms_and_supplied_misc_categories(): void
    {
        $service = app(CategorizationService::class);
        $names = ['T38.074.1080p', 'T28.385.1080p', 'SONE.481.JA0.12.2.LTX.1080p', 'MIDV.502_LTX_4K60FPS.2160p', 'FJIN.136.JA0.11.3.LTX.1080p'];
        foreach ([396, 400, 404, 406, 432, 450, 540, 1088] as $height) {
            $names[] = "MN.032.{$height}p";
        }
        foreach ($names as $name) {
            foreach ([$name, str_replace(['.', '_'], ' ', $name)] as $form) {
                self::assertFalse((new MiscCategorizer)->categorize(new ReleaseContext($form, 1, self::ADULT))->isSuccessful(), $form);
                foreach ([10, 20] as $category) {
                    self::assertSame(Category::XXX_JAV, $service->determineImportedCategory($category, 1, $form, null, ''), $form);
                }
            }
        }
        self::assertSame(Category::OTHER_MISC, $service->determineCategory(2, 'MN.032.404p')['categories_id']);
        self::assertSame(Category::XXX_JAV, $service->determineCategory(2, 'SONE.481.JA0.12.2.LTX.1080p')['categories_id']);
        foreach (['MN.2024.404p', 'WUNF.203.2016-12-03.1080p', 'VGhpc0lzTm90QVNob3dOYW1lMTIzNDU2Nzg5MA=='] as $name) {
            self::assertNotSame(Category::XXX_JAV, $service->determineCategory(1, $name)['categories_id']);
        }
    }

    public function test_previews_then_updates_only_the_requested_guid_once(): void
    {
        $this->release(1);
        $this->release(2);
        $this->release(3, category: 6040);
        $version = ReleaseBrowseService::getCacheVersion();
        Search::shouldReceive('bulkInsertReleases')->once()->withArgs(static fn (array $docs): bool => count($docs) === 1 && $docs[0]['id'] === 1 && $docs[0]['categories_id'] === 6048
            && $docs[0]['filename'] === 'MN.032.404p.mp4')->andReturn(['success' => 1, 'errors' => 0]);
        $options = ['--guid' => self::GUID];
        $this->artisan('releases:repair-misc', $options)->expectsOutputToContain('20 -> 6048 / jav_code_adult_group')->assertSuccessful();
        self::assertSame($version, ReleaseBrowseService::getCacheVersion());
        $this->assertDatabaseHas('releases', ['id' => 1, 'categories_id' => 20]);
        $options['--execute'] = true;
        $this->artisan('releases:repair-misc', $options)->assertSuccessful();
        self::assertGreaterThan($version, ReleaseBrowseService::getCacheVersion());
        $this->assertDatabaseHas('releases', ['id' => 1, 'categories_id' => 6048, 'searchname' => 'MN.032.404p', 'predb_id' => 42, 'movieinfo_id' => 123, 'isrenamed' => 1]);
        $this->assertDatabaseHas('releases', ['id' => 2, 'categories_id' => 20]);
        $this->artisan('releases:repair-misc', $options)->expectsOutputToContain('Inspected 0')->assertSuccessful();
    }

    public function test_skips_processing_claims_and_changed_files_and_names_between_review_and_write(): void
    {
        foreach (range(1, 5) as $id) {
            $this->release($id);
        }
        DB::table('releases')->where('id', 1)->update(['additional_pp_claim_token' => 'token']);
        DB::table('releases')->where('id', 2)->update(['passwordstatus' => 1]);
        DB::table('releases')->where('id', 3)->update(['rarinnerfilecount' => 2]);
        $changed = false;
        DB::listen(static function (QueryExecuted $event) use (&$changed): void {
            if (! $changed && str_contains($event->sql, 'from "release_files"')) {
                $changed = true;
                DB::table('release_files')->where('releases_id', 4)->update(['name' => 'different.mkv']);
                DB::table('releases')->where('id', 5)->update(['searchname' => 'Edited']);
            }
        });
        Search::shouldReceive('bulkInsertReleases')->never();
        $this->artisan('releases:repair-misc', ['--execute' => true])->expectsOutputToContain('skipped 5')->assertSuccessful();
        self::assertSame(5, DB::table('releases')->where('categories_id', 20)->count());
    }

    public function test_filters_batches_limits_and_syncs_secondary_categories(): void
    {
        $this->release(1);
        foreach ([2, 3, 4] as $id) {
            $this->release($id, 'Example.S01E01.1080p.x265', 10, 2);
        }
        $this->release(5, category: 6040);
        Search::shouldReceive('bulkInsertReleases')->twice()->andReturn(['success' => 1, 'errors' => 0]);
        $this->artisan('releases:repair-misc', ['--category' => '10', '--execute' => true, '--limit' => 2, '--batch' => 1])->expectsOutputToContain('updated 2')->assertSuccessful();
        $this->assertDatabaseHas('releases', ['id' => 2, 'categories_id' => 10]);
        $this->assertDatabaseHas('releases', ['id' => 5, 'categories_id' => 6040]);
        $this->assertDatabaseHas('release_categories', ['releases_id' => 4, 'categories_id' => Category::TV_X265]);
        foreach ([['--category' => '0'], ['--limit' => 0], ['--batch' => 1001], ['--guid' => '']] as $bad) {
            $this->artisan('releases:repair-misc', $bad + ['--execute' => true])->assertExitCode(2);
        }
    }

    public function test_season_pack_is_previewed_then_applied_as_a_whole(): void
    {
        $season = 'Sherlock-S04-1080p-NF-WEBDL-H264-EAC3-GP-TV-NLSubs';
        $this->release(1, $season, 20, 2);
        DB::table('release_files')->delete();
        foreach (['Sherlock-S04E01-First-1080p.mkv', 'Sherlock-S04E03-Last-1080p.mkv', 'sample.mkv'] as $file) {
            DB::table('release_files')->insert(['releases_id' => 1, 'name' => $season.'/'.$file]);
        }
        $this->artisan('releases:repair-misc', ['--details' => true])->expectsOutputToContain('Matching season episodes')->assertSuccessful();
        $this->assertDatabaseHas('releases', ['id' => 1, 'categories_id' => 20]);
        Search::shouldReceive('bulkInsertReleases')->once()->andReturn(['success' => 1, 'errors' => 0]);
        $this->artisan('releases:repair-misc', ['--execute' => true])->assertSuccessful();
        $release = DB::table('releases')->first();
        self::assertContains((int) $release->categories_id, Category::TV_GROUP);
        self::assertSame($season, $release->searchname);
    }

    public function test_garbled_name_needs_both_movie_subject_and_matching_file(): void
    {
        $pipeline = app(CategorizationPipeline::class);
        $file = 'In.The.Heart.Of.The.Sea.2015.1080p.AMZN.WEB-DL.H264-GPRS';
        $title = 'testtwhwhh rywhwyhwyrh';
        $movie = MiscReview::inspect($pipeline, $title, 2, '', [$file.'.mkv'], $file.'.par2 yEnc');
        self::assertContains($movie->category, Category::MOVIES_GROUP);
        self::assertNull(MiscReview::inspect($pipeline, $title, 2, '', [$file.'.mkv'], 'Other.par2 yEnc')->category);
    }

    public function test_compact_codes_are_restricted_to_adult_groups_and_video_heights(): void
    {
        $service = app(CategorizationService::class);
        foreach (['SMA528.450p', 'TBL021.420p', 'IRO.65.1088p', 'hnd489.1080p'] as $name) {
            foreach ([$name, str_replace('.', ' ', $name)] as $form) {
                self::assertSame(Category::XXX_JAV, $service->determineImportedCategory(20, 1, $form, null, ''), $form);
                self::assertNotSame(Category::XXX_JAV, $service->determineCategory(2, $form)['categories_id']);
            }
        }
        foreach (['IMG123.720p', 'SMA528', 'CAM.65.1080p', 'SMA2025.1080p', 'SMA528.100p'] as $name) {
            self::assertNotSame(Category::XXX_JAV, $service->determineCategory(1, $name)['categories_id'], $name);
        }
    }

    public function test_reports_index_failure_after_commit(): void
    {
        $this->release(1);
        Search::shouldReceive('bulkInsertReleases')->once()->andReturn(['success' => 0, 'errors' => 0]);
        $this->artisan('releases:repair-misc', ['--execute' => true])->expectsOutputToContain('Categories saved, search refresh failed')->assertFailed();
        $this->assertDatabaseHas('releases', ['id' => 1, 'categories_id' => 6048]);
    }

    public function test_rename_considers_stored_video(): void
    {
        $this->release(1, 'Lady in the Lake (1946) NLsub', 10, 2);
        app(RecategorizeReleaseAfterNameFix::class)->handle(new ReleaseNameFixed(1, 'Old', 'Lady in the Lake (1946) NLsub', 10, 2));
        $this->assertDatabaseHas('releases', ['id' => 1, 'categories_id' => Category::MOVIE_OTHER]);
    }

    /** @return iterable<string,array{string,list<string>,?int,3?:string}> */
    public static function cases(): iterable
    {
        yield 'season mixed shows' => ['Example-S04-1080p-WEBDL-H264', ['Example.S04E01.mkv', 'Another.S04E02.mkv'], null];
        yield 'season mismatch' => ['Example-S04-1080p-WEBDL-H264', ['Example.S04E01.mkv', 'Example.S03E02.mkv'], null];
        yield 'same episode twice' => ['Example-S04-1080p-WEBDL-H264', ['Example.S04E01.mkv', 'Example.S04E01.mp4'], null];
        yield 'season conflicting quality' => ['Example-S04-1080p-WEBDL-H264', ['Example.S04E01.mkv', 'Example.S04E02.2160p.mkv'], null];
        yield 'season mixed media' => ['Example-S04-1080p-WEBDL-H264', ['Example.S04E01.mkv', 'Example.S04E02.mkv', 'setup.exe'], null];
        yield 'studio' => ['Shoplyfter - Example Name', ['Shoplyfter - Example Name.mp4'], Category::XXX_OTHER, self::ADULT];
        yield 'numbered adult clip' => ['n0264.1080p', ['n0264.1080p.mp4'], Category::XXX_HD, self::ADULT];
        yield 'numbered clip outside group' => ['n0264.1080p', ['n0264.1080p.mp4'], null];
        yield 'unverified adult clip' => ['n0264.1080p', [], null, self::ADULT];
        yield 'VR' => ['Example4K.3840p_VR', ['Example4K.3840p_VR.mp4'], Category::XXX_VR, self::ADULT];
        yield 'opaque' => ['dc49bb14239a61ba9230a53b021da0ea', ['dc49bb14239a61ba9230a53b021da0ea.mkv'], null];
        yield 'opaque adult' => ['dc49bb14239a61ba9230a53b021da0ea.1080p', ['dc49bb14239a61ba9230a53b021da0ea.1080p.mp4'], null, self::ADULT];
        yield 'short movie' => ['Musk.2026.1080p.x264-MP4', ['Musk.2026.1080p.x264-MP4.mp4'], Category::MOVIE_HD];
        yield 'compact UHD' => ['watchable-runner2026-2160', ['watchable-runner2026-2160.mkv'], Category::MOVIE_UHD];
        yield 'unverified UHD' => ['watchable-runner2026-2160', ['different.mkv'], null];
        yield 'collection' => ['Dirty Harry - 5 films - mp4 - dutch subs', [], Category::MOVIE_OTHER];
        yield 'DVD' => ['T-34 2018 NL subs', ['film/VIDEO_TS/VIDEO_TS.IFO', 'film/VIDEO_TS/VTS_01_1.VOB', 'Adult advertisement.url'], Category::MOVIE_DVD];
        yield 'incomplete DVD' => ['T-34 2018 NL subs', ['film/VIDEO_TS/VIDEO_TS.IFO'], null];
        yield 'sports' => ['Formule1.2026.Grand.Prix.Kwalificatie.1080p', ['Formule1.2026.Grand.Prix.Kwalificatie.1080p.mkv'], null];
        yield 'film' => ['Because of the Cats (1973) NLsub', ['Because of the Cats (1973) NLsub.mkv', 'trailer.mp4', 'cover.jpg', 'sub.srt'], 2999];
        yield 'year only' => ['Film (1973)', ['Film (1973).mkv'], null];
        yield 'different film' => ['Film (1973) NLsub', ['Other (1973).mkv'], null];
        yield 'extra installer' => ['Film (1973) NLsub', ['Film (1973).mkv', 'setup.exe'], null];
        yield 'two videos' => ['Film (1973) NLsub', ['Film (1973).mkv', 'Other.mkv'], null];
        yield 'localized episode' => ['Out There (miniserie) 1080p NL subs - Aflevering 4', ['Out There - Aflevering 4.mkv'], 5040];
        yield 'german' => ['Der Promihof Folge 22 vom 31.12.2026', ['Der Promihof Folge 22.mkv'], 5999];
        yield 'episode mismatch' => ['Out There Aflevering 4', ['Out There Aflevering 5.mkv'], null];
        yield 'short series' => ['QI.S24E01.XL.XS.1080p.AAC2.0.x264', ['QI.S24E01.XL.XS.1080p.AAC2.0.x264.mp4'], 5040];
        yield 'unrelated episode' => ['Example.S01E01.1080p', ['Another.S01E01.1080p.mkv'], null];
        yield 'unrelated localized show' => ['Example Folge 12', ['Another Folge 12.mkv'], null];
        yield 'different local season' => ['Example Aflevering 4.04', ['S03E04.mkv'], null];
        yield 'unverified resolution' => ['Example.S01E01.1080p', ['Example.S01E01.2160p.mkv'], null];
        yield 'different episode' => ['Example.S01E01.1080p', ['Example.S01E02.1080p.mkv'], null];
        yield 'flac' => ['Ohio.Players-Angel-WEB-FLAC-16bit-PLZRWD', [], 3040];
        yield 'not audio' => ['Ohio.Players-Angel-WEB-FLAC-16bit-PLZRWD', ['Movie.mp4'], null];
        yield 'comic' => ['[Stripboek] Example 12', ['Example 12.cbr'], 7030, 'alt.binaries.comics'];
        yield 'mixed group' => ['[Stripboek] Example 12', ['Example 12.cbr'], null];
        yield 'adult' => ['[Stripboek] Example 18+', ['Example 18+.cbz'], null, 'alt.binaries.comics'];
        yield 'unrelated product' => ['MN.032.404p', ['ABC.678.404p.mp4'], null, self::ADULT];
        yield 'Unity game' => ['Example Title 4-RAZOR', ['Example Title 4/Example Title 4_Data/Managed/Assembly-CSharp.dll', 'Example Title 4/UnityCrashHandler32.exe'], 4050];
        yield 'unmatched game' => ['Other Title-RAZOR', ['Example Title 4/Example Title 4_Data/Managed/Assembly-CSharp.dll', 'Example Title 4/UnityCrashHandler32.exe'], null];
        yield 'named installer' => ['Example Reader v1.0', ['ExampleReader_Setup_v1.0.exe'], 4010];
        yield 'unrelated installer' => ['Example Reader v1.0', ['OtherReader_Setup_v1.0.exe'], null];
        yield 'game' => ['Private.Island-TENOKE', ['setup.exe'], 4050];
    }

    /** @param list<string> $files */
    #[DataProvider('cases')]
    public function test_review(string $name, array $files, ?int $expected, string $group = 'alt.binaries.misc'): void
    {
        $review = MiscReview::inspect(app(CategorizationPipeline::class), $name, 2, $group, $files);
        self::assertSame($expected, $review->category, $review->reason);
    }

    public function test_protects_movies_and_recognizes_structured_scene_names(): void
    {
        $service = app(CategorizationService::class);
        foreach (['The Hobbit - Extended Edition UHD 2160p', 'True Detective S 1-2-3-4 HEVC X265', 'Merlin - Adventure 2 Part Mini Series 1998 Eng Subs [H264-mp4]', 'V The complete series (1983-1985) Remux'] as $name) {
            self::assertNotContains(intdiv($service->determineCategory(2, $name)['categories_id'], 1000), [3, 7]);
        }
        self::assertSame(5, intdiv($service->determineCategory(2, 'Down.Cemetery.Road.S01E06.1080p.AV1.10bit-GP-TV-NLsubs-Retail')['categories_id'], 1000));
        self::assertSame(Category::MUSIC_VIDEO, $service->determineCategory(2, 'Artist - Song Official Music Video 1080p')['categories_id']);
        self::assertSame(Category::OTHER_HASHED, $service->determineCategory(2, 'VGhpc0lzTm90QVNob3dOYW1lMTIzNDU2Nzg5MA== S01E01 1080p')['categories_id']);
    }
}
