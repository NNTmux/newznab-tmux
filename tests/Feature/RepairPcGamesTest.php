<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\RenameApplyResult;
use App\Facades\Search;
use App\Models\Category;
use App\Services\Categorization\CategorizationService;
use App\Services\NameFixing\PcGameReview;
use App\Services\NameFixing\ReleaseUpdateService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ConfigurationTestBuilder;
use Tests\TestCase;

final class RepairPcGamesTest extends TestCase
{
    private const string MAGAZINE = '[Retromags.com] PC Gamer Issue 185 (March 2009) - retromags-pc-gamer-185-v1.part1.rar';

    private const string FILM = 'Joey & Matthew Lawrence, Brooke Anne Smith - Marry Christmas (2024) german"Marry Christmas.par2" yEnc';

    private const string GAME = 'Borderlands.The.Pre.Sequel.MULTi8.MARRY.CHRISTMAS-PLAZA';

    protected function setUp(): void
    {
        parent::setUp();
        ConfigurationTestBuilder::installDefaults();
        DB::statement('CREATE TABLE usenet_groups (id INTEGER PRIMARY KEY, name TEXT)');
        DB::statement('CREATE TABLE predb (id INTEGER PRIMARY KEY, title TEXT)');
        DB::statement('CREATE TABLE release_files (releases_id INTEGER, name TEXT, size INTEGER)');
        DB::statement('CREATE TABLE video_data (releases_id INTEGER, videoheight INTEGER)');
        DB::statement('CREATE TABLE releases (id INTEGER PRIMARY KEY, guid TEXT, name TEXT, searchname TEXT, categories_id INTEGER DEFAULT 4050, groups_id INTEGER, postdate TEXT, iscategorized INTEGER, isrenamed INTEGER, predb_id INTEGER DEFAULT 0, gamesinfo_id INTEGER DEFAULT -2, additional_pp_claim_token TEXT, book_lookup_attempts INTEGER, book_lookup_retry_at TEXT, book_name_normalized_at TEXT, passwordstatus INTEGER DEFAULT 1, haspreview INTEGER DEFAULT 1)');
        $this->createReleaseCategoriesTable();
        DB::table('usenet_groups')->insert([
            ['id' => 36, 'name' => 'alt.binaries.e-book'],
            ['id' => 153, 'name' => 'alt.binaries.tv.deutsch'],
            ['id' => 1, 'name' => 'alt.binaries.games'],
        ]);
    }

    /** @return iterable<string,array{string,int,int}> */
    public static function examples(): iterable
    {
        yield 'magazine' => [self::MAGAZINE, 36, Category::BOOKS_MAGAZINES];
        yield 'PCGames' => ['[Retromags.com] PCGames Issue 28 (Winter 1994) - retromags-2026-pcgames.part1.rar', 36, Category::BOOKS_MAGAZINES];
        yield 'volume' => ['PC Games Vol. 4 No. 08 (October 1997)', 36, Category::BOOKS_MAGAZINES];
        yield 'console' => ['XBOX World Issue 119 (August 2012)', 36, Category::BOOKS_MAGAZINES];
        yield 'windows' => ['Windows Visual Guide Vol.2, No.1 (Spring 1994)', 36, Category::BOOKS_MAGAZINES];
        yield 'strategy guide' => ['Red Baron II - The Official Strategy Guide (1997) [PC]', 36, Category::BOOKS_EBOOK];
        yield 'guide' => ['Yoshis Island DS Game Guide (2006) - retromags-2026-yoshis-island-ds-game-guide', 36, Category::BOOKS_EBOOK];
        yield 'real software' => ['Foxit.PDF.Editor.Pro.v14.0.4.Portable.x64.Multilingual', 36, Category::PC_0DAY];
        yield 'real scene' => [self::GAME, 1, Category::PC_GAMES];
        yield 'normalized group' => ['Northgard.Definitive.Edition.v4.3.29.43348-I_KnoW', 1, Category::PC_GAMES];
        yield 'Linux' => ['Empires.Of.The.Undergrowth.Exploding.Ants.v1.2.1.1.1.9.Linux-I KnoW', 1, Category::PC_GAMES];
        yield 'Steam rip' => ['Some.Game.Steam.Rip', 1, Category::PC_GAMES];
    }

    #[DataProvider('examples')]
    public function test_pipeline(string $title, int $group, int $category): void
    {
        $result = app(CategorizationService::class)->determineCategory($group, $title, debug: true, sourceName: $title);
        self::assertSame($category, $result['categories_id'], json_encode($result, JSON_THROW_ON_ERROR));
    }

