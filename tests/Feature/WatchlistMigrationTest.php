<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class WatchlistMigrationTest extends TestCase
{
    private Migration $migration;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge();
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        DB::statement('INSERT INTO users VALUES (1), (2)');
        DB::statement('CREATE TABLE user_movies (id INTEGER PRIMARY KEY, users_id INTEGER, imdbid TEXT, categories TEXT, created_at DATETIME, updated_at DATETIME)');
        DB::statement('CREATE TABLE user_series (id INTEGER PRIMARY KEY, users_id INTEGER, videos_id INTEGER, categories TEXT, created_at DATETIME, updated_at DATETIME)');
        $this->migration = require database_path('migrations/2026_12_16_113022_create_watchlist_items_table.php');
    }

    public function test_cutover_merges_duplicates_preserves_filters_and_rolls_back(): void
    {
        DB::table('user_movies')->insert([
            ['users_id' => 1, 'imdbid' => '0133093', 'categories' => '2040|2050', 'created_at' => '2022-01-01', 'updated_at' => null],
            ['users_id' => 1, 'imdbid' => '0133093', 'categories' => '2030|2040', 'created_at' => '2023-01-01', 'updated_at' => '2026-01-01'],
            ['users_id' => 2, 'imdbid' => '0133093', 'categories' => '', 'created_at' => null, 'updated_at' => null],
            ['users_id' => 2, 'imdbid' => '', 'categories' => null, 'created_at' => null, 'updated_at' => null],
        ]);
        DB::table('user_series')->insert([
            ['users_id' => 1, 'videos_id' => 7, 'categories' => '5040'],
            ['users_id' => 1, 'videos_id' => 7, 'categories' => 'NULL'],
            ['users_id' => 1, 'videos_id' => 0, 'categories' => null],
        ]);
        $this->migration->up();
        $this->assertFalse(Schema::hasTable('user_movies'));
        $this->assertFalse(Schema::hasTable('user_series'));
        $this->assertDatabaseCount('watchlist_items', 3);
        $this->assertDatabaseHas('watchlist_items', ['users_id' => 1, 'media_type' => 'movie', 'imdbid' => '0133093', 'videos_id' => null,
            'categories' => '2030|2040|2050', 'created_at' => '2022-01-01', 'updated_at' => '2026-01-01']);
        $this->assertDatabaseHas('watchlist_items', ['users_id' => 1, 'media_type' => 'tv', 'videos_id' => 7, 'categories' => null]);
        $this->assertDatabaseHas('watchlist_items', ['users_id' => 2, 'categories' => null]);

        $this->migration->down();
        $this->assertFalse(Schema::hasTable('watchlist_items'));
        $this->assertDatabaseCount('user_movies', 2);
        $this->assertDatabaseHas('user_movies', ['users_id' => 1, 'imdbid' => '0133093', 'categories' => '2030|2040|2050']);
        $this->assertDatabaseHas('user_series', ['users_id' => 1, 'videos_id' => 7, 'categories' => null]);
        $this->migration->up();
        DB::table('users')->where('id', 1)->delete();
        $this->assertDatabaseCount('watchlist_items', 1);
    }

    public function test_invalid_categories_keep_both_sources_and_allow_a_retry(): void
    {
        DB::table('user_movies')->insert(['users_id' => 1, 'imdbid' => '0133093']);
        DB::table('user_series')->insert(['users_id' => 1, 'videos_id' => 7, 'categories' => '5040|invalid']);
        try {
            $this->migration->up();
            $this->fail('Unexpected category data should stop the cutover.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Invalid category', $e->getMessage());
        }
        $this->assertDatabaseCount('user_movies', 1);
        $this->assertDatabaseCount('user_series', 1);
        DB::table('user_series')->update(['categories' => '5040']);
        $this->migration->up();
        $this->assertDatabaseCount('watchlist_items', 2);
    }
}
