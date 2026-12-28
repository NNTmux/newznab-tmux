<?php

namespace Tests\Feature;

use App\Services\Binaries\BinariesConfig;
use App\Services\Binaries\BinariesService;
use App\Services\Binaries\BinaryHandler;
use App\Services\Binaries\CollectionHandler;
use App\Services\Binaries\CrossPostOwnership;
use App\Services\Binaries\HeaderParser;
use App\Services\Binaries\HeaderStorageService;
use App\Services\Binaries\HeaderStorageTransaction;
use App\Services\Binaries\PartHandler;
use App\Services\BlacklistService;
use App\Services\CollectionsCleaningService;
use App\Services\NNTP\NNTPService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BinariesStorageInternalsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge();
        DB::reconnect();
    }

    public function test_header_parser_excludes_usenet_index_posts_and_returns_received_numbers(): void
    {
        $parser = new HeaderParser(new class extends BlacklistService
        {
            public function isBlackListed(array $msg, string $groupName): bool
            {
                return false;
            }
        });

        $result = $parser->parse([
            $this->rawHeader(101, 'Example.Release (1/2)'),
            $this->rawHeader(102, 'Usenet Index Post Example.Release (1/1)'),
            ['Subject' => 'Missing number (1/1)'],
        ], 'alt.test');

        $this->assertSame([101, 102], $result['received']);
        $this->assertCount(1, $result['headers']);
        $this->assertSame(1, $result['notYEnc']);
    }

    public function test_part_handler_ignored_duplicate_is_not_reported_failed(): void
    {
        DB::statement('CREATE TABLE parts (
            binaries_id INT,
            number INT,
            messageid VARCHAR(255),
            partnumber INT,
            size INT,
            UNIQUE(binaries_id, partnumber)
        )');

        $handler = new PartHandler(100);
        $this->assertTrue($handler->addPart(1, $this->parsedHeader(201, 1)));
        $this->assertTrue($handler->flush());
        $this->assertSame([201], $handler->getInsertedNumbers());
        $this->assertSame([], $handler->getFailedNumbers());

        $this->assertTrue($handler->addPart(1, $this->parsedHeader(201, 1)));
        $this->assertTrue($handler->flush());
        $this->assertSame([], $handler->getFailedNumbers());
        $this->assertSame(1, DB::table('parts')->count());
    }

    public function test_binary_handler_flushes_cached_article_aggregate_updates(): void
    {
        DB::statement('CREATE TABLE binaries (
            id INTEGER PRIMARY KEY,
            binaryhash BLOB,
            name VARCHAR(255),
            collections_id INT,
            totalparts INT,
            currentparts INT,
            filenumber INT,
            partsize INT,
            partcheck INT DEFAULT 0,
            UNIQUE(binaryhash, collections_id)
        )');
        DB::statement('CREATE TABLE parts (
            binaries_id INT,
            number INT,
            messageid VARCHAR(255),
            partnumber INT,
            size INT,
            UNIQUE(binaries_id, partnumber)
        )');

        $handler = new BinaryHandler;
        $first = $this->parsedHeader(251, 1, 'Aggregate.Release', 100);
        $second = $this->parsedHeader(252, 2, 'Aggregate.Release', 50);

        $binaryId = $handler->getOrCreateBinary($first, 1, 1, 0);
        $this->assertNotNull($binaryId);
        $this->assertSame($binaryId, $handler->getOrCreateBinary($second, 1, 1, 0));
        DB::table('parts')->insert([
            ['binaries_id' => $binaryId, 'number' => 251, 'messageid' => '<251@example>', 'partnumber' => 1, 'size' => 100],
            ['binaries_id' => $binaryId, 'number' => 252, 'messageid' => '<252@example>', 'partnumber' => 2, 'size' => 50],
        ]);
        $this->assertTrue($handler->refreshAggregates([$binaryId]));

        $binary = DB::table('binaries')->where('id', $binaryId)->first();
        $this->assertSame(2, (int) $binary->currentparts);
        $this->assertSame(150, (int) $binary->partsize);
    }

    public function test_sqlite_rollback_cleanup_keeps_unrelated_parts_with_same_article_number(): void
    {
        DB::statement('CREATE TABLE collections (id INTEGER PRIMARY KEY, collectionhash VARCHAR(40), noise VARCHAR(64))');
        DB::statement('CREATE TABLE binaries (id INTEGER PRIMARY KEY, collections_id INT)');
        DB::statement('CREATE TABLE parts (binaries_id INT, number INT, messageid VARCHAR(255), UNIQUE(binaries_id, number))');

        DB::table('collections')->insert(['id' => 1, 'collectionhash' => 'keep', 'noise' => '']);
        DB::table('binaries')->insert(['id' => 1, 'collections_id' => 1]);
        DB::table('parts')->insert(['binaries_id' => 1, 'number' => 777, 'messageid' => '<keep@example>']);

        $collectionHandler = new CollectionHandler;
        $binaryHandler = new BinaryHandler;
        $partHandler = new PartHandler;
        $transaction = new HeaderStorageTransaction($collectionHandler, $binaryHandler, $partHandler);

        $transaction->begin();
        DB::table('collections')->insert(['id' => 2, 'collectionhash' => 'rollback', 'noise' => $transaction->getBatchNoise()]);
        DB::table('binaries')->insert(['id' => 2, 'collections_id' => 2]);
        DB::table('parts')->insert(['binaries_id' => 2, 'number' => 777, 'messageid' => '<rollback@example>']);
        $this->setPrivateProperty($collectionHandler, 'insertedCollectionIds', [2 => true]);
        $this->setPrivateProperty($binaryHandler, 'insertedBinaryIds', [2 => true]);
        $transaction->markError();
        $this->assertFalse($transaction->finish());

        $this->assertSame(1, DB::table('parts')->where('binaries_id', 1)->where('number', 777)->count());
        $this->assertSame(0, DB::table('parts')->where('binaries_id', 2)->count());
    }

    public function test_header_storage_commits_successful_chunks_and_reports_failed_chunk_numbers(): void
    {
        $this->createHeaderStorageTables('CHECK(size < 500)');

        $service = new HeaderStorageService($this->deterministicCollectionHandler(), config: new BinariesConfig(sqlChunkSize: 2, headerChunkSize: 2));
        $failed = $service->store([
            $this->parsedHeader(301, 1, 'Chunk.One', 100),
            $this->parsedHeader(302, 2, 'Chunk.One', 100),
            $this->parsedHeader(303, 1, 'Chunk.Two', 999),
            $this->parsedHeader(304, 2, 'Chunk.Two', 999),
        ], ['id' => 1, 'name' => 'alt.test'], true);

        sort($failed);

        $this->assertSame([303, 304], $failed);
        $this->assertSame(1, DB::table('collections')->count());
        $this->assertSame(1, DB::table('binaries')->count());
        $this->assertSame(2, DB::table('parts')->count());
        $this->assertSame([301, 302], DB::table('parts')->orderBy('number')->pluck('number')->all());
    }

    public function test_header_storage_batch_reuses_collection_and_binary_for_parts(): void
    {
        $this->createHeaderStorageTables();

        $service = new HeaderStorageService($this->deterministicCollectionHandler(), config: new BinariesConfig(sqlChunkSize: 10));
        $failed = $service->store([
            $this->parsedHeader(401, 1, 'Batch.Release', 150),
            $this->parsedHeader(402, 2, 'Batch.Release', 175),
        ], ['id' => 1, 'name' => 'alt.test'], true);

        $binary = DB::table('binaries')->first();

        $this->assertSame([], $failed);
        $this->assertSame(1, DB::table('collections')->count());
        $this->assertSame(1, DB::table('binaries')->count());
        $this->assertSame(2, DB::table('parts')->count());
        $this->assertSame(2, (int) $binary->currentparts);
        $this->assertSame(325, (int) $binary->partsize);
    }

    public function test_header_storage_batch_updates_binary_that_exists_before_chunk(): void
    {
        $this->createHeaderStorageTables();

        $service = new HeaderStorageService($this->deterministicCollectionHandler(), config: new BinariesConfig(sqlChunkSize: 10));
        $this->assertSame([], $service->store([
            $this->parsedHeader(501, 1, 'Existing.Batch.Release', 100),
        ], ['id' => 1, 'name' => 'alt.test'], true));

        $this->assertSame([], $service->store([
            $this->parsedHeader(502, 2, 'Existing.Batch.Release', 150),
        ], ['id' => 1, 'name' => 'alt.test'], true));

        $binary = DB::table('binaries')->first();

        $this->assertSame(1, DB::table('collections')->count());
        $this->assertSame(1, DB::table('binaries')->count());
        $this->assertSame(2, DB::table('parts')->count());
        $this->assertSame(2, (int) $binary->currentparts);
        $this->assertSame(250, (int) $binary->partsize);
    }

    public function test_three_identical_ingestions_leave_authoritative_counts_unchanged(): void
    {
        $this->createHeaderStorageTables();

        $service = new HeaderStorageService($this->deterministicCollectionHandler(), config: new BinariesConfig(sqlChunkSize: 10));
        $headers = [
            $this->parsedHeader(551, 1, 'Idempotent.Release', 125),
            $this->parsedHeader(552, 2, 'Idempotent.Release', 175),
        ];

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->assertSame([], $service->store($headers, ['id' => 1, 'name' => 'alt.test'], true));
        }

        $binary = DB::table('binaries')->first();
        $collection = DB::table('collections')->first();
        $this->assertSame(1, DB::table('binaries')->count());
        $this->assertSame(2, DB::table('parts')->count());
        $this->assertSame(2, (int) $binary->currentparts);
        $this->assertSame(300, (int) $binary->partsize);
        $this->assertSame(300, (int) $collection->filesize);
    }

    public function test_duplicate_partnumber_prefers_non_empty_message_then_size_then_article_number(): void
    {
        DB::statement('CREATE TABLE parts (
            binaries_id INT,
            number INT,
            messageid VARCHAR(255),
            partnumber INT,
            size INT,
            UNIQUE(binaries_id, partnumber)
        )');

        $handler = new PartHandler(10);
        $small = $this->parsedHeader(900, 1, 'Preference.Release', 100);
        $large = $this->parsedHeader(901, 1, 'Preference.Release', 200);
        $this->assertTrue($handler->addPart(7, $small));
        $this->assertTrue($handler->addPart(7, $large));
        $this->assertTrue($handler->flush());

        $part = DB::table('parts')->first();
        $this->assertSame(901, (int) $part->number);
        $this->assertSame(200, (int) $part->size);
    }

    public function test_invalid_message_id_is_rejected_before_creating_rows(): void
    {
        $this->createHeaderStorageTables();
        $service = new HeaderStorageService($this->deterministicCollectionHandler(), config: new BinariesConfig(sqlChunkSize: 10));
        $header = $this->parsedHeader(910, 1, 'Invalid.Message.Release', 100);
        $header['Message-ID'] = "<invalid\u{00E9}@example>";

        $this->assertSame([910], $service->store([$header], ['id' => 1, 'name' => 'alt.test'], true));
        $this->assertSame(0, DB::table('collections')->count());
        $this->assertSame(0, DB::table('binaries')->count());
        $this->assertSame(0, DB::table('parts')->count());
    }

    /** @return iterable<string, array{bool, int, string}> */
    public static function invalidHeaders(): iterable
    {
        foreach ([true, false] as $repairTracking) {
            foreach ([
                'empty message ID' => [1, ''],
                'non-ASCII message ID' => [1, "<invalid\u{00E9}@example>"],
                'oversize message ID' => [1, str_repeat('x', 256)],
                'zero part number' => [0, '<valid@example>'],
                'part beyond declared total' => [3, '<valid@example>'],
            ] as $name => [$partNumber, $messageId]) {
                yield $name.' tracking='.(int) $repairTracking => [$repairTracking, $partNumber, $messageId];
            }
        }
    }

    #[DataProvider('invalidHeaders')]
    public function test_invalid_headers_do_not_discard_valid_neighbours(bool $repairTracking, int $partNumber, string $messageId): void
    {
        $this->createHeaderStorageTables();
        $service = new HeaderStorageService($this->deterministicCollectionHandler(), config: new BinariesConfig);
        $invalid = $this->parsedHeader(912, $partNumber, 'Invalid.Release');
        $invalid['Message-ID'] = $messageId;

        $failed = $service->store([
            $this->parsedHeader(911, 1, 'Valid.Release'),
            $invalid,
            $this->parsedHeader(913, 2, 'Valid.Release'),
        ], ['id' => 1, 'name' => 'alt.test'], $repairTracking);

        $this->assertSame([912], $failed);
        $this->assertSame([911, 913], DB::table('parts')->orderBy('number')->pluck('number')->all());
        $this->assertSame(1, DB::table('collections')->count());
        $this->assertSame(1, DB::table('binaries')->count());
        $this->assertSame(2, (int) DB::table('binaries')->value('currentparts'));
        $this->assertSame(200, (int) DB::table('collections')->value('filesize'));
    }

    /** @return iterable<string, array{bool}> */
    public static function repairModes(): iterable
    {
        yield 'update' => [true];
        yield 'repair or backfill' => [false];
    }

    #[DataProvider('repairModes')]
    public function test_database_rollback_reports_every_article_and_logs_without_debug(bool $repairTracking): void
    {
        $this->createHeaderStorageTables();
        DB::statement("CREATE TRIGGER reject_parts BEFORE INSERT ON parts BEGIN SELECT RAISE(ABORT, 'test storage failure'); END");
        config(['app.debug' => false]);
        Log::spy();
        $service = new HeaderStorageService($this->deterministicCollectionHandler(), config: new BinariesConfig);

        $failed = $service->store([
            $this->parsedHeader(914, 1),
            $this->parsedHeader(915, 2),
        ], ['id' => 1, 'name' => 'alt.test'], $repairTracking);

        $this->assertSame([914, 915], $failed);
        $this->assertSame(0, DB::table('parts')->count());
        $this->assertSame(0, DB::table('binaries')->count());
        $this->assertSame(0, DB::table('collections')->count());
        $this->assertSame(0, DB::transactionLevel());
        Log::shouldHaveReceived('error')->once()->with('Binary header storage chunk rolled back', Mockery::on(
            static fn (array $context): bool => $context['groups_id'] === 1
                && $context['article_count'] === 2
                && $context['attempts'] === 1
                && ! str_contains(json_encode($context), 'INSERT')
                && ! str_contains(json_encode($context), 'Example.Release')
        ));
    }

    public function test_part_repair_retains_rolled_back_articles_until_successful_retry(): void
    {
        $this->createHeaderStorageTables();
        $this->createMissedPartsTable();
        DB::table('missed_parts')->insert([
            ['numberid' => 1001, 'groups_id' => 1],
            ['numberid' => 1002, 'groups_id' => 1],
            ['numberid' => 1001, 'groups_id' => 2],
        ]);
        DB::statement("CREATE TRIGGER reject_parts BEFORE INSERT ON parts BEGIN SELECT RAISE(ABORT, 'test storage failure'); END");
        $headers = [$this->rawHeader(1001, 'Repair.Release (1/2)'), $this->rawHeader(1002, 'Repair.Release (2/2)')];
        $service = $this->scanService($headers, 2);

        $service->scan(['id' => 1, 'name' => 'alt.test'], 1001, 1002, 'partrepair', [1001, 1002]);

        $this->assertSame(0, DB::table('parts')->count());
        $this->assertSame([1001, 1002], DB::table('missed_parts')->where('groups_id', 1)->orderBy('numberid')->pluck('numberid')->all());

        DB::statement('DROP TRIGGER reject_parts');
        $service->scan(['id' => 1, 'name' => 'alt.test'], 1001, 1002, 'partrepair', [1001, 1002]);

        $this->assertSame(2, DB::table('parts')->count());
        $this->assertSame(0, DB::table('missed_parts')->where('groups_id', 1)->count());
        $this->assertSame(1, DB::table('missed_parts')->where('groups_id', 2)->count());
    }

    public function test_storage_repair_retries_rollbacks_without_touching_ordinary_gaps(): void
    {
        $this->createHeaderStorageTables();
        $this->createMissedPartsTable();
        DB::table('missed_parts')->insert(['numberid' => 1300, 'groups_id' => 1, 'attempts' => 1]);
        DB::statement("CREATE TRIGGER reject_parts BEFORE INSERT ON parts BEGIN SELECT RAISE(ABORT, 'rollback'); END");
        $headers = [$this->rawHeader(1301, 'Repair.Release (1/2)'), $this->rawHeader(1302, 'Repair.Release (2/2)')];
        $nntp = Mockery::mock(NNTPService::class);
        $nntp->shouldReceive('getXOVER')->twice()->andReturn($headers);
        $nntp->shouldReceive('getOverview')->twice()->with('1301-1302', true, false)->andReturn($headers);
        $service = $this->ownershipScanService($nntp, false);
        $group = ['id' => 1, 'name' => 'alt.binaries.test'];
        foreach (['update', 'backfill'] as $type) {
            $service->scan($group, 1301, 1303, $type);
        }
        $this->assertSame(2, DB::table('missed_parts')->where('storage_failure', 1)->where('attempts', 0)->count());
        $service->partRepair($group, storageOnly: true);
        $this->assertSame(2, DB::table('missed_parts')->where('storage_failure', 1)->where('attempts', 1)->count());
        DB::statement('DROP TRIGGER reject_parts');
        $service->partRepair($group, storageOnly: true);
        $this->assertSame(2, DB::table('parts')->count());
        $this->assertSame([1300 => 1], DB::table('missed_parts')->pluck('attempts', 'numberid')->all());
    }

    public function test_backfill_rollback_queues_failed_articles_for_part_repair(): void
    {
        $this->createHeaderStorageTables();
        $this->createMissedPartsTable();
        DB::statement("CREATE TRIGGER reject_parts BEFORE INSERT ON parts BEGIN SELECT RAISE(ABORT, 'test storage failure'); END");
        $nntp = Mockery::mock(NNTPService::class);
        $nntp->shouldReceive('getXOVER')->once()->andReturn([
            $this->rawHeader(1301, 'Backfill.Release (1/2)'),
            $this->rawHeader(1302, 'Backfill.Release (2/2)'),
        ]);
        $config = new BinariesConfig(headerChunkSize: 2, sqlChunkSize: 2);
        $service = new BinariesService(
            $config,
            new HeaderParser(new class extends BlacklistService
            {
                public function isBlackListed(array $msg, string $groupName): bool
                {
                    return false;
                }
            }),
            new HeaderStorageService($this->deterministicCollectionHandler(), config: $config),
            nntp: $nntp,
        );

        $service->scan(['id' => 1, 'name' => 'alt.test'], 1301, 1303, 'backfill');

        // Rolled-back articles are queued; 1303 was never returned by the server, so it is not.
        $this->assertSame([1301, 1302], DB::table('missed_parts')->orderBy('numberid')->pluck('numberid')->all());
    }

    public function test_chunk_locks_its_collections_in_id_order_before_writing_children(): void
    {
        $this->createHeaderStorageTables();
        $statements = [];
        $lockAttempts = 0;
        DB::listen(static function (QueryExecuted $query) use (&$statements, &$lockAttempts): void {
            if (preg_match('/^SELECT id FROM collections WHERE id IN \(.*\) ORDER BY id$/', $query->sql)) {
                $statements[] = ['lock', $query->bindings];
                // The first lock attempt hits contention; the chunk must be retried, not dropped.
                if (++$lockAttempts === 1) {
                    throw new QueryException('sqlite', $query->sql, $query->bindings, new \PDOException('database is locked'));
                }
            } elseif (str_starts_with($query->sql, 'insert or ignore into "collection_groups"')) {
                $statements[] = ['collection_groups', []];
            } elseif (str_starts_with($query->sql, 'insert or ignore into "binaries"')) {
                $statements[] = ['binaries', []];
            }
        });
        $service = new HeaderStorageService($this->deterministicCollectionHandler(), config: new BinariesConfig(sqlChunkSize: 10));

        $failed = $service->store([
            $this->parsedHeader(1601, 1, 'Zulu.Release'),
            $this->parsedHeader(1602, 1, 'Alpha.Release'),
            $this->parsedHeader(1603, 1, 'Mike.Release'),
        ], ['id' => 1, 'name' => 'alt.test'], false);

        $this->assertSame([], $failed);
        $this->assertSame(2, $lockAttempts);
        $collectionIds = DB::table('collections')->orderBy('id')->pluck('id')->map('intval')->all();
        // Locked before anything references the collections, and again on the retry.
        $this->assertSame(
            [['lock', $collectionIds], ['lock', $collectionIds], ['collection_groups', []], ['binaries', []]],
            $statements
        );
        $this->assertSame(3, DB::table('parts')->count());
    }

    public function test_update_skips_cross_posts_owned_by_another_group_without_queueing_them_as_missing(): void
    {
        $this->createHeaderStorageTables();
        $this->createMissedPartsTable();
        $owned = $this->rawHeader(1401, 'Owned.Release (1/1)');
        $owned['Xref'] = 'news.example.com alt.binaries.test:1401 alt.binaries.other:9001';
        $elsewhere = $this->rawHeader(1402, 'Elsewhere.Release (1/1)');
        $elsewhere['Xref'] = 'news.example.com alt.binaries.other:9002 alt.binaries.test:1402';
        $notCrossPosted = $this->rawHeader(1403, 'Local.Release (1/1)');
        $nntp = Mockery::mock(NNTPService::class);
        $nntp->shouldReceive('getXOVER')->once()->andReturn([$owned, $elsewhere, $notCrossPosted]);

        $this->ownershipScanService($nntp)->scan(['id' => 1, 'name' => 'alt.binaries.test'], 1401, 1403);

        $subjects = DB::table('collections')->orderBy('subject')->pluck('subject')->implode('|');
        $this->assertStringContainsString('Local.Release', $subjects);
        $this->assertStringContainsString('Owned.Release', $subjects);
        $this->assertStringNotContainsString('Elsewhere.Release', $subjects);
        $this->assertSame(2, DB::table('parts')->count());
        $this->assertSame(0, DB::table('missed_parts')->count(), 'skipped articles were received, not missing');
    }

    public function test_part_repair_is_not_filtered_by_cross_post_ownership(): void
    {
        $this->createHeaderStorageTables();
        $this->createMissedPartsTable();
        DB::table('missed_parts')->insert(['numberid' => 1501, 'groups_id' => 1]);
        $elsewhere = $this->rawHeader(1501, 'Elsewhere.Release (1/1)');
        $elsewhere['Xref'] = 'news.example.com alt.binaries.other:9501 alt.binaries.test:1501';
        $nntp = Mockery::mock(NNTPService::class);
        $nntp->shouldReceive('getOverview')->once()->andReturn([$elsewhere]);

        $this->ownershipScanService($nntp)->scan(['id' => 1, 'name' => 'alt.binaries.test'], 1501, 1501, 'partrepair', [1501]);

        $this->assertSame(1, DB::table('parts')->count());
        $this->assertSame(0, DB::table('missed_parts')->count());
    }

    /** @return iterable<string, array{int}> */
    public static function lockFailures(): iterable
    {
        yield 'eventual success' => [1];
        yield 'retry limit exhausted' => [10];
    }

    #[DataProvider('lockFailures')]
    public function test_transient_database_failures_retry_without_losing_failure_accounting(int $failures): void
    {
        $this->createHeaderStorageTables();
        config(['app.debug' => false]);
        Log::spy();
        $attempts = 0;
        DB::listen(static function (QueryExecuted $query) use (&$attempts, $failures): void {
            if (str_starts_with($query->sql, 'insert or ignore into "collections"') && ++$attempts <= $failures) {
                throw new QueryException('sqlite', $query->sql, $query->bindings, new \PDOException('database is locked'));
            }
        });
        $service = new HeaderStorageService($this->deterministicCollectionHandler(), config: new BinariesConfig);
        $invalid = $this->parsedHeader(1200, 0);

        $failed = $service->store([$invalid, $this->parsedHeader(1201, 1)], ['id' => 1, 'name' => 'alt.test'], false);

        $this->assertSame(min($failures + 1, 10), $attempts);
        $this->assertSame($failures === 1 ? [1200] : [1200, 1201], $failed);
        $this->assertSame($failures === 1 ? 1 : 0, DB::table('parts')->count());
        $this->assertSame(0, DB::transactionLevel());
        if ($failures === 1) {
            Log::shouldNotHaveReceived('error');
        } else {
            Log::shouldHaveReceived('error')->once()->with('Binary header storage chunk rolled back', Mockery::on(
                static fn (array $context): bool => $context['attempts'] === 10 && $context['reason'] === 'Lock retries exhausted'
            ));
        }
    }

    public function test_soft_header_storage_rollback_does_not_log_error_without_exception(): void
    {
        $this->createHeaderStorageTables();
        DB::statement('CREATE TRIGGER skip_collections BEFORE INSERT ON collections BEGIN SELECT RAISE(IGNORE); END');
        config(['app.debug' => false]);
        Log::spy();

        $service = new HeaderStorageService($this->deterministicCollectionHandler(), config: new BinariesConfig);

        $failed = $service->store([
            $this->parsedHeader(801, 1),
        ], ['id' => 1, 'name' => 'alt.test'], true);

        $this->assertSame([801], $failed);
        $this->assertSame(0, DB::table('parts')->count());
        $this->assertSame(0, DB::table('binaries')->count());
        $this->assertSame(0, DB::table('collections')->count());
        $this->assertSame(0, DB::transactionLevel());
        Log::shouldNotHaveReceived('error');
    }

    public function test_part_repair_retires_filtered_articles_but_keeps_invalid_and_missing_articles(): void
    {
        $this->createHeaderStorageTables();
        $this->createMissedPartsTable();
        foreach (range(1101, 1105) as $number) {
            DB::table('missed_parts')->insert(['numberid' => $number, 'groups_id' => 1]);
        }
        $invalid = $this->rawHeader(1104, 'Invalid.Release (1/2)');
        $invalid['Message-ID'] = '';
        $service = $this->scanService([
            $this->rawHeader(1101, 'Valid.Release (1/2)'),
            $this->rawHeader(1102, 'Text post'),
            $this->rawHeader(1103, 'Blacklisted.Release (1/2)'),
            $invalid,
        ]);

        $service->scan(['id' => 1, 'name' => 'alt.test'], 1101, 1105, 'partrepair', range(1101, 1105));

        $this->assertSame([1101], DB::table('parts')->pluck('number')->all());
        $this->assertSame([1104, 1105], DB::table('missed_parts')->orderBy('numberid')->pluck('numberid')->all());
    }

    /** @param list<array<string, mixed>> $headers */
    private function scanService(array $headers, int $calls = 1): BinariesService
    {
        $nntp = Mockery::mock(NNTPService::class);
        $nntp->shouldReceive('getOverview')->times($calls)->andReturn($headers);
        $parser = new HeaderParser(new class extends BlacklistService
        {
            public function isBlackListed(array $msg, string $groupName): bool
            {
                return str_contains($msg['Subject'], 'Blacklisted.Release');
            }
        });
        $config = new BinariesConfig(headerChunkSize: 2, sqlChunkSize: 2);

        return new BinariesService(
            $config,
            $parser,
            new HeaderStorageService($this->deterministicCollectionHandler(), config: $config),
            nntp: $nntp,
        );
    }

    /**
     * Ownership where alt.binaries.test and alt.binaries.other are active and cover every article.
     */
    private function ownershipScanService(NNTPService $nntp, bool $repair = true): BinariesService
    {
        $config = new BinariesConfig(partRepair: $repair, headerChunkSize: 10, sqlChunkSize: 10);

        return new BinariesService(
            $config,
            new HeaderParser(new class extends BlacklistService
            {
                public function isBlackListed(array $msg, string $groupName): bool
                {
                    return false;
                }
            }),
            new HeaderStorageService($this->deterministicCollectionHandler(), config: $config),
            nntp: $nntp,
            crossPostOwnership: new CrossPostOwnership(['alt.binaries.test' => 1, 'alt.binaries.other' => 1]),
        );
    }

    private function createMissedPartsTable(): void
    {
        DB::statement('CREATE TABLE missed_parts (
            id INTEGER PRIMARY KEY,
            numberid INT,
            groups_id INT,
            attempts INT DEFAULT 0,
            storage_failure INT DEFAULT 0,
            UNIQUE(numberid, groups_id)
        )');
    }

    public function test_zero_file_number_uses_subject_and_poster_identity(): void
    {
        $this->createHeaderStorageTables();
        $service = new HeaderStorageService($this->deterministicCollectionHandler(), config: new BinariesConfig(sqlChunkSize: 10));
        $first = $this->parsedHeader(920, 1, 'Unknown.File.Release', 100);
        $second = $this->parsedHeader(921, 1, 'Unknown.File.Release', 100);
        $second['From'] = 'another-poster@example.com';

        $this->assertSame([], $service->store([$first, $second], ['id' => 1, 'name' => 'alt.test'], true));
        $this->assertSame(1, DB::table('collections')->count());
        $this->assertSame(2, DB::table('binaries')->count());
        $this->assertSame(2, DB::table('parts')->count());
    }

    public function test_unresolvable_binary_fails_only_its_own_header_not_the_chunk(): void
    {
        $this->createHeaderStorageTables();
        // Reproduce the legacy global UNIQUE(binaryhash) that production still carried.
        DB::statement('CREATE UNIQUE INDEX binaries_binaryhash_unique ON binaries (binaryhash)');

        $service = new HeaderStorageService($this->deterministicCollectionHandler(), config: new BinariesConfig(sqlChunkSize: 10));
        $failed = $service->store([
            $this->parsedHeader(940, 1, 'Post.Alpha [01/02]'),
            $this->parsedHeader(941, 1, 'Post.Bravo [01/03]'),
            $this->parsedHeader(942, 1, 'Unnumbered.Charlie'),
        ], ['id' => 1, 'name' => 'alt.test'], true);

        // Exactly one of the two colliding "file 1" headers loses; the rest commit.
        $this->assertCount(1, $failed);
        $this->assertContains($failed[0], [940, 941]);
        $stored = DB::table('parts')->orderBy('number')->pluck('number')->all();
        $this->assertCount(2, $stored);
        $this->assertContains(942, $stored);
        $this->assertNotContains($failed[0], $stored);
    }

    public function test_numbered_files_persist_in_every_collection_after_global_hash_index_is_dropped(): void
    {
        $this->createHeaderStorageTables();
        DB::statement('CREATE UNIQUE INDEX binaries_binaryhash_unique ON binaries (binaryhash)');

        $migration = require database_path('migrations/2026_11_01_105406_drop_global_binaryhash_unique_index.php');
        $migration->up();

        $service = new HeaderStorageService($this->deterministicCollectionHandler(), config: new BinariesConfig(sqlChunkSize: 10));
        $failed = $service->store([
            $this->parsedHeader(950, 1, 'Post.Alpha [01/02]'),
            $this->parsedHeader(951, 1, 'Post.Bravo [01/03]'),
        ], ['id' => 1, 'name' => 'alt.test'], true);

        $this->assertSame([], $failed);
        $this->assertSame(2, DB::table('collections')->count());
        $this->assertSame(2, DB::table('binaries')->where('filenumber', 1)->count());
        $this->assertSame(2, DB::table('parts')->count());
        $this->assertSame(
            [],
            DB::select("SELECT name FROM sqlite_master WHERE type = 'index' AND name = 'binaries_binaryhash_unique'")
        );
    }

    public function test_known_collection_and_binary_are_not_reinserted_but_totalparts_still_grows(): void
    {
        $this->createHeaderStorageTables();
        $service = new HeaderStorageService($this->deterministicCollectionHandler(), config: new BinariesConfig(sqlChunkSize: 10));
        $this->assertSame([], $service->store([
            $this->parsedHeaderWithTotal(960, 1, 2, 'Known.Release'),
        ], ['id' => 1, 'name' => 'alt.test'], true));

        $inserts = [];
        DB::listen(static function (QueryExecuted $query) use (&$inserts): void {
            if (preg_match('/^insert\b.*\binto\s+["`]?(collections|binaries|collection_groups)["`]?\s/i', $query->sql, $match)) {
                $inserts[] = strtolower($match[1]);
            }
        });

        $this->assertSame([], $service->store([
            $this->parsedHeaderWithTotal(961, 2, 5, 'Known.Release'),
        ], ['id' => 1, 'name' => 'alt.test'], true));

        $this->assertSame([], $inserts);
        $this->assertSame(1, DB::table('binaries')->count());
        $this->assertSame(5, (int) DB::table('binaries')->value('totalparts'));
        $this->assertSame(2, DB::table('parts')->count());
    }

    public function test_chunk_of_already_stored_parts_skips_binary_reaggregation(): void
    {
        $this->createHeaderStorageTables();
        $service = new HeaderStorageService($this->deterministicCollectionHandler(), config: new BinariesConfig(sqlChunkSize: 10));
        $headers = [
            $this->parsedHeader(970, 1, 'Rescanned.Release'),
            $this->parsedHeader(971, 2, 'Rescanned.Release'),
        ];
        $this->assertSame([], $service->store($headers, ['id' => 1, 'name' => 'alt.test'], true));

        $binaryUpdates = 0;
        DB::listen(static function (QueryExecuted $query) use (&$binaryUpdates): void {
            if (preg_match('/^update\s+["`]?binaries\b/i', $query->sql)) {
                $binaryUpdates++;
            }
        });

        $this->assertSame([], $service->store($headers, ['id' => 1, 'name' => 'alt.test'], true));

        $this->assertSame(0, $binaryUpdates);
        $this->assertSame(2, (int) DB::table('binaries')->value('currentparts'));
    }

    public function test_cross_post_groups_are_normalized_and_deduplicated(): void
    {
        $this->createHeaderStorageTables();
        $service = new HeaderStorageService($this->deterministicCollectionHandler(), config: new BinariesConfig(sqlChunkSize: 10));
        $header = $this->parsedHeader(930, 1, 'Cross.Post.Release', 100);
        $header['Xref'] = 'news.example alt.binaries.one:930 alt.binaries.two:931 alt.binaries.one:930';

        $this->assertSame([], $service->store([$header], ['id' => 1, 'name' => 'alt.binaries.one'], true));
        $this->assertSame(
            ['alt.binaries.one', 'alt.binaries.two'],
            DB::table('collection_groups')->orderBy('group_name')->pluck('group_name')->all()
        );
    }

    public function test_header_storage_does_not_merge_same_subject_across_different_collections(): void
    {
        $this->createHeaderStorageTables();

        $handler = new BinaryHandler;
        $header = $this->parsedHeader(601, 1, 'Same.Subject', 100);
        $firstId = $handler->getOrCreateBinary($header, 10, 1, 0);
        $secondId = $handler->getOrCreateBinary($header, 20, 1, 0);

        $this->assertNotNull($firstId);
        $this->assertNotNull($secondId);
        $this->assertNotSame($firstId, $secondId);
        $this->assertSame(2, DB::table('binaries')->count());
    }

    private function rawHeader(int $number, string $subject): array
    {
        return [
            'Number' => $number,
            'Subject' => $subject,
            'From' => 'poster@example.com',
            'Date' => time(),
            'Bytes' => 100,
            'Message-ID' => '<msg'.$number.'@example.com>',
            'Xref' => 'news.example.com group:'.$number,
        ];
    }

    private function parsedHeader(int $number, int $partNumber, string $subjectBase = 'Example.Release', int $bytes = 100): array
    {
        return $this->parsedHeaderWithTotal($number, $partNumber, 2, $subjectBase, $bytes);
    }

    private function parsedHeaderWithTotal(int $number, int $partNumber, int $totalParts, string $subjectBase, int $bytes = 100): array
    {
        $header = $this->rawHeader($number, $subjectBase.' ('.$partNumber.'/'.$totalParts.')');
        $header['Bytes'] = $bytes;
        $header['matches'] = [
            0 => $header['Subject'],
            1 => $subjectBase,
            2 => $partNumber,
            3 => $totalParts,
        ];

        return $header;
    }

    private function createHeaderStorageTables(string $partSizeConstraint = ''): void
    {
        DB::statement('CREATE TABLE collections (
            id INTEGER PRIMARY KEY,
            subject VARCHAR(255),
            fromname VARCHAR(255),
            date DATETIME NULL,
            xref TEXT DEFAULT \'\',
            groups_id INT,
            totalfiles INT,
            collectionhash VARCHAR(40) UNIQUE,
            collection_regexes_id INT,
            dateadded DATETIME NULL,
            last_seen_at DATETIME NULL,
            filecheck INT DEFAULT 0,
            filesize INT DEFAULT 0,
            noise VARCHAR(64) DEFAULT \'\'
        )');

        DB::statement('CREATE TABLE collection_groups (
            collections_id INT,
            group_name VARCHAR(255),
            UNIQUE(collections_id, group_name)
        )');

        DB::statement('CREATE TABLE binaries (
            id INTEGER PRIMARY KEY,
            binaryhash BLOB,
            name VARCHAR(255),
            collections_id INT,
            totalparts INT,
            currentparts INT,
            filenumber INT,
            partsize INT,
            partcheck INT DEFAULT 0,
            UNIQUE(binaryhash, collections_id)
        )');

        DB::statement('CREATE TABLE parts (
            binaries_id INT,
            number INT,
            messageid VARCHAR(255),
            partnumber INT,
            size INT '.$partSizeConstraint.',
            UNIQUE(binaries_id, partnumber)
        )');

        DB::statement('CREATE TABLE collection_regexes (
            id INTEGER PRIMARY KEY,
            group_regex VARCHAR(255),
            regex VARCHAR(255),
            status INT DEFAULT 1,
            ordinal INT DEFAULT 0
        )');
    }

    public function test_record_changed_since_last_read_is_treated_as_transient(): void
    {
        $service = new HeaderStorageService($this->deterministicCollectionHandler(), config: new BinariesConfig(sqlChunkSize: 10));
        $method = new \ReflectionMethod($service, 'isTransientLockError');

        $pdo1020 = new \PDOException("SQLSTATE[HY000]: General error: 1020 Record has changed since last read in table 'collections'; try restarting transaction");
        $pdo1020->errorInfo = ['HY000', 1020, "Record has changed since last read in table 'collections'"];
        $checkRead = new QueryException('mariadb', 'INSERT INTO collections ...', [], $pdo1020);

        $this->assertTrue($method->invoke($service, $checkRead));

        $pdo1062 = new \PDOException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry');
        $pdo1062->errorInfo = ['23000', 1062, 'Duplicate entry'];
        $duplicateKey = new QueryException('mariadb', 'INSERT INTO collections ...', [], $pdo1062);

        $this->assertFalse($method->invoke($service, $duplicateKey));
        $this->assertFalse($method->invoke($service, null));
    }

    private function deterministicCollectionHandler(): CollectionHandler
    {
        return new CollectionHandler(new class extends CollectionsCleaningService
        {
            public function __construct()
            {
                parent::__construct();
            }

            public function collectionsCleaner(string $subject, string $groupName = ''): array
            {
                return ['id' => 0, 'name' => $subject];
            }
        });
    }

    private function setPrivateProperty(object $object, string $property, mixed $value): void
    {
        $reflection = new \ReflectionProperty($object, $property);
        $reflection->setValue($object, $value);
    }
}