    private function seedCases(): void
    {
        DB::table('predb')->insert(['id' => 221596, 'title' => self::GAME]);
        DB::table('releases')->insert([
            ['id' => 152461306, 'guid' => 'film', 'name' => self::FILM, 'searchname' => self::GAME, 'predb_id' => 221596, 'groups_id' => 153, 'postdate' => now()],
            ['id' => 152109265, 'guid' => 'book', 'name' => self::MAGAZINE.' - yEnc', 'searchname' => self::MAGAZINE, 'predb_id' => 0, 'groups_id' => 36, 'postdate' => now()->subDays(14)],
        ]);
        DB::table('video_data')->insert(['releases_id' => 152461306, 'videoheight' => 1080]);
        DB::table('release_files')->insert([
            ['releases_id' => 152461306, 'name' => 'Marry Christmas.avi', 'size' => 864833838],
            ['releases_id' => 152109265, 'name' => 'PC Gamer Issue 185 (March 2009).cbz', 'size' => 183859354],
        ]);
    }

    public function test_preview_then_apply_only_4050_once_and_preserve_artifacts(): void
    {
        $this->seedCases();
        DB::table('releases')->insert(['id' => 3, 'name' => self::MAGAZINE, 'groups_id' => 36, 'categories_id' => 3010]);
        DB::table('release_files')->insert(['releases_id' => 3, 'name' => 'PC Gamer Issue 185 (March 2009).cbz']);
        Search::shouldReceive('updateRelease')->twice();
        $before = DB::table('releases')->get()->toArray();
        $this->artisan('releases:repair-pc-games --release-id=152461306')->expectsOutputToContain('Marry Christmas (2024) german')->expectsOutput('repair 1')->assertSuccessful();
        $this->artisan('releases:repair-pc-games --guid=book')->expectsOutput('repair 1')->assertSuccessful();
        $this->artisan('releases:repair-pc-games --days=7')->expectsOutput('repair 1')->assertSuccessful();
        $this->artisan('releases:repair-pc-games --limit=1')->expectsOutput('repair 1')->assertSuccessful();
        self::assertEquals($before, DB::table('releases')->get()->toArray());
        $this->artisan('releases:repair-pc-games --batch=1 --execute')->expectsOutput('applied 2')->assertSuccessful();
        $this->assertDatabaseHas('releases', ['id' => 152109265, 'categories_id' => 7010, 'searchname' => 'PC Gamer Issue 185 (March 2009)', 'gamesinfo_id' => 0]);
        $this->assertDatabaseHas('releases', ['id' => 152461306, 'name' => self::FILM, 'searchname' => 'Marry Christmas (2024) german', 'predb_id' => 0, 'gamesinfo_id' => 0, 'passwordstatus' => 1, 'haspreview' => 1]);
        self::assertContains(DB::table('releases')->where('id', 152461306)->value('categories_id'), [Category::MOVIE_HD, Category::MOVIE_FOREIGN]);
        $this->assertDatabaseHas('releases', ['id' => 3, 'categories_id' => 3010]);
        $this->assertDatabaseCount('release_files', 3);
        $this->artisan('releases:repair-pc-games --execute')->expectsOutput('applied 0')->assertSuccessful();
    }

    public function test_execute_skips_claimed_and_independently_renamed_rows(): void
    {
        $this->seedCases();
        Search::shouldReceive('updateRelease')->never();
        DB::table('releases')->where('guid', 'film')->update(['additional_pp_claim_token' => 'busy']);
        DB::table('releases')->where('guid', 'book')->update(['searchname' => 'Manual correction', 'isrenamed' => 1]);
        $before = DB::table('releases')->get()->toArray();
        $this->artisan('releases:repair-pc-games --execute')->expectsOutput('review 2')->expectsOutput('applied 0')->assertSuccessful();
        self::assertEquals($before, DB::table('releases')->get()->toArray());
        $this->artisan('releases:repair-pc-games --execute --dry-run')->assertExitCode(2);
    }

    public function test_concurrent_rename_or_category_change_prevents_a_write(): void
    {
        $this->seedCases();
        Search::shouldReceive('updateRelease')->never();
        $row = DB::table('releases')->where('guid', 'book')->first();
        $decision = PcGameReview::inspect($row, ['PC Gamer Issue 185 (March 2009).cbz'], true);
        $service = app(ReleaseUpdateService::class);
        DB::table('releases')->where('guid', 'book')->update(['categories_id' => 7010]);
        self::assertSame(RenameApplyResult::StaleIdentity, $service->applyPcGameReview($row, $decision));
        DB::table('releases')->where('guid', 'book')->update(['categories_id' => 4050, 'searchname' => 'Manual correction']);
        self::assertSame(RenameApplyResult::StaleIdentity, $service->applyPcGameReview($row, $decision));
        $this->artisan('releases:repair-pc-games --limit=0 --execute')->assertExitCode(2);
    }
}
