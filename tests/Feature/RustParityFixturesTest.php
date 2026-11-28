<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class RustParityFixturesTest extends TestCase
{
    private const string FIXTURES = 'tests/Fixtures/rust-parity';

    private const array OUTPUTS = [
        'collection_names.jsonl',
        'seeded_collection_names.jsonl',
        'collection_regexes.jsonl',
        'seeded_release_names.jsonl',
        'release_naming_regexes.jsonl',
        'binary_identity.jsonl',
        'file_counter.jsonl',
    ];

    /**
     * The export is deterministic and slow enough that the tests share one run per process.
     */
    private static ?string $exportDirectory = null;

    protected function setUp(): void
    {
        parent::setUp();
        // The export loads both regex seeders, which together need more than the CLI default of 128M.
        ini_set('memory_limit', '512M');
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge();
        DB::reconnect();
        Cache::flush();
    }

    public function test_committed_fixtures_match_a_fresh_export(): void
    {
        $directory = $this->exportFixtures();

        foreach (self::OUTPUTS as $file) {
            $this->assertSame(
                File::get(base_path(self::FIXTURES.'/'.$file)),
                File::get($directory.'/'.$file),
                "{$file} is stale: run php artisan rust:export-parity-fixtures and commit the result."
            );
        }
    }

    public function test_the_same_post_maps_to_one_collection_across_its_files(): void
    {
        $doa = array_values(array_filter(
            $this->readJsonl('collection_names.jsonl'),
            static fn (array $row): bool => str_contains($row['subject'], 'DOA-OEEANBRN'),
        ));

        $this->assertCount(2, $doa);
        $this->assertSame(array_unique(array_column($doa, 'collection_hash')), [$doa[0]['collection_hash']]);
        $this->assertSame(102, $doa[0]['total_files']);
        $this->assertSame(-10, $doa[0]['regex_id']);
    }

    public function test_seeded_regexes_are_snapshotted_and_their_examples_are_replayed(): void
    {
        $regexes = $this->readJsonl('collection_regexes.jsonl');
        $seeded = $this->readJsonl('seeded_collection_names.jsonl');

        $this->assertCount(602, $regexes);

        $ids = array_column($regexes, 'id');
        $sorted = $ids;
        sort($sorted);
        $this->assertSame($sorted, $ids, 'the snapshot is in id order, which breaks ordering ties');
        $this->assertSame($ids, array_values(array_unique($ids)));

        $matched = array_filter($seeded, static fn (array $row): bool => $row['regex_id'] > 0);
        $this->assertGreaterThan(200, count($matched), 'seeded examples should exercise many regexes');
        $this->assertSame([], array_diff(array_column($matched, 'regex_id'), $ids), 'every matched regex is in the snapshot');
    }

    public function test_seeded_release_names_are_snapshotted_and_replayed(): void
    {
        $regexes = $this->readJsonl('release_naming_regexes.jsonl');
        $seeded = $this->readJsonl('seeded_release_names.jsonl');

        $this->assertCount(1157, $regexes);
        $ids = array_column($regexes, 'id');
        $this->assertSame(array_values(array_unique($ids)), $ids);

        $matched = array_filter($seeded, static fn (array $row): bool => $row['regex_id'] > 0);
        $this->assertGreaterThan(500, count($matched), 'seeded examples should match many release regexes');
        $this->assertSame([], array_diff(array_column($matched, 'regex_id'), $ids), 'every matched regex is in the snapshot');

        // A disabled row never names a release, even when its own example is in the fixture.
        $disabled = array_column(array_filter($regexes, static fn (array $row): bool => $row['status'] === 0), 'id');
        $this->assertSame([], array_values(array_intersect(array_column($seeded, 'regex_id'), $disabled)));
    }

    public function test_refuses_to_run_with_a_shared_cache_store(): void
    {
        config(['cache.default' => 'file']);
        $directory = sys_get_temp_dir().'/rust-parity-refused-'.uniqid();

        $this->artisan('rust:export-parity-fixtures', ['--output' => $directory])
            ->assertFailed();

        $this->assertFileDoesNotExist($directory.'/collection_names.jsonl');
    }

    public function test_refuses_to_reseed_a_database_that_is_not_sqlite(): void
    {
        config(['database.default' => 'mysql']);
        DB::purge();
        $directory = sys_get_temp_dir().'/rust-parity-refused-'.uniqid();

        $this->artisan('rust:export-parity-fixtures', ['--output' => $directory])
            ->assertFailed();

        $this->assertFileDoesNotExist($directory.'/collection_names.jsonl');
    }

    private function exportFixtures(): string
    {
        if (self::$exportDirectory === null) {
            $directory = sys_get_temp_dir().'/rust-parity-'.getmypid();
            File::deleteDirectory($directory);
            File::ensureDirectoryExists($directory);
            File::copy(base_path(self::FIXTURES.'/cases.json'), $directory.'/cases.json');

            $this->artisan('rust:export-parity-fixtures', ['--output' => $directory])
                ->assertSuccessful();

            self::$exportDirectory = $directory;
            register_shutdown_function(static fn () => File::deleteDirectory($directory));
        }

        return self::$exportDirectory;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readJsonl(string $file): array
    {
        return array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            array_values(array_filter(explode("\n", File::get($this->exportFixtures().'/'.$file)))),
        );
    }
}
