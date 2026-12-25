<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Category;
use Carbon\CarbonInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SQLite tables behind the trending charts, plus short helpers to fill them.
 *
 * `trending_daily_stats` comes from the real migration, so tests cannot drift from it.
 */
trait CreatesTrendingTables
{
    protected function createTrendingTables(): void
    {
        Schema::create('movieinfo', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('imdbid', 100)->nullable()->unique();
            $table->unsignedInteger('tmdbid')->default(0);
            $table->unsignedInteger('traktid')->default(0);
            $table->string('title')->default('');
            $table->string('year', 4)->default('');
            $table->string('rating', 4)->default('');
            $table->boolean('cover')->default(false);
        });
        Schema::create('videos', static function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedTinyInteger('type')->default(0);
            $table->string('title')->default('');
            $table->string('countries_id', 2)->default('');
            $table->dateTime('started')->nullable();
        });
        Schema::create('tv_info', static function (Blueprint $table): void {
            $table->unsignedInteger('videos_id')->primary();
            $table->text('summary')->nullable();
            $table->string('publisher')->nullable();
            $table->boolean('image')->default(false);
        });
        Schema::create('releases', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('searchname')->default('');
            $table->integer('categories_id')->default(Category::OTHER_MISC);
            $table->string('imdbid', 100)->nullable();
            $table->unsignedInteger('videos_id')->default(0);
            $table->smallInteger('passwordstatus')->default(0);
        });
        $this->createReleaseCategoriesTable();
        Schema::create('user_downloads', static function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('users_id');
            $table->string('hosthash', 50)->nullable();
            $table->dateTime('timestamp');
            $table->integer('releases_id');
        });

        $this->trendingDailyStatsMigration()->up();
    }

    /**
     * A movie whose imdbid is its id padded to seven digits.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function trendingMovie(int $id, string $title, array $attributes = []): void
    {
        DB::table('movieinfo')->insert(['id' => $id, 'imdbid' => $this->trendingImdbId($id), 'title' => $title, ...$attributes]);
    }

    /**
     * A TV show with its `tv_info` row.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function trendingShow(int $id, string $title, array $attributes = []): void
    {
        DB::table('videos')->insert(['id' => $id, 'title' => $title, ...$attributes]);
        DB::table('tv_info')->insert(['videos_id' => $id]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function trendingMovieRelease(int $releaseId, int $movieId, array $attributes = []): void
    {
        DB::table('releases')->insert([
            'id' => $releaseId,
            'categories_id' => Category::MOVIE_HD,
            'imdbid' => $this->trendingImdbId($movieId),
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function trendingShowRelease(int $releaseId, int $showId, array $attributes = []): void
    {
        DB::table('releases')->insert([
            'id' => $releaseId,
            'categories_id' => Category::TV_HD,
            'videos_id' => $showId,
            ...$attributes,
        ]);
    }

    /**
     * One download of the release by each listed user, at `$at` (now when omitted).
     *
     * @param  list<int>  $userIds
     */
    protected function trendingDownloads(int $releaseId, array $userIds, ?CarbonInterface $at = null): void
    {
        $timestamp = ($at ?? now())->format('Y-m-d H:i:s');

        foreach ($userIds as $userId) {
            DB::table('user_downloads')->insert(['users_id' => $userId, 'releases_id' => $releaseId, 'timestamp' => $timestamp]);
        }
    }

    protected function trendingImdbId(int $movieId): string
    {
        return str_pad((string) $movieId, 7, '0', STR_PAD_LEFT);
    }

    private function trendingDailyStatsMigration(): Migration
    {
        return require database_path('migrations/2026_11_29_210410_create_trending_daily_stats_table.php');
    }
}
