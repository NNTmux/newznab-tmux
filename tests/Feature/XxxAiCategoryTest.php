<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Services\Api\ApiCapabilitiesService;
use App\Services\Categorization\CategorizationService;
use App\Services\Categorization\Categorizers\XxxCategorizer;
use App\Services\Categorization\ReleaseContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\ConfigurationTestBuilder;
use Tests\TestCase;

final class XxxAiCategoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        ConfigurationTestBuilder::installDefaults();
        DB::statement('CREATE TABLE usenet_groups (id INTEGER PRIMARY KEY, name TEXT, active INTEGER, description TEXT, last_updated TEXT)');
        DB::table('usenet_groups')->insert([
            ['id' => 1, 'name' => 'alt.binaries.erotica.erotica'],
            ['id' => 2, 'name' => 'alt.binaries.misc'],
            ['id' => 3, 'name' => 'alt.binaries.multimedia.erotica.anime'],
        ]);
    }

    /** @return iterable<array{int,string}> */
    public static function labelledReleases(): iterable
    {
        yield [1, 'Studio.Title.AI.Generated.2026.1440p'];
        yield [1, 'Title.ai_generated.1080p'];
        yield [1, 'AI.Drama.Sample.Title.1.11.1280p'];
        yield [1, 'Studio.AI.PORN.1200p'];
        yield [1, 'AiPorn.Example.Title.1664p'];
        yield [1, 'Studio.AI.Futa.1408p'];
        yield [1, '[AI] Clip.720p'];
        yield [1, '(ai) Example Photo Set'];
        yield [1, '[AI] CAWB.082.1080p'];
        yield [2, 'XXX.Sample.AIGenerated'];
        yield [2, 'XXX.Title.AI Generated.480p'];
        yield [2, 'XXX.Title.AI-Generated.2160p'];
        yield [2, 'XXX.[AI].Example.Imageset'];
        yield [2, 'XXX.(AI).Title.12_videos_pack'];
        yield [2, 'XXX.Title.AI.Generated.DVD.ISO'];
        yield [2, 'XXXVR180.Example.AI.Generated.4K'];
        yield [2, 'SSIS-123.Title.AI.Generated.1080p'];
        yield [2, 'OnlyFans.Creator.AI.Generated.1080p'];
    }

    #[DataProvider('labelledReleases')]
    public function test_ai_wins_for_posted_and_normalized_adult_names(int $group, string $name): void
    {
        $context = new ReleaseContext($name, $group, $group === 1 ? 'alt.binaries.erotica.erotica' : 'alt.binaries.misc');
        self::assertSame(Category::XXX_AI, (new XxxCategorizer)->categorize($context)->categoryId);
        $result = app(CategorizationService::class)->determineCategory($group, $name, debug: true);
        self::assertSame(Category::XXX_AI, $result['categories_id'], $result['debug']['matched_by']);
        self::assertSame('xxx_ai', $result['debug']['matched_by']);
        self::assertSame(0.95, $result['debug']['final_confidence']);
    }

    public function test_names_technical_uses_and_unrelated_substrings_keep_their_categories(): void
    {
        $service = app(CategorizationService::class);
        foreach (['Ai.Misaki', 'AI.Therapist', 'AI.Bully', 'AI-Enhanced', 'AI.Upscale', 'AIGeneratedElsewhere',
            'Shanghai.Generated', 'AI.Enabled', 'Title.AI.Drama', 'AI', 'A.I.'] as $title) {
            self::assertSame(Category::XXX_HD, $service->determineCategory(1, "XXX.$title.1080p")['categories_id'], $title);
        }
        self::assertSame(Category::XXX_UHD, $service->determineCategory(1, 'XXX.Studio.1.ai.x2.4k')['categories_id']);
        self::assertSame(Category::XXX_PACK, $service->determineCategory(1, 'Studio.ai.pack.2160p-12.videos.pack')['categories_id']);
        self::assertSame(Category::XXX_JAV, $service->determineCategory(1, 'SSIS-123.HEVC.AI.SUBTITLES.720p')['categories_id']);
    }

    public function test_label_alone_cannot_establish_adult_content_or_override_other_media(): void
    {
        $service = app(CategorizationService::class);
        foreach (['[AI] Title.1080p', 'Example.AI.Generated.2026.1080p', 'AI.Drama.Title.720p'] as $title) {
            foreach ([2, 3] as $group) {
                self::assertNotSame(Category::XXX_AI, $service->determineCategory($group, $title)['categories_id'], $title);
            }
        }
        foreach (['Movie.AI.Generated.2026.1080p.BluRay.x264', '[AI] Show.S01E01.720p.WEB-DL',
            'AI.Generated.Art.Book.EPUB', 'Tools.AI.Generated.x64.exe', 'Album.AI.Generated.WEB.FLAC'] as $title) {
            self::assertSame($service->determineCategory(1, str_replace(['AI.Generated.', '[AI] '], '', $title))['categories_id'],
                $service->determineCategory(1, $title)['categories_id'], $title);
        }
        self::assertNotSame(Category::XXX_AI, $service->determineCategory(1, 'AI.Generated.Sample.1080p', contentFileName: 'book.pdf')['categories_id']);
        self::assertSame(Category::OTHER_HASHED, $service->determineCategory(1, '[AI] d41d8cd98f00b204e9800998ecf8427e')['categories_id']);
    }

    public function test_imports_refine_supplied_adult_categories_only_with_a_label(): void
    {
        $service = app(CategorizationService::class);
        foreach ([Category::XXX_HD, Category::XXX_JAV, Category::XXX_ONLYFANS, Category::XXX_AI] as $supplied) {
            self::assertSame(Category::XXX_AI, $service->determineImportedCategory($supplied, 2, 'Title.AI.Generated', '', ''));
            self::assertSame(Category::XXX_AI, $service->determineImportedCategory($supplied, 2, 'Title.1080p', '', '[AI] Title.1080p'));
            self::assertSame($supplied, $service->determineImportedCategory($supplied, 2, 'Ai.Misaki.1080p', '', ''));
        }
        foreach ([Category::MOVIE_HD, Category::TV_HD, Category::BOOKS_EBOOK] as $supplied) {
            self::assertSame($supplied, $service->determineImportedCategory($supplied, 1, 'XXX.AI.Generated.1080p', '', ''));
        }
        foreach ([null, Category::OTHER_MISC, Category::OTHER_HASHED] as $supplied) {
            self::assertSame(Category::XXX_AI, $service->determineImportedCategory($supplied, 1, 'Title.AI.Generated.1080p', '', ''));
        }
    }

    public function test_migration_refreshes_catalogs_preserves_settings_and_refuses_id_conflicts(): void
    {
        DB::statement('CREATE TABLE root_categories (id INTEGER PRIMARY KEY, title TEXT, status INTEGER)');
        DB::statement('CREATE TABLE categories (id INTEGER PRIMARY KEY, title TEXT, root_categories_id INTEGER, status INTEGER, description TEXT, disablepreview INTEGER, minsizetoformrelease INTEGER, maxsizetoformrelease INTEGER)');
        $migration = require database_path('migrations/2027_01_02_091822_add_ai_to_xxx_categories.php');
        $migration->up();
        $this->assertDatabaseCount('categories', 0);
        DB::table('root_categories')->insert(['id' => 6000, 'title' => 'XXX', 'status' => 1]);
        foreach (['cat_children_6000', 'header_category_catalog', 'api_v1_caps_catalogs', 'api_v2_capabilities_json_v4'] as $key) {
            Cache::put($key, ['stale']);
        }
        $migration->up();
        $this->assertDatabaseHas('categories', ['id' => 6049, 'title' => 'AI', 'root_categories_id' => 6000, 'status' => 1]);
        self::assertFalse(Cache::has('header_category_catalog'));
        self::assertSame([6049], Category::getCategorySearch([6000], builder: true));
        self::assertSame([6049], Category::getCategorySearch([6049], builder: true));
        self::assertSame([], Category::getForMenu([6049]));
        Cache::put('api_registration_status', ['available' => true, 'is_open' => true]);
        $caps = app(ApiCapabilitiesService::class);
        self::assertSame([6049], array_column($caps->v1(true)['categories'][0]['categories'], 'id'));
        self::assertSame([6049 => 'AI'], $caps->v2()['categories'][0]['subcategories']);
        DB::table('categories')->update(['status' => 2, 'disablepreview' => 1]);
        $migration->up();
        $migration->down();
        $this->assertDatabaseHas('categories', ['id' => 6049, 'status' => 2, 'disablepreview' => 1]);
        DB::table('categories')->update(['title' => 'Custom']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('6049');
        $migration->up();
    }
}
