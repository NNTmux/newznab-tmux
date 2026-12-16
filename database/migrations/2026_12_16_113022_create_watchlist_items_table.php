<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SOURCES = ['movie' => ['user_movies', 'imdbid'], 'tv' => ['user_series', 'videos_id']];

    public function up(): void
    {
        // Run with writes paused. MariaDB commits DDL independently of the copy.
        if (! Schema::hasTable('watchlist_items')) {
            Schema::create('watchlist_items', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('users_id');
                $table->string('media_type', 5);
                $table->string('imdbid', 100)->nullable();
                $table->unsignedInteger('videos_id')->nullable();
                $table->text('categories')->nullable();
                $table->timestamps();
                $table->foreign('users_id')->references('id')->on('users')->cascadeOnDelete()->cascadeOnUpdate();
                $table->unique(['users_id', 'imdbid']);
                $table->unique(['users_id', 'videos_id']);
                $table->index(['users_id', 'media_type']);
            });

            if (DB::connection()->getDriverName() !== 'sqlite') {
                DB::statement("ALTER TABLE watchlist_items ADD CONSTRAINT watchlist_target CHECK (
                    (media_type = 'movie' AND imdbid IS NOT NULL AND imdbid REGEXP '^[0-9]+$' AND imdbid REGEXP '[1-9]' AND videos_id IS NULL)
                    OR (media_type = 'tv' AND videos_id IS NOT NULL AND videos_id > 0 AND imdbid IS NULL)
                )");
            }
        }

        foreach (self::SOURCES as $type => [$source, $column]) {
            if (Schema::hasTable($source)) {
                $this->copy($source, $type, $column);
            }
        }

        Schema::dropIfExists('user_movies');
        Schema::dropIfExists('user_series');
    }

    private function copy(string $source, string $type, string $column): void
    {
        $skipped = 0;
        $copied = 0;
        // Keep all duplicates for an owner in the same batch, even on a retry.
        DB::table($source)->select('users_id')->distinct()->chunkById(100, function ($owners) use ($source, $type, $column, &$skipped, &$copied): void {
            $users = $owners->pluck('users_id');
            $items = [];
            foreach (DB::table($source)->whereIn('users_id', $users)->cursor() as $row) {
                $id = trim((string) $row->$column);
                if ($type === 'movie') {
                    $id = preg_replace('/^tt/i', '', $id);
                }
                if (! ctype_digit($id) || trim($id, '0') === '') {
                    $skipped++;

                    continue;
                }

                $key = $row->users_id.':'.$id;
                $old = $items[$key] ?? null;
                $categories = trim((string) $row->categories);
                if ($categories === '' || strtoupper($categories) === 'NULL' || ($old && $old['categories'] === null)) {
                    $categories = null;
                } else {
                    $ids = array_unique(explode('|', $categories.($old ? '|'.$old['categories'] : '')));
                    foreach ($ids as $category) {
                        if (! ctype_digit($category)) {
                            throw new RuntimeException("Invalid category in {$source} row {$row->id}. Original tables retained.");
                        }
                    }
                    sort($ids, SORT_NUMERIC);
                    $categories = implode('|', $ids);
                }

                $created = array_filter([$old['created_at'] ?? null, $row->created_at]);
                $updated = array_filter([$old['updated_at'] ?? null, $row->updated_at]);
                $items[$key] = [
                    'users_id' => (int) $row->users_id,
                    'media_type' => $type,
                    $column => $type === 'movie' ? $id : (int) $id,
                    'categories' => $categories,
                    'created_at' => $created ? min($created) : null,
                    'updated_at' => $updated ? max($updated) : null,
                ];
            }

            foreach (array_chunk($items, 150) as $batch) {
                DB::table('watchlist_items')->upsert($batch, ['users_id', $column], ['categories', 'created_at', 'updated_at']);
            }
            $copied += count($items);
            $saved = DB::table('watchlist_items')->where('media_type', $type)->whereIn('users_id', $users);
            foreach ($saved->cursor() as $item) {
                $key = $item->users_id.':'.$item->$column;
                $expected = $items[$key] ?? null;
                if (! $expected || $expected['categories'] !== $item->categories || $expected['created_at'] !== $item->created_at || $expected['updated_at'] !== $item->updated_at) {
                    throw new RuntimeException("Watchlist verification failed for {$source}. Original tables retained.");
                }
                unset($items[$key]);
            }
            if ($items) {
                throw new RuntimeException("Missing watchlist entries from {$source}. Original tables retained.");
            }
        }, 'users_id');

        if (DB::table('watchlist_items')->where('media_type', $type)->count() !== $copied) {
            throw new RuntimeException("Unexpected watchlist count for {$source}. Original tables retained.");
        }
        if ($skipped) {
            Log::warning("Watchlist migration skipped {$skipped} invalid identifiers in {$source}.");
        }
    }

    public function down(): void
    {
        foreach (self::SOURCES as $type => [$source, $column]) {
            if (! Schema::hasTable($source)) {
                Schema::create($source, function (Blueprint $table) use ($column): void {
                    $table->increments('id');
                    $table->unsignedInteger('users_id');
                    if ($column === 'imdbid') {
                        $table->string('imdbid', 100)->nullable();
                    } else {
                        $table->unsignedInteger('videos_id');
                    }
                    $table->text('categories')->nullable();
                    $table->timestamps();
                    $table->index(['users_id', $column]);
                    $table->foreign('users_id')->references('id')->on('users')->cascadeOnDelete()->cascadeOnUpdate();
                });
            }

            DB::transaction(function () use ($source, $type, $column): void {
                $columns = ['users_id', $column, 'categories', 'created_at', 'updated_at'];
                $rows = DB::table('watchlist_items')->where('media_type', $type);
                if (! DB::table($source)->exists()) {
                    DB::table($source)->insertUsing($columns, (clone $rows)->select($columns));
                }
                if (DB::table($source)->count() !== $rows->count()) {
                    throw new RuntimeException("Failed to restore {$source}. Watchlist retained.");
                }
            });
        }
        Schema::drop('watchlist_items');
    }
};
