<?php

declare(strict_types=1);

namespace Tests\Unit\Services\NameFixing;

use App\Models\Category;
use App\Services\NameFixing\NameFixingQueryService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\TestCase;

class NameFixingQueryServiceTest extends TestCase
{
    public function test_crc_donor_queries_keep_file_sizes_and_normalize_legacy_hash_keys(): void
    {
        $database = $this->createMock(ConnectionInterface::class);
        $database->expects($this->once())->method('select')
            ->willReturnCallback(function (string $sql, array $bindings): array {
                $this->assertContains('00000ABC', $bindings);
                $this->assertContains('00abc', $bindings);
                $this->assertNotContains('not-a-hash', $bindings);
                $this->assertStringContainsString('FROM release_files rf', $sql);
                $this->assertStringContainsString('rf.size AS filesize', $sql);

                return [(object) ['match_key' => 'abc', 'filesize' => 123, 'predb_id' => 42]];
            });
        $service = new NameFixingQueryService($database);

        $donors = $service->crcDonors(['00000abc', 'not-a-hash']);

        $this->assertSame(123, $donors['00000ABC'][0]->filesize);
    }

    public function test_invalid_crc_lookup_values_do_not_query_the_database(): void
    {
        $database = $this->createMock(ConnectionInterface::class);
        $database->expects($this->never())->method('select');
        $service = new NameFixingQueryService($database);

        $this->assertSame([], $service->crcDonors(['invalid', '123456789']));
    }

    public function test_sql_scans_are_ordered_and_exclude_releases_created_mid_run(): void
    {
        $database = new SQLiteConnection(new PDO('sqlite::memory:'));
        $database->statement('CREATE TABLE releases (id INTEGER PRIMARY KEY, guid, name, searchname, fromname, groups_id, categories_id INTEGER, size, predb_id INTEGER DEFAULT 0, isrenamed INTEGER DEFAULT 0, proc_files INTEGER DEFAULT 0)');
        $database->statement('CREATE TABLE release_files (releases_id INTEGER PRIMARY KEY, name)');
        $database->statement('WITH RECURSIVE ids(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM ids WHERE n < 1004) INSERT INTO releases(id,categories_id) SELECT n,10 FROM ids');
        $database->statement("INSERT INTO release_files SELECT id, 'first' FROM releases WHERE id != 11");
        $service = new NameFixingQueryService($database);

        $ids = [];
        foreach ($service->candidateBatches('files', 2, 1) as $batch) {
            $ids = [...$ids, ...array_column($batch, 'id')];
            $database->statement('UPDATE releases SET proc_files=1 WHERE id <= 1001');
            $database->statement('INSERT OR IGNORE INTO releases(id,categories_id) VALUES (1005,10)');
            $database->statement("INSERT OR IGNORE INTO release_files VALUES (1005, 'next')");
        }

        self::assertSame(array_values(array_diff(range(1, 1004), [11])), $ids);
        self::assertSame([1004, 1003], array_column($service->prefileCandidateBatch(PHP_INT_MAX, 2, true, 1004), 'releases_id'));
        self::assertSame([10, 12], array_column($service->prefileCandidateBatch(9, 2, false), 'releases_id'));
    }

    public function test_empty_recent_scan_needs_only_an_existence_probe(): void
    {
        $database = $this->createMock(ConnectionInterface::class);
        $database->expects(self::once())->method('select')
            ->with(self::callback(static fn (string $sql): bool => str_contains($sql, 'WHERE EXISTS') && ! str_contains($sql, 'ORDER BY')))
            ->willReturn([]);

        self::assertSame([], iterator_to_array((new NameFixingQueryService($database))->candidateBatches('files', 1, 1)));
    }

    public function test_media_reads_every_row_in_stable_order(): void
    {
        $database = new SQLiteConnection(new PDO('sqlite::memory:'));
        $database->statement('CREATE TABLE media_infos (id INTEGER PRIMARY KEY, releases_id INTEGER, unique_id, movie_name, file_name)');
        $database->statement("INSERT INTO media_infos VALUES (2,11,'uid','movie','file'), (1,11,NULL,NULL,NULL)");
        $service = new NameFixingQueryService($database);
        self::assertSame([null, 'uid'], array_column($service->mediaRows([11]), 'uid'));
    }

