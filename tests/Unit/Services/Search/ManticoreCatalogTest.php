<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Search;

use App\Enums\SecondarySearchIndex;
use App\Services\Search\Drivers\ManticoreSearchDriver;
use Manticoresearch\Client;
use Manticoresearch\Response;
use Tests\TestCase;

final class ManticoreCatalogTest extends TestCase
{
    public function test_fields_are_scoped_before_limiting_and_cache_entries_do_not_overlap(): void
    {
        $client = $this->createMock(Client::class);
        $driver = new ManticoreSearchDriver(['indexes' => ['music' => 'custom_music']]);
        $driver->manticoreSearch = $client;
        $requests = [];
        $client->expects(self::exactly(2))->method('search')->willReturnCallback(function (array $request) use (&$requests): Response {
            $requests[] = $request['body'];
            $response = $this->createStub(Response::class);
            $response->method('getResponse')->willReturn(['hits' => ['total' => 1, 'hits' => [['_id' => count($requests)]]]]);

            return $response;
        });
        $search = fn (array $fields) => $driver->searchSecondaryIdsByFields(SecondarySearchIndex::Music, $fields, 25);

        self::assertSame([], $search(['unsupported' => 'River']));
        self::assertSame([], $search(['artist' => ' ', 'title' => '']));
        self::assertSame([1], $search(['artist' => 'River']));
        self::assertSame([2], $search(['title' => 'River']));
        self::assertSame([1], $search(['artist' => 'River']));
        self::assertSame('custom_music', $requests[0]['table']);
        self::assertSame(['id'], $requests[0]['_source']);
        self::assertSame(25, $requests[0]['limit']);
        self::assertSame('@artist (River)', $requests[0]['query']['bool']['must'][0]['query_string']);
        self::assertSame('@title (River)', $requests[1]['query']['bool']['must'][0]['query_string']);
    }

    public function test_console_platform_is_an_attribute_filter_even_without_a_title(): void
    {
        $client = $this->createMock(Client::class);
        $driver = new ManticoreSearchDriver(['indexes' => ['console' => 'console_rt']]);
        $driver->manticoreSearch = $client;
        $client->expects(self::once())->method('search')->willReturnCallback(function (array $request): Response {
            self::assertSame([['equals' => ['platform' => 'Xbox 360']]], $request['body']['query']['bool']['must']);
            $response = $this->createStub(Response::class);
            $response->method('getResponse')->willReturn(['hits' => ['total' => 1, 'hits' => [['_id' => 7]]]]);

            return $response;
        });

        self::assertSame([7], $driver->searchSecondaryIdsByFields(SecondarySearchIndex::Console, ['title' => '', 'platform' => 'Xbox 360'], 10));
    }
}
