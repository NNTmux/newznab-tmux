<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Facades\Search;
use App\Services\Releases\ReleaseBrowseService;
use App\Support\Configuration\IngestionConfigurationData;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class ReleaseBrowseSearchCacheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        $this->app['cache']->setDefaultDriver('array');
        Cache::flush();
    }

    #[Test]
    public function it_reuses_the_search_result_when_excluded_categories_have_equivalent_ordering(): void
    {
        Search::shouldReceive('isAvailable')->twice()->andReturnTrue();
        Search::shouldReceive('searchReleasesFiltered')
            ->once()
            ->withArgs(function (array $criteria, int $limit, int $offset): bool {
                return $criteria['excluded_category_ids'] === [2030, 2020]
                    && $limit === 100
                    && $offset === 0;
            })
            ->andReturn($this->searchResult(42));

        $service = new ReleaseBrowseService;

        $first = $service->getBrowseRangeForApi(1, [], 0, 100, 'posted_desc', -1, [2030, 2020]);
        $second = $service->getBrowseRangeForApi(1, [], 0, 100, 'posted_desc', -1, [2020, 2030]);

        $this->assertSame(42, $first[0]->id);
        $this->assertSame(42, $second[0]->id);
    }

    #[Test]
    public function it_keeps_the_first_page_independent_from_the_paginated_block(): void
    {
        Search::shouldReceive('isAvailable')->times(3)->andReturnTrue();
        Search::shouldReceive('searchReleasesFiltered')
            ->once()
            ->withArgs(fn (array $criteria, int $limit, int $offset): bool => $limit === 100 && $offset === 0)
            ->andReturn($this->searchResult(42));
        Search::shouldReceive('searchReleasesFiltered')
            ->once()
            ->withArgs(fn (array $criteria, int $limit, int $offset): bool => $limit === 500 && $offset === 100)
            ->andReturn($this->searchResultRange(101, 500, 10_000));

        $service = new ReleaseBrowseService;

        $firstPage = $service->getBrowseRangeForApi(1, [], 0, 100, 'posted_desc');
        $secondPage = $service->getBrowseRangeForApi(2, [], 100, 100, 'posted_desc');
        $thirdPage = $service->getBrowseRangeForApi(3, [], 200, 100, 'posted_desc');

        $this->assertSame(42, $firstPage[0]->id);
        $this->assertSame(101, $secondPage[0]->id);
        $this->assertSame(200, $secondPage[99]->id);
        $this->assertSame(201, $thirdPage[0]->id);
        $this->assertSame(300, $thirdPage[99]->id);
    }

    #[Test]
    public function it_reuses_a_deep_search_block_for_adjacent_pages(): void
    {
        Search::shouldReceive('isAvailable')->twice()->andReturnTrue();
        Search::shouldReceive('searchReleasesFiltered')
            ->once()
            ->withArgs(fn (array $criteria, int $limit, int $offset): bool => $limit === 500 && $offset === 2600)
            ->andReturn($this->searchResultRange(2601, 500, 10_000));

        $service = new ReleaseBrowseService;

        $firstPage = $service->getBrowseRangeForApi(27, [], 2600, 100, 'posted_desc');
        $secondPage = $service->getBrowseRangeForApi(28, [], 2700, 100, 'posted_desc');

        $this->assertCount(100, $firstPage);
        $this->assertSame(2601, $firstPage[0]->id);
        $this->assertSame(2700, $firstPage[99]->id);
        $this->assertCount(100, $secondPage);
        $this->assertSame(2701, $secondPage[0]->id);
        $this->assertSame(2800, $secondPage[99]->id);
    }

    #[Test]
    public function it_uses_an_exact_search_when_a_request_crosses_a_block_boundary(): void
    {
        Search::shouldReceive('isAvailable')->once()->andReturnTrue();
        Search::shouldReceive('searchReleasesFiltered')
            ->once()
            ->withArgs(fn (array $criteria, int $limit, int $offset): bool => $limit === 100 && $offset === 3050)
            ->andReturn($this->searchResultRange(3051, 100, 10_000));

        $service = new ReleaseBrowseService;

        $page = $service->getBrowseRangeForApi(31, [], 3050, 100, 'posted_desc');

        $this->assertCount(100, $page);
        $this->assertSame(3051, $page[0]->id);
        $this->assertSame(3150, $page[99]->id);
    }

    #[Test]
    public function it_preserves_each_search_total_when_two_filters_return_the_same_ids(): void
    {
        Search::shouldReceive('isAvailable')->twice()->andReturnTrue();
        Search::shouldReceive('searchReleasesFiltered')->twice()->andReturn(
            ['ids' => [42], 'total' => 23],
            ['ids' => [42], 'total' => 7],
        );
        Cache::put('configuration:ingestion', IngestionConfigurationData::defaults());
        DB::shouldReceive('select')->andReturnUsing(static fn () => [(object) ['id' => 42]]);

        $service = new ReleaseBrowseService;
        $all = $service->getBrowseRangeForApi(1, [], 0, 1, 'posted_desc');
        $recent = $service->getBrowseRangeForApi(1, [], 0, 1, 'posted_desc', 5);
        $this->assertSame(23, $all[0]->_totalrows);
        $this->assertSame(7, $recent[0]->_totalrows);
    }

    #[Test]
    public function it_retries_failed_blocks_and_caches_genuine_empty_results(): void
    {
        Search::shouldReceive('isAvailable')->andReturnTrue();
        Search::shouldReceive('searchReleasesFiltered')->twice()->andReturn(
            ['available' => false, 'ids' => [], 'total' => 0],
            ['available' => true, 'ids' => [], 'total' => 0],
        );

        $service = new ReleaseBrowseService;
        foreach ([100, 200, 300] as $offset) {
            $this->assertSame([], $service->getBrowseRangeForApi(1, [], $offset, 100, 'posted_desc'));
        }
    }

    #[Test]
    public function it_keeps_stale_blocks_after_a_failed_refresh_and_recovers_on_the_next_refresh(): void
    {
        Search::shouldReceive('isAvailable')->andReturnTrue();
        Search::shouldReceive('searchReleasesFiltered')->times(3)->andReturn(
            $this->searchResult(7),
            ['available' => false, 'ids' => [], 'total' => 0],
            $this->searchResult(8),
        );
        $service = new ReleaseBrowseService;
        $read = static fn () => $service->getBrowseRangeForApi(1, [], 0, 100, 'posted_desc')[0]->id;
        $this->assertSame(7, $read());
        $this->travel(61)->seconds();
        $this->assertSame(7, $read());
        \Illuminate\Support\defer()->invoke();
        $this->assertSame(7, $read());
        \Illuminate\Support\defer()->invoke();
        $this->assertSame(8, $read());
    }

    /**
     * @return array{ids: list<int>, documents: list<array<string, mixed>>, total: int}
     */
    private function searchResult(int $id): array
    {
        return $this->searchResultRange($id, 1);
    }

    /**
     * @return array{ids: list<int>, documents: list<array<string, mixed>>, total: int}
     */
    private function searchResultRange(int $firstId, int $count, ?int $total = null): array
    {
        $ids = range($firstId, $firstId + $count - 1);

        return [
            'ids' => $ids,
            'documents' => array_map(static fn (int $id): array => [
                'id' => $id,
                'searchname' => 'Example release '.$id,
                'postdate_ts' => 1_700_000_000 + $id,
                'adddate_ts' => 1_700_000_100 + $id,
            ], $ids),
            'total' => $total ?? count($ids),
        ];
    }
}
