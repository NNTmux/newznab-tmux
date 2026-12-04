<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * SQLite index names are unique per database, so each test builds the one table it is about.
 */
final class DropRedundantRequestLogIndexesMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge();
    }

    #[Test]
    public function it_drops_the_user_and_hosthash_indexes_of_the_request_log_on_a_production_layout(): void
    {
        $this->createRequestLog([
            'userid' => ['users_id'],
            'hosthash' => ['hosthash'],
            'timestamp' => ['timestamp'],
            'ix_user_requests_users_timestamp' => ['users_id', 'timestamp'],
        ]);

        $this->migration()->up();

        $this->assertSame(['ix_user_requests_users_timestamp', 'timestamp'], $this->indexNames('user_requests'));
    }

    #[Test]
    public function it_drops_the_duplicate_release_index_of_the_download_log(): void
    {
        Schema::create('user_downloads', static function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('users_id');
            $table->string('hosthash', 50)->nullable();
            $table->dateTime('timestamp');
            $table->integer('releases_id');
            $table->index('users_id', 'userid');
            $table->index('hosthash', 'hosthash');
            $table->index('releases_id', 'releaseid');
            $table->index('releases_id', 'ix_user_downloads_releases_id');
            $table->index(['users_id', 'timestamp'], 'ix_user_downloads_users_timestamp');
        });

        $this->migration()->up();

        $this->assertSame(
            ['ix_user_downloads_releases_id', 'ix_user_downloads_users_timestamp'],
            $this->indexNames('user_downloads'),
        );
    }

    #[Test]
    public function it_keeps_the_user_index_when_the_index_that_covers_it_is_missing(): void
    {
        $this->createRequestLog([
            'userid' => ['users_id'],
            'timestamp' => ['timestamp'],
        ]);

        $this->migration()->up();

        $this->assertSame(['timestamp', 'userid'], $this->indexNames('user_requests'));
    }

    #[Test]
    public function it_drops_the_second_unique_imdb_index_only_while_another_unique_one_remains(): void
    {
        Schema::create('movieinfo', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('imdbid', 100)->nullable();
            $table->unique('imdbid', 'imdbid');
            $table->index('imdbid', 'ix_movieinfo_imdbid');
        });
        $migration = $this->migration();

        $migration->up();
        $keptWithoutUniqueTwin = $this->indexNames('movieinfo');
        Schema::table('movieinfo', static function (Blueprint $table): void {
            $table->dropIndex('ix_movieinfo_imdbid');
            $table->unique('imdbid', 'ix_movieinfo_imdbid');
        });
        $migration->up();

        $this->assertSame(['imdbid', 'ix_movieinfo_imdbid'], $keptWithoutUniqueTwin);
        $this->assertSame(['ix_movieinfo_imdbid'], $this->indexNames('movieinfo'));
    }

    #[Test]
    public function down_restores_the_user_index_the_repository_schema_defines(): void
    {
        $this->createRequestLog([
            'userid' => ['users_id'],
            'hosthash' => ['hosthash'],
            'ix_user_requests_users_timestamp' => ['users_id', 'timestamp'],
        ]);
        $migration = $this->migration();
        $migration->up();

        $migration->down();
        $migration->down();

        $this->assertSame(['ix_user_requests_users_timestamp', 'userid'], $this->indexNames('user_requests'));
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_04_203657_drop_redundant_request_log_indexes.php');
    }

    /**
     * @param  array<string, list<string>>  $indexes
     */
    private function createRequestLog(array $indexes): void
    {
        Schema::create('user_requests', static function (Blueprint $table) use ($indexes): void {
            $table->increments('id');
            $table->unsignedInteger('users_id');
            $table->string('request')->default('');
            $table->string('hosthash', 50)->nullable();
            $table->dateTime('timestamp');

            foreach ($indexes as $name => $columns) {
                $table->index($columns, $name);
            }
        });
    }

    /**
     * @return list<string>
     */
    private function indexNames(string $table): array
    {
        return collect(Schema::getIndexes($table))
            ->reject(static fn (array $index): bool => $index['primary'])
            ->pluck('name')
            ->sort()
            ->values()
            ->all();
    }
}
