<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Facades\Search;
use App\Services\BookService;
use App\Services\ConsoleService;
use App\Services\GamesService;
use App\Services\MusicService;
use App\Services\Releases\ReleaseBrowseService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\TestCase;

final class CoverCatalogQueryTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $originalRequest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalRequest = $_REQUEST;
        $_REQUEST = [];
        config(['database.default' => 'testing', 'cache.default' => 'array']);
        DB::purge();
        Cache::flush();
        $this->mock(ReleaseBrowseService::class)->shouldReceive('showPasswords')->andReturn('<= 0');
        Search::shouldReceive('isAvailable')->never();

        DB::statement('CREATE TABLE root_categories (id INTEGER PRIMARY KEY)');
        DB::statement('CREATE TABLE usenet_groups (id INTEGER PRIMARY KEY, name TEXT)');
        DB::statement('CREATE TABLE genres (id INTEGER PRIMARY KEY, title TEXT)');
        DB::statement("INSERT INTO genres VALUES (1, 'Adventure')");
        DB::statement('CREATE TABLE release_nfos (releases_id INTEGER PRIMARY KEY)');
        DB::statement('CREATE TABLE dnzb_failures (release_id INTEGER, failed INTEGER)');
        DB::statement('INSERT INTO dnzb_failures VALUES (3, 1), (3, 4)');
        DB::statement('INSERT INTO release_nfos VALUES (3)');
    }

    protected function tearDown(): void
    {
        $_REQUEST = $this->originalRequest;
        parent::tearDown();
    }

    /** @return array<string, array{class-string, string, string}> */
    public static function catalogs(): array
    {
        return [
            'Audio' => [MusicService::class, 'getMusicRange', 'musicinfo'],
            'Console' => [ConsoleService::class, 'getConsoleRange', 'consoleinfo'],
            'Games' => [GamesService::class, 'getGamesRange', 'gamesinfo'],
            'Books' => [BookService::class, 'getBookRange', 'bookinfo'],
        ];
    }

    /** @param class-string $service */
    #[DataProvider('catalogs')]
    public function test_visible_titles_are_ranked_before_hydration_with_two_distinct_releases(string $service, string $method, string $table): void
    {
        DB::statement("CREATE TABLE {$table} (id INTEGER PRIMARY KEY, title TEXT, cover INTEGER, publisher TEXT, url TEXT,
            artist TEXT, author TEXT, platform TEXT, overview TEXT, review TEXT, year INTEGER, genres_id INTEGER,
            releasedate TEXT, publishdate TEXT, esrb TEXT)");
        DB::statement("INSERT INTO {$table} (id, title, cover, genres_id, releasedate) VALUES
            (1,'Alpha',1,1,'2024-01-01'), (2,'Beta',1,1,'2025-01-01'), (3,'Hidden',0,1,NULL), (4,'Excluded',1,1,NULL)");
        DB::statement("CREATE TABLE releases (id INTEGER PRIMARY KEY, {$table}_id INTEGER, postdate TEXT, size INTEGER,
            passwordstatus INTEGER, categories_id INTEGER, guid TEXT, searchname TEXT, adddate TEXT, haspreview INTEGER,
            grabs INTEGER, comments INTEGER, totalpart INTEGER, groups_id INTEGER)");
        DB::statement("INSERT INTO releases (id, {$table}_id, postdate, size, passwordstatus, categories_id) VALUES
            (1,1,'2025-01-01',30,0,3010), (2,1,'2025-04-01',10,0,3010), (3,1,'2025-04-01',12,-1,3010),
            (4,2,'2025-04-01',50,0,3010), (5,2,'2025-06-01',20,1,3010), (6,3,'2025-07-01',70,0,3010),
            (7,4,'2025-08-01',80,0,3020), (8,1,'2025-09-01',90,0,3020)");

        $catalog = (new ReflectionClass($service))->newInstanceWithoutConstructor();
        $page = static fn (int $offset, string $sort = '', array $excluded = [3020]) => $catalog->{$method}(
            $offset + 1, [-1], $offset, 1, $sort, excludedCats: $excluded,
        );
        DB::enableQueryLog();
        $first = $page(0)->first();
        $this->assertSame(1, $first->id);
        $this->assertSame(2, (int) $first->_totalcount);
        $this->assertSame(3, (int) $first->total_releases);
        $this->assertSame('2025-04-01', $first->latest_postdate);
        $this->assertSame([3, 2], array_column($first->releases, 'id'));
        $this->assertSame(4, $first->releases[0]->failed_count);
        $this->assertSame(3, $first->releases[0]->nfoid);
        $this->assertCount(2, DB::getQueryLog());
        DB::flushQueryLog();
        $this->assertSame(1, $page(0)->first()->id);
        $this->assertSame([], DB::getQueryLog());

        $this->assertSame(2, $page(1)->first()->id);
        $this->assertEmpty($page(2));
        $this->assertSame(2, $page(0, 'size_desc')->first()->id);
        $this->assertSame(3, (int) $page(0, '', [])->first()->_totalcount);
        $this->assertSame(4, $catalog->{$method}(1, [3020], 1, 1, '')->first()->id);
        if ($table === 'consoleinfo') {
            $this->assertSame('Adventure', $first->genre);
        }
        if ($table === 'gamesinfo') {
            $this->assertSame(2024, (int) $first->year);
            DB::table('gamesinfo')->where('id', 1)->update(['title' => "Alpha's Game"]);
            DB::flushQueryLog();
            $_REQUEST = ['title' => "Alpha's"];
            $this->assertSame(1, $page(0)->first()->id);
            $this->assertSame(["%Alpha's%"], DB::getQueryLog()[0]['bindings']);
            $this->assertSame([], DB::getQueryLog()[1]['bindings']);
            $_REQUEST = ['title' => 'Bet%'];
            $this->assertSame(2, $page(0)->first()->id);
        }
    }
}
