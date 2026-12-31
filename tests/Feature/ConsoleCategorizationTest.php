<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Services\Api\ApiCapabilitiesService;
use App\Services\Categorization\CategorizationService;
use App\Services\Categorization\Categorizers\ConsoleCategorizer;
use App\Services\Categorization\ReleaseContext;
use App\Services\ConsoleService;
use App\Services\NameFixing\Extractors\FileNameExtractor;
use App\Services\NameFixing\PredbMatchGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ConfigurationTestBuilder;
use Tests\TestCase;

final class ConsoleCategorizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ConfigurationTestBuilder::installDefaults();
        DB::statement('CREATE TABLE usenet_groups (id INTEGER PRIMARY KEY, name TEXT, active INTEGER, description TEXT, last_updated TEXT)');
        DB::table('usenet_groups')->insert([
            ['id' => 1, 'name' => 'alt.binaries.games'],
            ['id' => 2, 'name' => 'alt.binaries.console.ps3'],
            ['id' => 3, 'name' => 'alt.binaries.sounds.music'],
            ['id' => 4, 'name' => 'alt.binaries.games.wii'],
        ]);
    }

    /** @return iterable<array{string,int}> */
    public static function games(): iterable
    {
        yield ['Until_Then_PS5-LiGHTFORCE', 1190];
        yield ['Yars.Rising.PS5-DUPLEX', 1190];
        yield ['PPSA17525-App0', 1190];
        yield ['Football_Legends_2026_NSW-SUXXORS', 1150];
        yield ['Muse Dash Update v6.10.0 NSW-VENOM', 1150];
        yield ['Japanese Rural Life Adventure NSW-HR', 1150];
        yield ['EA SPORTS FC 27 In-Game Commentary Italian DLC NSW-VENOM', 1150];
        yield ['BUSTAFELLOWS_season2_Update_v1.0.3_NSW-VENOM', 1150];
        yield ['Pokemon.Shield.Nintendo.Switch', 1150];
        yield ['Adventure.xci', 1150];
        yield ['Game.Title.Xbox.Series.S', 1160];
        yield ['Game Title Xbox Series X/S', 1160];
        yield ['Game_Title_XSX-GROUP', 1160];
        yield ['Game.Title.XSS-GROUP', 1160];
        yield ['Game.Title.XBSX-GROUP', 1160];
        yield ['Game.Title.PS4.CUSA12345', 1180];
        yield ['Game.PS3-DUPLEX', 1080];
        yield ['Game.PSVita', 1120];
        yield ['Game.PSP', 1020];
        yield ['Title.XBOX360.DLC', 1070];
        yield ['Title.Xbox.360', 1050];
        yield ['Title.XBOXONE', 1140];
        yield ['Title.XBOX', 1040];
        yield ['Game.Wii.U', 1130];
        yield ['Shimano.Extreme.Fishing.PAL.WII-REV0', 1030];
        yield ['Title.WiiWare', 1060];
        yield ['Strong.Bads.Cool.Game.Episode.5.8-Bit.Is.Enough.USA.WiiWare.WII-P2P', 1060];
        yield ['Title.NDS', 1010];
        yield ['Title.3DS', 1110];
        yield ['Title.SNES.ROMs', 1999];
    }

    #[DataProvider('games')]
    public function test_posted_and_pipeline_normalized_games(string $name, int $category): void
    {
        $raw = new ReleaseContext($name, 1);
        $categorizer = new ConsoleCategorizer;
        self::assertFalse($categorizer->shouldSkip($raw));
        self::assertSame($category, $categorizer->categorize($raw)->categoryId);
        foreach ([1, 2, 3] as $group) {
            $result = app(CategorizationService::class)->determineCategory($group, $name, debug: true);
            self::assertSame($category, $result['categories_id'], $result['debug']['matched_by'].' in group '.$group);
        }
    }

    public function test_ambiguous_tokens_and_non_game_payloads_do_not_become_console_releases(): void
    {
        $service = app(CategorizationService::class);
        foreach (['Narfbach-Insight-(PS316)-WEB-2026-PTC', 'Rekons.XSX.XR591.WEB.2026.PTC',
            'State.Of.Origin.2022.Game.1.NSW.v.QLD', 'Chris Isaak - Wicked Game', 'gB1zq7LEwcIe',
            'File.11.18.GB', 'DLC.Update.Pack.USA', 'The.Switch.2010.1080p.BluRay', 'Guide.PS5.PDF',
            'My.Show.S01E02.PS5-DUPLEX', 'Track.NSW-VENOM.FLAC', 'Nintendo.Switch.Strategy.Guide.EPUB',
            'Software.3DS.Max.2026.x64', 'Episode.PS5.XXX.1080p', 'Elden.Ring-TENOKE', 'An.Unrelated.Title',
            'Game.PS4.PS5-DUPLEX', 'Album.XSS.SINGLE', 'Wicked.Wii.Bluray'] as $title) {
            foreach ([1, 2, 4] as $group) {
                $id = $service->determineCategory($group, $title)['categories_id'];
                self::assertNotSame(1, intdiv($id, 1000), $title);
            }
        }
        self::assertSame(4050, $service->determineCategory(1, 'Kill.Switch-TENOKE')['categories_id']);
        self::assertNotSame(1190, $service->determineCategory(1, 'Game.PS5-DUPLEX', contentFileName: 'video.mkv')['categories_id']);
        $extracted = (new FileNameExtractor)->extractFromFile('Animal Crossing [0100000000000000].nsp');
        self::assertNotNull($extracted);
        self::assertSame(1150, $service->determineCategory(2, $extracted->newName)['categories_id']);
        self::assertSame(1150, $service->determineCategory(2, 'Animal Crossing', contentFileName: 'game.nsp')['categories_id']);
        self::assertSame(1190, $service->determineCategory(2, 'Asylum_PS5-LiGHTFORCE / lfc-asyl [03/80] - "lfc-asyl.r00"')['categories_id']);
        self::assertSame(1080, $service->determineCategory(2, 'Hitman HD Trilogy PS3 - [089/104] - "Hitman HD Trilogy.part088.rar"')['categories_id']);
        self::assertSame(1080, $service->determineCategory(2, 'duplex-wrathofthewitch')['categories_id']);
        self::assertSame(7020, $service->determineCategory(1, 'Retromags-2026-grand-theft-auto-san-andreas-signature-series-official-strategy-guide-PS2')['categories_id']);
        self::assertSame(7010, $service->determineCategory(1, '[Retromags.com] Official Xbox Magazine Holiday Preview Guide (2004) - retromags-official-xbox-magazine')['categories_id']);
        self::assertSame(1080, $service->determineImportedCategory(1080, 2, 'Game.PS5-DUPLEX', '', 'Game.PS5-DUPLEX'));
    }

    public function test_audio_evidence_blocks_misleading_predb_game_titles(): void
    {
        $name = 'Starlight Shores NSW-SUXXORS';
        $subject = '[1/7] - "The.Southern.-.KYSH-EP11.(2026).-.FLAC.par2" yEnc';
        self::assertFalse(PredbMatchGuard::permitsGameTitle($name, '01.-.Starlight.flac', '', false));
        self::assertFalse(PredbMatchGuard::permitsGameTitle($name, 'Starlight', $subject, false));
        self::assertTrue(PredbMatchGuard::permitsGameTitle($name, 'Starlight.nsp', $name, true));
        $result = app(CategorizationService::class)->determineCategory(3, $name, sourceName: $subject);
        self::assertNotSame(1150, $result['categories_id']);
    }

    public function test_parse_metadata_without_network_lookups(): void
    {
        $service = app(ConsoleService::class);
        $game = $service->parseTitle('Muse.Dash.Update.v6.10.0.NSW-VENOM');
        self::assertIsArray($game);
        self::assertSame('Muse Dash', $game['title']);
        self::assertSame('Nintendo Switch', $game['platform']);
        $game = $service->parseTitle('Yars.Rising.DLC.PS5-DUPLEX');
        self::assertIsArray($game);
        self::assertSame('Yars Rising', $game['title']);
        self::assertSame('PlayStation 5', $game['platform']);
        self::assertSame('1', $game['dlc']);
        self::assertSame('Xbox Series X/S', $service->parseTitle('Halo.Xbox.Series.X')['platform']);
        self::assertFalse($service->parseTitle('PPSA17525-App0'));
    }

    public function test_browse_and_cover_routes_keep_the_entire_xbox_label(): void
    {
        foreach (['Console', 'browse'] as $name) {
            $url = route($name, ['id' => 'Xbox Series X/S'] + ($name === 'browse' ? ['parentCategory' => 'Console'] : []));
            $route = app('router')->getRoutes()->match(Request::create($url));
            self::assertSame($name, $route->getName());
            self::assertSame('Xbox Series X/S', $route->parameter('id'));
        }
    }

    public function test_migration_preserves_admin_settings_and_refreshes_console_filters(): void
    {
        DB::statement('CREATE TABLE root_categories (id INTEGER PRIMARY KEY, title TEXT, status INTEGER)');
        DB::statement('CREATE TABLE categories (id INTEGER PRIMARY KEY, title TEXT, root_categories_id INTEGER, status INTEGER, description TEXT, disablepreview INTEGER, minsizetoformrelease INTEGER, maxsizetoformrelease INTEGER)');
        $migration = require database_path('migrations/2026_12_31_142106_add_modern_console_categories.php');
        $migration->up();
        $this->assertDatabaseCount('categories', 0);
        DB::table('root_categories')->insert(['id' => 1000, 'title' => 'Console', 'status' => 1]);
        DB::table('categories')->insert(['id' => 1190, 'title' => 'Existing', 'root_categories_id' => 1000, 'status' => 0]);
        try {
            $migration->up();
            self::fail('Conflicting ID accepted');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('1190', $e->getMessage());
        }
        $this->assertDatabaseCount('categories', 1);
        DB::table('categories')->update(['title' => 'PS5']);
        Cache::put('cat_children_1000', [1190]);
        Cache::put('api_v1_caps_catalogs', ['stale']);
        $migration->up();
        $migration->up();
        self::assertFalse(Cache::has('api_v1_caps_catalogs'));
        $this->assertDatabaseHas('categories', ['id' => 1190, 'status' => 0]);
        self::assertEqualsCanonicalizing([1150, 1160, 1190], Category::getCategorySearch([1000], builder: true));
        self::assertSame([1150], Category::getCategorySearch([1150], builder: true));
        self::assertCount(3, Category::getChildren(1000));
        self::assertSame([1160, 1190], array_column(Category::getForMenu([1150])[0]['categories'], 'id'));
        Cache::put('api_registration_status', ['available' => true, 'is_open' => true]);
        $caps = app(ApiCapabilitiesService::class);
        self::assertSame([1150, 1160, 1190], array_column($caps->v1(true)['categories'][0]['categories'], 'id'));
        self::assertSame([1150 => 'Nintendo Switch', 1160 => 'Xbox Series X/S', 1190 => 'PS5'],
            $caps->v2()['categories'][0]['subcategories']);
    }
}
