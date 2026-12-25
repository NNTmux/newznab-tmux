<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Exceptions\TvProviderException;
use App\Services\AniListRateLimiter;
use App\Services\PopulateAniListService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use ReflectionProperty;
use Tests\TestCase;

class AniListServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'nntmux.echocli' => false,
        ]);

        $this->freezeSecond();
    }

    public function test_search_anime_returns_media_results(): void
    {
        $service = $this->makeServiceWithResponses(
            $this->graphqlResponse([
                'data' => [
                    'Page' => [
                        'media' => [[
                            'id' => 9253,
                            'idMal' => 9253,
                            'title' => [
                                'romaji' => 'Steins;Gate',
                                'english' => 'Steins;Gate',
                                'native' => 'Steins;Gate',
                            ],
                            'episodes' => 24,
                            'averageScore' => 91,
                            'format' => 'TV',
                            'genres' => ['Sci-Fi', 'Thriller'],
                        ]],
                    ],
                ],
            ])
        );

        $result = $service->searchAnime('Steins;Gate', 1);

        $this->assertIsArray($result);
        $this->assertCount(1, $result);
        $this->assertSame(9253, $result[0]['id']);
        $this->assertSame(9253, $result[0]['idMal']);
        $this->assertSame('Steins;Gate', $result[0]['title']['romaji']);
    }

    public function test_search_anime_returns_empty_array_when_no_matches_exist(): void
    {
        $service = $this->makeServiceWithResponses(
            $this->graphqlResponse([
                'data' => [
                    'Page' => [
                        'media' => [],
                    ],
                ],
            ])
        );

        $result = $service->searchAnime('NonExistentAnime12345');

        $this->assertSame([], $result);
    }

    public function test_get_anime_by_id_returns_media_payload(): void
    {
        $service = $this->makeServiceWithResponses(
            $this->graphqlResponse([
                'data' => [
                    'Media' => [
                        'id' => 5114,
                        'idMal' => 5114,
                        'title' => [
                            'romaji' => 'Fullmetal Alchemist: Brotherhood',
                            'english' => 'Fullmetal Alchemist: Brotherhood',
                            'native' => '鋼の錬金術師 FULLMETAL ALCHEMIST',
                        ],
                        'format' => 'TV',
                    ],
                ],
            ])
        );

        $result = $service->getAnimeById(5114);

        $this->assertIsArray($result);
        $this->assertSame(5114, $result['id']);
        $this->assertSame('TV', $result['format']);
    }

    public function test_get_anime_by_id_returns_false_when_api_returns_errors(): void
    {
        $service = $this->makeServiceWithResponses(
            $this->graphqlResponse([
                'errors' => [
                    ['message' => 'Bad query'],
                ],
            ])
        );

        $result = $service->getAnimeById(999999);

        $this->assertFalse($result);
    }

    public function test_rate_limit_is_shared_by_fresh_clients_and_expires_without_an_http_retry(): void
    {
        $service = $this->makeServiceWithResponses(new Response(429, ['Retry-After' => '45']));
        try {
            $service->searchAnime('First');
            $this->fail('Expected a rate limit.');
        } catch (TvProviderException $e) {
            $this->assertSame(429, $e->statusCode);
            $this->assertSame(45, $e->retryAfterSeconds);
        }

        $other = $this->makeServiceWithResponses($this->graphqlResponse(['data' => ['Media' => ['id' => 1]]]));
        $this->travel(44)->seconds();
        try {
            $other->getAnimeById(1);
            $this->fail('A second client should respect the cooldown.');
        } catch (TvProviderException $e) {
            $this->assertSame(1, $e->retryAfterSeconds);
        }

        $this->travel(1)->second();
        $this->assertSame(['id' => 1], $other->getAnimeById(1));
    }

    public function test_last_allowed_response_is_used_and_reset_time_blocks_new_calls(): void
    {
        $service = $this->makeServiceWithResponses(new Response(200, [
            'X-RateLimit-Remaining' => '0',
            'X-RateLimit-Reset' => (string) (now()->timestamp + 24),
        ], '{"data":{"Page":{"media":[]}}}'));

        $this->assertSame([], $service->searchAnime('Missing'));
        $this->assertSame(24, AniListRateLimiter::remainingSeconds());
        AniListRateLimiter::pause(10);
        $this->assertSame(24, AniListRateLimiter::remainingSeconds());
    }

    public function test_request_budget_is_a_rolling_minute_across_clients(): void
    {
        $response = $this->graphqlResponse(['data' => ['Page' => ['media' => []]]]);
        $this->makeServiceWithResponses($response)->searchAnime('First');
        $this->travel(10)->seconds();
        for ($i = 1; $i < 20; $i++) {
            $this->makeServiceWithResponses(clone $response)->searchAnime("Title {$i}");
        }

        $this->assertSame(50, AniListRateLimiter::remainingSeconds());
        $next = $this->makeServiceWithResponses(clone $response);
        try {
            $next->searchAnime('Next');
            $this->fail('Exceeded the shared request budget.');
        } catch (TvProviderException $e) {
            $this->assertSame(50, $e->retryAfterSeconds);
        }

        $this->travel(50)->seconds();
        $this->assertSame([], $next->searchAnime('Next'));
        $this->assertSame(10, AniListRateLimiter::remainingSeconds());
    }

    public function test_graphql_overload_is_not_an_empty_search(): void
    {
        $service = $this->makeServiceWithResponses(new Response(200, [], '{"errors":[{"status":529}],"data":{"Page":{"media":[]}}}'));
        $this->expectException(TvProviderException::class);
        $this->expectExceptionCode(529);
        $service->searchAnime('Title');
    }

    private function makeServiceWithResponses(Response ...$responses): PopulateAniListService
    {
        $service = new PopulateAniListService;

        $client = new Client([
            'base_uri' => 'https://graphql.anilist.co',
            'handler' => HandlerStack::create(new MockHandler($responses)),
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
        ]);

        $property = new ReflectionProperty($service, 'client');
        $property->setValue($service, $client);

        return $service;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function graphqlResponse(array $body, int $status = 200): Response
    {
        return new Response(
            $status,
            [
                'X-RateLimit-Remaining' => '19',
                'X-RateLimit-Reset' => (string) (time() + 60),
            ],
            json_encode($body) ?: '{}'
        );
    }
}
