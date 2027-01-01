<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\SecondarySearchIndex;
use App\Enums\TvLookupStatus;
use App\Facades\Search;
use App\Http\Controllers\Api\ApiController;
use App\Http\Controllers\Api\ApiV2Controller;
use App\Models\Category;
use App\Models\User;
use App\Services\Api\ApiUsageService;
use App\Services\Api\V2\ApiReleaseFilters;
use App\Services\Api\V2\ApiV2Contract;
use App\Services\Api\V2\ApiV2Schema;
use App\Services\Nzb\NzbImportService;
use App\Services\Nzb\NzbService;
use App\Services\Nzb\NzbUploadManifestService;
use App\Services\Releases\ReleaseBrowseService;
use App\Services\Releases\ReleaseSearchService;
use App\Services\Search\DTO\ReleaseSearchQuery;
use App\Services\Search\DTO\SearchCursor;
use App\Services\Search\DTO\SearchPage;
use App\Services\Search\SearchCursorCodec;
use App\Services\Search\SearchService;
use App\Services\Search\Support\SearchFailureTracker;
use App\View\Composers\GlobalDataComposer;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use PDO;
use Pdo\Sqlite;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\Fixtures\NzbUpload;
use Tests\Support\ConfigurationTestBuilder;
use Tests\Support\CreatesContentTable;
use Tests\TestCase;

class ApiRequestMatrixTest extends TestCase
{
    use CreatesContentTable;

    private string $nzbUploadFolder;

    private string $databasePath;

    /** @var array<string, string|false> */
    private array $originalEnvironment = [];

