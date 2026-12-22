<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\NzbImportStatus;
use App\Services\MovieService;
use App\Services\NfoImportService as LegacyNfoImportService;
use App\Services\NfoService;
use App\Services\Nzb\NfoImportService;
use App\Services\Nzb\NzbUploadManifestService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PDO;
use Psr\Log\LoggerInterface;
use Tests\Support\ConfigurationTestBuilder;
use Tests\TestCase;

final class NfoImportServiceTest extends TestCase
{
    private string $databasePath;

    private string $uploadFolder;

    /** @var array<string, string|false> */
    private array $originalEnvironment = [];

    public function createApplication()
    {
        $this->databasePath = sys_get_temp_dir().'/nntmux-nfo-import-test.sqlite';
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
            'nntmux.echocli' => false,
            'database.connections.sqlite.database' => $this->databasePath,
            'nntmux.tmp_unrar_path' => sys_get_temp_dir().'/nntmux-nfo-import-tmp',
        ]);
        DB::purge();
        DB::reconnect();

        Schema::dropAllTables();
        Schema::create('releases', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('guid')->unique();
            $table->string('searchname')->nullable();
            $table->string('name')->nullable();
            $table->integer('nfostatus')->default(-1);
        });
        Schema::create('release_nfos', function (Blueprint $table): void {
            $table->unsignedInteger('releases_id')->primary();
            $table->binary('nfo')->nullable();
        });

        $this->uploadFolder = sys_get_temp_dir().'/nntmux-nfo-import-'.bin2hex(random_bytes(6));
        (new Filesystem)->makeDirectory($this->uploadFolder, 0775, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->uploadFolder);
        (new Filesystem)->deleteDirectory(sys_get_temp_dir().'/nntmux-nfo-import-tmp');

        if (file_exists($this->databasePath)) {
            unlink($this->databasePath);
        }

        parent::tearDown();

        foreach ($this->originalEnvironment as $key => $value) {
            $this->setEnvironmentValue($key, $value === false ? null : $value);
        }
    }

    public function test_it_replaces_an_existing_nfo_for_the_manifest_release(): void
    {
        $guid = '11111111-1111-4111-8111-111111111111';
        DB::table('releases')->insert(['id' => 1, 'guid' => $guid, 'nfostatus' => -1]);
        DB::table('release_nfos')->insert([
            'releases_id' => 1,
            'nfo' => "\x1f\x8b\x08\x00".gzcompress('old information'),
        ]);

        [$manifestPath, $nfoPath, $manifests] = $this->makeResolvedUpload($guid);
        $service = new NfoImportService(new Filesystem, $manifests, new NfoService);

        $result = $service->importManifest($manifestPath);

        $this->assertSame('imported', $result['status']);
        $stored = DB::table('release_nfos')->where('releases_id', 1)->value('nfo');
        $this->assertIsString($stored);
        $this->assertSame('new release information', gzuncompress(substr($stored, 4)));
        $this->assertSame(1, DB::table('releases')->where('id', 1)->value('nfostatus'));
        $this->assertSame(NzbUploadManifestService::STATE_NFO_IMPORTED, $manifests->read($manifestPath)['state']);
        $this->assertFileExists($nfoPath);
    }

    public function test_nfo_import_log_channel_is_available(): void
    {
        $this->assertInstanceOf(LoggerInterface::class, Log::channel('nfo_import'));
    }

    public function test_it_deletes_a_successfully_imported_nfo_when_requested(): void
    {
        $guid = '22222222-2222-4222-8222-222222222222';
        DB::table('releases')->insert(['id' => 1, 'guid' => $guid, 'nfostatus' => -1]);
        [$manifestPath, $nfoPath, $manifests] = $this->makeResolvedUpload($guid);

        $result = (new NfoImportService(new Filesystem, $manifests, new NfoService))
            ->importManifest($manifestPath, delete: true);

        $this->assertSame('imported', $result['status']);
        $this->assertFileDoesNotExist($nfoPath);
        $this->assertFileExists($manifestPath);
    }

    public function test_duplicate_nzb_manifest_is_not_linked_and_can_delete_its_nfo(): void
    {
        $filesystem = new Filesystem;
        $manifests = new NzbUploadManifestService($filesystem);
        $directory = $this->uploadFolder.'/duplicate';
        $filesystem->makeDirectory($directory, 0775, true);
        $filesystem->put($directory.'/Release.nzb', '<nzb></nzb>');
        $filesystem->put($directory.'/different.nfo', 'duplicate release information');
        $manifestPath = $directory.'/'.NzbUploadManifestService::FILENAME;
        $manifests->create($directory, 'duplicate', 'Release.nzb', 'different.nfo');
        $manifests->recordNzbOutcome(
            $directory.'/Release.nzb',
            NzbImportStatus::Duplicate,
            null,
            null,
        );

        $result = (new NfoImportService($filesystem, $manifests, new NfoService))
            ->importManifest($manifestPath, deleteFailed: true);

        $this->assertSame('skipped', $result['status']);
        $this->assertFileDoesNotExist($directory.'/different.nfo');
        $this->assertSame(NzbUploadManifestService::STATE_NZB_DUPLICATE, $manifests->read($manifestPath)['state']);
    }

    public function test_missing_release_is_terminal_and_cleanup_respects_delete_failed(): void
    {
        [$path, $nfo, $manifests] = $this->makeResolvedUpload('missing');
        $args = ['--folder' => $this->uploadFolder, '--delete' => true];
        $this->artisan('nntmux:import-nfos', $args)->assertFailed();
        self::assertSame('nfo_orphaned', $manifests->read($path)['state']);
        self::assertFileExists($nfo);
        $this->artisan('nntmux:import-nfos', $args)->assertSuccessful();
        self::assertFileExists($nfo);
        $this->artisan('nntmux:import-nfos', $args + ['--delete-failed' => true])->assertSuccessful();
        self::assertFileDoesNotExist($nfo);
    }

    public function test_reused_release_ids_never_receive_paired_nfos(): void
    {
        [$path, $nfo, $manifests] = $this->makeResolvedUpload('previous');
        DB::table('releases')->insert(['id' => 1, 'guid' => 'replacement']);
        $args = ['--folder' => $this->uploadFolder, '--delete' => true, '--delete-failed' => true];
        $this->artisan('nntmux:import-nfos', $args)->assertFailed();
        $this->artisan('nntmux:import-nfos', $args)->assertSuccessful();
        self::assertSame('nfo_orphaned', $manifests->read($path)['state']);
        self::assertFileDoesNotExist($nfo);
        self::assertSame(0, DB::table('release_nfos')->count());
    }

    public function test_database_errors_keep_the_paired_payload_until_the_next_successful_run(): void
    {
        [$path, $nfo, $manifests] = $this->makeResolvedUpload('original');
        DB::table('releases')->insert(['id' => 1, 'guid' => 'original']);
        $args = ['--folder' => $this->uploadFolder, '--delete' => true, '--delete-failed' => true];
        Schema::rename('releases', 'offline');
        $this->artisan('nntmux:import-nfos', $args)->assertFailed();
        self::assertSame('nfo_failed', $manifests->read($path)['state']);
        Schema::rename('offline', 'releases');
        Schema::rename('release_nfos', 'offline_nfos');
        $this->artisan('nntmux:import-nfos', $args)->assertFailed();
        self::assertSame(2, $manifests->read($path)['retry_count']);
        self::assertFileExists($nfo);
        Schema::rename('offline_nfos', 'release_nfos');
        $this->artisan('nntmux:import-nfos', $args)->assertSuccessful();
        self::assertSame('nfo_imported', $manifests->read($path)['state']);
        self::assertFileDoesNotExist($nfo);
    }

    public function test_standalone_inspection_failure_does_not_delete_the_upload(): void
    {
        ConfigurationTestBuilder::installDefaults();
        $file = $this->uploadFolder.'/Standalone.nfo';
        file_put_contents($file, 'standalone release information');
        config(['nntmux.tmp_unrar_path' => $this->uploadFolder.'/unavailable/']);
        DB::table('releases')->insert(['id' => 1, 'guid' => 'legacy', 'searchname' => 'Standalone']);
        $this->app->instance(LegacyNfoImportService::class, new LegacyNfoImportService(
            new NfoService, $this->createStub(MovieService::class),
        ));
        $this->artisan('nntmux:import-nfos', ['--folder' => $this->uploadFolder, '--delete-failed' => true])->assertFailed();
        self::assertFileExists($file);
        self::assertSame(0, DB::table('release_nfos')->count());
    }

    public function test_mixed_inbox_processes_standalone_nfos_while_a_paired_upload_is_locked(): void
    {
        ConfigurationTestBuilder::installDefaults();
        [$path, $nfo, $manifests] = $this->makeResolvedUpload('paired');
        DB::table('releases')->insert([
            ['id' => 1, 'guid' => 'paired', 'searchname' => 'Paired'],
            ['id' => 2, 'guid' => 'legacy', 'searchname' => 'Standalone'],
            ['id' => 3, 'guid' => 'unrelated', 'searchname' => 'different'],
        ]);
        $legacy = $this->uploadFolder.'/Standalone.nfo';
        file_put_contents($legacy, 'standalone info');
        $validator = $this->createMock(NfoService::class);
        $validator->expects(self::once())->method('validateNfoForImport')->willReturn(true);
        $this->app->instance(LegacyNfoImportService::class, new LegacyNfoImportService(
            $validator, $this->createStub(MovieService::class),
        ));
        $args = ['--folder' => $this->uploadFolder, '--delete' => true, '--delete-failed' => true,
            '--no-process-tv' => true, '--no-process-imdb' => true];
        $manifests->withLock(dirname($path), function () use ($args): void {
            $this->artisan('nntmux:import-nfos', $args)->assertSuccessful();
        });
        self::assertFileExists($nfo);
        self::assertFileDoesNotExist($legacy);
        self::assertSame([2], DB::table('release_nfos')->pluck('releases_id')->all());
        $this->artisan('nntmux:import-nfos', $args)->assertSuccessful();
        self::assertSame([1, 2], DB::table('release_nfos')->orderBy('releases_id')->pluck('releases_id')->all());
    }

    public function test_it_rejects_a_manifest_path_that_escapes_the_upload_directory(): void
    {
        $filesystem = new Filesystem;
        $directory = $this->uploadFolder.'/unsafe';
        $filesystem->makeDirectory($directory, 0775, true);
        $outsidePath = $this->uploadFolder.'/outside.nfo';
        $filesystem->put($outsidePath, 'outside information');
        $manifestPath = $directory.'/'.NzbUploadManifestService::FILENAME;
        $filesystem->put($manifestPath, json_encode([
            'version' => 1,
            'upload_id' => 'unsafe',
            'state' => NzbUploadManifestService::STATE_NZB_IMPORTED,
            'nzb' => ['filename' => 'Release.nzb'],
            'nfo' => ['filename' => '../outside.nfo'],
            'release_id' => 1,
            'release_guid' => 'unsafe-guid',
        ], JSON_THROW_ON_ERROR));

        $manifests = new NzbUploadManifestService($filesystem);
        $result = (new NfoImportService($filesystem, $manifests, new NfoService))
            ->importManifest($manifestPath, deleteFailed: true);

        $this->assertSame('failed', $result['status']);
        $this->assertFileExists($outsidePath);
    }

    /**
     * @return array{string,string,NzbUploadManifestService}
     */
    private function makeResolvedUpload(string $guid): array
    {
        $filesystem = new Filesystem;
        $manifests = new NzbUploadManifestService($filesystem);
        $directory = $this->uploadFolder.'/resolved';
        $filesystem->makeDirectory($directory, 0775, true);
        $nzbPath = $directory.'/Release.nzb';
        $nfoPath = $directory.'/different.nfo';
        $filesystem->put($nzbPath, '<nzb></nzb>');
        $filesystem->put($nfoPath, 'new release information');
        $manifestPath = $directory.'/'.NzbUploadManifestService::FILENAME;
        $manifests->create($directory, 'resolved', 'Release.nzb', 'different.nfo');
        $manifests->recordNzbOutcome($nzbPath, NzbImportStatus::Inserted, 1, $guid);

        return [$manifestPath, $nfoPath, $manifests];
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
}
