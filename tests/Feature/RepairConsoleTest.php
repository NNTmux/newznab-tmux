<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\RenameApplyResult;
use App\Facades\Search;
use App\Services\Categorization\CategorizationPipeline;
use App\Services\Categorization\ConsoleReview;
use App\Services\NameFixing\ReleaseUpdateService;
use Illuminate\Support\Facades\DB;
use Tests\Support\ConfigurationTestBuilder;
use Tests\TestCase;

final class RepairConsoleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ConfigurationTestBuilder::installDefaults();
        DB::statement('CREATE TABLE categories (id INTEGER PRIMARY KEY, title TEXT, root_categories_id INTEGER)');
        foreach ([1150 => 'Nintendo Switch', 1160 => 'Xbox Series X/S', 1190 => 'PS5'] as $id => $title) {
            DB::table('categories')->insert(['id' => $id, 'title' => $title, 'root_categories_id' => 1000]);
        }
        DB::statement('CREATE TABLE usenet_groups (id INTEGER PRIMARY KEY, name TEXT)');
        DB::statement('CREATE TABLE predb (id INTEGER PRIMARY KEY, title TEXT)');
        DB::statement('CREATE TABLE release_files (releases_id INTEGER, name TEXT, size INTEGER)');
        DB::statement('CREATE TABLE video_data (releases_id INTEGER, videoheight INTEGER)');
        DB::statement('CREATE TABLE releases (id INTEGER PRIMARY KEY, guid TEXT, name TEXT, searchname TEXT, categories_id INTEGER, groups_id INTEGER, postdate TEXT, iscategorized INTEGER, isrenamed INTEGER DEFAULT 0, predb_id INTEGER DEFAULT 0, additional_pp_claim_token TEXT, nzb_creation_claim_token TEXT, consoleinfo_id INTEGER, gamesinfo_id INTEGER, bookinfo_id INTEGER, musicinfo_id INTEGER, videos_id INTEGER, tv_episodes_id INTEGER, movieinfo_id INTEGER, imdbid INTEGER, anidbid INTEGER)');
        $this->createReleaseCategoriesTable();
        DB::table('usenet_groups')->insert(['id' => 1, 'name' => 'alt.binaries.games']);
    }

    /** @param array<string,mixed> $extra */
    private function release(int $id, string $name, int $category, array $extra = []): void
    {
        DB::table('releases')->insert($extra + ['id' => $id, 'guid' => 'guid-'.$id, 'name' => $name, 'searchname' => $name,
            'categories_id' => $category, 'groups_id' => 1, 'postdate' => now()]);
    }

    private function file(int $id, string $file): void
    {
        DB::table('release_files')->insert(['releases_id' => $id, 'name' => $file, 'size' => 1024]);
    }

    public function test_preview_filters_execution_and_idempotency(): void
    {
        $this->release(1, 'Until_Then_PS5-LiGHTFORCE', 1080, ['consoleinfo_id' => -2, 'predb_id' => 1, 'postdate' => now()->subDays(14)]);
        $this->release(2, 'Football Legends 2026 NSW-SUXXORS', 5060, ['predb_id' => 2]);
        $this->release(3, 'Mario.Kart.NSW-VENOM', 1999);
        $this->file(3, 'Mario Kart.nsp');
        $this->file(3, 'sample.mp4');
        DB::table('predb')->insert([['id' => 1, 'title' => 'Until.Then.PS5-LiGHTFORCE'], ['id' => 2, 'title' => 'Football_Legends_2026_NSW-SUXXORS']]);
        $before = DB::table('releases')->get()->all();
        Search::shouldReceive('updateRelease')->times(3);
        $this->artisan('releases:repair-console')->expectsOutput('1080 → 1190 1')->expectsOutput('repair 2')->assertSuccessful();
        $this->artisan('releases:repair-console --category=1080 --dry-run')->expectsOutput('repair 1')->assertSuccessful();
        $this->artisan('releases:repair-console --limit=1 --batch=1')->expectsOutput('1999 → 1150 1')->assertSuccessful();
        $this->artisan('releases:repair-console --include-misplaced --days=7')->expectsOutput('repair 2')->assertSuccessful();
        $this->artisan('releases:repair-console --include-misplaced --release-id=2')->expectsOutput('5060 → 1150 1')->assertSuccessful();
        self::assertEquals($before, DB::table('releases')->get()->all());
        $this->artisan('releases:repair-console --batch=1 --execute')->expectsOutput('applied 2')->assertSuccessful();
        $this->assertDatabaseHas('releases', ['id' => 1, 'categories_id' => 1190, 'consoleinfo_id' => null, 'predb_id' => 1,
            'name' => 'Until_Then_PS5-LiGHTFORCE', 'searchname' => 'Until_Then_PS5-LiGHTFORCE']);
        $this->assertDatabaseHas('releases', ['id' => 2, 'categories_id' => 5060]);
        $this->artisan('releases:repair-console --include-misplaced --guid=guid-2 --execute')->expectsOutput('applied 1')->assertSuccessful();
        $this->assertDatabaseHas('releases', ['id' => 2, 'categories_id' => 1150, 'predb_id' => 2]);
        $this->artisan('releases:repair-console --execute')->expectsOutput('unchanged 3')->expectsOutput('applied 0')->assertSuccessful();
    }

    public function test_ps5_app_files_are_game_evidence_but_unrelated_media_is_not(): void
    {
        $this->release(1, 'Zorro_The_Chronicles_PS5-LiGHTFORCE', 1080);
        $this->file(1, 'PPSA06508-app0\Media\IntroVideo\Zorro Intro.webm');
        $this->file(1, 'PPSA06508-app0\eboot.bin');
        $this->release(2, 'Starlight Shores NSW-SUXXORS', 3999, ['name' => 'Album.FLAC.par2', 'predb_id' => 2]);
        DB::table('predb')->insert(['id' => 2, 'title' => 'Starlight.Shores.NSW-SUXXORS']);
        $this->file(2, '01.-.Starlight.flac');
        Search::shouldReceive('updateRelease')->once()->with(1);
        $this->artisan('releases:repair-console --include-misplaced --days=7 --execute')->expectsOutput('applied 1')->assertSuccessful();
        $this->assertDatabaseHas('releases', ['id' => 1, 'categories_id' => 1190]);
        $this->assertDatabaseHas('releases', ['id' => 2, 'categories_id' => 3999]);
    }

    public function test_media_and_software_need_corresponding_payloads(): void
    {
        $this->release(1, 'Black.Knight.S01E01.1080p.WEB-DL.x265', 1130);
        DB::table('video_data')->insert(['releases_id' => 1, 'videoheight' => 1080]);
        $this->release(2, 'He.Got.Game.1998.1080p.BluRay.x264', 1030);
        $this->file(2, 'He Got Game.mkv');
        $this->release(3, 'The.Police.Live.1979.FLAC', 1030);
        $this->file(3, '01 Intro.flac');
        $this->release(4, 'Mario Kart Wii Official Game Guide PDF', 1030);
        $this->file(4, 'guide.pdf');
        $this->release(5, 'Elden.Ring-TENOKE', 1999);
        $this->file(5, 'setup.exe');
        $this->release(6, 'Foxit.PDF.Editor.Pro.v14.0.4.Portable.x64.Multilingual', 1030);
        $this->file(6, 'setup.msi');
        $this->release(7, 'He.Got.Game.1998.1080p.BluRay.x264', 1030);
        Search::shouldReceive('updateRelease')->times(6);
        $this->artisan('releases:repair-console --execute')->expectsOutput('review 1')->expectsOutput('applied 6')->assertSuccessful();
        foreach ([1 => 5, 2 => 2, 3 => 3, 4 => 7, 5 => 4, 6 => 4, 7 => 1] as $id => $root) {
            self::assertSame($root, intdiv(DB::table('releases')->where('id', $id)->value('categories_id'), 1000), 'Row '.$id);
        }
        $this->assertDatabaseHas('release_categories', ['releases_id' => 1]);
        $this->artisan('releases:repair-console --execute')->expectsOutput('applied 0')->assertSuccessful();
    }

    public function test_uncertain_and_protected_releases_are_untouched(): void
    {
        Search::shouldReceive('updateRelease')->never();
        $name = 'Until.Then.PS5-LiGHTFORCE';
        DB::table('predb')->insert(['id' => 1, 'title' => $name]);
        foreach ([1 => ['additional_pp_claim_token' => 'busy'], 2 => ['nzb_creation_claim_token' => 'busy'],
            3 => ['consoleinfo_id' => 9], 4 => ['musicinfo_id' => 77], 5 => ['predb_id' => 7],
            6 => ['name' => 'Another.Title.PS4'], 7 => [], 8 => ['predb_id' => 0]] as $id => $extra) {
            $this->release($id, $name, 1080, $extra + ['predb_id' => 1]);
        }
        $this->file(7, 'movie.mkv');
        $this->file(7, 'game.pkg');
        $this->release(9, 'Album.XSX.2026.WEB', 1140);
        $this->release(10, $name, 20, ['predb_id' => 1]);
        $before = DB::table('releases')->get()->all();
        $this->artisan('releases:repair-console --include-misplaced --days=1 --execute')->expectsOutput('applied 0')->assertSuccessful();
        self::assertEquals($before, DB::table('releases')->get()->all());
    }

    public function test_stale_evidence_cannot_be_applied(): void
    {
        Search::shouldReceive('updateRelease')->never();
        $title = 'Until.Then.PS5-LiGHTFORCE';
        $this->release(1, $title, 1080, ['predb_id' => 1]);
        DB::table('predb')->insert(['id' => 1, 'title' => $title]);
        $row = DB::table('releases')->first();
        $row->group_name = 'alt.binaries.games';
        $row->predb_title = $title;
        $review = ConsoleReview::inspect(app(CategorizationPipeline::class), $row, [], 0);
        self::assertSame('repair', $review->status);
        $updates = app(ReleaseUpdateService::class);
        foreach (['guid' => 'other', 'searchname' => 'edited', 'categories_id' => 1180, 'consoleinfo_id' => 9, 'additional_pp_claim_token' => 'busy'] as $field => $value) {
            DB::table('releases')->update([$field => $value]);
            self::assertSame(RenameApplyResult::StaleIdentity, $updates->applyConsoleReview($row, $review));
            DB::table('releases')->update([$field => $row->$field]);
        }
        DB::table('predb')->update(['title' => 'Changed']);
        self::assertSame(RenameApplyResult::PredbInvalid, $updates->applyConsoleReview($row, $review));
    }

    public function test_execution_requires_the_expected_category_ids(): void
    {
        DB::table('categories')->where('id', 1190)->update(['title' => 'Other use']);
        $this->artisan('releases:repair-console --execute')->assertFailed();
    }

    public function test_invalid_filters_are_rejected(): void
    {
        foreach (['--include-misplaced', '--category=4010', '--batch=0', '--batch=1001', '--days=-1', '--limit=0',
            '--release-id=abc', '--dry-run --execute'] as $options) {
            $this->artisan('releases:repair-console '.$options)->assertExitCode(2);
        }
    }
}
