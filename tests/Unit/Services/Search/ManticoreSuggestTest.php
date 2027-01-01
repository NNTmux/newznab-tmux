<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Search;

use App\Services\Search\Drivers\ManticoreSearchDriver;
use Illuminate\Support\Facades\Cache;
use Manticoresearch\Client;
use Manticoresearch\Response;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class ManticoreSuggestTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $driverConfig = [
        'host' => '127.0.0.1',
        'port' => 9308,
        'indexes' => [
            'releases' => 'releases_rt',
        ],
        'suggest' => [
            'enabled' => true,
            'max_edits' => 4,
        ],
        'cache_minutes' => 5,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'search.index_generation' => 'suggest-test',
        ]);
    }

    #[Test]
    public function it_normalizes_native_numeric_suggestions_and_metrics(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->once())
            ->method('suggest')
            ->willReturn([[
                'suggest' => 12345,
                'distance' => '2',
                'docs' => '7',
            ]]);

        $driver = $this->driverWithClient($client);
        $expected = [[
            'suggest' => '12345',
            'distance' => 2,
            'docs' => 7,
        ]];

        self::assertSame($expected, $driver->suggest('12354'));
        self::assertSame($expected, Cache::get($this->cacheKey('12354')));
    }

    #[Test]
    public function it_normalizes_cached_numeric_suggestions_without_contacting_manticore(): void
    {
        $query = 'cached';
        Cache::put($this->cacheKey($query), [[
            'suggest' => 67890,
            'distance' => '1',
            'docs' => '4',
        ]]);

        $client = $this->createMock(Client::class);
        $client->expects($this->never())->method('suggest');

        self::assertSame([[
            'suggest' => '67890',
            'distance' => 1,
            'docs' => 4,
        ]], $this->driverWithClient($client)->suggest($query));
    }

    #[Test]
    public function it_discards_malformed_suggestion_rows(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->once())
            ->method('suggest')
            ->willReturn([
                'invalid',
                ['suggest' => []],
                ['suggest' => '   '],
                ['suggest' => 'valid', 'distance' => 'invalid', 'docs' => null],
            ]);

        self::assertSame([[
            'suggest' => 'valid',
            'distance' => 0,
            'docs' => 0,
        ]], $this->driverWithClient($client)->suggest('valud'));
    }

    #[Test]
    public function native_dictionary_keys_are_ranked_by_distance_before_popularity(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->once())->method('suggest')->willReturn([
            'matter' => ['distance' => 2, 'docs' => 500],
            'matrix' => ['distance' => 1, 'docs' => 10],
        ]);
        $client->expects($this->never())->method('search');
        $driver = $this->driverWithClient($client);
        self::assertSame(['matrix', 'matter'], array_column($driver->suggest('matrx'), 'suggest'));
        self::assertSame('matrix', $driver->suggest('matrx')[0]['suggest']);
    }

    #[Test]
    public function multiword_suggestions_preserve_the_prefix_and_require_an_adjacent_title_match(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->never())->method('suggest');
        $client->expects($this->once())->method('search')->willReturnCallback(function (array $request): Response {
            self::assertSame(['searchname'], $request['body']['_source']);
            self::assertStringContainsString('"The mat*"', $request['body']['query']['bool']['must'][0]['query_string']);
            $response = $this->createStub(Response::class);
            $response->method('getResponse')->willReturn(['hits' => ['total' => 2, 'hits' => [
                ['_id' => 1, '_source' => ['searchname' => 'The.Matrix.1080p']],
                ['_id' => 2, '_source' => ['searchname' => 'Other.Matri']],
            ]]]);

            return $response;
        });
        self::assertSame(['The Matrix'], array_column($this->driverWithClient($client)->suggest('The matrxi'), 'suggest'));
    }

    #[Test]
    public function it_skips_operators_technical_terms_and_short_unicode_input(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->never())->method('suggest');
        $client->expects($this->never())->method('search');
        $driver = $this->driverWithClient($client);
        foreach (['-film', 'film | movie', 'film*', '"the film"', 'Film 2026', 'S07E01', 'Film HEVC', 'Film.x265-GROUP', 'Film 1080p x265 GROUP'] as $input) {
            self::assertSame([], $driver->suggest($input));
        }
        self::assertSame([], $driver->autocomplete('映'));
    }

    private function driverWithClient(Client $client): ManticoreSearchDriver
    {
        $driver = new ManticoreSearchDriver($this->driverConfig);
        $driver->manticoreSearch = $client;

        return $driver;
    }

    private function cacheKey(string $query): string
    {
        return 'manticore:suggest:v2:suggest-test:'.md5('releases_rt'.$query);
    }
}
