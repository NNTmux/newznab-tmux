<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ConfigurationDomain;
use App\Models\Release;
use App\Services\Binaries\BinariesConfig;
use App\Services\CollectionCleanupService;
use App\Services\Nzb\NzbCreationCandidateQuery;
use App\Services\Nzb\NzbService;
use App\Services\ReleaseImageService;
use App\Services\ReleaseProcessingService;
use App\Services\Releases\ReleaseManagementService;
use App\Support\Data\NzbCreationResult;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Tests\Support\ConfigurationTestBuilder;
use Tests\TestCase;

class NzbCreationReliabilityTest extends TestCase
{
    private string $databasePath = '';

    private string $tempNzbPath = '';

    /**
     * @var array<string, string|false>
     */
    private array $originalEnvironment = [];

    public function createApplication()
    {
        $this->databasePath = sys_get_temp_dir().'/nntmux-nzb-creation-reliability-test.sqlite';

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

        $this->tempNzbPath = sys_get_temp_dir().'/nntmux-nzb-reliability-'.uniqid('', true);
        mkdir($this->tempNzbPath, 0777, true);
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $this->databasePath]);
        config(['nntmux_settings.path_to_nzbs' => $this->tempNzbPath]);
        DB::purge();
        DB::reconnect();
        DB::connection()->getPdo()->createFunction('UNIX_TIMESTAMP', static fn (?string $value): int => strtotime((string) $value));

        $this->createSchema();
        NzbCreationCandidateQuery::flushCapabilityCache();
    }

    protected function tearDown(): void
    {
        NzbCreationCandidateQuery::flushCapabilityCache();
        $this->deleteDirectory($this->tempNzbPath);
        if ($this->databasePath !== '' && file_exists($this->databasePath)) {
            unlink($this->databasePath);
        }

        parent::tearDown();

        foreach ($this->originalEnvironment as $key => $value) {
            $this->setEnvironmentValue($key, $value === false ? null : $value);
        }
    }

    public function test_candidate_query_skips_active_claims_and_recovers_stale_claims(): void
    {
        $this->insertRelease(1, 'a', claimedAt: now(), postdate: '2026-07-13 10:00:00');
        $this->insertRelease(2, 'b', claimedAt: now()->subSeconds(301), postdate: '2026-07-13 09:00:00');
        $this->insertRelease(3, 'c', postdate: '2026-07-13 08:00:00');

        $claimed = NzbCreationCandidateQuery::claimBatch(null, 10, 'token-one', ['id']);

        $this->assertSame([2, 3], $claimed->pluck('id')->all());
        $this->assertSame('token-one', DB::table('releases')->where('id', 2)->value('nzb_creation_claim_token'));
        $this->assertSame('claimed', DB::table('releases')->where('id', 1)->value('nzb_creation_claim_token'));
    }

    public function test_deterministic_creation_failure_deletes_release_and_cbp_rows(): void
    {
        $this->insertRelease(1, 'a');
        $this->insertCbp(200, 2000, 1);

        $service = $this->releaseProcessingService(
            NzbCreationResult::deterministic('Collection has invalid data.', [200])
        );

        $this->assertSame(0, $service->createNZBs(null));
        $this->assertSame(0, DB::table('releases')->count());
        $this->assertSame(0, DB::table('collections')->count());
        $this->assertSame(0, DB::table('binaries')->count());
        $this->assertSame(0, DB::table('parts')->count());
    }

    public function test_transient_creation_failure_records_retry_before_threshold(): void
    {
        Log::partialMock();
        $nzbCreationLogger = new RecordingNzbCreationLogger;
        Log::shouldReceive('channel')
            ->once()
            ->with('nzb_creation')
            ->andReturn($nzbCreationLogger);

        $this->insertRelease(1, 'a', attempts: 0);
        $this->insertCbp(200, 2000, 1);

        $service = $this->releaseProcessingService(
            NzbCreationResult::transient('Temporary filesystem failure.', [200])
        );

        $this->assertSame(0, $service->createNZBs(null));
        $this->assertSame(1, DB::table('releases')->count());
        $this->assertSame(1, (int) DB::table('release_nzb_creation_failures')->where('releases_id', 1)->value('attempts'));
        $this->assertSame('Temporary filesystem failure.', DB::table('release_nzb_creation_failures')->where('releases_id', 1)->value('last_error'));
        $this->assertNotNull(DB::table('release_nzb_creation_failures')->where('releases_id', 1)->value('created_at'));
        $this->assertNotNull(DB::table('release_nzb_creation_failures')->where('releases_id', 1)->value('updated_at'));
        $this->assertNull(DB::table('releases')->where('id', 1)->value('nzb_creation_claimed_at'));
        $this->assertSame(1, DB::table('collections')->count());
        $this->assertSame('NZB creation failed; release will be retried', $nzbCreationLogger->warnings[0]['message']);
        $this->assertSame(1, $nzbCreationLogger->warnings[0]['context']['release_id']);
        $this->assertSame(str_repeat('a', 36), $nzbCreationLogger->warnings[0]['context']['guid']);
        $this->assertSame(NzbCreationResult::FAILURE_TRANSIENT, $nzbCreationLogger->warnings[0]['context']['failure_type']);
        $this->assertSame('Temporary filesystem failure.', $nzbCreationLogger->warnings[0]['context']['reason']);
        $this->assertSame(1, $nzbCreationLogger->warnings[0]['context']['next_attempt']);
        $this->assertSame(3, $nzbCreationLogger->warnings[0]['context']['max_attempts']);
    }

    public function test_third_transient_creation_failure_deletes_release_and_cbp_rows(): void
    {
        Log::partialMock();
        $nzbCreationLogger = new RecordingNzbCreationLogger;
        Log::shouldReceive('channel')
            ->once()
            ->with('nzb_creation')
            ->andReturn($nzbCreationLogger);

        $this->insertRelease(1, 'a', attempts: 2);
        $this->insertCbp(200, 2000, 1);

        $service = $this->releaseProcessingService(
            NzbCreationResult::transient('Repeated filesystem failure.', [200])
        );

        $this->assertSame(0, $service->createNZBs(null));
        $this->assertSame(0, DB::table('releases')->count());
        $this->assertSame(0, DB::table('collections')->count());
        $this->assertSame(0, DB::table('binaries')->count());
        $this->assertSame(0, DB::table('parts')->count());
        $this->assertSame(0, DB::table('release_nzb_creation_failures')->count());
        $this->assertSame('Deleting release after NZB creation failure', $nzbCreationLogger->warnings[0]['message']);
        $this->assertSame(1, $nzbCreationLogger->warnings[0]['context']['release_id']);
        $this->assertSame(str_repeat('a', 36), $nzbCreationLogger->warnings[0]['context']['guid']);
        $this->assertSame(NzbCreationResult::FAILURE_TRANSIENT, $nzbCreationLogger->warnings[0]['context']['failure_type']);
        $this->assertSame('Repeated filesystem failure.', $nzbCreationLogger->warnings[0]['context']['reason']);
        $this->assertSame(3, $nzbCreationLogger->warnings[0]['context']['attempt']);
        $this->assertSame(3, $nzbCreationLogger->warnings[0]['context']['max_attempts']);
    }

    public function test_repeated_transient_failure_increments_attempts_and_touches_updated_at(): void
    {
        Log::partialMock();
        Log::shouldReceive('channel')->once()->with('nzb_creation')->andReturn(new RecordingNzbCreationLogger);

        $this->insertRelease(1, 'a');
        $this->insertCbp(200, 2000, 1);
        DB::table('release_nzb_creation_failures')->insert([
            'releases_id' => 1,
            'attempts' => 1,
            'last_error' => 'Earlier failure.',
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);

        $service = $this->releaseProcessingService(
            NzbCreationResult::transient('Another filesystem failure.', [200])
        );

        $this->assertSame(0, $service->createNZBs(null));

        $failure = DB::table('release_nzb_creation_failures')->where('releases_id', 1)->first();

        $this->assertSame(2, (int) $failure->attempts);
        $this->assertSame('Another filesystem failure.', $failure->last_error);
        $this->assertSame('2026-01-01 00:00:00', $failure->created_at);
        $this->assertNotSame('2026-01-01 00:00:00', $failure->updated_at);
    }

    public function test_attempt_cap_holds_when_the_failure_relation_was_dropped(): void
    {
        Log::partialMock();
        $nzbCreationLogger = new RecordingNzbCreationLogger;
        Log::shouldReceive('channel')->once()->with('nzb_creation')->andReturn($nzbCreationLogger);

        $this->insertRelease(1, 'a', attempts: 2);
        $this->insertCbp(200, 2000, 1);

        $service = (new ReleaseProcessingService(
            nzb: new RelationDroppingNzbService(NzbCreationResult::transient('Repeated filesystem failure.', [200])),
            releaseManagement: new DatabaseOnlyReleaseManagementService,
            collectionCleanupService: app(CollectionCleanupService::class),
        ))->setEchoCLI(false);

        $this->assertSame(0, $service->createNZBs(null));
        $this->assertSame(0, DB::table('releases')->count());
        $this->assertSame('Deleting release after NZB creation failure', $nzbCreationLogger->warnings[0]['message']);
        $this->assertSame(3, $nzbCreationLogger->warnings[0]['context']['attempt']);
    }

    public function test_writer_classifies_final_rename_failure_as_transient_without_final_file(): void
    {
        $this->insertRelease(1, 'd');
        $this->insertWritableCbp(200, 2000, 1);
        $release = Release::query()->findOrFail(1);
        $release->setRelation('category', (object) ['title' => 'Misc', 'parent' => (object) ['title' => 'Other']]);

        $nzb = new RenameFailingNzbService(app(CollectionCleanupService::class));
        $result = $nzb->createNzbForRelease($release);

        $this->assertFalse($result->success);
        $this->assertTrue($result->isTransientFailure());
        $this->assertStringContainsString('move temporary NZB into place', $result->reason);
        $this->assertFileDoesNotExist($nzb->getNzbPath($release->guid));
        $this->assertSame(0, (int) DB::table('releases')->where('id', 1)->value('nzbstatus'));
    }

    public function test_writer_streams_multiple_keyset_pages_in_segment_order(): void
    {
        $this->insertRelease(1, 'h');
        DB::table('release_nzb_creation_failures')->insert([
            'releases_id' => 1,
            'attempts' => 1,
            'last_error' => 'Earlier failure.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->insertWritableCbp(200, 2000, 1);
        DB::table('binaries')->where('id', 2000)->update(['totalparts' => 3, 'currentparts' => 3]);
        DB::table('parts')->where('binaries_id', 2000)->delete();
        DB::table('parts')->insert([
            ['binaries_id' => 2000, 'messageid' => '<part02@example.test>', 'partnumber' => 2, 'size' => 200],
            ['binaries_id' => 2000, 'messageid' => '<part01@example.test>', 'partnumber' => 1, 'size' => 100],
            ['binaries_id' => 2000, 'messageid' => '<part03@example.test>', 'partnumber' => 3, 'size' => 300],
        ]);
        $release = Release::query()->findOrFail(1);
        $release->setRelation('category', (object) ['title' => 'Misc', 'parent' => (object) ['title' => 'Other']]);

        $nzb = new NzbService(app(CollectionCleanupService::class), new BinariesConfig(nzbStreamRows: 2));
        $result = $nzb->createNzbForRelease($release);

        $this->assertTrue($result->success, $result->reason);
        $xml = unzipGzipFile((string) $result->path);
        $this->assertIsString($xml);
        $this->assertLessThan(strpos($xml, 'part02@example.test'), strpos($xml, 'part01@example.test'));
        $this->assertLessThan(strpos($xml, 'part03@example.test'), strpos($xml, 'part02@example.test'));
        $this->assertStringContainsString('<group>alt.test</group>', $xml);
        $this->assertSame(0, DB::table('release_nzb_creation_failures')->count());
        $this->assertDatabaseHas('releases', ['id' => 1, 'completion' => 100, 'size' => 600, 'totalpart' => 1]);
    }

    public function test_writer_orders_files_by_collection_then_name_across_batches(): void
    {
        $this->insertRelease(1, 'i');
        $this->insertWritableCbp(200, 2000, 1);
        DB::table('collections')->insert([
            'id' => 100, 'releases_id' => 1, 'fromname' => 'poster@example.test',
            'date' => '2026-07-13 10:00:00', 'xref' => 'alt.test:1', 'groups_id' => 1,
        ]);
        DB::table('binaries')->where('id', 2000)->update(['name' => 'Charlie.rar', 'totalparts' => 2, 'currentparts' => 2]);
        DB::table('binaries')->insert([
            ['id' => 2001, 'collections_id' => 200, 'name' => 'Alpha.rar', 'totalparts' => 2, 'currentparts' => 2],
            ['id' => 2002, 'collections_id' => 200, 'name' => 'Bravo.rar', 'totalparts' => 2, 'currentparts' => 2],
            ['id' => 2003, 'collections_id' => 100, 'name' => 'Zulu.rar', 'totalparts' => 2, 'currentparts' => 2],
        ]);
        DB::table('parts')->where('binaries_id', 2000)->delete();
        foreach ([2000, 2001, 2002, 2003] as $binaryId) {
            DB::table('parts')->insert([
                ['binaries_id' => $binaryId, 'messageid' => "<{$binaryId}-2@example.test>", 'partnumber' => 2, 'size' => 20],
                ['binaries_id' => $binaryId, 'messageid' => "<{$binaryId}-1@example.test>", 'partnumber' => 1, 'size' => 10],
            ]);
        }

        // A two-segment budget forces one batch per binary.
        $xml = $this->writeNzb(new BinariesConfig(nzbStreamRows: 2));

        $this->assertSame(
            ['Zulu.rar (1/2)', 'Alpha.rar (1/2)', 'Bravo.rar (1/2)', 'Charlie.rar (1/2)'],
            $this->attributeValues($xml, 'subject')
        );
        $this->assertSame(
            ['2003-1', '2003-2', '2001-1', '2001-2', '2002-1', '2002-2', '2000-1', '2000-2'],
            $this->segmentIds($xml)
        );
    }

    public function test_writer_pages_a_binary_larger_than_the_segment_budget(): void
    {
        $this->insertRelease(1, 'j');
        $this->insertWritableCbp(200, 2000, 1);
        DB::table('binaries')->where('id', 2000)->update(['totalparts' => 5, 'currentparts' => 5]);
        DB::table('parts')->where('binaries_id', 2000)->delete();
        foreach ([4, 1, 5, 3, 2] as $partNumber) {
            DB::table('parts')->insert([
                'binaries_id' => 2000, 'messageid' => "<2000-{$partNumber}@example.test>", 'partnumber' => $partNumber, 'size' => 10,
            ]);
        }

        $xml = $this->writeNzb(new BinariesConfig(nzbStreamRows: 2));

        $this->assertSame(['2000-1', '2000-2', '2000-3', '2000-4', '2000-5'], $this->segmentIds($xml));
        $this->assertSame(1, substr_count($xml, '<file '));
    }

    public function test_writer_uses_actual_segment_totals_and_bytes_for_small_releases(): void
    {
        ConfigurationTestBuilder::update(ConfigurationDomain::Ingestion, ['completion_percent' => 75]);
        $this->insertRelease(1, 'j');
        $this->insertRelease(2, 'k');
        $this->insertWritableCbp(200, 2000, 1);
        DB::table('binaries')->where('id', 2000)->update(['totalparts' => 4, 'currentparts' => 4]);
        DB::table('parts')->insert([
            ['binaries_id' => 2000, 'messageid' => '<third@example.test>', 'partnumber' => 3, 'size' => 300],
            ['binaries_id' => 2000, 'messageid' => '<fourth@example.test>', 'partnumber' => 4, 'size' => 400],
        ]);
        $this->writeNzb(new BinariesConfig(nzbStreamRows: 2));

        $this->assertDatabaseHas('releases', ['id' => 1, 'nzbstatus' => 1, 'completion' => 75, 'size' => 800, 'totalpart' => 1]);
        $this->assertDatabaseHas('releases', ['id' => 2, 'completion' => 0]);
    }

    public function test_writer_refuses_a_sparse_nzb_even_when_the_cached_count_was_complete(): void
    {
        $this->insertRelease(1, 'j');
        $this->insertWritableCbp(200, 2000, 1);
        DB::table('binaries')->update(['totalparts' => 10, 'currentparts' => 10]);
        $release = Release::query()->findOrFail(1);
        $nzb = app(NzbService::class);
        $result = $nzb->createNzbForRelease($release);

        self::assertTrue($result->isDeterministicFailure());
        self::assertFileDoesNotExist($nzb->getNzbPath($release->guid));
        $this->assertDatabaseHas('releases', ['id' => 1, 'nzbstatus' => 0, 'completion' => 0]);
    }

    public function test_each_collection_must_pass_before_combining_segment_counts(): void
    {
        ConfigurationTestBuilder::update(ConfigurationDomain::Ingestion, ['completion_percent' => 60]);
        $this->insertRelease(1, 'j');
        $this->insertWritableCbp(200, 2000, 1);
        DB::table('collections')->insert([
            'id' => 201, 'releases_id' => 1, 'fromname' => 'poster@example.test',
            'date' => '2026-07-13 10:00:00', 'xref' => 'alt.test:1', 'groups_id' => 1, 'totalfiles' => 1,
        ]);
        DB::table('binaries')->insert(['id' => 2001, 'collections_id' => 201, 'name' => 'Second.rar', 'totalparts' => 2]);
        DB::table('parts')->insert(['binaries_id' => 2001, 'messageid' => '<second@example.test>', 'partnumber' => 1, 'size' => 200]);

        $release = Release::query()->findOrFail(1);
        $nzb = app(NzbService::class);
        $this->assertTrue($nzb->createNzbForRelease($release)->isDeterministicFailure());
        $this->assertFileDoesNotExist($nzb->getNzbPath($release->guid));

        ConfigurationTestBuilder::update(ConfigurationDomain::Ingestion, ['completion_percent' => 50]);
        $this->writeNzb(new BinariesConfig(nzbStreamRows: 1));
        $this->assertEqualsWithDelta(200 / 3, (float) $release->refresh()->completion, 0.00001);
        $this->assertDatabaseHas('releases', ['id' => 1, 'size' => 300, 'totalpart' => 2]);
    }

    public function test_split_sets_require_every_segment_even_if_the_site_threshold_is_met(): void
    {
        ConfigurationTestBuilder::update(ConfigurationDomain::Ingestion, ['completion_percent' => 50]);
        $this->insertRelease(1, 'j');
        $this->insertWritableCbp(200, 2000, 1);
        DB::table('collections')->update(['subject' => 'Example__NZBSPLIT__12345678__NZBSPLIT__Example.7z.001', 'totalfiles' => 1]);
        DB::table('binaries')->update(['totalparts' => 2]);
        $release = Release::query()->findOrFail(1);
        $nzb = app(NzbService::class);

        $this->assertTrue($nzb->createNzbForRelease($release)->isDeterministicFailure());
        $this->assertFileDoesNotExist($nzb->getNzbPath($release->guid));
    }

    /** @return array<string, array{int, int}> */
    public static function invalidSegments(): array
    {
        return [
            'duplicate within a batch' => [1, 10],
            'duplicate across pages' => [1, 1],
            'zero before the first page' => [0, 1],
            'above the declared total' => [3, 10],
        ];
    }

    #[DataProvider('invalidSegments')]
    public function test_writer_rejects_invalid_segment_numbers(int $number, int $pageSize): void
    {
        $this->insertRelease(1, 'j');
        $this->insertWritableCbp(200, 2000, 1);
        DB::table('binaries')->update(['totalparts' => 2, 'currentparts' => 3]);
        DB::table('parts')->insert([
            ['binaries_id' => 2000, 'messageid' => '<extra@example.test>', 'partnumber' => $number, 'size' => 100],
            ['binaries_id' => 2000, 'messageid' => '<last@example.test>', 'partnumber' => 2, 'size' => 100],
        ]);
        $release = Release::query()->findOrFail(1);
        $nzb = new NzbService(app(CollectionCleanupService::class), new BinariesConfig(nzbStreamRows: $pageSize));
        $result = $nzb->createNzbForRelease($release);

        $this->assertTrue($result->isDeterministicFailure());
        $this->assertSame('Invalid segment number for binary 2000.', $result->reason);
        $this->assertFileDoesNotExist($nzb->getNzbPath($release->guid));
        $this->assertSame([], glob(\dirname($nzb->getNzbPath($release->guid)).'/*.tmp*') ?: []);
    }

    public function test_writer_fails_deterministically_when_a_binary_has_no_parts(): void
    {
        $this->insertRelease(1, 'k');
        $this->insertWritableCbp(200, 2000, 1);
        DB::table('binaries')->insert(['id' => 2001, 'collections_id' => 200, 'name' => 'Empty.rar', 'totalparts' => 1]);
        $release = Release::query()->findOrFail(1);
        $release->setRelation('category', (object) ['title' => 'Misc', 'parent' => (object) ['title' => 'Other']]);

        $nzb = new NzbService(app(CollectionCleanupService::class));
        $result = $nzb->createNzbForRelease($release);

        $this->assertTrue($result->isDeterministicFailure());
        $this->assertSame('Binary 2001 has no parts.', $result->reason);
        $this->assertSame([200], $result->collectionIds);
        $this->assertFileDoesNotExist($nzb->getNzbPath($release->guid));
        $this->assertSame([], glob(\dirname($nzb->getNzbPath($release->guid)).'/*.tmp*') ?: []);
    }

    private function writeNzb(BinariesConfig $config): string
    {
        $release = Release::query()->findOrFail(1);
        $release->setRelation('category', (object) ['title' => 'Misc', 'parent' => (object) ['title' => 'Other']]);

        $result = (new NzbService(app(CollectionCleanupService::class), $config))->createNzbForRelease($release);

        $this->assertTrue($result->success, $result->reason);
        $xml = unzipGzipFile((string) $result->path);
        $this->assertIsString($xml);

        return $xml;
    }

    /**
     * @return list<string>
     */
    private function attributeValues(string $xml, string $attribute): array
    {
        preg_match_all('/\b'.preg_quote($attribute, '/').'="([^"]*)"/', $xml, $matches);

        return $matches[1];
    }

    /**
     * Segment message ids in document order, without the surrounding markup and host.
     *
     * @return list<string>
     */
    private function segmentIds(string $xml): array
    {
        preg_match_all('/<segment [^>]*>(?:&lt;)?([^@<&]+)@/', $xml, $matches);

        return $matches[1];
    }

    public function test_stale_temporary_nzb_cleanup_deletes_only_old_temp_files(): void
    {
        $directory = $this->tempNzbPath.'/a';
        mkdir($directory, 0777, true);

        $oldTemporary = $directory.'/'.str_repeat('e', 36).'.nzb.gz.tmp.123.'.str_repeat('a', 12);
        $recentTemporary = $directory.'/'.str_repeat('f', 36).'.nzb.gz.tmp.456.'.str_repeat('b', 12);
        $finalNzb = $directory.'/'.str_repeat('g', 36).'.nzb.gz';

        file_put_contents($oldTemporary, 'old');
        file_put_contents($recentTemporary, 'recent');
        file_put_contents($finalNzb, 'final');
        touch($oldTemporary, time() - 7200);
        touch($recentTemporary, time() - 60);
        touch($finalNzb, time() - 7200);

        $nzb = new NzbService(app(CollectionCleanupService::class));

        $this->assertSame([$oldTemporary], $nzb->findStaleTemporaryNzbPaths(3600));
        $this->assertSame(1, $nzb->cleanupStaleTemporaryNzbs(3600));
        $this->assertFileDoesNotExist($oldTemporary);
        $this->assertFileExists($recentTemporary);
        $this->assertFileExists($finalNzb);
    }

    private function releaseProcessingService(NzbCreationResult $result): ReleaseProcessingService
    {
        return (new ReleaseProcessingService(
            nzb: new FakeNzbCreationService($result),
            releaseManagement: new DatabaseOnlyReleaseManagementService,
            collectionCleanupService: app(CollectionCleanupService::class),
        ))->setEchoCLI(false);
    }

    private function insertRelease(
        int $id,
        string $leftguid,
        int $attempts = 0,
        ?\DateTimeInterface $claimedAt = null,
        string $postdate = '2026-07-13 00:00:00',
    ): void {
        DB::table('releases')->insert([
            'id' => $id,
            'guid' => str_pad($leftguid, 36, $leftguid),
            'leftguid' => $leftguid,
            'name' => 'Release.'.$id,
            'searchname' => 'Release.'.$id,
            'groups_id' => 1,
            'categories_id' => 1,
            'postdate' => $postdate,
            'nzbstatus' => NzbService::NZB_NONE,
            'nzb_creation_claimed_at' => $claimedAt?->format('Y-m-d H:i:s'),
            'nzb_creation_claim_token' => $claimedAt === null ? null : 'claimed',
        ]);

        if ($attempts > 0) {
            DB::table('release_nzb_creation_failures')->insert([
                'releases_id' => $id,
                'attempts' => $attempts,
                'last_error' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function insertCbp(int $collectionId, int $binaryId, int $releaseId): void
    {
        DB::table('collections')->insert([
            'id' => $collectionId,
            'releases_id' => $releaseId,
        ]);
        DB::table('binaries')->insert([
            'id' => $binaryId,
            'collections_id' => $collectionId,
        ]);
        DB::table('parts')->insert([
            'binaries_id' => $binaryId,
        ]);
    }

    private function insertWritableCbp(int $collectionId, int $binaryId, int $releaseId): void
    {
        DB::table('usenet_groups')->insert(['id' => 1, 'name' => 'alt.test']);
        DB::table('collections')->insert([
            'id' => $collectionId,
            'releases_id' => $releaseId,
            'fromname' => 'poster@example.test',
            'date' => '2026-07-13 10:00:00',
            'xref' => 'alt.test:12345',
            'groups_id' => 1,
        ]);
        DB::table('binaries')->insert([
            'id' => $binaryId,
            'collections_id' => $collectionId,
            'name' => 'Example.Release.part01.rar yEnc',
            'totalparts' => 1,
        ]);
        DB::table('parts')->insert([
            'binaries_id' => $binaryId,
            'messageid' => '<part01@example.test>',
            'partnumber' => 1,
            'size' => 100,
        ]);
    }

    private function createSchema(): void
    {
        foreach (['parts', 'binaries', 'collections', 'release_nzb_creation_failures', 'release_nzb_passwords', 'releases', 'categories', 'root_categories', 'usenet_groups'] as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table}");
        }
        DB::statement('CREATE TABLE root_categories (id INTEGER PRIMARY KEY, title VARCHAR(255), status INTEGER DEFAULT 1, disablepreview INTEGER DEFAULT 0)');
        DB::statement('CREATE TABLE categories (id INTEGER PRIMARY KEY, title VARCHAR(255), root_categories_id INTEGER NULL)');
        DB::statement('CREATE TABLE releases (
            id INTEGER PRIMARY KEY,
            guid VARCHAR(64),
            leftguid VARCHAR(1),
            name VARCHAR(255),
            searchname VARCHAR(255),
            groups_id INTEGER,
            categories_id INTEGER,
            postdate DATETIME NULL,
            nzbstatus INTEGER,
            size INTEGER DEFAULT 0,
            totalpart INTEGER DEFAULT 0,
            completion REAL DEFAULT 0,
            nzb_creation_claimed_at DATETIME NULL,
            nzb_creation_claim_token VARCHAR(64) NULL
        )');
        DB::statement('CREATE TABLE release_nzb_creation_failures (
            releases_id INTEGER PRIMARY KEY,
            attempts INTEGER DEFAULT 0,
            last_error TEXT NULL,
            created_at DATETIME NULL,
            updated_at DATETIME NULL,
            FOREIGN KEY (releases_id) REFERENCES releases(id) ON DELETE CASCADE
        )');
        DB::statement('CREATE TABLE release_nzb_passwords (
            releases_id INTEGER PRIMARY KEY,
            password VARCHAR(255) NOT NULL,
            FOREIGN KEY (releases_id) REFERENCES releases(id) ON DELETE CASCADE
        )');
        DB::statement('CREATE TABLE usenet_groups (id INTEGER PRIMARY KEY, name VARCHAR(255))');
        DB::statement('CREATE TABLE collections (
            id INTEGER PRIMARY KEY,
            releases_id INTEGER NULL,
            totalfiles INTEGER DEFAULT 0,
            subject VARCHAR(255) NULL,
            fromname VARCHAR(255) NULL,
            date DATETIME NULL,
            xref TEXT NULL,
            groups_id INTEGER NULL
        )');
        DB::statement('CREATE TABLE binaries (
            id INTEGER PRIMARY KEY,
            collections_id INTEGER,
            name VARCHAR(255) NULL,
            totalparts INTEGER NULL,
            filenumber INTEGER DEFAULT 0,
            currentparts INTEGER NOT NULL DEFAULT 0
        )');
        DB::statement('CREATE TABLE parts (
            binaries_id INTEGER,
            messageid VARCHAR(255) NULL,
            partnumber INTEGER NULL,
            size INTEGER NULL
        )');
        DB::table('root_categories')->insert(['id' => 1, 'title' => 'Other']);
        DB::table('categories')->insert(['id' => 1, 'title' => 'Misc', 'root_categories_id' => 1]);
    }

    private function deleteDirectory(string $path): void
    {
        if ($path === '' || ! is_dir($path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isDir() && ! $item->isLink()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }

        rmdir($path);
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

class FakeNzbCreationService extends NzbService
{
    public function __construct(private readonly NzbCreationResult $result)
    {
        parent::__construct(app(CollectionCleanupService::class));
    }

    public function createNzbForRelease(Release $release): NzbCreationResult
    {
        return $this->result;
    }
}

class RelationDroppingNzbService extends FakeNzbCreationService
{
    public function createNzbForRelease(Release $release): NzbCreationResult
    {
        $release->unsetRelation('nzbCreationFailure');

        return parent::createNzbForRelease($release);
    }
}

class DatabaseOnlyReleaseManagementService extends ReleaseManagementService
{
    /**
     * @param  array<string, mixed>  $identifiers
     */
    public function deleteSingleWithService(array $identifiers, NzbService $nzb, ReleaseImageService $releaseImage): void
    {
        Release::query()->where('guid', $identifiers['g'])->delete();
    }
}

class RenameFailingNzbService extends NzbService
{
    protected function moveTemporaryNzbIntoPlace(string $temporaryPath, string $finalPath): bool
    {
        return false;
    }
}

class RecordingNzbCreationLogger extends AbstractLogger
{
    /**
     * @var list<array{level: mixed, message: string, context: array<string, mixed>}>
     */
    public array $warnings = [];

    /**
     * @param  array<string, mixed>  $context
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->warnings[] = [
            'level' => $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}
