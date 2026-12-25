<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Releases\BrowseCache;
use App\Services\Releases\ReleaseBrowseService;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

final class BrowseCountTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'testing', 'cache.default' => 'array']);
        DB::purge();
        Cache::flush();
        DB::statement('CREATE TABLE root_categories (id INTEGER PRIMARY KEY)');
        DB::statement('CREATE TABLE usenet_groups (id INTEGER PRIMARY KEY, name TEXT)');
        DB::statement('CREATE TABLE releases (id INTEGER PRIMARY KEY, categories_id INTEGER, groups_id INTEGER, passwordstatus INTEGER)');
        $this->createReleaseCategoriesTable();
        DB::statement("INSERT INTO usenet_groups VALUES (1, 'one'), (2, 'two')");
        DB::statement('INSERT INTO releases VALUES (1, 2030, 1, -1), (2, 2030, 1, 0), (3, 2040, 2, 0), (4, 2040, 1, 1), (5, 2030, 1, 2)');
    }

    public function test_limit_is_inside_count_and_cache_is_scoped_to_cap_visibility_and_version(): void
    {
        $service = new class extends ReleaseBrowseService
        {
            public string $visibility = '<= 0';

            public function showPasswords(): string
            {
                return $this->visibility;
            }
        };

        config(['nntmux.max_pager_results' => 2]);
        DB::enableQueryLog();
        $this->assertSame(2, $service->getBrowseCount([-1]));
        $this->assertStringContainsString('LIMIT 2)', DB::getQueryLog()[0]['query']);

        // Redis returns a cached integer as a numeric string.
        $store = Cache::getStore();
        $this->assertInstanceOf(ArrayStore::class, $store);
        $countKey = array_find_key($store->all(), static fn ($entry, $key) => str_starts_with($key, 'browse_count_'));
        $this->assertNotNull($countKey);
        Cache::put($countKey, (string) Cache::get($countKey));
        $this->assertSame(2, $service->getBrowseCount([-1]));
        $this->assertCount(1, DB::getQueryLog());

        config(['nntmux.max_pager_results' => 10]);
        $this->assertSame(3, $service->getBrowseCount([-1]));
        $service->visibility = '<= 1';
        $this->assertSame(4, $service->getBrowseCount([-1]));
        $this->assertSame(2, $service->getBrowseCount([2030]));
        $this->assertSame(2, $service->getBrowseCount([-1], excludedCats: [2030]));
        $this->assertSame(3, $service->getBrowseCount([-1], groupName: 'one'));
        $this->assertSame(0, $service->getBrowseCount([2030], groupName: 'two'));
        DB::table('releases')->where('id', 5)->update(['passwordstatus' => 0]);
        ReleaseBrowseService::bumpCacheVersion();
        $this->assertSame(5, $service->getBrowseCount([-1]));

        config(['nntmux.max_pager_results' => 0]);
        DB::flushQueryLog();
        $this->assertSame(5, $service->getBrowseCount([-1]));
        $this->assertStringNotContainsString('LIMIT', DB::getQueryLog()[0]['query']);
    }

    public function test_failed_load_releases_the_lock_and_does_not_cache_an_error(): void
    {
        $key = 'browse-test';
        try {
            BrowseCache::remember($key, 5, static function () use ($key): never {
                $competingLock = Cache::lock($key.':lock', 1);
                self::assertFalse($competingLock->get());
                throw new RuntimeException('Query failed');
            });
            $this->fail('Expected a failed load');
        } catch (RuntimeException $error) {
            $this->assertSame('Query failed', $error->getMessage());
        }
        $this->assertNull(Cache::get($key));
        $this->assertTrue(Cache::lock($key.':lock', 1)->get(static fn () => true));
        $this->assertSame(0, BrowseCache::remember($key, 5, static fn () => 0));
        $this->assertSame(0, BrowseCache::remember($key, 5, static fn () => 1));
    }
}