    public function test_uid_and_hash_lookups_chunk_and_deduplicate_keys(): void
    {
        $database = $this->createMock(ConnectionInterface::class);
        $database->expects(self::exactly(4))->method('select')
            ->willReturnCallback(static function (string $sql, array $bindings): array {
                self::assertLessThanOrEqual(501, count($bindings));
                self::assertSame(substr_count($sql, '?'), count($bindings));

                return [(object) ['match_key' => $bindings[0]]];
            });
        $service = new NameFixingQueryService($database);
        $keys = array_map(static fn (int $id): string => "key-{$id}", range(0, 500));
        array_unshift($keys, 'key-0');
        self::assertSame(['key-0', 'key-500'], array_keys($service->uidDonors($keys)));
        self::assertSame(['key-0', 'key-500'], array_keys($service->hashDonors($keys)));
    }

    public function test_predb_worker_sizing_counts_only_until_all_partitions_are_needed(): void
    {
        $database = $this->createMock(ConnectionInterface::class);
        $database->expects(self::exactly(5))->method('select')
            ->with(self::callback(static fn (string $sql): bool => str_contains($sql, 'LIMIT ?) pending') && str_contains($sql, 'p.searched = 0')),
                self::callback(static fn (array $bindings): bool => $bindings[1] === 3001))
            ->willReturn(...array_map(static fn (int $n): array => [(object) ['available' => $n]], [0, 200, 201, 3000, 3001]));
        $service = new NameFixingQueryService($database);
        self::assertSame(0, $service->predbWorkerCount(0));
        foreach ([0, 1, 2, 15, 16] as $workers) {
            self::assertSame($workers, $service->predbWorkerCount(200));
        }
    }

    public function test_it_preserves_every_source_row_when_grouping_by_release(): void
    {
        $database = $this->createStub(ConnectionInterface::class);
        $service = new NameFixingQueryService($database);
        $first = (object) ['releases_id' => 10, 'textstring' => 'first.rar'];
        $second = (object) ['releases_id' => 10, 'textstring' => 'second.rar'];
        $third = (object) ['releases_id' => 20, 'textstring' => 'third.rar'];

        $grouped = $service->groupByReleaseId([$first, $second, $third]);

        $this->assertSame([$first, $second], $grouped[10]);
        $this->assertSame([$third], $grouped[20]);
    }

    public function test_file_candidates_use_exists_without_lossy_grouping(): void
    {
        $database = $this->createMock(ConnectionInterface::class);
        $database->expects($this->once())
            ->method('select')
            ->with(
                $this->callback(static fn (string $sql): bool => str_contains($sql, 'EXISTS (SELECT 1 FROM release_files')
                    && ! str_contains($sql, 'GROUP BY')),
                $this->callback(static fn (array $bindings): bool => $bindings[array_key_last($bindings)] === 100)
            )
            ->willReturn([]);

        $service = new NameFixingQueryService($database);
        $service->candidateBatch(NameFixingQueryService::SOURCE_FILES, 2, 2, 0, 100);
    }

    public function test_other_sources_do_not_wait_for_additional_processing(): void
    {
        $database = $this->createMock(ConnectionInterface::class);
        $database->expects($this->once())
            ->method('select')
            ->with($this->callback(static fn (string $sql): bool => ! str_contains($sql, 'passwordstatus')))
            ->willReturn([]);

        $service = new NameFixingQueryService($database);
        $service->candidateBatch(NameFixingQueryService::SOURCE_HASH, 1, 1, 0, 100);
    }