    public function createApplication()
    {
        $this->databasePath = sys_get_temp_dir().'/nntmux-api-matrix-test.sqlite';
        $this->originalEnvironment = [
            'APP_ENV' => getenv('APP_ENV'),
            'DB_CONNECTION' => getenv('DB_CONNECTION'),
            'DB_DATABASE' => getenv('DB_DATABASE'),
        ];

        if (file_exists($this->databasePath)) {
            unlink($this->databasePath);
        }

        $pdo = new PDO('sqlite:'.$this->databasePath);

        $this->setEnvironmentValue('APP_ENV', 'testing');
        $this->setEnvironmentValue('DB_CONNECTION', 'sqlite');
        $this->setEnvironmentValue('DB_DATABASE', $this->databasePath);

        $app = require __DIR__.'/../../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $this->databasePath,
            'mail.from.address' => 'api-matrix@example.test',
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
        ]);

        DB::purge();
        DB::reconnect();
        Cache::flush();
        Schema::dropAllTables();

        $this->nzbUploadFolder = sys_get_temp_dir().'/nntmux-api-matrix-'.bin2hex(random_bytes(6));
        config(['nntmux.nzb_upload_folder' => $this->nzbUploadFolder]);

        $this->createSchema();
        $this->createReleaseCategoriesTable();
        $this->seedData();
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->nzbUploadFolder);

        if (file_exists($this->databasePath)) {
            unlink($this->databasePath);
        }

        parent::tearDown();

        foreach ($this->originalEnvironment as $key => $value) {
            $this->setEnvironmentValue($key, $value === false ? null : $value);
        }
    }

    public function test_v1_invalid_sort_returns_xml_201_error(): void
    {
        $token = (string) DB::table('users')->value('api_token');

        $response = $this->get('/api/v1/api?t=search&apikey='.$token.'&q=test&sort=bad_value');

        $response->assertBadRequest();
        $response->assertSee('<error code="201"', false);
        $response->assertSee('Incorrect parameter (sort', false);
    }

    public function test_v1_invalid_maxage_returns_xml_201_error(): void
    {
        $token = (string) DB::table('users')->value('api_token');

        $response = $this->get('/api/v1/api?t=search&apikey='.$token.'&q=test&maxage=abc');

        $response->assertBadRequest();
        $response->assertSee('<error code="201"', false);
        $response->assertSee('maxage must be numeric', false);
    }

    public function test_v1_invalid_apikey_returns_xml_401_error(): void
    {
        $response = $this->get('/api/v1/api?t=search&apikey=invalid-token&q=test');

        $response->assertUnauthorized();
        $response->assertSee('<error code="100" description="Incorrect user credentials (wrong API key)"/>', false);
    }

    public function test_v2_invalid_api_token_returns_json_401_error(): void
    {
        $this->getJson('/api/v2/search?api_token=invalid-token&id=test')
            ->assertUnauthorized()
            ->assertJsonPath('error', 'Incorrect user credentials');
    }

    public function test_v2_disabled_user_is_rejected_before_request_is_recorded(): void
    {
        DB::table('users')->insert([
            'username' => 'disabled_matrix_user',
            'email' => 'disabled-matrix@example.test',
            'password' => bcrypt('secret'),
            'roles_id' => 3,
            'api_token' => 'disabled-matrix-token',
            'verified' => 1,
            'email_verified_at' => now(),
            'rate_limit' => 60,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->getJson('/api/v2/search?api_token=disabled-matrix-token&id=test')
            ->assertForbidden()
            ->assertJsonPath('error', 'Account suspended');

        $this->assertSame(0, DB::table('user_requests')->count());
    }

    public function test_v2_invalid_sort_returns_json_400_error(): void
    {
        $token = (string) DB::table('users')->value('api_token');

        $this->getJson('/api/v2/search?api_token='.$token.'&id=test&sort=bad_value')
            ->assertStatus(400)
            ->assertJsonPath('error', 'Incorrect parameter (sort must be one of: cat_asc/desc, name_asc/desc, size_asc/desc, files_asc/desc, stats_asc/desc, posted_asc/desc)');
    }

    public function test_v2_invalid_maxage_returns_json_400_error(): void
    {
        $token = (string) DB::table('users')->value('api_token');

        $this->getJson('/api/v2/search?api_token='.$token.'&id=test&maxage=abc')
            ->assertStatus(400)
            ->assertJsonPath('error', 'Incorrect parameter (maxage must be numeric)');
    }

    public function test_v2_search_reuses_cached_release_rows(): void
    {
        $token = (string) DB::table('users')->value('api_token');
        $request = Request::create('/api/v2/search', 'GET', [
            'api_token' => $token,
            'id' => 'ubuntu',
        ]);

        $releaseSearchService = Mockery::mock(ReleaseSearchService::class);
        $releaseSearchService->shouldReceive('apiSearch')
            ->once()
            ->with('ubuntu', -1, 0, 250, -1, [5030], [-1], 0, 'posted_desc', null, Mockery::type(ApiReleaseFilters::class))
            ->andReturn(collect());

        $releaseBrowseService = Mockery::mock(ReleaseBrowseService::class);
        $releaseBrowseService->shouldNotReceive('getBrowseRangeForApi');

        $controller = new ApiV2Controller($releaseSearchService, $releaseBrowseService);

        $firstResponse = $controller->apiSearch($request);
        $secondResponse = $controller->apiSearch($request);

        $this->assertSame(200, $firstResponse->getStatusCode());
        $this->assertSame(200, $secondResponse->getStatusCode());
        $this->assertSame([], $firstResponse->getData(true)['results']);
        $this->assertSame([], $secondResponse->getData(true)['results']);
    }

    public function test_v2_search_keeps_category_separator_unescaped_in_json_body(): void
    {
        $token = (string) DB::table('users')->value('api_token');
        $request = Request::create('/api/v2/search', 'GET', [
            'api_token' => $token,
            'id' => 'ubuntu',
        ]);

        $releaseSearchService = Mockery::mock(ReleaseSearchService::class);
        $releaseSearchService->shouldReceive('apiSearch')
            ->once()
            ->with('ubuntu', -1, 0, 250, -1, [5030], [-1], 0, 'posted_desc', null, Mockery::type(ApiReleaseFilters::class))
            ->andReturn(collect([
                (object) [
                    '_totalrows' => 1,
                    'searchname' => 'Ubuntu.Movie.Release',
                    'guid' => 'movie-release-guid',
                    'categories_id' => 2040,
                    'category_name' => 'Movies > WEBDL',
                    'adddate' => '2026-01-03 00:00:00',
                    'size' => 123456,
                    'totalpart' => 10,
                    'grabs' => 2,
                    'comments' => 1,
                    'passwordstatus' => 0,
                    'postdate' => '2026-01-02 00:00:00',
                ],
            ]));

        $releaseBrowseService = Mockery::mock(ReleaseBrowseService::class);
        $releaseBrowseService->shouldNotReceive('getBrowseRangeForApi');

        $controller = new ApiV2Controller($releaseSearchService, $releaseBrowseService);
        $response = $controller->apiSearch($request);

        $content = $response->getContent();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertIsString($content);
        $this->assertSame('Movies > WEBDL', $response->getData(true)['results'][0]['categoryName']);
        $this->assertStringContainsString('"categoryName":"Movies > WEBDL"', $content);
        $this->assertStringNotContainsString('\u003E', $content);
    }

    public function test_v1_search_keeps_category_separator_unescaped_in_json_body(): void
    {
        $token = (string) DB::table('users')->value('api_token');
        $request = Request::create('/api/v1/api', 'GET', [
            't' => 'search',
            'o' => 'json',
            'apikey' => $token,
            'q' => 'ubuntu',
        ]);

        $releaseSearchService = Mockery::mock(ReleaseSearchService::class);
        $releaseSearchService->shouldReceive('apiSearch')
            ->once()
            ->with('ubuntu', -1, 0, 250, -1, [5030], [-1], 0, 'posted_desc')
            ->andReturn(collect([
                (object) [
                    '_totalrows' => 1,
                    'searchname' => 'Ubuntu.Movie.Release',
                    'guid' => 'movie-release-guid',
                    'categories_id' => 2040,
                    'category_name' => 'Movies > WEBDL',
                    'adddate' => '2026-01-03 00:00:00',
                    'size' => 123456,
                    'totalpart' => 10,
                    'grabs' => 2,
                    'comments' => 1,
                    'passwordstatus' => 0,
                    'postdate' => '2026-01-02 00:00:00',
                ],
            ]));

        $releaseBrowseService = Mockery::mock(ReleaseBrowseService::class);
        $releaseBrowseService->shouldNotReceive('getBrowseRangeForApi');

        $controller = new ApiController($releaseSearchService, $releaseBrowseService);
        $response = $controller->api($request);

        $this->assertNotNull($response);
        $content = $response->getContent();

        $this->assertIsString($content);
        $this->assertStringContainsString('"category":"Movies > WEBDL"', $content);
        $this->assertStringNotContainsString('\u003E', $content);
    }

    public function test_v1_search_reuses_cached_release_rows(): void
    {
        $token = (string) DB::table('users')->value('api_token');
        $request = Request::create('/api/v1/api', 'GET', [
            't' => 'search',
            'apikey' => $token,
            'q' => 'ubuntu',
        ]);

        $releaseSearchService = Mockery::mock(ReleaseSearchService::class);
        $releaseSearchService->shouldReceive('apiSearch')
            ->once()
            ->with('ubuntu', -1, 0, 250, -1, [5030], [-1], 0, 'posted_desc')
            ->andReturn(collect());

        $releaseBrowseService = Mockery::mock(ReleaseBrowseService::class);
        $releaseBrowseService->shouldNotReceive('getBrowseRangeForApi');

        $controller = new class($releaseSearchService, $releaseBrowseService) extends ApiController
        {
            /**
             * @var array{data:mixed,params:array<string,mixed>,xml:bool,offset:int,type:string}|null
             */
            public ?array $capturedOutput = null;

            public function output(mixed $data, array $params, bool $xml, int $offset, string $type = '', array $headers = [])
            {
                $this->capturedOutput = [
                    'data' => $data,
                    'params' => $params,
                    'xml' => $xml,
                    'offset' => $offset,
                    'type' => $type,
                ];
            }
        };

        $controller->api($request);
        $this->assertNotNull($controller->capturedOutput);
        $this->assertSame('api', $controller->capturedOutput['type']);
        $this->assertSame(1, DB::table('user_requests')->count());

        $controller->api($request);
        $this->assertSame('api', $controller->capturedOutput['type']);
        $this->assertSame(2, DB::table('user_requests')->count());
    }

    public function test_v1_movie_without_search_params_returns_recent_movie_feed(): void
    {
        $token = (string) DB::table('users')->value('api_token');
        $request = Request::create('/api/v1/api', 'GET', [
            't' => 'm',
            'apikey' => $token,
        ]);

        $releaseSearchService = Mockery::mock(ReleaseSearchService::class);
        $releaseBrowseService = Mockery::mock(ReleaseBrowseService::class);
        $releaseBrowseService->shouldReceive('getBrowseRangeForApi')
            ->once()
            ->andReturn(collect());

        $controller = new class($releaseSearchService, $releaseBrowseService) extends ApiController
        {
            /**
             * @var array{data:mixed,params:array<string,mixed>,xml:bool,offset:int,type:string}|null
             */
            public ?array $capturedOutput = null;

            public function output(mixed $data, array $params, bool $xml, int $offset, string $type = '', array $headers = [])
            {
                $this->capturedOutput = [
                    'data' => $data,
                    'params' => $params,
                    'xml' => $xml,
                    'offset' => $offset,
                    'type' => $type,
                ];
            }
        };

        $controller->api($request);
        $this->assertNotNull($controller->capturedOutput);
        $this->assertSame('api', $controller->capturedOutput['type']);
        $this->assertInstanceOf(Collection::class, $controller->capturedOutput['data']);
    }

    public function test_v1_tv_without_search_params_returns_recent_tv_feed(): void
    {
        $token = (string) DB::table('users')->value('api_token');
        $request = Request::create('/api/v1/api', 'GET', [
            't' => 'tv',
            'apikey' => $token,
        ]);

        $releaseSearchService = Mockery::mock(ReleaseSearchService::class);
        $releaseBrowseService = Mockery::mock(ReleaseBrowseService::class);
        $releaseBrowseService->shouldReceive('getBrowseRangeForApi')
            ->once()
            ->andReturn(collect());

        $controller = new class($releaseSearchService, $releaseBrowseService) extends ApiController
        {
            /**
             * @var array{data:mixed,params:array<string,mixed>,xml:bool,offset:int,type:string}|null
             */
            public ?array $capturedOutput = null;

            public function output(mixed $data, array $params, bool $xml, int $offset, string $type = '', array $headers = [])
            {
                $this->capturedOutput = [
                    'data' => $data,
                    'params' => $params,
                    'xml' => $xml,
                    'offset' => $offset,
                    'type' => $type,
                ];
            }
        };

        $controller->api($request);
        $this->assertNotNull($controller->capturedOutput);
        $this->assertSame('api', $controller->capturedOutput['type']);
        $this->assertInstanceOf(Collection::class, $controller->capturedOutput['data']);
    }

    public function test_v1_music_without_query_browses_requested_categories(): void
    {
        $token = (string) DB::table('users')->value('api_token');
        $request = Request::create('/api/v1/api', 'GET', [
            't' => 'music',
            'cat' => '3000,3010,3020,3030,3040,3050,3060,3999',
            'extended' => '1',
            'apikey' => $token,
        ]);

        $releaseSearchService = Mockery::mock(ReleaseSearchService::class);
        $releaseSearchService->shouldNotReceive('apiMusicSearch');
        $releaseBrowseService = Mockery::mock(ReleaseBrowseService::class);
        $releaseBrowseService->shouldReceive('getBrowseRangeForApi')
            ->once()
            ->with(
                1,
                ['3000', '3010', '3020', '3030', '3040', '3050', '3060', '3999'],
                0,
                250,
                'posted_desc',
                -1,
                [5030],
                -1,
                0
            )
            ->andReturn(collect());

        $controller = new class($releaseSearchService, $releaseBrowseService) extends ApiController
        {
            /**
             * @var array{data:mixed,params:array<string,mixed>,xml:bool,offset:int,type:string}|null
             */
            public ?array $capturedOutput = null;

            public function output(mixed $data, array $params, bool $xml, int $offset, string $type = '', array $headers = [])
            {
                $this->capturedOutput = [
                    'data' => $data,
                    'params' => $params,
                    'xml' => $xml,
                    'offset' => $offset,
                    'type' => $type,
                ];
            }
        };

        $controller->api($request);
        $this->assertNotNull($controller->capturedOutput);
        $this->assertSame('api', $controller->capturedOutput['type']);
        $this->assertInstanceOf(Collection::class, $controller->capturedOutput['data']);
    }

    public function test_v1_book_without_query_browses_requested_categories(): void
    {
        $token = (string) DB::table('users')->value('api_token');
        $request = Request::create('/api/v1/api', 'GET', [
            't' => 'book',
            'cat' => '3030,7020,8010',
            'extended' => '1',
            'apikey' => $token,
        ]);

        $releaseSearchService = Mockery::mock(ReleaseSearchService::class);
        $releaseSearchService->shouldNotReceive('apiBookSearch');
        $releaseBrowseService = Mockery::mock(ReleaseBrowseService::class);
        $releaseBrowseService->shouldReceive('getBrowseRangeForApi')
            ->once()
            ->with(
                1,
                ['3030', '7020', '8010'],
                0,
                250,
                'posted_desc',
                -1,
                [5030],
                -1,
                0
            )
            ->andReturn(collect());

        $controller = new class($releaseSearchService, $releaseBrowseService) extends ApiController
        {
            /**
             * @var array{data:mixed,params:array<string,mixed>,xml:bool,offset:int,type:string}|null
             */
            public ?array $capturedOutput = null;

            public function output(mixed $data, array $params, bool $xml, int $offset, string $type = '', array $headers = [])
            {
                $this->capturedOutput = [
                    'data' => $data,
                    'params' => $params,
                    'xml' => $xml,
                    'offset' => $offset,
                    'type' => $type,
                ];
            }
        };

        $controller->api($request);
        $this->assertNotNull($controller->capturedOutput);
        $this->assertSame('api', $controller->capturedOutput['type']);
        $this->assertInstanceOf(Collection::class, $controller->capturedOutput['data']);
    }

    public function test_v1_music_and_book_without_query_default_to_their_root_categories(): void
    {
        $token = (string) DB::table('users')->value('api_token');

        foreach ([
            'music' => [Category::MUSIC_ROOT],
            'book' => [Category::BOOKS_ROOT],
        ] as $type => $expectedCategory) {
            $request = Request::create('/api/v1/api', 'GET', [
                't' => $type,
                'apikey' => $token,
            ]);

            $releaseSearchService = Mockery::mock(ReleaseSearchService::class);
            $releaseBrowseService = Mockery::mock(ReleaseBrowseService::class);
            $releaseBrowseService->shouldReceive('getBrowseRangeForApi')
                ->once()
                ->with(
                    1,
                    $expectedCategory,
                    0,
                    250,
                    'posted_desc',
                    -1,
                    [5030],
                    -1,
                    0
                )
                ->andReturn(collect());

            $controller = new class($releaseSearchService, $releaseBrowseService) extends ApiController
            {
                public ?array $capturedOutput = null;

                public function output(mixed $data, array $params, bool $xml, int $offset, string $type = '', array $headers = [])
                {
                    $this->capturedOutput = compact('data', 'params', 'xml', 'offset', 'type');
                }
            };

            $controller->api($request);
            $this->assertNotNull($controller->capturedOutput);
            $this->assertSame('api', $controller->capturedOutput['type']);
        }
    }

    public function test_v2_audio_without_id_browses_requested_categories(): void
    {
        $token = (string) DB::table('users')->value('api_token');
        $request = Request::create('/api/v2/audio', 'GET', [
            'cat' => '3000,3010,3020,3030,3040,3050,3060,3999',
            'api_token' => $token,
        ]);

        $releaseSearchService = Mockery::mock(ReleaseSearchService::class);
        $releaseSearchService->shouldNotReceive('apiMusicSearch');
        $releaseBrowseService = Mockery::mock(ReleaseBrowseService::class);
        $releaseBrowseService->shouldReceive('getBrowseRangeForApi')
            ->once()
            ->with(
                1,
                ['3000', '3010', '3020', '3030', '3040', '3050', '3060', '3999'],
                0,
                250,
                'posted_desc',
                -1,
                [5030],
                -1,
                0, null, Mockery::type(ApiReleaseFilters::class)
            )
            ->andReturn(collect());

        $controller = new ApiV2Controller($releaseSearchService, $releaseBrowseService);

        $response = $controller->audio($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $response->getData(true)['results']);
    }

    public function test_v2_books_without_id_browses_requested_categories(): void
    {
        $token = (string) DB::table('users')->value('api_token');
        $request = Request::create('/api/v2/books', 'GET', [
            'cat' => '3030,7020,8010',
            'api_token' => $token,
        ]);

        $releaseSearchService = Mockery::mock(ReleaseSearchService::class);
        $releaseSearchService->shouldNotReceive('apiBookSearch');
        $releaseBrowseService = Mockery::mock(ReleaseBrowseService::class);
        $releaseBrowseService->shouldReceive('getBrowseRangeForApi')
            ->once()
            ->with(
                1,
                ['3030', '7020', '8010'],
                0,
                250,
                'posted_desc',
                -1,
                [5030],
                -1,
                0, null, Mockery::type(ApiReleaseFilters::class)
            )
            ->andReturn(collect());

        $controller = new ApiV2Controller($releaseSearchService, $releaseBrowseService);

        $response = $controller->books($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $response->getData(true)['results']);
    }

    public function test_v2_audio_and_books_without_id_default_to_their_root_categories(): void
    {
        $token = (string) DB::table('users')->value('api_token');

        foreach ([
            'audio' => ['method' => 'audio', 'category' => [Category::MUSIC_ROOT]],
            'books' => ['method' => 'books', 'category' => [Category::BOOKS_ROOT]],
        ] as $endpoint => $expectation) {
            $request = Request::create('/api/v2/'.$endpoint, 'GET', [
                'api_token' => $token,
            ]);

            $releaseSearchService = Mockery::mock(ReleaseSearchService::class);
            $releaseBrowseService = Mockery::mock(ReleaseBrowseService::class);
            $releaseBrowseService->shouldReceive('getBrowseRangeForApi')
                ->once()
                ->with(
                    1,
                    $expectation['category'],
                    0,
                    250,
                    'posted_desc',
                    -1,
                    [5030],
                    -1,
                    0, null, Mockery::type(ApiReleaseFilters::class)
                )
                ->andReturn(collect());

            $controller = new ApiV2Controller($releaseSearchService, $releaseBrowseService);
            $response = $controller->{$expectation['method']}($request);

            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame([], $response->getData(true)['results']);
        }
    }

    public function test_v2_movies_and_tv_browse_their_own_categories(): void
    {
        $browse = Mockery::mock(ReleaseBrowseService::class);
        $this->app->instance(ReleaseBrowseService::class, $browse);
        foreach (['movies' => 2000, 'tv' => 5000] as $path => $root) {
            $browse->shouldReceive('getBrowseRangeForApi')->once()->with(1, [$root], 0, 250, 'posted_desc', -1, [5030], -1, 0, null, Mockery::type(ApiReleaseFilters::class))->andReturn([]);
            $this->withToken($this->apiToken())->getJson('/api/v2/'.$path)->assertOk()->assertJsonPath('pagination.total', 0);
        }
    }

    public function test_v1_caps_menu_data_includes_groups_and_genres(): void
    {
        $apiController = app(ApiController::class);
        $reflection = new ReflectionClass($apiController);
        $typeProperty = $reflection->getProperty('type');
        $typeProperty->setValue($apiController, 'caps');

        $menu = $apiController->getForMenu();

        $this->assertSame('alt.binaries.test', $menu['groups'][0]['name']);
        $this->assertArrayHasKey('lastupdate', $menu['groups'][0]);
        $this->assertSame('Test Genre', $menu['genres'][0]['name']);
        $this->assertSame(3000, $menu['genres'][0]['categoryid']);
    }

    public function test_v1_caps_catalogs_are_served_from_cache_between_requests(): void
    {
        $firstResponse = $this->get('/api/v1/api?t=caps')->assertOk()->getContent();
        DB::table('usenet_groups')->insert(['name' => 'alt.binaries.added-later', 'active' => true]);

        $secondResponse = $this->get('/api/v1/api?t=caps')->assertOk()->getContent();

        $this->assertStringContainsString('alt.binaries.test', $firstResponse);
        $this->assertStringContainsString('alt.binaries.test', $secondResponse);
        $this->assertStringNotContainsString('alt.binaries.added-later', $secondResponse);
    }

    public function test_v2_capabilities_includes_groups_and_genres(): void
    {
        $this->getJson('/api/v2/capabilities')
            ->assertOk()
            ->assertJsonPath('groups.0.name', 'alt.binaries.test')
            ->assertJsonPath('genres.0.name', 'Test Genre')
            ->assertJsonPath('genres.0.categoryId', 3000)
            ->assertJsonStructure(['groups' => [['lastUpdate']]]);
    }

    public function test_caps_advertise_the_configured_page_limits(): void
    {
        $this->assertStringContainsString('<limits max="500" default="250"/>', $this->get('/api/v1/api?t=caps')->assertOk()->getContent());
        $this->getJson('/api/v2/capabilities')
            ->assertOk()
            ->assertJsonPath('limits', ['max' => 500, 'default' => 250]);

        config(['nntmux.api.max_limit' => 300, 'nntmux.api.default_limit' => 400]);

        $this->assertStringContainsString('<limits max="300" default="300"/>', $this->get('/api/v1/api?t=caps')->assertOk()->getContent());
        $this->getJson('/api/v2/capabilities')->assertJsonPath('limits', ['max' => 300, 'default' => 300]);
    }

    public function test_v2_details_returns_camel_case_fields(): void
    {
        $token = (string) DB::table('users')->value('api_token');

        $this->getJson('/api/v2/details?api_token='.$token.'&id=release-guid')
            ->assertOk()
            ->assertJsonPath('title', 'Ubuntu.Release')
            ->assertJsonPath('details', 'http://localhost/details/release-guid')
            ->assertJsonPath('link', 'http://localhost/getnzb?id=release-guid.nzb&r='.$token)
            ->assertJsonPath('category', 5030)
            ->assertJsonPath('categoryName', 'TV > SD')
            ->assertJsonStructure(['usenetDate', 'imdbId', 'tmdbId', 'traktId', 'tvAirDate', 'tvdbId', 'tvrageId', 'tvmazeId',
                'publishedAt', 'indexedAt', 'tv' => ['episodeTitle', 'airDate']])
            ->assertJsonMissingPath('size')
            ->assertJsonPath('sizeBytes', 123456)
            ->assertJsonPath('files', 10)
            ->assertJsonPath('grabs', 2)
            ->assertJsonPath('comments', 1)
            ->assertJsonPath('password', 0);

        $this->assertFalse(Cache::has('api_user_stats:'.DB::table('users')->value('id')));
    }

    public function test_v1_nzbadd_stages_differently_named_nzb_and_nfo_fields(): void
    {
        $token = (string) DB::table('users')->value('api_token');

        $this->post('/api/v1/api?t=nzbadd&apikey='.$token, [
            'cat' => '5040',
            'nzb' => UploadedFile::fake()->createWithContent(
                'Release.nzb',
                NzbUpload::XML,
            ),
            'nfo' => UploadedFile::fake()->createWithContent('scene-info.nfo', 'release information'),
        ])->assertOk()
            ->assertHeader('Content-Type', 'text/xml; charset=UTF-8')
            ->assertSee('<success id="0" guid="" categoryid="5040" name="Release" />', false);

        $this->assertNotNull($this->findStagedFile('Release.nzb'));
        $this->assertNotNull($this->findStagedFile('scene-info.nfo'));
        $this->assertNotNull($this->findStagedFile('nntmux-upload.json'));
    }

    public function test_v1_nzbadd_preserves_legacy_file_fallback_and_rejects_mixed_contracts(): void
    {
        $token = (string) DB::table('users')->value('api_token');

        $this->post('/api/v1/api?t=nzbadd&apikey='.$token, [
            'file' => UploadedFile::fake()->createWithContent(
                'Legacy.nzb',
                NzbUpload::XML,
            ),
        ])->assertOk()
            ->assertSee('name="Legacy"', false);

        $this->assertNotNull($this->findStagedFile('Legacy.nzb'));

        $this->post('/api/v1/api?t=nzbadd&apikey='.$token, [
            'file' => UploadedFile::fake()->createWithContent(
                'Mixed.nzb',
                NzbUpload::XML,
            ),
            'nzb' => UploadedFile::fake()->createWithContent(
                'Modern.nzb',
                NzbUpload::XML,
            ),
        ])->assertBadRequest()
            ->assertSee('<error code="201"', false);
    }

    public function test_v2_nzbadd_stages_a_differently_named_nzb_and_nfo(): void
    {
        $token = (string) DB::table('users')->value('api_token');
        $nzb = UploadedFile::fake()->createWithContent(
            'Release.nzb',
            NzbUpload::XML,
        );
        $nfo = UploadedFile::fake()->createWithContent('scene-info.nfo', 'release information');

        $this->post('/api/v2/nzbadd', [
            'api_token' => $token,
            'cat' => '5040',
            'nzb' => $nzb,
            'nfo' => $nfo,
        ])->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'staged')
            ->assertJsonPath('name', 'Release')
            ->assertJsonPath('category', '5040')
            ->assertJsonPath('files.nzb.filename', 'Release.nzb')
            ->assertJsonPath('files.nfo.filename', 'scene-info.nfo');

        $this->assertNotNull($this->findStagedFile('Release.nzb'));
        $this->assertNotNull($this->findStagedFile('scene-info.nfo'));
        $this->assertNotNull($this->findStagedFile('nntmux-upload.json'));
        $this->assertSame(0, DB::table('user_requests')->count());
    }

    public function test_v2_nzbadd_publishes_before_indexing_and_archives_only_after_nfo_import(): void
    {
        $manifest = $this->stageImportPair();
        $folder = $this->nzbUploadFolder;
        $this->artisan('nntmux:import-nzbs', ['--folder' => $folder, '--filename' => true, '--delete' => true])->assertSuccessful();
        $record = app(NzbUploadManifestService::class)->read($manifest);
        self::assertSame('nzb_imported', $record['state']);
        self::assertSame(3072, DB::table('releases')->where('id', $record['release_id'])->value('size'));
        self::assertFileDoesNotExist(dirname($manifest).'/Release.nzb');
        self::assertFileExists(dirname($manifest).'/other.nfo');

        $this->artisan('nntmux:import-nfos', ['--folder' => $folder, '--delete' => true, '--delete-failed' => true])->assertSuccessful();
        self::assertSame('release information', gzuncompress(substr(DB::table('release_nfos')->where('releases_id', $record['release_id'])->value('nfo'), 4)));
        self::assertFileExists($folder.'/.completed/'.$record['upload_id'].'/nntmux-upload.json');
        self::assertSame([], app(NzbUploadManifestService::class)->findManifests($folder));
        $this->artisan('nntmux:import-nzbs', ['--folder' => $folder])->assertSuccessful();
        self::assertSame(2, DB::table('releases')->count());
    }

    public function test_v2_nzbadd_retries_after_failed_publication_without_losing_either_file(): void
    {
        $path = $this->stageImportPair();
        $args = ['--folder' => $this->nzbUploadFolder, '--delete' => true, '--delete-failed' => true];
        $this->app->instance(NzbImportService::class, new class extends NzbImportService
        {
            protected function writeCompressedNzb(string $path, string $contents): bool
            {
                return false;
            }
        });
        $this->artisan('nntmux:import-nzbs', $args)->assertFailed();
        self::assertSame(1, DB::table('releases')->count());
        $manifest = app(NzbUploadManifestService::class)->read($path);
        self::assertSame('nzb_failed', $manifest['state']);
        self::assertSame(1, $manifest['retry_count']);
        $this->artisan('nntmux:import-nfos', $args)->assertSuccessful();
        self::assertFileExists(dirname($path).'/other.nfo');
        self::assertFileExists(dirname($path).'/Release.nzb');
        $this->app->forgetInstance(NzbImportService::class);
        $this->artisan('nntmux:import-nzbs', $args)->assertSuccessful();
        self::assertSame($manifest['pending_guid'], app(NzbUploadManifestService::class)->read($path)['release_guid']);
        $this->artisan('nntmux:import-nfos', $args)->assertSuccessful();
        self::assertSame(1, DB::table('release_nfos')->count());
    }

    public function test_v2_nzbadd_reconciles_commit_before_manifest_write_and_isolates_corrupt_neighbors(): void
    {
        $path = $this->stageImportPair(indexUpdates: 2);
        $args = ['--folder' => $this->nzbUploadFolder, '--filename' => true];
        $manifests = app(NzbUploadManifestService::class);
        $guid = $manifests->reserveGuid($path, NzbUpload::XML);
        $pending = file_get_contents($path);
        $bad = $this->nzbUploadFolder.'/000-bad';
        mkdir($bad);
        file_put_contents($bad.'/nntmux-upload.json', '{');
        file_put_contents($bad.'/invalid.nzb', NzbUpload::XML);
        $this->artisan('nntmux:import-nzbs', $args)->assertFailed();
        self::assertFileExists($bad.'/invalid.nzb');
        self::assertSame($guid, $manifests->read($path)['release_guid']);

        // Emulate a worker disappearing between SQL commit and manifest rename.
        file_put_contents($path, $pending);
        $this->artisan('nntmux:import-nzbs', ['--folder' => dirname($path), '--delete' => true])->assertSuccessful();
        self::assertSame(2, DB::table('releases')->count());
        self::assertSame('nzb_imported', $manifests->read($path)['state']);
        self::assertSame($guid, $manifests->read($path)['release_guid']);
    }

    public function test_v2_nzbadd_refuses_empty_xml_without_staging_either_payload(): void
    {
        $this->post('/api/v2/nzbadd', [
            'api_token' => $this->apiToken(),
            'nzb' => UploadedFile::fake()->createWithContent('Empty.nzb', '<nzb/>'),
            'nfo' => UploadedFile::fake()->createWithContent('other.nfo', 'release information'),
        ])->assertBadRequest()->assertJsonPath('error', 'Invalid NZB payload');
        self::assertDirectoryDoesNotExist($this->nzbUploadFolder);
    }

    private function stageImportPair(int $indexUpdates = 1): string
    {
        config([
            'nntmux.nzb_import_folder' => $this->nzbUploadFolder,
            'nntmux_settings.path_to_nzbs' => $this->nzbUploadFolder.'/.storage/',
            'nntmux.echocli' => false,
        ]);
        ConfigurationTestBuilder::installDefaults();
        Schema::table('releases', function (Blueprint $table): void {
            $table->string('name')->default('');
            $table->string('leftguid')->default('');
            foreach (['nzbstatus', 'isrenamed', 'iscategorized', 'predb_id'] as $column) {
                $table->integer($column)->default(0);
            }
        });
        DB::statement('CREATE TABLE binaryblacklist (id INTEGER, optype INTEGER, status INTEGER, description TEXT, groupname TEXT, regex TEXT, msgcol INTEGER, last_activity TEXT)');
        DB::statement('CREATE TABLE release_nfos (releases_id INTEGER PRIMARY KEY, nfo BLOB)');
        $pdo = DB::connection()->getPdo();
        if ($pdo instanceof Sqlite) {
            $pdo->createFunction('REGEXP', static fn (): int => 0);
        }
        Search::shouldReceive('matchPredbExact')->andReturnNull();
        Search::shouldReceive('updateRelease')->times($indexUpdates)->andReturnUsing(function (int $id): void {
            self::assertSame(0, DB::transactionLevel());
            $guid = DB::table('releases')->where('id', $id)->value('guid');
            self::assertSame(NzbUpload::XML, app(NzbService::class)->readNzbContents($guid));
        });
        $this->post('/api/v2/nzbadd', [
            'api_token' => $this->apiToken(),
            'nzb' => UploadedFile::fake()->createWithContent('Release.nzb', NzbUpload::XML),
            'nfo' => UploadedFile::fake()->createWithContent('other.nfo', 'release information'),
        ])->assertCreated();
        $manifest = $this->findStagedFile('nntmux-upload.json');
        self::assertNotNull($manifest);

        return $manifest;
    }

    public function test_v2_nzbadd_ignores_an_exhausted_api_quota_without_recording_usage(): void
    {
        $userId = (int) DB::table('users')->value('id');
        $token = (string) DB::table('users')->value('api_token');
        DB::table('roles')->where('id', 1)->update(['apirequests' => 0]);
        DB::table('user_requests')->insert([
            'users_id' => $userId,
            'request' => '/api/v2/search?api_token=redacted',
            'timestamp' => now(),
        ]);

        $this->post('/api/v2/nzbadd', [
            'api_token' => $token,
            'nzb' => UploadedFile::fake()->createWithContent(
                'QuotaExempt.nzb',
                NzbUpload::XML,
            ),
        ])->assertCreated();

        $this->assertSame(1, DB::table('user_requests')->count());
        $this->assertNotNull($this->findStagedFile('QuotaExempt.nzb'));
    }

    public function test_v2_nzbadd_requires_posting_privileges(): void
    {
        DB::table('users')->update(['can_post' => false]);
        $token = (string) DB::table('users')->value('api_token');

        $this->post('/api/v2/nzbadd', [
            'api_token' => $token,
            'nzb' => UploadedFile::fake()->createWithContent(
                'Release.nzb',
                NzbUpload::XML,
            ),
        ])->assertForbidden()
            ->assertJsonPath('error', 'Insufficient privileges/not authorized');
    }

    public function test_v2_query_search_passes_the_same_arguments_as_the_equivalent_get(): void
    {
        $token = $this->apiToken();
        $search = $this->bindSearchMocks();
        $search->shouldReceive('apiSearch')
            ->once()
            ->with('ubuntu', -1, 0, 250, -1, [5030], ['2000', '5030'], 0, 'posted_desc', null, Mockery::type(ApiReleaseFilters::class))
            ->andReturn(collect([$this->releaseRow(1)]));

        $query = $this->queryJson('/api/v2/search', ['api_token' => $token, 'id' => 'ubuntu', 'cat' => [2000, 5030]]);
        // Same canonical filters hit the same row-cache entry, so the mock is not called again.
        $get = $this->getJson('/api/v2/search?api_token='.$token.'&id=ubuntu&cat=2000,5030');

        $query->assertOk()->assertJsonPath('results.0.title', 'Ubuntu.Movie.Release');
        $get->assertOk();
        $this->assertSame($get->json('results'), $query->json('results'));
        $this->assertSame('/api/v2/search?cat=2000%2C5030&id=ubuntu', DB::table('user_requests')->value('request'));
    }

    public function test_v1_query_search_returns_xml(): void
    {
        $search = $this->bindSearchMocks();
        $search->shouldReceive('apiSearch')
            ->once()
            ->with('ubuntu', -1, 0, 250, -1, [5030], [-1], 0, 'posted_desc')
            ->andReturn(collect());

        $response = $this->queryJson('/api/v1/api', ['t' => 'search', 'apikey' => $this->apiToken(), 'q' => 'ubuntu']);

        $response->assertOk();
        $this->assertStringContainsString('xml', (string) $response->headers->get('Content-Type'));
        $this->assertSame(1, DB::table('user_requests')->count());
    }

    public function test_legacy_post_and_head_requests_are_unchanged(): void
    {
        $post = $this->post('/api/v1/api', ['t' => 'caps']);

        $post->assertOk()->assertHeader('Accept-Query', 'application/json');
        $this->assertStringNotContainsString('no-store', (string) $post->headers->get('Cache-Control'));

        $this->call('HEAD', '/api/v2/capabilities')->assertOk();
    }

    public function test_v2_query_rejects_missing_and_invalid_tokens_in_the_body(): void
    {
        $this->queryJson('/api/v2/search', ['id' => 'ubuntu'])
            ->assertBadRequest()
            ->assertJsonPath('error', 'Missing parameter (api_token)');

        $this->queryJson('/api/v2/search', ['api_token' => 'invalid-token', 'id' => 'ubuntu'])
            ->assertUnauthorized()
            ->assertJsonPath('error', 'Incorrect user credentials');
    }

    public function test_v2_query_is_rejected_once_the_daily_quota_is_exhausted(): void
    {
        DB::table('roles')->where('id', 1)->update(['apirequests' => 0]);
        DB::table('user_requests')->insert([
            'users_id' => (int) DB::table('users')->value('id'),
            'request' => '/api/v2/search?id=earlier',
            'timestamp' => now(),
        ]);

        $this->queryJson('/api/v2/search', ['api_token' => $this->apiToken(), 'id' => 'ubuntu'])
            ->assertTooManyRequests()
            ->assertJsonPath('error', 'Request limit reached');
    }

    public function test_v2_query_rate_limit_reads_the_body_token_and_429_is_not_cacheable(): void
    {
        DB::table('users')->update(['rate_limit' => 1]);
        $this->bindSearchMocks()->shouldReceive('apiSearch')->once()->andReturn(collect());
        $body = ['api_token' => $this->apiToken(), 'id' => 'ubuntu'];

        $this->queryJson('/api/v2/search', $body)->assertOk();
        $limited = $this->queryJson('/api/v2/search', $body);

        $limited->assertTooManyRequests()->assertHeader('X-RateLimit-Remaining', '0');
        $this->assertNotCacheable($limited);
    }

    public function test_query_requires_exactly_application_json(): void
    {
        $uri = '/api/v2/search';
        $body = (string) json_encode(['api_token' => $this->apiToken(), 'id' => 'ubuntu']);

        $this->queryRaw($uri, $body, 'application/vnd.api+json')->assertStatus(415);
        $this->queryRaw($uri, 'id=ubuntu', 'application/x-www-form-urlencoded')->assertStatus(415);
        $this->queryRaw($uri, $body, 'application/json; charset=latin1')->assertStatus(415);
        $this->assertSame(0, DB::table('user_requests')->count());
    }

    public function test_query_body_over_the_configured_limit_is_rejected(): void
    {
        config(['nntmux.api.query_max_body_bytes' => 64]);

        $this->queryJson('/api/v2/search', ['api_token' => $this->apiToken(), 'id' => str_repeat('a', 64)])
            ->assertStatus(413)
            ->assertJsonPath('error', 'QUERY body exceeds the maximum size');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function invalidQueryBodies(): array
    {
        return [
            'malformed JSON' => ['{"id":', 'QUERY body must be valid JSON without nested values'],
            'JSON array' => ['["ubuntu"]', 'QUERY body must be a JSON object'],
            'nested object' => ['{"id":{"a":1}}', 'Parameter id has an unsupported type'],
            'deeply nested' => ['{"cat":[[2000]]}', 'QUERY body must be valid JSON without nested values'],
            'JSON null' => ['{"id":null}', 'Parameter id has an unsupported type'],
            'boolean' => ['{"id":true}', 'Parameter id has an unsupported type'],
            'cat as object' => ['{"cat":{"0":2000,"1":5030}}', 'Parameter cat has an unsupported type'],
            'list for a scalar parameter' => ['{"id":["a","b"]}', 'Parameter id has an unsupported type'],
        ];
    }

    #[DataProvider('invalidQueryBodies')]
    public function test_query_rejects_invalid_bodies(string $body, string $error): void
    {
        $this->queryRaw('/api/v2/search?api_token='.$this->apiToken(), $body)
            ->assertBadRequest()
            ->assertJsonPath('error', $error);

        $this->assertSame(0, DB::table('user_requests')->count());
    }

    public function test_query_rejects_nested_url_parameters(): void
    {
        $this->queryJson('/api/v2/search?group[a]=x', ['api_token' => $this->apiToken(), 'id' => 'ubuntu'])
            ->assertBadRequest()
            ->assertJsonPath('error', 'Parameter group has an unsupported type');
    }

    public function test_query_rejects_a_parameter_sent_in_both_url_and_body(): void
    {
        $this->queryJson('/api/v2/search?id=debian', ['api_token' => $this->apiToken(), 'id' => 'ubuntu'])
            ->assertBadRequest()
            ->assertJsonPath('error', 'Parameter id must not be sent in both the URL and the body');
    }

    public function test_query_rejects_hostile_field_names_with_a_fixed_well_formed_xml_error(): void
    {
        $response = $this->queryRaw('/api/v1/api', (string) json_encode([
            't' => 'search',
            "<a\"\r\n>" => 1,
        ]));

        $response->assertBadRequest();
        $xml = simplexml_load_string((string) $response->getContent());
        $this->assertNotFalse($xml);
        $this->assertSame('201', (string) $xml['code']);
        $this->assertSame('Parameter names may only contain letters, digits and underscores (max 32)', (string) $xml['description']);
    }

    public function test_query_rejects_more_than_64_parameters(): void
    {
        $body = ['api_token' => $this->apiToken()];
        for ($i = 0; $i < 64; $i++) {
            $body['p'.$i] = 'x';
        }

        $this->queryJson('/api/v2/search', $body)
            ->assertBadRequest()
            ->assertJsonPath('error', 'QUERY requests accept at most 64 parameters');
    }

    public function test_query_empty_values_behave_like_empty_get_parameters(): void
    {
        $token = $this->apiToken();
        $this->bindSearchMocks()->shouldReceive('apiSearch')
            ->once()
            ->with(null, -1, 0, 250, -1, [5030], [-1], 0, 'posted_desc', null, Mockery::type(ApiReleaseFilters::class))
            ->andReturn(collect());

        $this->getJson('/api/v2/search?api_token='.$token.'&id=')->assertOk();
        $this->queryJson('/api/v2/search', ['api_token' => $token, 'id' => ''])->assertOk();
        $this->queryJson('/api/v2/search?id=', ['api_token' => $token])->assertOk();
    }

    public function test_v1_query_refuses_side_effecting_functions_before_recording_usage(): void
    {
        foreach (['get', 'g', 'nzbadd'] as $function) {
            $response = $this->queryJson('/api/v1/api', ['t' => $function, 'apikey' => $this->apiToken(), 'id' => 'release-guid']);

            $response->assertBadRequest();
            $response->assertSee('<error code="203" description="Function not available via QUERY"/>', false);
        }

        $this->assertSame(0, DB::table('user_requests')->count());
        $this->assertSame(0, DB::table('user_downloads')->count());
    }

    public function test_v2_getnzb_does_not_accept_query(): void
    {
        $response = $this->queryJson('/api/v2/getnzb', ['api_token' => $this->apiToken(), 'id' => 'release-guid']);

        $response->assertMethodNotAllowed();
        $this->assertNotCacheable($response);
        $this->assertSame(0, DB::table('user_downloads')->count());
    }

    public function test_accept_query_is_advertised_on_get_and_query_responses(): void
    {
        $get = $this->getJson('/api/v2/search?api_token=invalid-token&id=test');
        $query = $this->queryJson('/api/v2/search', ['api_token' => 'invalid-token', 'id' => 'test']);

        $get->assertHeader('Accept-Query', 'application/json');
        $query->assertHeader('Accept-Query', 'application/json');
        $this->assertStringNotContainsString('no-store', (string) $get->headers->get('Cache-Control'));
        $this->assertNotCacheable($query);
        $this->getJson('/api/v2/capabilities')->assertHeaderMissing('Accept-Query');
    }

    public function test_options_lists_allowed_methods_and_accept_query(): void
    {
        $v2 = $this->call('OPTIONS', '/api/v2/search');
        $v1 = $this->call('OPTIONS', '/api/v1/api');

        $v2->assertNoContent()->assertHeader('Accept-Query', 'application/json');
        $this->assertEqualsCanonicalizing(['GET', 'HEAD', 'QUERY', 'OPTIONS'], explode(', ', (string) $v2->headers->get('Allow')));
        $this->assertEqualsCanonicalizing(['GET', 'HEAD', 'POST', 'QUERY', 'OPTIONS'], explode(', ', (string) $v1->headers->get('Allow')));
    }

    public function test_cors_preflight_allows_query_with_a_json_content_type(): void
    {
        $response = $this->call('OPTIONS', '/api/v2/search', [], [], [], [
            'HTTP_ORIGIN' => 'https://client.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'QUERY',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type',
        ]);

        $response->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
        $this->assertStringContainsString('QUERY', (string) $response->headers->get('Access-Control-Allow-Methods'));
        $this->assertStringContainsString('content-type', strtolower((string) $response->headers->get('Access-Control-Allow-Headers')));
    }

    public function test_cors_exposes_query_headers_to_browser_clients(): void
    {
        $response = $this->queryJson('/api/v2/search', ['api_token' => 'invalid-token'], ['Origin' => 'https://client.example']);

        $response->assertHeader('Access-Control-Allow-Origin', '*');
        $this->assertEqualsCanonicalizing(
            ['accept-query', 'allow'],
            array_map('trim', explode(',', strtolower((string) $response->headers->get('Access-Control-Expose-Headers'))))
        );
    }

    public function test_cursor_cache_uses_the_validated_ordered_position_not_the_encrypted_token(): void
    {
        $path = '/api/v2/search?api_token='.$this->apiToken().'&id=ubuntu&limit=1&cursor=';
        $search = $this->bindSearchMocks();
        $search->shouldReceive('apiSearch')->times(3)->andReturn(
            collect([$this->releaseRow(10)]),
            collect([$this->releaseRow(11)]),
            collect([$this->releaseRow(12)]),
        );
        $codec = app(SearchCursorCodec::class);
        $cursor = $codec->decode($this->getJson($path)->assertOk()->json('pagination.nextCursor'));
        $token = static fn (array $tuple): string => $codec->encode(new SearchCursor(
            $tuple, $cursor->total, $cursor->queryHash, $cursor->driver, $cursor->indexGeneration, time() + 60,
        ));
        $a = $token([100, 42]);
        $b = $token([100, 42]);
        $this->assertNotSame($a, $b);
        $this->getJson($path.urlencode($a))->assertOk()->assertJsonPath('total', 11);
        $this->getJson($path.urlencode($b))->assertOk()->assertJsonPath('total', 11);
        $this->getJson($path.urlencode($token([42, 100])))->assertOk()->assertJsonPath('total', 12);
        $this->getJson($path.urlencode('bad'.$b))->assertBadRequest();
    }

    public function test_browse_variants_share_rows_without_resolving_registration_or_caching_user_metadata(): void
    {
        $token = $this->apiToken();
        $service = Mockery::mock(ReleaseBrowseService::class);
        $service->shouldReceive('getBrowseRangeForApi')->once()->andReturn([$this->releaseRow(1)]);
        $this->app->instance(ReleaseBrowseService::class, $service);
        $url = '/api/v1/api?apikey='.$token.'&cat=2040&t=';
        Cache::forget('api_registration_status');
        $this->get($url.'search')->assertOk()->assertSee('Ubuntu.Movie.Release');
        $this->getJson($url.'movie&o=json&del=1')->assertOk()
            ->assertJsonPath('item.0.link', url('/getnzb').'?id=movie-release-guid.nzb&r='.$token.'&del=1');
        $this->assertFalse(Cache::has('api_registration_status'));
        $this->assertDatabaseCount('user_requests', 2);
    }

    public function test_search_cursor_is_shared_by_equivalent_get_and_query_filters_only(): void
    {
        $token = $this->apiToken();
        $this->bindSearchMocks()->shouldReceive('apiSearch')->andReturn(collect([$this->releaseRow(3)]));

        $cursor = (string) $this->getJson('/api/v2/search?api_token='.$token.'&id=ubuntu&cat=2000,5030&limit=1&cursor=')
            ->assertOk()
            ->json('pagination.nextCursor');
        $this->assertNotSame('', $cursor);

        $equivalent = [
            'QUERY list' => fn (): TestResponse => $this->queryJson('/api/v2/search', ['api_token' => $token, 'id' => 'ubuntu', 'cat' => [2000, 5030], 'limit' => 1, 'cursor' => $cursor]),
            'QUERY csv' => fn (): TestResponse => $this->queryJson('/api/v2/search', ['api_token' => $token, 'id' => 'ubuntu', 'cat' => '2000, 5030', 'limit' => '1', 'cursor' => $cursor]),
            'GET cat[]' => fn (): TestResponse => $this->getJson('/api/v2/search?api_token='.$token.'&id=ubuntu&cat[]=2000&cat[]=5030&limit=1&cursor='.urlencode($cursor)),
        ];
        foreach ($equivalent as $label => $request) {
            $this->assertSame(200, $request()->status(), $label);
        }

        $this->queryJson('/api/v2/search', ['api_token' => $token, 'id' => 'debian', 'cat' => [2000, 5030], 'limit' => 1, 'cursor' => $cursor])
            ->assertBadRequest()
            ->assertJsonPath('error', 'Search cursor does not match this query or index generation.');
        $this->queryJson('/api/v2/movies', ['api_token' => $token, 'id' => 'ubuntu', 'cat' => [2000, 5030], 'limit' => 1, 'cursor' => $cursor])
            ->assertBadRequest()
            ->assertJsonPath('error', 'Search cursor does not match this query or index generation.');
    }

    /** @return array<string, array{string}> */
    public static function partialSearchVersions(): array
    {
        return ['v1' => ['v1'], 'v2' => ['v2']];
    }

    #[DataProvider('partialSearchVersions')]
    public function test_get_and_query_api_searches_share_the_strict_partial_name_policy(string $version): void
    {
        config(['search.drivers.manticore.fuzzy.enabled' => true]);
        $name = 'The.Legend.of.Hanuman.S07';
        $index = Mockery::mock(SearchService::class, [$this->app]);
        $index->shouldReceive('isAvailable')->andReturn(true);
        $index->shouldReceive('getCurrentDriver')->andReturn('manticore');
        $index->shouldNotReceive('searchReleasesWithFuzzy');
        $index->shouldReceive('searchReleasePage')->once()->withArgs(function (ReleaseSearchQuery $query) use ($name): bool {
            $this->assertSame($name, $query->phrases);
            $this->assertTrue($query->partialReleaseName);
            $this->assertFalse($query->tryFuzzy);

            return true;
        })->andReturn(new SearchPage([1, 2], 2, false, 'manticore', documents: [
            ['id' => 1, 'searchname' => $name.'.1080p.WEB-DL.x264-TEST', 'guid' => 'season-pack', 'categories_id' => 5030, 'postdate_ts' => 1792713600, 'adddate_ts' => 1792713600],
            ['id' => 2, 'searchname' => $name.'E01.1080p.WEB-DL.x264-TEST', 'guid' => 'season-episode', 'categories_id' => 5030, 'postdate_ts' => 1792713600, 'adddate_ts' => 1792713600],
        ]));
        $this->app->instance(SearchService::class, $index);
        $parameters = $version === 'v1'
            ? ['apikey' => $this->apiToken(), 't' => 'search', 'o' => 'json', 'q' => $name]
            : ['api_token' => $this->apiToken(), 'id' => $name];
        $path = $version === 'v1' ? '/api/v1/api' : '/api/v2/search';

        foreach ([$this->getJson($path.'?'.http_build_query($parameters)), $this->queryJson($path, $parameters)] as $response) {
            $response->assertOk()
                ->assertSee($name.'.1080p.WEB-DL.x264-TEST', false)
                ->assertSee($name.'E01.1080p.WEB-DL.x264-TEST', false)
                ->assertDontSee('Hanuman.S01', false);
        }
    }

    public function test_search_cursor_from_before_the_matching_change_is_rejected(): void
    {
        $this->bindSearchMocks()->shouldNotReceive('apiSearch');
        $oldHash = hash('sha256', json_encode([
            'endpoint' => 'api/v2/search',
            'params' => ['id' => 'Hanuman S07', 'limit' => '1'],
        ], JSON_THROW_ON_ERROR));
        $cursor = app(SearchCursorCodec::class)->encode(new SearchCursor(
            sortValues: [1], total: 10, queryHash: $oldHash, driver: Search::getCurrentDriver(),
            indexGeneration: (string) config('search.index_generation', '1'), expiresAt: time() + 600,
        ));

        $this->getJson('/api/v2/search?'.http_build_query([
            'api_token' => $this->apiToken(), 'id' => 'Hanuman S07', 'limit' => 1, 'cursor' => $cursor,
        ]))->assertBadRequest()->assertJsonPath('error', 'Search cursor does not match this query or index generation.');
    }

    public function test_query_api_hits_and_downloads_from_query_links_are_registered(): void
    {
        $token = $this->apiToken();
        $userId = (int) DB::table('users')->value('id');
        $nzbFolder = sys_get_temp_dir().'/nntmux-api-matrix-nzbs-'.bin2hex(random_bytes(6));
        config(['nntmux_settings.path_to_nzbs' => $nzbFolder]);
        $nzbFile = app(NzbService::class)->getNzbPath('release-guid', 0, true);
        file_put_contents($nzbFile, (string) gzencode('<?xml version="1.0" encoding="UTF-8"?><nzb xmlns="http://www.newzbin.com/DTD/2003/nzb"></nzb>'));

        try {
            // Two API hits over QUERY: a v1 search and a v2 details lookup.
            $this->bindSearchMocks()->shouldReceive('apiSearch')->once()->andReturn(collect());
            $this->queryJson('/api/v1/api', ['t' => 'search', 'apikey' => $token, 'q' => 'ubuntu'])->assertOk();
            $link = (string) $this->queryJson('/api/v2/details', ['api_token' => $token, 'id' => 'release-guid'])
                ->assertOk()
                ->json('link');

            // The download link returned by the QUERY response registers a grab.
            $download = $this->get($link);
            $download->assertOk()->assertHeader('Content-Type', 'application/x-nzb');
            $download->streamedContent();
        } finally {
            (new Filesystem)->deleteDirectory($nzbFolder);
        }

        $this->assertSame(['/api/v1/api?q=ubuntu&t=search', '/api/v2/details?id=release-guid'],
            DB::table('user_requests')->where('users_id', $userId)->orderBy('id')->pluck('request')->all());
        $this->assertSame(1, DB::table('user_downloads')->where(['users_id' => $userId, 'releases_id' => 1])->count());
        $this->assertSame(1, (int) DB::table('users')->where('id', $userId)->value('grabs'));
        $this->assertNotNull(DB::table('users')->where('id', $userId)->value('lastdownload'));
        $this->assertSame(3, (int) DB::table('releases')->where('guid', 'release-guid')->value('grabs'));

        Cache::forget('api_user_stats:'.$userId);
        $stats = app(ApiUsageService::class)->statistics($userId);
        $this->assertSame(2, (int) $stats->api_count);
        $this->assertSame(1, (int) $stats->grab_count);
    }

    /** @return iterable<string, array{string}> */
    public static function singleDownloads(): iterable
    {
        yield 'token' => ['/getnzb?id=release-guid.nzb&r='];
        yield 'v1' => ['/api/v1/api?t=get&id=release-guid&apikey='];
        yield 'v2' => ['/api/v2/getnzb?id=release-guid.nzb&api_token='];
    }

    #[DataProvider('singleDownloads')]
    public function test_token_download_reads_the_release_once_and_sends_its_metadata_headers(string $path): void
    {
        DB::table('releases')->where('id', 1)->update(['imdbid' => '0133093', 'nfostatus' => 1]);
        $nzbFolder = $this->writeReleaseNzb();
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $response = $this->get($path.$this->apiToken());
            $response->assertOk();
            $this->assertSame(NzbUpload::XML, $response->streamedContent());
        } finally {
            (new Filesystem)->deleteDirectory($nzbFolder);
        }

        $releaseSelects = collect(DB::getQueryLog())
            ->pluck('query')
            ->filter(static fn (string $query): bool => preg_match('/^select .* from "?releases"?/i', $query) === 1);
        $response->assertHeader('X-DNZB-Category', 'TV &gt; SD');
        $response->assertHeader('X-DNZB-MoreInfo', 'http://www.imdb.com/title/tt0133093');
        $response->assertHeader('X-DNZB-NFO', url('/nfo/release-guid'));
        $this->assertCount(1, $releaseSelects);
        $this->assertSame(3, (int) DB::table('releases')->where('id', 1)->value('grabs'));
    }

    public function test_failure_chain_redirects_to_real_nzbs_and_charges_only_the_token_owner(): void
    {
        Schema::create('dnzb_failures', static function (Blueprint $table): void {
            $table->unsignedInteger('release_id');
            $table->unsignedInteger('users_id');
            $table->integer('failed');
            $table->primary(['release_id', 'users_id']);
        });
        Schema::table('releases', static function (Blueprint $table): void {
            $table->integer('nzbstatus')->default(1);
            $table->integer('predb_id')->default(0);
            $table->integer('completion')->default(0);
        });
        $token = $this->apiToken();
        Cache::put(User::categoryExclusionCacheKey(1), []);
        DB::table('roles')->where('id', 1)->update(['downloadrequests' => 3]);
        DB::table('users')->insert(['username' => 'session', 'email' => 'session@example.test', 'password' => 'unused', 'api_token' => 'session-token']);
        DB::table('releases')->where('id', 1)->update(['searchname' => 'Series.S01E02.480p.WEB-DL-A', 'tv_episodes_id' => 23]);
        $original = (array) DB::table('releases')->first();
        $folder = $this->writeReleaseNzb();
        Search::shouldReceive('updateRelease')->times(3);
        Search::shouldReceive('searchReleasesFiltered')->times(3)->andReturn(['ids' => [], 'available' => false]);

        try {
            foreach ([2 => 'repack-guid', 3 => 'other-guid'] as $id => $guid) {
                DB::table('releases')->insert(array_replace($original, [
                    'id' => $id, 'guid' => $guid, 'grabs' => 0,
                    'searchname' => 'Series.S01E02.480p.WEB-DL.'.($id === 2 ? 'REPACK-B' : 'C'),
                ]));
                $path = app(NzbService::class)->getNzbPath($guid, 0, true);
                file_put_contents($path, gzencode(str_replace('Release.mkv', $guid.'.mkv', NzbUpload::XML)));
            }

            $download = $this->get('/getnzb?id=release-guid&r='.$token)->assertOk();
            $this->actingAs(User::findOrFail(2));
            foreach ([2 => 'repack-guid', 3 => 'other-guid'] as $id => $guid) {
                $callback = $this->get($download->headers->get('X-DNZB-Failure'))->assertStatus(303);
                $callback->assertRedirect(url('/getnzb?id='.$guid.'&r='.$token));
                $this->assertDatabaseCount('user_downloads', $id - 1);
                $download = $this->get($callback->headers->get('Location'))->assertOk()
                    ->assertHeader('Content-Type', 'application/x-nzb')
                    ->assertHeader('X-DNZB-Failure', url('/failed?guid='.$guid.'&userid=1&api_token='.$token));
                self::assertTrue($download->headers->hasCacheControlDirective('no-store'));
                self::assertStringContainsString($guid.'.mkv', $download->streamedContent());
                $this->assertDatabaseHas('user_downloads', ['releases_id' => $id, 'users_id' => 1]);
                $this->assertDatabaseHas('releases', ['id' => $id, 'grabs' => 1]);
            }
            $this->get($download->headers->get('X-DNZB-Failure'))->assertNotFound()->assertHeader('X-DNZB-RCode', '404');
            $this->get($callback->headers->get('Location'))->assertTooManyRequests();
            $this->assertDatabaseCount('dnzb_failures', 3);
            $this->assertDatabaseCount('user_downloads', 3);
            $this->assertDatabaseHas('users', ['id' => 1, 'grabs' => 3]);
            $this->assertDatabaseHas('users', ['id' => 2, 'grabs' => 0]);
        } finally {
            (new Filesystem)->deleteDirectory($folder);
        }
    }

    public function test_token_download_reuses_the_cached_api_user(): void
    {
        $token = $this->apiToken();
        $nzbFolder = $this->writeReleaseNzb();

        try {
            $this->get('/getnzb?id=release-guid.nzb&r='.$token)->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get('/getnzb?id=release-guid.nzb&r='.$token)->assertOk();
        } finally {
            (new Filesystem)->deleteDirectory($nzbFolder);
        }

        $userLookups = collect(DB::getQueryLog())
            ->pluck('query')
            ->filter(static fn (string $query): bool => preg_match('/^select .* from "?(users|roles|model_has_roles)"?/i', $query) === 1);
        $this->assertSame([], $userLookups->values()->all());
        $this->assertSame(2, DB::table('user_downloads')->count());
    }

    public function test_v2_getnzb_streams_the_nzb_and_records_one_grab(): void
    {
        $userId = (int) DB::table('users')->value('id');
        $nzbFolder = $this->writeReleaseNzb();

        try {
            $response = $this->withToken($this->apiToken())->get('/api/v2/getnzb?id=release-guid');
            $this->assertNotCacheable($response);
            $response->assertOk()->assertHeader('Content-Type', 'application/x-nzb');
            $this->assertStringContainsString('<nzb', $response->streamedContent());
        } finally {
            (new Filesystem)->deleteDirectory($nzbFolder);
        }

        $this->assertSame(1, DB::table('user_requests')->where('users_id', $userId)->count());
        $this->assertSame(1, DB::table('user_downloads')->where(['users_id' => $userId, 'releases_id' => 1])->count());
    }

    public function test_v2_getnzb_without_a_backing_nzb_file_returns_a_json_404(): void
    {
        config(['nntmux_settings.path_to_nzbs' => sys_get_temp_dir().'/nntmux-api-matrix-missing-'.bin2hex(random_bytes(6))]);

        $this->getJson('/api/v2/getnzb?api_token='.$this->apiToken().'&id=release-guid')
            ->assertNotFound()
            ->assertJsonPath('error', 'NZB file not found!');

        $this->assertSame(0, DB::table('user_downloads')->count());
    }

    public function test_v2_getnzb_with_an_exhausted_download_allowance_returns_a_json_429(): void
    {
        $userId = (int) DB::table('users')->value('id');
        DB::table('roles')->where('id', 1)->update(['downloadrequests' => 1]);
        DB::table('user_downloads')->insert(['users_id' => $userId, 'releases_id' => 1, 'timestamp' => now()]);
        $nzbFolder = $this->writeReleaseNzb();

        try {
            $this->getJson('/api/v2/getnzb?api_token='.$this->apiToken().'&id=release-guid')
                ->assertTooManyRequests()
                ->assertJsonPath('error', 'Download limit reached');
        } finally {
            (new Filesystem)->deleteDirectory($nzbFolder);
        }

        $this->assertSame(1, DB::table('user_downloads')->where('users_id', $userId)->count());
    }

    public function test_v2_getnzb_for_an_unknown_guid_returns_a_json_404(): void
    {
        $this->getJson('/api/v2/getnzb?api_token='.$this->apiToken().'&id=unknown-guid')
            ->assertNotFound()
            ->assertJsonPath('error', 'No such item (the guid you provided has no release in our database)');
    }

    public function test_v2_quota_allows_exactly_the_role_limit_despite_cached_statistics(): void
    {
        $userId = (int) DB::table('users')->value('id');
        DB::table('roles')->where('id', 1)->update(['apirequests' => 2]);
        $this->bindSearchMocks()->shouldReceive('apiSearch')->twice()->andReturn(collect());
        // Warm the 60-second display cache at zero requests.
        app(ApiUsageService::class)->statistics($userId);

        $this->getJson('/api/v2/search?api_token='.$this->apiToken().'&id=one')
            ->assertOk()
            ->assertJsonPath('apiCurrent', 1);
        $this->getJson('/api/v2/search?api_token='.$this->apiToken().'&id=two')
            ->assertOk()
            ->assertJsonPath('apiCurrent', 2);
        $this->getJson('/api/v2/search?api_token='.$this->apiToken().'&id=three')
            ->assertTooManyRequests()
            ->assertJsonPath('error', 'Request limit reached');

        $this->assertSame(2, DB::table('user_requests')->where('users_id', $userId)->count());
    }

    public function test_v1_quota_rejects_a_user_exactly_at_the_role_limit(): void
    {
        DB::table('roles')->where('id', 1)->update(['apirequests' => 1]);
        DB::table('user_requests')->insert([
            'users_id' => (int) DB::table('users')->value('id'),
            'request' => '/api/v1/api?q=earlier&t=search',
            'timestamp' => now(),
        ]);

        $this->get('/api/v1/api?t=search&apikey='.$this->apiToken().'&q=ubuntu')
            ->assertTooManyRequests()
            ->assertSee('Request limit reached (1/1)', false);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidV2PaginationProvider(): array
    {
        return [
            'zero limit' => ['limit=0', 'Incorrect parameter (limit must be a positive integer, at most 500 results are returned)'],
            'non-numeric limit' => ['limit=ten', 'Incorrect parameter (limit must be a positive integer, at most 500 results are returned)'],
            'negative offset' => ['offset=-5', 'Incorrect parameter (offset must be a non-negative integer)'],
            'fractional offset' => ['offset=1.5', 'Incorrect parameter (offset must be a non-negative integer)'],
        ];
    }

    #[DataProvider('invalidV2PaginationProvider')]
    public function test_v2_search_rejects_invalid_pagination(string $parameter, string $error): void
    {
        $this->bindSearchMocks()->shouldNotReceive('apiSearch');

        $this->getJson('/api/v2/search?api_token='.$this->apiToken().'&id=ubuntu&'.$parameter)
            ->assertBadRequest()
            ->assertJsonPath('error', $error);
    }

    public function test_v2_search_caps_limit_at_the_advertised_maximum(): void
    {
        $this->bindSearchMocks()->shouldReceive('apiSearch')
            ->once()
            ->with('ubuntu', -1, 0, 500, -1, [5030], [-1], 0, 'posted_desc', null, Mockery::type(ApiReleaseFilters::class))
            ->andReturn(collect());

        $this->getJson('/api/v2/search?api_token='.$this->apiToken().'&id=ubuntu&limit=5000')->assertOk();
    }

    public function test_v2_get_rejects_array_values_for_scalar_parameters_before_recording_usage(): void
    {
        $this->bindSearchMocks()->shouldNotReceive('apiSearch');

        $this->getJson('/api/v2/search?api_token='.$this->apiToken().'&id[]=ubuntu')
            ->assertBadRequest()
            ->assertJsonPath('error', 'Parameter id has an unsupported type');

        $this->assertSame(0, DB::table('user_requests')->count());
    }

    public function test_v2_anime_passes_minsize_to_the_search(): void
    {
        $this->bindSearchMocks()->shouldReceive('animeSearch')
            ->once()
            ->with(-1, 0, 250, 'naruto', [-1], -1, [5030], -1, 'posted_desc', 1024, Mockery::type(ApiReleaseFilters::class))
            ->andReturn(collect());

        $this->getJson('/api/v2/anime?api_token='.$this->apiToken().'&id=naruto&minsize=1024')->assertOk();
    }

    public function test_v2_search_failure_returns_retryable_503_and_is_not_cached(): void
    {
        $search = $this->bindSearchMocks();
        $search->shouldReceive('apiSearch')->once()->andReturnUsing(function (): Collection {
            app(SearchFailureTracker::class)->record();

            return collect();
        });
        $search->shouldReceive('apiSearch')->once()->andReturn(collect([$this->releaseRow(1)]));

        $this->getJson('/api/v2/search?api_token='.$this->apiToken().'&id=ubuntu')
            ->assertServiceUnavailable()
            ->assertHeader('Retry-After', '30')
            ->assertJsonPath('retryAfter', 30)
            ->assertJsonPath('code', 'search_unavailable')
            ->assertJsonPath('error', 'Search is temporarily unavailable, retry shortly');

        $this->getJson('/api/v2/search?api_token='.$this->apiToken().'&id=ubuntu')
            ->assertOk()
            ->assertJsonCount(1, 'results');
    }

    public function test_v2_search_failure_serves_the_last_known_rows_while_they_are_still_stale_cached(): void
    {
        config(['nntmux.api.release_cache_ttl' => 1, 'nntmux.api.release_cache_jitter' => 0]);
        $search = $this->bindSearchMocks();
        $search->shouldReceive('apiSearch')->once()->andReturn(collect([$this->releaseRow(1)]));
        $search->shouldReceive('apiSearch')->once()->andReturnUsing(function (): Collection {
            app(SearchFailureTracker::class)->record();

            return collect();
        });

        $this->getJson('/api/v2/search?api_token='.$this->apiToken().'&id=ubuntu')->assertOk()->assertJsonCount(1, 'results');
        $this->travel(5)->seconds();

        $this->getJson('/api/v2/search?api_token='.$this->apiToken().'&id=ubuntu')
            ->assertOk()
            ->assertJsonCount(1, 'results');
    }

    public function test_v2_search_results_include_the_release_guid(): void
    {
        $this->bindSearchMocks()->shouldReceive('apiSearch')->once()->andReturn(collect([$this->releaseRow(1)]));

        $this->getJson('/api/v2/search?api_token='.$this->apiToken().'&id=ubuntu')
            ->assertOk()
            ->assertJsonPath('results.0.guid', 'movie-release-guid')
            ->assertJsonMissingPath('results.0.categories.subcategories')
            ->assertJsonMissingPath('results.0.categoryIds');
    }

    public function test_v2_details_and_indexed_search_show_all_named_subcategories_primary_first(): void
    {
        $this->prepareMedia(true);
        DB::table('root_categories')->where('id', 2000)->update(['title' => 'Movies']);
        $subcategories = [
            ['id' => 2045, 'name' => 'UHD'],
            ['id' => 2060, 'name' => 'BluRay'],
            ['id' => 2090, 'name' => 'X265'],
        ];
        foreach ($subcategories as $category) {
            DB::table('categories')->insert(['id' => $category['id'], 'root_categories_id' => 2000, 'title' => $category['name']]);
        }
        DB::table('categories')->insert([
            ['id' => 5045, 'root_categories_id' => 5000, 'title' => 'UHD'],
            ['id' => 5010, 'root_categories_id' => 5000, 'title' => 'WEB-DL'],
        ]);
        DB::table('releases')->where('id', 1)->update(['categories_id' => 2045]);
        DB::table('release_categories')->insert([
            ['releases_id' => 1, 'categories_id' => 2060],
            ['releases_id' => 1, 'categories_id' => 2090],
        ]);
        Search::shouldReceive('searchReleasesFiltered')->once()->andReturn([
            'ids' => [1, 2], 'total' => 2, 'fuzzy' => false,
            'documents' => [[
                'id' => 1, 'guid' => 'release-guid', 'categories_id' => 2045, 'category_name' => 'Movies > UHD',
                'secondary_category_ids' => [2060, 2090], 'searchname' => 'Movie.UHD.BluRay.2160p.x265',
                'postdate_ts' => 1792713600, 'adddate_ts' => 1792713600,
            ], [
                'id' => 2, 'guid' => 'tv-guid', 'categories_id' => 5045, 'category_name' => 'TV > UHD',
                'secondary_category_ids' => [5010], 'searchname' => 'Show.S01E01.2160p.WEB-DL',
                'postdate_ts' => 1792713599, 'adddate_ts' => 1792713599,
            ]],
        ]);

        $details = $this->getJson('/api/v2/details?id=release-guid')->assertOk();
        $search = $this->getJson('/api/v2/search')->assertOk();
        $this->assertCamelCaseKeys($details->json());
        $this->assertCamelCaseKeys($search->json());
        foreach (['' => $details, 'results.0.' => $search] as $prefix => $response) {
            $response
                ->assertJsonPath($prefix.'category', 2045)
                ->assertJsonPath($prefix.'categories.parentId', 2000)
                ->assertJsonPath($prefix.'categories.id', 2045)
                ->assertJsonPath($prefix.'categories.name', 'UHD')
                ->assertJsonPath($prefix.'categoryIds', [2045, 2060, 2090])
                ->assertJsonPath($prefix.'categories.subcategories', $subcategories);
        }
        $search->assertJsonPath('results.1.categoryIds', [5045, 5010])
            ->assertJsonPath('results.1.categories.subcategories', [
                ['id' => 5045, 'name' => 'UHD'],
                ['id' => 5010, 'name' => 'WEB-DL'],
            ]);
    }

    public function test_v2_capabilities_only_advertise_filters_the_endpoints_apply(): void
    {
        $searching = $this->getJson('/api/v2/capabilities')->assertOk()->json('searching');

        foreach ($searching as $function => $capability) {
            $parameters = explode(',', $capability['supportedParams']);
            $this->assertContains('minage', $parameters, $function);
            $this->assertContains('maxsize', $parameters, $function);
            $this->assertNotContains('genre', $parameters, $function);
        }
        $this->assertContains('minsize', explode(',', $searching['animeSearch']['supportedParams']));
    }

    public function test_name_sorted_api_search_orders_all_index_candidates_by_name_before_paging(): void
    {
        DB::table('releases')->insert(array_merge((array) DB::table('releases')->where('id', 1)->first(), [
            'id' => 2,
            'searchname' => 'Alpha.Release',
            'guid' => 'alpha-guid',
        ]));
        $pdo = DB::connection()->getPdo();
        if ($pdo instanceof Sqlite) {
            $pdo->createFunction('CONCAT', static fn (...$parts): string => implode('', $parts));
        }
        Search::shouldReceive('isAvailable')->andReturn(true);
        Search::shouldReceive('searchReleasePage')
            ->twice()
            ->withArgs(static fn (ReleaseSearchQuery $query): bool => $query->offset === 0 && $query->limit === 2000)
            ->andReturn(new SearchPage(ids: [1, 2], total: 2, fuzzy: false, driver: 'manticore'));
        $service = app(ReleaseSearchService::class);

        $firstPage = $service->apiSearch('release', -1, 0, 1, -1, [], [-1], 0, 'name_asc');
        $secondPage = $service->apiSearch('release', -1, 1, 1, -1, [], [-1], 0, 'name_asc');

        $this->assertInstanceOf(\stdClass::class, $firstPage[0]);
        $this->assertSame(['Alpha.Release'], $firstPage->pluck('searchname')->all());
        $this->assertSame(2, $firstPage[0]->_totalrows);
        $this->assertTrue($firstPage[0]->_search_has_more);
        $this->assertSame(['Ubuntu.Release'], $secondPage->pluck('searchname')->all());
        $this->assertFalse($secondPage[0]->_search_has_more);
    }

    public function test_excluded_categories_do_not_trigger_another_candidate_query(): void
    {
        Search::shouldReceive('isAvailable')->andReturnTrue();
        Search::shouldReceive('searchReleasesByExternalId')->once()->andReturn([1, 2]);
        Search::shouldNotReceive('searchReleasesFiltered');
        $rows = app(ReleaseSearchService::class)->moviesSearch(imDbId: '0133093', cat: [2040], excludedCategories: [2040]);
        $this->assertCount(0, $rows);
    }

    public function test_movie_name_search_filters_every_index_match_before_capping(): void
    {
        config(['search.default' => 'manticore', 'search.drivers.manticore.max_matches' => 7500]);
        Search::shouldReceive('isAvailable')->andReturn(true);
        Search::shouldReceive('searchReleasesFiltered')->once()->with([
            'phrases' => ['searchname' => 'ubuntu'], 'try_fuzzy' => false, 'partial_release_name' => true, 'password_allow_rar' => false,
        ], 7500)->andReturn(['ids' => [1], 'total' => 1, 'fuzzy' => false]);
        Search::shouldReceive('searchReleasesFiltered')->once()->withArgs(
            static fn (array $criteria): bool => ($criteria['release_ids'] ?? []) === [1] && $criteria['phrases'] === null,
        )->andReturn(['ids' => [], 'total' => 0, 'fuzzy' => false]);

        $releases = app(ReleaseSearchService::class)->moviesSearch(name: 'ubuntu');

        $this->assertCount(0, $releases);
    }

    public function test_v2_bearer_and_query_aliases_share_rows_and_keep_tokens_out_of_new_links_and_audits(): void
    {
        $row = $this->releaseRow(2);
        $row->size = '4294967296';
        $row->imdbid = '0816692';
        $this->bindSearchMocks()->shouldReceive('apiSearch')->once()->andReturn(collect([$row]));
        $this->withToken($this->apiToken())->getJson('/api/v2/search?query=ubuntu&limit=1')
            ->assertOk()->assertJsonMissingPath('results.0.size')
            ->assertJsonPath('results.0.sizeBytes', 4294967296)
            ->assertJsonPath('results.0.imdbId', '0816692')
            ->assertJsonPath('results.0.identifiers.imdb', 'tt0816692')
            ->assertJsonPath('results.0.links.download', url('/api/v2/getnzb?id=movie-release-guid'))
            ->assertJsonPath('pagination.nextOffset', 1)->assertJsonPath('usage.requests.remaining', 999);
        $this->queryJson('/api/v2/search', ['api_token' => $this->apiToken(), 'id' => 'ubuntu', 'limit' => 1])
            ->assertOk()->assertJsonPath('apiCurrent', 2);
        $this->assertSame(['/api/v2/search?id=ubuntu&limit=1'], DB::table('user_requests')->distinct()->pluck('request')->all());
        $this->getJson('/api/v2/details?api_token=other&id=release-guid')->assertBadRequest()->assertJsonPath('code', 'invalid_parameter');
        $this->getJson('/api/v2/search?query=example&id=different')->assertBadRequest();
        $this->assertDatabaseCount('user_requests', 2);
    }

    public function test_v2_bearer_and_legacy_tokens_share_the_throttle(): void
    {
        DB::table('users')->update(['rate_limit' => 1]);
        $this->bindSearchMocks()->shouldReceive('apiSearch')->once()->andReturn(collect());
        $this->getJson('/api/v2/search?query=ubuntu', ['Authorization' => 'Bearer '.$this->apiToken()])
            ->assertOk()->assertHeader('X-RateLimit-Remaining', '0');
        $response = $this->getJson('/api/v2/search?id=ubuntu&api_token='.$this->apiToken())
            ->assertTooManyRequests()->assertJsonPath('code', 'rate_limit_exceeded')->assertJsonPath('retryable', true);
        $this->assertSame((int) $response->headers->get('Retry-After'), $response->json('retryAfter'));
        $response->assertJsonMissingPath('retry_after');
        $this->assertDatabaseCount('user_requests', 1);
    }

    public function test_v2_cursor_preserves_filter_bounds_and_advances_offset_across_methods(): void
    {
        $this->bindSearchMocks()->shouldReceive('apiSearch')->twice()->andReturn(collect([$this->releaseRow(2)]), collect([$this->releaseRow(2)]));
        $this->withToken($this->apiToken());
        $cursor = $this->getJson('/api/v2/search?query=ubuntu&limit=1&minage=2&maxsize=4096&cursor=')
            ->assertOk()->assertJsonPath('pagination.offset', 0)->assertJsonPath('pagination.hasMore', true)->json('pagination.nextCursor');
        $body = ['id' => 'ubuntu', 'limit' => 1, 'minage' => 2, 'maxsize' => 4096, 'cursor' => $cursor, 'api_token' => $this->apiToken()];
        $this->queryJson('/api/v2/search', $body)->assertOk()->assertJsonPath('pagination.offset', 1)
            ->assertJsonPath('pagination.hasMore', false)->assertJsonPath('pagination.nextCursor', null);
        $body['maxsize'] = 4097;
        $this->queryJson('/api/v2/search', $body)->assertBadRequest()->assertJsonPath('code', 'invalid_cursor');
    }

    public function test_v2_rejects_malformed_filters_and_returns_typed_errors(): void
    {
        $this->withToken($this->apiToken());
        foreach (['search?minage=2&maxage=1', 'search?minsize=7&maxsize=5', 'search?maxsize=-1', 'search?minage=1.1', 'movies?tmdbid=oops', 'movies?year=202', 'tv?tvdbid=1&airdate=2025-02-29', 'details?id=release-guid&include=invalid'] as $path) {
            $this->getJson('/api/v2/'.$path)->assertBadRequest()->assertJsonPath('code', 'invalid_parameter')->assertJsonPath('retryable', false);
        }
        $this->getJson('/api/v2/details?id=unknown')->assertNotFound()->assertJsonPath('code', 'release_not_found');
        $this->withToken('bad')->getJson('/api/v2/search')->assertUnauthorized()->assertJsonPath('code', 'invalid_credentials');
    }

    public function test_v2_capabilities_match_schema_and_public_download_contract(): void
    {
        $caps = $this->getJson('/api/v2/capabilities')->assertOk()
            ->assertJsonPath('api.authentication.0', 'bearer')
            ->assertJsonPath('api.authentication.1', 'api_token')
            ->assertJsonPath('api.features.httpQuery', true)
            ->assertJsonPath('endpoints.getNzb.path', '/api/v2/getnzb')
            ->assertJsonPath('endpoints.nzbAdd.path', '/api/v2/nzbadd')
            ->assertJsonPath('endpoints.tv.authenticationRequired', true)
            ->assertJsonPath('endpoints.tv.identifiers.1', 'tvdbid')
            ->json();
        $this->assertCamelCaseKeys($caps);
        $schema = app(ApiV2Schema::class)->document();
        $release = $schema['components']['schemas']['Release'];
        self::assertArrayNotHasKey('size', $release['properties']);
        self::assertSame('int64', $release['properties']['sizeBytes']['format']);
        $categories = $release['properties']['categories'];
        self::assertSame('integer', $release['properties']['categoryIds']['items']['type']);
        self::assertNotContains('categoryIds', $release['required']);
        self::assertSame(['id', 'name'], $categories['properties']['subcategories']['items']['required']);
        self::assertNotContains('subcategories', $categories['required']);
        foreach ($caps['endpoints'] as $endpoint) {
            foreach ($endpoint['methods'] as $method) {
                $this->assertArrayHasKey(strtolower($method), $schema['paths'][$endpoint['path']]);
            }
        }
        $this->assertDatabaseCount('user_requests', 0);
    }

    public function test_v2_index_and_browse_receive_age_and_size_bounds_before_paging(): void
    {
        $this->freezeTime();
        $cutoff = now()->subSeconds(172800)->timestamp;
        Search::shouldReceive('getCurrentDriver')->andReturn('manticore');
        Search::shouldReceive('isAvailable')->andReturnTrue();
        Search::shouldReceive('searchReleasePage')->once()->withArgs(static fn (ReleaseSearchQuery $query): bool => $query->maxSize === 4294967296 && $query->maxDate === $cutoff && $query->minSize === 12 && $query->limit === 5
        )->andReturn(new SearchPage([], 0, false, 'manticore'));
        Search::shouldReceive('searchReleasesFiltered')->once()->withArgs(static fn (array $criteria, int $limit, int $offset): bool => $criteria['max_date'] === $cutoff && $criteria['max_size'] === 4294967296 && $limit === 5 && $offset === 0
        )->andReturn(['ids' => [], 'total' => 0, 'fuzzy' => false]);
        $this->withToken($this->apiToken());
        $url = '/api/v2/search?minage=2&minsize=12&maxsize=4294967296&limit=5';
        $this->getJson($url.'&query=release')->assertOk()->assertJsonPath('pagination.hasMore', false);
        $this->getJson($url)->assertOk()->assertJsonPath('pagination.total', 0);
    }

    public function test_sql_browse_and_anime_counts_are_scoped_to_bindings_and_release_version(): void
    {
        $this->prepareMedia();
        DB::statement('CREATE TABLE release_nfos (releases_id INTEGER PRIMARY KEY)');
        Schema::table('releases', fn (Blueprint $table) => $table->integer('jpgstatus')->default(0));
        DB::table('releases')->update(['postdate' => now()->subSeconds(86400), 'size' => 100, 'anidbid' => 17]);
        $release = (array) DB::table('releases')->first();
        DB::table('releases')->insert(array_replace($release, ['id' => 2, 'guid' => 'other-release', 'size' => 200]));
        $browse = new ReleaseBrowseService;
        $search = new ReleaseSearchService;
        foreach ([[200, 2], [100, 1], [200, 2], [200, 1]] as $index => [$maxSize, $expected]) {
            if ($index === 3) {
                DB::table('releases')->where('id', 2)->update(['size' => 201]);
                ReleaseBrowseService::bumpCacheVersion();
            }
            $filters = new ApiReleaseFilters(1, $maxSize, []);
            $page = $browse->getBrowseRangeForApi(1, [5030], 0, 1, 'posted_desc', maxAge: 1, minSize: 100, filters: $filters);
            $anime = $search->animeSearch(17, limit: 1, cat: [5030], maxAge: 1, minSize: 100, filters: $filters);

            foreach ([$page, $anime] as $rows) {
                $this->assertCount(1, $rows);
                $this->assertSame($expected, (int) $rows[0]->_totalrows);
                $this->assertSame($expected === 2 ? 200 : 100, (int) $rows[0]->size);
            }
        }
    }

    public function test_v2_music_verifies_index_candidates_against_the_requested_fields(): void
    {
        $this->prepareMedia(true);
        Search::shouldReceive('searchSecondaryIdsByFields')->once()->with(SecondarySearchIndex::Music, ['artist' => 'Artist', 'title' => 'Album'], 2000, '')->andReturn([1, 2]);
        DB::table('musicinfo')->insert([
            ['id' => 1, 'artist' => 'Artist', 'title' => 'Album'],
            ['id' => 2, 'artist' => 'Album', 'title' => 'Artist'],
        ]);
        DB::table('releases')->update(['musicinfo_id' => 2, 'categories_id' => 3010]);
        $this->getJson('/api/v2/audio?artist=Artist&album=Album')->assertOk()->assertJsonCount(0, 'results');
    }

    public function test_v2_structured_metadata_filters_and_shared_details(): void
    {
        $this->prepareMedia();
        DB::table('musicinfo')->insert(['id' => 1, 'artist' => 'Pink Floyd', 'title' => 'The Wall', 'year' => '1979']);
        DB::table('bookinfo')->insert(['id' => 1, 'author' => 'Isaac Asimov', 'title' => 'Foundation']);
        DB::table('releases')->update(['musicinfo_id' => 1, 'categories_id' => 3010, 'nfostatus' => 1, 'haspreview' => -1, 'postdate' => now()->subDays(2)]);
        $url = '/api/v2/audio?artist=Pink&album=Wall&year=1979&include=media,availability&minage=2&maxage=2&maxsize=123456';
        $this->getJson($url)->assertOk()->assertJsonPath('results.0.music.album', 'The Wall')->assertJsonPath('results.0.availability.nfo', true)
            ->assertJsonPath('results.0.availability.preview', null)->assertJsonPath('results.0.group', 'alt.binaries.test');
        $this->getJson($url.'&offset=10')->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonCount(0, 'results');
        foreach (['1979' => '1980', '123456' => '123455', 'minage=2&maxage=2' => 'minage=3&maxage=4', 'minage=2&maxage=2&' => 'minage=0&maxage=1&'] as $key => $replacement) {
            $this->getJson(str_replace((string) $key, $replacement, $url))->assertOk()->assertJsonCount(0, 'results');
        }
        DB::table('releases')->update(['bookinfo_id' => 1, 'categories_id' => 7020]);
        $this->getJson('/api/v2/books?title=Foundation&author=Asimov&include=media')->assertOk()->assertJsonPath('results.0.book.author', 'Isaac Asimov');
        $this->getJson('/api/v2/details?id=release-guid&include=media')->assertOk()->assertJsonPath('guid', 'release-guid')
            ->assertJsonPath('book.title', 'Foundation')->assertJsonPath('mediaType', 'book')->assertJsonPath('group', 'alt.binaries.test');
    }

    public function test_v2_external_identifiers_year_specials_and_daily_episodes(): void
    {
        $this->prepareMedia();
        Search::shouldReceive('searchReleasesByExternalId')->andReturn([]);
        DB::table('movieinfo')->insert(['id' => 1, 'imdbid' => '0816692', 'tmdbid' => 157336, 'title' => 'Interstellar', 'year' => '2014']);
        DB::table('releases')->update(['categories_id' => 2040, 'movieinfo_id' => 1, 'imdbid' => '0816692']);
        $movie = '/api/v2/movies?imdbid=tt0816692&tmdbid=157336&cat=2040&include=media&year=';
        $this->getJson($movie.'2014')->assertOk()->assertJsonPath('results.0.movie.year', 2014);
        $this->getJson($movie.'2015')->assertOk()->assertJsonCount(0, 'results');
        DB::table('videos')->insert(['id' => 1, 'tvdb' => 123, 'type' => 0]);
        DB::table('tv_episodes')->insert(['id' => 1, 'series' => 0, 'episode' => 3, 'title' => 'Special', 'firstaired' => '2025-11-10']);
        DB::table('releases')->update(['videos_id' => 1, 'tv_episodes_id' => 1, 'categories_id' => 5030]);
        $tv = '/api/v2/tv?tvdbid=123&cat=5030&';
        foreach (['season=0&episode=3', 'season=2025&ep=11/10', 'airdate=2025-11-10'] as $query) {
            $this->getJson($tv.$query)->assertOk()->assertJsonPath('results.0.tv.season', 0)->assertJsonPath('results.0.tv.episodeTitle', 'Special');
        }
        $this->getJson($tv.'season=1&episode=3')->assertOk()->assertJsonCount(0, 'results');
        $this->getJson($tv.'tmdbid=999&query=Ubuntu')->assertOk()->assertJsonCount(0, 'results');

        DB::table('releases')->update(['tv_episodes_id' => TvLookupStatus::SeasonPack->value, 'searchname' => 'Ubuntu.S02.1080p']);
        $this->getJson($tv.'season=2')->assertOk()->assertJsonPath('results.0.tv.season', 2)->assertJsonPath('results.0.tv.episode', null);
        $this->getJson($tv.'season=20')->assertOk()->assertJsonCount(0, 'results');
        $this->getJson($tv.'season=2&episode=3')->assertOk()->assertJsonCount(0, 'results');
    }

    public function test_v2_help_shows_the_token_and_links_directly_to_authenticated_examples(): void
    {
        $this->withoutVite();
        $this->createContentTable();
        Schema::create('users_releases', fn (Blueprint $table) => $table->integer('users_id'));
        $user = User::query()->firstOrFail();
        $user->lastlogin = now();
        $this->actingAs($user);
        $state = (new ReflectionClass(GlobalDataComposer::class))->getProperty('resolvedData');
        $state->setValue(null, null);
        try {
            $this->withoutMiddleware();
            $page = $this->get('/apiv2help')->assertOk()
                ->assertSeeText('Your API Credentials')->assertSeeText('Available Functions')
                ->assertSee(url('/api/v2'))->assertSee(route('apihelp'))
                ->assertSee('type="text" id="apikeyInput" value="api_token='.e($user->api_token).'" readonly', false)
                ->assertSee('Copy API token parameter')->assertSee('Copy token only')
                ->assertDontSee('Reveal')->assertDontSee('apiV2Example')
                ->assertSee('minage=1&maxage=30')->assertSee('sort=size_desc')
                ->assertDontSee('NNTMUX_TOKEN')->assertDontSee('C#')->assertDontSee('Postman')
                ->assertDontSee('OpenAPI')->assertDontSee('Migrating a Newznab integration');
            $page->assertSee('href="'.url('/api/v2/capabilities').'"', false)
                ->assertDontSee('href="'.url('/api/v2/nzbadd'), false);
            $token = rawurlencode($user->api_token);
            foreach (ApiV2Contract::endpoints() as $endpoint) {
                if ($endpoint['authenticationRequired'] && in_array('GET', $endpoint['methods'], true)) {
                    $page->assertSee('href="'.url($endpoint['path']).'?', false);
                }
            }
            foreach (['search?query=ubuntu', 'tv?tvdbid=121361&season=2&episode=3', 'search?query=ubuntu&sort=size_desc'] as $example) {
                $page->assertSee('href="'.e(url('/api/v2/'.$example).'&api_token='.$token).'"', false);
            }
            $this->assertDatabaseCount('user_requests', 0);
            $this->assertDatabaseCount('user_downloads', 0);
        } finally {
            $state->setValue(null, null);
        }
    }

    public function test_v2_developer_downloads_remain_available_separately(): void
    {
        $this->withoutMiddleware();
        $this->get('/apiv2help/openapi')->assertOk()->assertJsonPath('openapi', '3.2.0')
            ->assertJsonPath('paths./api/v2/tv.query.operationId', 'queryTv')
            ->assertJsonPath('components.securitySchemes.bearer.scheme', 'bearer');
        $this->get('/apiv2help/postman')->assertDownload('nntmux_api_v2.postman_collection.json');
        $this->get('/apiv2help/sample')->assertDownload('NNTmuxClient.cs');
    }

    /** @param array<array-key, mixed> $payload */
    private function assertCamelCaseKeys(array $payload): void
    {
        foreach ($payload as $key => $value) {
            if (is_string($key)) {
                self::assertMatchesRegularExpression('/^[a-z][a-zA-Z0-9]*$/D', $key);
            }
            if (is_array($value)) {
                $this->assertCamelCaseKeys($value);
            }
        }
    }

    private function prepareMedia(bool $indexed = false): void
    {
        $this->freezeTime();
        $this->withToken($this->apiToken());
        Cache::put(User::categoryExclusionCacheKey(1), [], 300);
        Search::shouldReceive('getCurrentDriver')->andReturn('manticore');
        Search::shouldReceive('isAvailable')->andReturn($indexed);
        $pdo = DB::connection()->getPdo();
        if ($pdo instanceof Sqlite) {
            $pdo->createFunction('CONCAT', static fn (...$parts): string => implode('', $parts));
        }
        foreach ([2000 => 2040, 3000 => 3010, 7000 => 7020] as $root => $category) {
            DB::table('root_categories')->insert(['id' => $root, 'title' => 'Root']);
            DB::table('categories')->insert(['id' => $category, 'root_categories_id' => $root, 'title' => 'Sub']);
        }
        Schema::table('videos', fn (Blueprint $table) => $table->string('title')->nullable());
        Schema::table('videos', fn (Blueprint $table) => $table->integer('type')->default(0));
        Schema::table('movieinfo', function (Blueprint $table): void {
            $table->string('year');
            $table->string('title');
        });
        foreach (['musicinfo', 'bookinfo', 'anidb_info'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->integer('id');
                foreach (['artist', 'author', 'title', 'year', 'anilist_id', 'anidbid'] as $column) {
                    $table->string($column)->nullable();
                }
            });
        }
    }

    private function writeReleaseNzb(): string
    {
        $nzbFolder = sys_get_temp_dir().'/nntmux-api-matrix-nzbs-'.bin2hex(random_bytes(6));
        config(['nntmux_settings.path_to_nzbs' => $nzbFolder]);
        $nzbFile = app(NzbService::class)->getNzbPath('release-guid', 0, true);
        file_put_contents($nzbFile, (string) gzencode(NzbUpload::XML));

        return $nzbFolder;
    }

    private function apiToken(): string
    {
        return (string) DB::table('users')->value('api_token');
    }

    /**
     * Bind search/browse mocks into the container so HTTP-level requests reach them.
     */
    private function bindSearchMocks(): ReleaseSearchService&Mockery\MockInterface
    {
        $search = Mockery::mock(ReleaseSearchService::class);
        $browse = Mockery::mock(ReleaseBrowseService::class);
        $browse->shouldNotReceive('getBrowseRangeForApi');
        $this->app->instance(ReleaseSearchService::class, $search);
        $this->app->instance(ReleaseBrowseService::class, $browse);

        return $search;
    }

    private function releaseRow(int $totalRows): object
    {
        return (object) [
            '_totalrows' => $totalRows,
            'searchname' => 'Ubuntu.Movie.Release',
            'guid' => 'movie-release-guid',
            'categories_id' => 2040,
            'category_name' => 'Movies > WEBDL',
            'adddate' => '2026-01-03 00:00:00',
            'size' => 123456,
            'totalpart' => 10,
            'grabs' => 2,
            'comments' => 1,
            'passwordstatus' => 0,
            'postdate' => '2026-01-02 00:00:00',
        ];
    }

    private function queryRaw(string $uri, string $content, string $contentType = 'application/json'): TestResponse
    {
        return $this->call('QUERY', $uri, [], [], [], [
            'CONTENT_TYPE' => $contentType,
            'CONTENT_LENGTH' => (string) strlen($content),
            'HTTP_ACCEPT' => 'application/json',
        ], $content);
    }

    private function assertNotCacheable(TestResponse $response): void
    {
        $cacheControl = (string) $response->headers->get('Cache-Control');

        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
    }

    private function createSchema(): void
    {
        Schema::create('roles', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->string('guard_name')->default('web');
            $table->integer('rate_limit')->default(60);
            $table->integer('apirequests')->default(1000);
            $table->integer('downloadrequests')->default(100);
            $table->integer('addyears')->default(0);
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('username')->unique();
            $table->string('email')->unique();
            $table->string('password');
            $table->unsignedInteger('roles_id')->default(1);
            $table->string('api_token')->nullable()->index();
            $table->string('host')->nullable();
            $table->timestamp('apiaccess')->nullable();
            $table->boolean('verified')->default(true);
            $table->timestamp('email_verified_at')->nullable();
            $table->integer('rate_limit')->default(60);
            $table->boolean('can_post')->default(true);
            $table->integer('grabs')->default(0);
            $table->timestamp('lastdownload')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('permissions', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->string('guard_name')->default('web');
            $table->timestamps();
        });

        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->unsignedInteger('role_id');
            $table->string('model_type');
            $table->unsignedInteger('model_id');
            $table->primary(['role_id', 'model_id', 'model_type']);
        });

        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedInteger('permission_id');
            $table->string('model_type');
            $table->unsignedInteger('model_id');
            $table->primary(['permission_id', 'model_id', 'model_type']);
        });

        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedInteger('permission_id');
            $table->unsignedInteger('role_id');
            $table->primary(['permission_id', 'role_id']);
        });

        Schema::create('root_categories', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title')->default('');
            $table->integer('status')->default(1);
        });

        Schema::create('categories', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title')->default('');
            $table->unsignedInteger('root_categories_id')->nullable();
            $table->integer('status')->default(1);
            $table->text('description')->nullable();
        });

        Schema::create('user_excluded_categories', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('users_id');
            $table->unsignedInteger('categories_id');
        });

        Schema::create('user_requests', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('users_id');
            $table->text('request')->nullable();
            $table->timestamp('timestamp')->nullable();
        });

        Schema::create('user_downloads', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('users_id');
            $table->unsignedInteger('releases_id')->nullable();
            $table->timestamp('timestamp')->nullable();
        });

        Schema::create('videos', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('tvdb')->nullable();
            $table->unsignedInteger('trakt')->nullable();
            $table->unsignedInteger('tvrage')->nullable();
            $table->unsignedInteger('tvmaze')->nullable();
            $table->string('imdb')->nullable();
            $table->unsignedInteger('tmdb')->nullable();
        });

        Schema::create('tv_episodes', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('title')->nullable();
            $table->string('series')->nullable();
            $table->string('episode')->nullable();
            $table->date('firstaired')->nullable();
        });

        Schema::create('movieinfo', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('imdbid')->nullable();
            $table->unsignedInteger('tmdbid')->nullable();
            $table->unsignedInteger('traktid')->nullable();
        });

        Schema::create('releases', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('searchname');
            $table->string('guid')->index();
            $table->dateTime('postdate');
            $table->unsignedInteger('categories_id');
            $table->unsignedBigInteger('size');
            $table->unsignedInteger('totalpart');
            $table->string('fromname')->nullable();
            $table->integer('passwordstatus')->default(0);
            $table->unsignedInteger('grabs')->default(0);
            $table->unsignedInteger('comments')->default(0);
            $table->dateTime('adddate');
            $table->unsignedInteger('videos_id')->default(0);
            $table->unsignedInteger('tv_episodes_id')->default(0);
            $table->integer('haspreview')->default(0);
            $table->integer('nfostatus')->default(0);
            $table->integer('anidbid')->default(0);
            $table->integer('bookinfo_id')->default(0);
            $table->string('imdbid')->nullable();
            $table->unsignedInteger('movieinfo_id')->default(0);
            $table->unsignedInteger('musicinfo_id')->default(0);
            $table->unsignedInteger('consoleinfo_id')->default(0);
            $table->unsignedInteger('groups_id')->nullable();
        });

        Schema::create('releases_groups', function (Blueprint $table): void {
            $table->unsignedInteger('releases_id')->default(0);
            $table->unsignedInteger('groups_id')->default(0);
        });

        Schema::create('usenet_groups', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->boolean('active')->default(true);
            $table->string('description')->nullable();
            $table->timestamp('last_updated')->nullable();
        });

        Schema::create('genres', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title');
            $table->integer('type')->default(3000);
            $table->boolean('disabled')->default(false);
        });

        Schema::create('registration_periods', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->boolean('is_enabled')->default(true);
            $table->text('notes')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->unsignedInteger('updated_by')->nullable();
            $table->timestamps();
        });
    }

    private function findStagedFile(string $filename): ?string
    {
        foreach ((new Filesystem)->allFiles($this->nzbUploadFolder) as $file) {
            if ($file->getFilename() === $filename) {
                return $file->getPathname();
            }
        }

        return null;
    }

    private function setEnvironmentValue(string $key, ?string $value): void
    {
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);

            return;
        }

        putenv($key.'='.$value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    private function seedData(): void
    {

        DB::table('roles')->insert([
            [
                'id' => 1,
                'name' => 'User',
                'guard_name' => 'web',
                'rate_limit' => 60,
                'apirequests' => 1000,
                'downloadrequests' => 100,
                'addyears' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 3,
                'name' => 'Disabled',
                'guard_name' => 'web',
                'rate_limit' => 60,
                'apirequests' => 0,
                'downloadrequests' => 0,
                'addyears' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('users')->insert([
            'username' => 'matrix_user',
            'email' => 'matrix@example.test',
            'password' => bcrypt('secret'),
            'roles_id' => 1,
            'api_token' => Str::random(32),
            'verified' => 1,
            'email_verified_at' => now(),
            'rate_limit' => 60,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('root_categories')->insert([
            'id' => 5000,
            'title' => 'TV',
            'status' => 1,
        ]);

        DB::table('categories')->insert([
            'id' => 5030,
            'title' => 'SD',
            'root_categories_id' => 5000,
            'status' => 1,
            'description' => 'TV SD',
        ]);

        DB::table('usenet_groups')->insert([
            'id' => 1,
            'name' => 'alt.binaries.test',
            'active' => 1,
            'description' => 'Test usenet group',
            'last_updated' => now(),
        ]);

        DB::table('releases')->insert([
            'id' => 1,
            'searchname' => 'Ubuntu.Release',
            'guid' => 'release-guid',
            'postdate' => '2026-01-02 00:00:00',
            'categories_id' => 5030,
            'size' => 123456,
            'totalpart' => 10,
            'fromname' => 'poster',
            'passwordstatus' => 0,
            'grabs' => 2,
            'comments' => 1,
            'adddate' => '2026-01-03 00:00:00',
            'videos_id' => 0,
            'tv_episodes_id' => 0,
            'haspreview' => 0,
            'nfostatus' => 0,
            'movieinfo_id' => 0,
            'musicinfo_id' => 0,
            'consoleinfo_id' => 0,
            'groups_id' => 1,
        ]);

        DB::table('genres')->insert([
            'id' => 1,
            'title' => 'Test Genre',
            'type' => 3000,
            'disabled' => 0,
        ]);
    }
}
