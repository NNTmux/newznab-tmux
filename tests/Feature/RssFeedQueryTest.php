<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\WatchlistType;
use App\Facades\Search;
use App\Http\Controllers\Api\RSS;
use App\Http\Controllers\Api\XML_Response;
use App\Models\Category;
use App\Models\Release;
use App\Models\WatchlistItem;
use App\Services\Releases\WatchlistReleaseQuery;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The feeds' release queries, run on SQLite with the few MySQL functions they use.
 */
final class RssFeedQueryTest extends TestCase
{
    private const int USER_ID = 7;

    private const int SHOW_ID = 40;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);

        DB::purge();
        DB::reconnect();
        Cache::flush();

        $this->registerMysqlFunctions();
        $this->createSchema();
        $this->createReleaseCategoriesTable();
        $this->travelTo(Carbon::parse('2026-12-04 12:00:00'));
    }

    #[Test]
    public function watchlist_feed_without_a_number_stops_at_the_newest_hundred(): void
    {
        DB::table('watchlist_items')->insert(['media_type' => 'tv', 'users_id' => self::USER_ID, 'videos_id' => self::SHOW_ID]);
        $this->releases(RSS::MAX_FEED_ITEMS + 5, ['categories_id' => Category::TV_HD, 'videos_id' => self::SHOW_ID]);

        $feed = app(RSS::class)->getWatchlistRss(0, self::USER_ID);

        $this->assertCount(RSS::MAX_FEED_ITEMS, $feed);
        $this->assertSame('release-1', $feed->first()->searchname, 'The newest release leads the feed.');
        $this->assertSame('release-100', $feed->last()->searchname, 'Releases past the hundredth are left out.');
    }

    #[Test]
    public function watchlist_feed_lists_only_followed_shows_in_the_categories_chosen_for_them(): void
    {
        DB::table('watchlist_items')->insert(['media_type' => 'tv', 'users_id' => self::USER_ID, 'videos_id' => self::SHOW_ID, 'categories' => Category::TV_HD.'|'.Category::TV_UHD]);
        $this->release('followed-hd', ['categories_id' => Category::TV_HD, 'videos_id' => self::SHOW_ID]);
        $this->release('followed-sd', ['categories_id' => Category::TV_SD, 'videos_id' => self::SHOW_ID]);
        $this->release('other-show', ['categories_id' => Category::TV_HD, 'videos_id' => self::SHOW_ID + 1]);

        $feed = app(RSS::class)->getWatchlistRss(0, self::USER_ID);

        $this->assertSame(['followed-hd'], $feed->pluck('searchname')->all());
        $this->assertSame('TV-HD', $feed->first()->category_name);
    }

    #[Test]
    public function watchlist_feed_ignores_a_list_entry_without_an_imdb_id(): void
    {
        DB::table('watchlist_items')->insert([
            ['media_type' => 'movie', 'users_id' => self::USER_ID, 'imdbid' => ''],
            ['media_type' => 'movie', 'users_id' => self::USER_ID, 'imdbid' => '0133093'],
        ]);
        $this->release('unidentified-movie', ['categories_id' => Category::MOVIE_HD, 'imdbid' => '']);
        $this->release('listed-movie', ['categories_id' => Category::MOVIE_HD, 'imdbid' => '0133093']);

        $feed = app(RSS::class)->getWatchlistRss(0, self::USER_ID);

        $this->assertSame(['listed-movie'], $feed->pluck('searchname')->all());
    }

    #[Test]
    public function web_and_feed_share_matches_with_independent_password_rules_and_global_limits(): void
    {
        $movie = ['imdbid' => '0133093'];
        $tv = ['videos_id' => self::SHOW_ID];
        DB::table('watchlist_items')->insert($movie + ['users_id' => self::USER_ID, 'media_type' => 'movie', 'categories' => Category::MOVIE_HD]);
        DB::table('watchlist_items')->insert($tv + ['users_id' => self::USER_ID, 'media_type' => 'tv']);
        DB::table('tv_episodes')->insert(['id' => 88, 'firstaired' => '2025-01-01']);
        $this->release('movie', $movie + ['postdate' => '2026-12-03 00:00:00']);
        $this->release('episode', $tv + ['categories_id' => Category::TV_HD, 'tv_episodes_id' => 88]);
        $this->release('older', $tv + ['categories_id' => Category::TV_SD, 'postdate' => '2026-12-02 00:00:00']);
        $this->release('untested', $movie + ['passwordstatus' => -1, 'postdate' => '2026-12-01 00:00:00']);
        $this->release('wrong-category', $movie + ['categories_id' => Category::MOVIE_SD]);
        $this->release('wrong-type', $tv + ['categories_id' => Category::MOVIE_HD]);
        $this->release('untracked', ['imdbid' => '1234567']);

        $rss = app(RSS::class);
        $feed = $rss->getWatchlistRss(2, self::USER_ID);
        $this->assertSame(['episode', 'movie'], $feed->pluck('searchname')->all());
        $payload = [
            'Parameters' => ['extended' => 1, 'dl' => '1', 'del' => '0', 'token' => 'test', 'uid' => self::USER_ID,
                'requests' => 1, 'apilimit' => 100, 'grabs' => 0, 'downloadlimit' => 10, 'oldestapi' => '', 'oldestgrab' => ''],
            'Data' => $feed, 'Type' => 'rss', 'Offset' => 0,
            'Server' => ['server' => ['title' => 'Test', 'strapline' => 'Test', 'email' => 'test@example.test', 'meta' => 'usenet', 'url' => 'https://example.test']],
        ];
        $xml = simplexml_load_string((new XML_Response($payload))->returnXML());
        $this->assertSame(['episode', 'movie'], array_map('strval', $xml->xpath('//item/title')));
        $this->assertSame(['episode', 'movie'], array_column((new XML_Response($payload))->returnArray()['item'], 'title'));
        $this->assertSame(['movie', 'older'], $rss->getWatchlistRss(2, self::USER_ID, [Category::TV_HD])->pluck('searchname')->all());
        $this->assertSame(['movie'], $rss->getWatchlistRss(2, self::USER_ID, [], 3)->pluck('searchname')->all());
        $this->assertEmpty($rss->getWatchlistRss(2, self::USER_ID + 1));

        $query = app(WatchlistReleaseQuery::class);
        $page = $query->page(self::USER_ID, WatchlistType::cases(), [], 'posted_desc', 2, 2);
        $this->assertSame(4, $page->total());
        $this->assertSame(['older', 'untested'], $page->pluck('searchname')->all());
        $this->assertSame(['episode'], $query->page(self::USER_ID, [WatchlistType::Tv], [Category::TV_SD], 'name_asc', 1, 2)->pluck('searchname')->all());

        $item = WatchlistItem::where('videos_id', self::SHOW_ID)->firstOrFail();
        $item->update(['categories' => (string) Category::TV_SD]);
        $this->assertSame(['movie', 'older'], $rss->getWatchlistRss(2, self::USER_ID)->pluck('searchname')->all());
        $item->delete();
        $this->assertSame(['movie'], $rss->getWatchlistRss(2, self::USER_ID)->pluck('searchname')->all());
    }

    #[Test]
    public function secondary_categories_match_feeds_and_watchlists_once_and_can_hide_the_primary(): void
    {
        Search::shouldReceive('updateRelease')->once();
        $id = Release::insertRelease([
            'name' => 'movie', 'searchname' => 'Film.2026.1080p.3D.BluRay', 'categories_id' => Category::MOVIE_HD,
            'guid' => 'movie-guid', 'groups_id' => 1, 'postdate' => now(), 'fromname' => 'poster',
            'totalpart' => 10, 'size' => 1000000, 'nzbstatus' => 1, 'isrenamed' => 1, 'predb_id' => 0,
        ]);
        DB::table('releases')->where('id', $id)->update(['imdbid' => '0133093']);
        DB::table('watchlist_items')->insert(['imdbid' => '0133093', 'users_id' => self::USER_ID,
            'media_type' => 'movie', 'categories' => '2050|2060']);
        Search::shouldReceive('isAvailable')->andReturnFalse();
        $rss = app(RSS::class);
        $this->assertCount(1, $rss->getRss([2050], -1, -1, self::USER_ID));
        $this->assertCount(1, $rss->getRss([2040, 2050, 2060], -1, -1, self::USER_ID));
        $this->assertCount(0, $rss->getRss([2040], -1, -1, self::USER_ID, excludedCats: [2050]));
        $this->assertCount(1, $rss->getWatchlistRss(10, self::USER_ID));
        $this->assertCount(0, $rss->getWatchlistRss(10, self::USER_ID, [2060]));
    }

    #[Test]
    public function category_feed_reads_the_database_when_the_search_index_has_no_answer(): void
    {
        $this->release('older-hd-movie', ['categories_id' => Category::MOVIE_HD, 'postdate' => '2026-12-01 10:00:00']);
        $this->release('newer-hd-movie', ['categories_id' => Category::MOVIE_HD, 'postdate' => '2026-12-03 10:00:00']);
        $this->release('tv-episode', ['categories_id' => Category::TV_HD]);
        $this->release('locked-hd-movie', ['categories_id' => Category::MOVIE_HD, 'passwordstatus' => 10]);
        Search::shouldReceive('isAvailable')->andReturn(true);
        Search::shouldReceive('searchReleasesFiltered')->once()->andReturn(['ids' => [], 'total' => 0]);

        $feed = app(RSS::class)->getRss([(string) Category::MOVIE_HD], -1, -1, self::USER_ID);

        $this->assertSame(['newer-hd-movie', 'older-hd-movie'], $feed->pluck('searchname')->all());
        $this->assertSame('Movies > HD', $feed->first()->category_name);
    }

    #[Test]
    public function feed_keeps_the_order_the_search_index_returned(): void
    {
        $first = $this->release('first', ['postdate' => '2026-12-01 10:00:00']);
        $second = $this->release('second', ['postdate' => '2026-12-02 10:00:00']);
        $third = $this->release('third', ['postdate' => '2026-12-03 10:00:00']);
        Search::shouldReceive('isAvailable')->andReturn(true);
        Search::shouldReceive('searchReleasesFiltered')->once()->andReturn(['ids' => [$second, $third, $first], 'total' => 3]);

        $feed = app(RSS::class)->getRss([0], -1, -1, self::USER_ID);

        $this->assertSame(['second', 'third', 'first'], $feed->pluck('searchname')->all());
    }

    #[Test]
    public function console_parent_and_individual_feeds_respect_new_platform_exclusions(): void
    {
        DB::table('root_categories')->insert(['id' => Category::GAME_ROOT, 'title' => 'Console']);
        foreach ([1150 => 'Nintendo Switch', 1160 => 'Xbox Series X/S', 1190 => 'PS5'] as $id => $title) {
            DB::table('categories')->insert(['id' => $id, 'title' => $title, 'root_categories_id' => Category::GAME_ROOT]);
            $this->release($title, ['categories_id' => $id]);
        }
        $this->release('movie');
        Search::shouldReceive('isAvailable')->andReturn(false);
        $rss = app(RSS::class);
        $this->assertEqualsCanonicalizing(['Nintendo Switch', 'Xbox Series X/S'],
            $rss->getRss([1000], -1, -1, self::USER_ID, excludedCats: [1190])->pluck('searchname')->all());
        $this->assertSame(['PS5'], $rss->getRss([1190], -1, -1, self::USER_ID)->pluck('searchname')->all());
    }

    #[Test]
    public function feed_hides_excluded_categories_even_after_another_user_loaded_the_same_feed(): void
    {
        $this->release('hd-movie', ['categories_id' => Category::MOVIE_HD]);
        $this->release('hd-episode', ['categories_id' => Category::TV_HD]);
        Search::shouldReceive('isAvailable')->andReturn(false);
        $rss = app(RSS::class);
        $unrestricted = $rss->getRss([0], -1, -1, self::USER_ID);

        $restricted = $rss->getRss([0], -1, -1, self::USER_ID + 1, excludedCats: [Category::TV_HD]);

        $this->assertEqualsCanonicalizing(['hd-movie', 'hd-episode'], $unrestricted->pluck('searchname')->all());
        $this->assertSame(['hd-movie'], $restricted->pluck('searchname')->all());
    }

    #[Test]
    public function search_index_is_told_which_categories_the_user_may_not_see(): void
    {
        $movie = $this->release('hd-movie');
        Search::shouldReceive('isAvailable')->andReturn(true);
        Search::shouldReceive('searchReleasesFiltered')
            ->once()
            ->withArgs(static fn (array $criteria): bool => $criteria['excluded_category_ids'] === [Category::TV_SD, Category::TV_HD])
            ->andReturn(['ids' => [$movie], 'total' => 1]);

        $feed = app(RSS::class)->getRss([0], -1, -1, self::USER_ID, excludedCats: [(string) Category::TV_HD, Category::TV_SD, Category::TV_HD]);

        $this->assertSame(['hd-movie'], $feed->pluck('searchname')->all());
    }

    #[Test]
    public function feed_rows_carry_the_ids_their_cover_and_nfo_link_are_built_from(): void
    {
        DB::table('musicinfo')->insert(['id' => 31, 'title' => 'An Album', 'cover' => true]);
        $this->release('an-album', ['musicinfo_id' => 31, 'consoleinfo_id' => 32, 'bookinfo_id' => 33, 'nfostatus' => 1]);
        Search::shouldReceive('isAvailable')->andReturn(false);

        $row = app(RSS::class)->getRss([0], -1, -1, self::USER_ID)->first();

        $this->assertSame(
            ['musicinfo_id' => 31, 'consoleinfo_id' => 32, 'bookinfo_id' => 33, 'nfostatus' => 1, 'mu_cover' => 1],
            ['musicinfo_id' => $row->musicinfo_id, 'consoleinfo_id' => $row->consoleinfo_id, 'bookinfo_id' => $row->bookinfo_id, 'nfostatus' => $row->nfostatus, 'mu_cover' => (int) $row->mu_cover],
        );
    }

    #[Test]
    public function cart_feed_shows_a_release_as_soon_as_it_is_added_to_the_cart(): void
    {
        $inCart = $this->release('in-cart');
        $addedLater = $this->release('added-later');
        $this->release('someone-elses');
        DB::table('users_releases')->insert(['users_id' => self::USER_ID, 'releases_id' => $inCart]);
        $rss = app(RSS::class);
        $before = $rss->getRss([-2], -1, -1, self::USER_ID);
        DB::table('users_releases')->insert(['users_id' => self::USER_ID, 'releases_id' => $addedLater]);

        $after = $rss->getRss([-2], -1, -1, self::USER_ID);

        $this->assertSame(['in-cart'], $before->pluck('searchname')->all());
        $this->assertEqualsCanonicalizing(['in-cart', 'added-later'], $after->pluck('searchname')->all());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function release(string $searchname, array $attributes = []): int
    {
        return (int) Release::factory()->createQuietly([
            'searchname' => $searchname,
            'postdate' => '2026-12-04 00:00:00',
            'adddate' => '2026-12-04 00:00:00',
            'categories_id' => Category::MOVIE_HD,
            ...$attributes,
        ])->id;
    }

    /**
     * `release-1` is the newest; each later one was posted a minute earlier.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function releases(int $count, array $attributes): void
    {
        $newest = Carbon::parse('2026-12-04 00:00:00');

        for ($number = 1; $number <= $count; $number++) {
            $this->release('release-'.$number, [...$attributes, 'postdate' => $newest->copy()->subMinutes($number)->toDateTimeString()]);
        }
    }

    /**
     * The feed SQL is written for MySQL/MariaDB; SQLite lacks these three functions.
     */
    private function registerMysqlFunctions(): void
    {
        // Both FIELD() and FIND_IN_SET() give the 1-based position, or 0 when absent.
        $position = static function (mixed $needle, array $haystack): int {
            $index = array_search((string) $needle, array_map(strval(...), $haystack), true);

            return $index === false ? 0 : $index + 1;
        };

        $pdo = DB::connection()->getPdo();
        $pdo->createFunction('CONCAT', static fn (...$parts): string => implode('', $parts));
        $pdo->createFunction('FIELD', static fn (mixed $needle, mixed ...$haystack): int => $position($needle, $haystack));
        $pdo->createFunction('FIND_IN_SET', static fn (mixed $needle, ?string $set): int => $position($needle, explode(',', (string) $set)), 2);
    }

    private function createSchema(): void
    {
        Schema::create('root_categories', static function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('title');
        });
        Schema::create('categories', static function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('title');
            $table->unsignedInteger('root_categories_id');
        });
        Schema::create('usenet_groups', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
        });
        Schema::create('releases', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name')->default('');
            $table->string('searchname')->default('');
            $table->string('fromname')->default('');
            $table->string('guid');
            $table->string('leftguid', 1);
            $table->dateTime('postdate')->nullable();
            $table->dateTime('adddate')->nullable();
            $table->integer('categories_id');
            $table->unsignedInteger('groups_id')->default(0);
            $table->unsignedBigInteger('size')->default(0);
            $table->integer('totalpart')->default(0);
            $table->integer('grabs')->default(0);
            $table->integer('comments')->default(0);
            $table->smallInteger('passwordstatus')->default(0);
            $table->integer('haspreview')->default(0);
            $table->integer('jpgstatus')->default(0);
            $table->tinyInteger('nfostatus')->default(-1);
            $table->tinyInteger('nzbstatus')->default(0);
            $table->boolean('isrenamed')->default(false);
            $table->boolean('iscategorized')->default(false);
            $table->integer('predb_id')->default(0);
            $table->unsignedInteger('videos_id')->default(0);
            $table->integer('tv_episodes_id')->default(0);
            $table->integer('anidbid')->nullable();
            $table->string('imdbid', 100)->nullable();
            $table->integer('movieinfo_id')->nullable();
            $table->integer('musicinfo_id')->nullable();
            $table->integer('consoleinfo_id')->nullable();
            $table->integer('bookinfo_id')->nullable();
        });
        Schema::create('movieinfo', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('imdbid', 100)->nullable();
            $table->string('title')->default('');
            $table->boolean('cover')->default(false);
            foreach (['rating', 'plot', 'year', 'genre', 'director', 'actors'] as $column) {
                $table->string($column)->default('');
            }
        });
        foreach (['musicinfo', 'consoleinfo'] as $mediaTable) {
            Schema::create($mediaTable, static function (Blueprint $table): void {
                $table->increments('id');
                $table->unsignedInteger('genres_id')->nullable();
                $table->boolean('cover')->default(false);
                foreach (['title', 'url', 'artist', 'publisher', 'releasedate', 'review', 'tracks'] as $column) {
                    $table->string($column)->nullable();
                }
            });
        }
        Schema::create('bookinfo', static function (Blueprint $table): void {
            $table->increments('id');
            $table->boolean('cover')->default(false);
        });
        Schema::create('genres', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title');
        });
        Schema::create('videos', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title')->default('');
        });
        Schema::create('watchlist_items', static function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('users_id');
            $table->string('media_type');
            $table->integer('videos_id')->nullable();
            $table->string('imdbid', 100)->nullable();
            $table->string('categories')->nullable();
            $table->timestamps();
        });
        Schema::create('tv_episodes', static function (Blueprint $table): void {
            $table->increments('id');
            $table->date('firstaired');
        });
        Schema::create('users_releases', static function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('users_id');
            $table->unsignedInteger('releases_id');
        });

        DB::table('root_categories')->insert([
            ['id' => Category::MOVIE_ROOT, 'title' => 'Movies'],
            ['id' => Category::TV_ROOT, 'title' => 'TV'],
        ]);
        DB::table('categories')->insert([
            ['id' => Category::MOVIE_HD, 'title' => 'HD', 'root_categories_id' => Category::MOVIE_ROOT],
            ['id' => Category::TV_HD, 'title' => 'HD', 'root_categories_id' => Category::TV_ROOT],
            ['id' => Category::TV_SD, 'title' => 'SD', 'root_categories_id' => Category::TV_ROOT],
            ['id' => Category::TV_UHD, 'title' => 'UHD', 'root_categories_id' => Category::TV_ROOT],
        ]);
    }
}