    public function test_uid_candidates_only_use_media_infos(): void
    {
        $database = $this->createMock(ConnectionInterface::class);
        $database->expects($this->once())
            ->method('select')
            ->with(
                $this->callback(static fn (string $sql): bool => str_contains($sql, 'FROM media_infos source_media')
                    && str_contains($sql, 'source_media.unique_id IS NOT NULL')
                    && ! str_contains($sql, 'release_unique')),
                [0, PHP_INT_MAX, 100]
            )
            ->willReturn([]);

        $service = new NameFixingQueryService($database);
        $service->candidateBatch(NameFixingQueryService::SOURCE_UID, 2, 3, 0, 100);
    }

    public function test_media_rows_only_load_from_media_infos(): void
    {
        $database = $this->createMock(ConnectionInterface::class);
        $database->expects($this->once())
            ->method('select')
            ->with(
                $this->callback(static fn (string $sql): bool => str_contains($sql, 'FROM media_infos mi')
                    && str_contains($sql, 'mi.releases_id IN (?,?)')
                    && ! str_contains($sql, 'release_unique')
                    && ! str_contains($sql, 'UNION ALL')),
                [11, 22]
            )
            ->willReturn([]);

        $service = new NameFixingQueryService($database);
        $service->mediaRows([11, 22]);
    }

    public function test_uid_donors_only_load_from_media_infos(): void
    {
        $database = $this->createMock(ConnectionInterface::class);
        $database->expects($this->once())
            ->method('select')
            ->with(
                $this->callback(static fn (string $sql): bool => str_contains($sql, 'FROM media_infos mi')
                    && str_contains($sql, 'mi.unique_id IN (?,?)')
                    && ! str_contains($sql, 'release_unique')
                    && ! str_contains($sql, 'UNION ALL')),
                ['first-uid', 'second-uid', 'nonscene@Ef.net (EF)']
            )
            ->willReturn([]);

        $service = new NameFixingQueryService($database);

        $this->assertSame([], $service->uidDonors(['first-uid', 'second-uid']));
    }

    public function test_xxx_candidates_include_compact_searchnames_and_xxx_sd_categories(): void
    {
        $database = $this->createMock(ConnectionInterface::class);
        $database->expects($this->once())
            ->method('select')
            ->with(
                $this->callback(static fn (string $sql): bool => str_contains($sql, "r.searchname LIKE 'SDX264XXX-%'")
                    && str_contains($sql, "source_xxx.name LIKE '%SDX264XXX-%'")
                    && str_contains($sql, (string) Category::XXX_SD)
                    && str_contains($sql, '6042')
                    && str_contains($sql, '6080')),
                $this->callback(static fn (array $bindings): bool => array_slice($bindings, -3) === [0, PHP_INT_MAX, 100])
            )
            ->willReturn([]);

        $service = new NameFixingQueryService($database);
        $service->candidateBatch(NameFixingQueryService::SOURCE_XXX, 2, 1, 0, 100);
    }

    public function test_xxx_file_rows_include_sdporn_and_compact_sdx_names(): void
    {
        $database = $this->createMock(ConnectionInterface::class);
        $database->expects($this->once())
            ->method('select')
            ->with(
                $this->callback(static fn (string $sql): bool => str_contains($sql, "rf.name LIKE '%SDPORN%'")
                    && str_contains($sql, "rf.name LIKE '%SDX264XXX-%'")),
                [11]
            )
            ->willReturn([]);

        $service = new NameFixingQueryService($database);
        $service->fileRows([11], NameFixingQueryService::SOURCE_XXX);
    }

    public function test_predb_workers_use_disjoint_modulo_partitions_without_offsets(): void
    {
        $database = $this->createMock(ConnectionInterface::class);
        $database->expects($this->once())
            ->method('select')
            ->with(
                $this->callback(static fn (string $sql): bool => str_contains($sql, 'MOD(p.id, ?) = ?')
                    && ! str_contains($sql, 'OFFSET')),
                $this->callback(static fn (array $bindings): bool => $bindings[1] === 4
                    && $bindings[2] === 2
                    && $bindings[3] === 250)
            )
            ->willReturn([]);

        $service = new NameFixingQueryService($database);
        $service->predbBatch(3, 4, 250);
    }
}
