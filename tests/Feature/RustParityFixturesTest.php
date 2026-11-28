<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class RustParityFixturesTest extends TestCase
{
    private const string FIXTURES = 'tests/Fixtures/rust-parity';

    private const array OUTPUTS = ['collection_names.jsonl', 'binary_identity.jsonl', 'file_counter.jsonl'];

    private string $scratchDirectory;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge();
        DB::reconnect();
        Cache::flush();

        DB::statement('CREATE TABLE collection_regexes (
            id INTEGER PRIMARY KEY, group_regex VARCHAR(255), regex VARCHAR(255),
            status INT DEFAULT 1, ordinal INT DEFAULT 0
        )');

        $this->scratchDirectory = sys_get_temp_dir().'/rust-parity-'.uniqid();
        File::ensureDirectoryExists($this->scratchDirectory);
        File::copy(base_path(self::FIXTURES.'/cases.json'), $this->scratchDirectory.'/cases.json');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->scratchDirectory);
        parent::tearDown();
    }

    public function test_committed_fixtures_match_a_fresh_export(): void
    {
        $this->artisan('rust:export-parity-fixtures', ['--output' => $this->scratchDirectory])
            ->assertSuccessful();

        foreach (self::OUTPUTS as $file) {
            $this->assertSame(
                File::get(base_path(self::FIXTURES.'/'.$file)),
                File::get($this->scratchDirectory.'/'.$file),
                "{$file} is stale: run php artisan rust:export-parity-fixtures and commit the result."
            );
        }
    }

    public function test_the_same_post_maps_to_one_collection_across_its_files(): void
    {
        $this->artisan('rust:export-parity-fixtures', ['--output' => $this->scratchDirectory])
            ->assertSuccessful();

        $rows = array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            array_filter(explode("\n", File::get($this->scratchDirectory.'/collection_names.jsonl'))),
        );
        $doa = array_values(array_filter($rows, static fn (array $row): bool => str_contains($row['subject'], 'DOA-OEEANBRN')));

        $this->assertCount(2, $doa);
        $this->assertSame(array_unique(array_column($doa, 'collection_hash')), [$doa[0]['collection_hash']]);
        $this->assertSame(102, $doa[0]['total_files']);
        $this->assertSame(-10, $doa[0]['regex_id']);
    }

    public function test_refuses_to_export_while_collection_regexes_have_rows(): void
    {
        DB::table('collection_regexes')->insert(['group_regex' => 'alt.binaries.test', 'regex' => '/(?P<match0>.+)/', 'status' => 1, 'ordinal' => 0]);

        $this->artisan('rust:export-parity-fixtures', ['--output' => $this->scratchDirectory])
            ->assertFailed();

        $this->assertFileDoesNotExist($this->scratchDirectory.'/collection_names.jsonl');
    }
}
