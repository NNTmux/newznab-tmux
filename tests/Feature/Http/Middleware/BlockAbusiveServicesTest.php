<?php

namespace Tests\Feature\Http\Middleware;

use App\Http\Middleware\BlockAbusiveServices;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class BlockAbusiveServicesTest extends TestCase
{
    private BlockAbusiveServices $middleware;

    protected function setUp(): void
    {
        parent::setUp();
        $this->middleware = app(BlockAbusiveServices::class);
        Cache::flush();
    }

    /**
     * Test that normal requests pass through.
     */
    public function test_allows_normal_requests(): void
    {
        Http::fake([
            'ip-api.com/*' => Http::response([
                'status' => 'success',
                'as' => 'AS15169 Google LLC',
                'org' => 'Google LLC',
            ], 200),
        ]);

        $request = Request::create('/api/test', 'GET');
        $request->headers->set('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0.0.0');
        $request->server->set('REMOTE_ADDR', '8.8.8.8');

        $response = $this->middleware->handle($request, function ($req) {
            return new Response('OK', 200);
        });

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals('OK', $response->getContent());
    }

    /**
     * Test that AIOStreams User-Agent is blocked.
     */
    public function test_blocks_aiostreams_user_agent(): void
    {
        $request = Request::create('/api/test', 'GET');
        $request->headers->set('User-Agent', 'AIOStreams/1.0');
        $request->server->set('REMOTE_ADDR', '8.8.8.8');

        $response = $this->middleware->handle($request, function ($req) {
            return new Response('OK', 200);
        });

        $this->assertEquals(403, $response->getStatusCode());
        $this->assertStringContainsString('Streaming services are not allowed', $response->getContent());
    }

    /**
     * Test that UsenetStreamer User-Agent is blocked.
     */
    public function test_blocks_usenetstreamer_user_agent(): void
    {
        $request = Request::create('/api/test', 'GET');
        $request->headers->set('User-Agent', 'UsenetStreamer/2.0');
        $request->server->set('REMOTE_ADDR', '8.8.8.8');

        $response = $this->middleware->handle($request, function ($req) {
            return new Response('OK', 200);
        });

        $this->assertEquals(403, $response->getStatusCode());
        $this->assertStringContainsString('Streaming services are not allowed', $response->getContent());
    }

    /**
     * Test that Stremio User-Agent is blocked.
     */
    public function test_blocks_stremio_user_agent(): void
    {
        $request = Request::create('/api/test', 'GET');
        $request->headers->set('User-Agent', 'Stremio/4.5.0');
        $request->server->set('REMOTE_ADDR', '8.8.8.8');

        $response = $this->middleware->handle($request, function ($req) {
            return new Response('OK', 200);
        });

        $this->assertEquals(403, $response->getStatusCode());
        $this->assertStringContainsString('Streaming services are not allowed', $response->getContent());
    }

    /**
     * Test that User-Agent check is case-insensitive.
     */
    public function test_blocks_user_agent_case_insensitive(): void
    {
        $request = Request::create('/api/test', 'GET');
        $request->headers->set('User-Agent', 'AIOSTREAMS/1.0 (uppercase)');
        $request->server->set('REMOTE_ADDR', '8.8.8.8');

        $response = $this->middleware->handle($request, function ($req) {
            return new Response('OK', 200);
        });

        $this->assertEquals(403, $response->getStatusCode());
    }

    /**
     * Test that Oracle Cloud ASN is blocked.
     */
    public function test_blocks_oracle_cloud_asn(): void
    {
        Http::fake([
            'ip-api.com/*' => Http::response([
                'status' => 'success',
                'as' => 'AS31898 Oracle Corporation',
                'org' => 'Oracle Corporation',
            ], 200),
        ]);

        $request = Request::create('/api/test', 'GET');
        $request->headers->set('User-Agent', 'Mozilla/5.0');
        $request->server->set('REMOTE_ADDR', '129.146.10.50');

        $response = $this->middleware->handle($request, function ($req) {
            return new Response('OK', 200);
        });

        $this->assertEquals(403, $response->getStatusCode());
        $json = json_decode($response->getContent(), true);
        $this->assertStringContainsString('Oracle Cloud Infrastructure', $json['message']);
    }

    /**
     * Test that Cloudflare WARP ASN is blocked.
     */
    public function test_blocks_cloudflare_warp_asn(): void
    {
        Http::fake([
            'ip-api.com/*' => Http::response([
                'status' => 'success',
                'as' => 'AS13335 Cloudflare Inc',
                'org' => 'Cloudflare Inc',
            ], 200),
        ]);

        $request = Request::create('/api/test', 'GET');
        $request->headers->set('User-Agent', 'Mozilla/5.0');
        $request->server->set('REMOTE_ADDR', '104.16.50.100');

        $response = $this->middleware->handle($request, function ($req) {
            return new Response('OK', 200);
        });

        $this->assertEquals(403, $response->getStatusCode());
        $json = json_decode($response->getContent(), true);
        $this->assertStringContainsString('Cloudflare WARP', $json['message']);
    }

    /**
     * Test that the ASN lookup uses the free ip-api.com endpoint, which is HTTP only.
     * The free tier answers HTTPS requests with 403 "SSL unavailable for this endpoint".
     */
    public function test_asn_lookup_uses_free_http_endpoint(): void
    {
        Http::fake([
            'https://ip-api.com/*' => Http::response([
                'status' => 'fail',
                'message' => 'SSL unavailable for this endpoint, order a key at https://members.ip-api.com/',
            ], 403),
            'http://ip-api.com/*' => Http::response([
                'status' => 'success',
                'as' => 'AS31898 Oracle Corporation',
                'org' => 'Oracle Corporation',
            ], 200),
        ]);

        $request = Request::create('/api/test', 'GET');
        $request->headers->set('User-Agent', 'Mozilla/5.0');
        $request->server->set('REMOTE_ADDR', '129.146.10.50');

        $response = $this->middleware->handle($request, function ($req) {
            return new Response('OK', 200);
        });

        $this->assertEquals(403, $response->getStatusCode());
        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'http://ip-api.com/json/129.146.10.50'));
    }

    /**
     * Test that ip-api.com stays the ASN source unless InternetData is selected.
     */
    public function test_internetdata_is_not_called_by_default(): void
    {
        Http::fake([
            'ip-api.com/*' => Http::response([
                'status' => 'success',
                'as' => 'AS15169 Google LLC',
                'org' => 'Google LLC',
            ], 200),
        ]);

        $response = $this->handleFromAddress('8.8.8.8');

        $this->assertEquals(200, $response->getStatusCode());
        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'http://ip-api.com/json/8.8.8.8'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'internetdata.io'));
    }

    /**
     * Test that a blocked ASN is blocked when InternetData is the ASN source, and that it
     * is asked without a key unless one is configured.
     */
    public function test_internetdata_blocks_oracle_cloud_asn_without_a_key(): void
    {
        config()->set('nntmux.asn_lookup_provider', 'internetdata');
        config()->set('nntmux.internetdata_api_key', null);

        Http::fake([
            'api.internetdata.io/*' => Http::response([
                'ip' => '129.146.10.50',
                'asn' => ['asn' => 31898, 'name' => 'Oracle Corporation', 'domain' => 'oracle.com'],
            ], 200),
        ]);

        $response = $this->handleFromAddress('129.146.10.50');

        $this->assertEquals(403, $response->getStatusCode());
        $json = json_decode($response->getContent(), true);
        $this->assertStringContainsString('Oracle Cloud', $json['message']);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.internetdata.io/129.146.10.50'
            && ! $request->hasHeader('Authorization'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'ip-api.com'));
    }

    /**
     * Test that a configured InternetData key is sent as a bearer token.
     */
    public function test_internetdata_sends_the_configured_key_as_bearer_token(): void
    {
        config()->set('nntmux.asn_lookup_provider', 'internetdata');
        config()->set('nntmux.internetdata_api_key', 'test-key');

        Http::fake([
            'api.internetdata.io/*' => Http::response([
                'asn' => ['asn' => 13335, 'name' => 'Cloudflare, Inc.'],
            ], 200),
        ]);

        $response = $this->handleFromAddress('104.28.1.1');

        $this->assertEquals(403, $response->getStatusCode());
        $json = json_decode($response->getContent(), true);
        $this->assertStringContainsString('Cloudflare WARP', $json['message']);
        Http::assertSent(fn ($request) => $request->header('Authorization') === ['Bearer test-key']);
    }

    /**
     * Test that an ASN that is not blocked passes when InternetData is the ASN source.
     */
    public function test_internetdata_allows_non_blocked_asn(): void
    {
        config()->set('nntmux.asn_lookup_provider', 'internetdata');

        Http::fake([
            'api.internetdata.io/*' => Http::response([
                'ip' => '8.8.8.8',
                'asn' => ['asn' => 15169, 'name' => 'Google LLC', 'domain' => 'google.com'],
            ], 200),
        ]);

        $response = $this->handleFromAddress('8.8.8.8');

        $this->assertEquals(200, $response->getStatusCode());
    }

    /**
     * Test that InternetData answers without an ASN, or with a failure, never block a request,
     * and that the failure is not looked up again on the next one.
     */
    public function test_internetdata_failures_allow_the_request(): void
    {
        config()->set('nntmux.asn_lookup_provider', 'internetdata');

        Http::fake([
            'api.internetdata.io/1.1.1.1' => Http::response(['ip' => '1.1.1.1', 'is_bogon' => false], 200),
            'api.internetdata.io/*' => Http::response(null, 429),
        ]);

        $this->assertEquals(200, $this->handleFromAddress('1.1.1.1')->getStatusCode());
        $this->assertEquals(200, $this->handleFromAddress('129.146.10.50')->getStatusCode());
        $this->assertEquals(200, $this->handleFromAddress('129.146.10.50')->getStatusCode());
    }

    /**
     * Test that InternetData lookups are cached like the others.
     */
    public function test_internetdata_lookups_are_cached(): void
    {
        config()->set('nntmux.asn_lookup_provider', 'internetdata');

        Http::fake([
            'api.internetdata.io/*' => Http::response([
                'asn' => ['asn' => 15169, 'name' => 'Google LLC'],
            ], 200),
        ]);

        $this->handleFromAddress('8.8.8.8');
        $this->handleFromAddress('8.8.8.8');

        Http::assertSentCount(1);
    }

    /**
     * Test that a blocked ASN is blocked when IP2Location.io is the ASN source, and that it
     * is asked without a key unless one is configured.
     */
    public function test_ip2location_blocks_oracle_cloud_asn_without_a_key(): void
    {
        config()->set('nntmux.asn_lookup_provider', 'ip2location');
        config()->set('nntmux.ip2location_io_api_key', null);

        Http::fake([
            'api.ip2location.io/*' => Http::response([
                'ip' => '129.146.10.50',
                'country_code' => 'US',
                'asn' => '31898',
                'as' => 'Oracle Corporation',
                'is_proxy' => false,
            ], 200),
        ]);

        $response = $this->handleFromAddress('129.146.10.50');

        $this->assertEquals(403, $response->getStatusCode());
        $json = json_decode($response->getContent(), true);
        $this->assertStringContainsString('Oracle Cloud', $json['message']);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.ip2location.io/?ip=129.146.10.50'
            && ! $request->hasHeader('Authorization'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'ip-api.com'));
    }

    /**
     * Test that a configured IP2Location.io key is sent as a bearer token.
     */
    public function test_ip2location_sends_the_configured_key_as_bearer_token(): void
    {
        config()->set('nntmux.asn_lookup_provider', 'ip2location');
        config()->set('nntmux.ip2location_io_api_key', 'test-key');

        Http::fake([
            'api.ip2location.io/*' => Http::response([
                'asn' => '13335',
                'as' => 'CloudFlare Inc',
            ], 200),
        ]);

        $response = $this->handleFromAddress('104.28.1.1');

        $this->assertEquals(403, $response->getStatusCode());
        $json = json_decode($response->getContent(), true);
        $this->assertStringContainsString('Cloudflare WARP', $json['message']);
        Http::assertSent(fn ($request) => $request->header('Authorization') === ['Bearer test-key']);
    }

    /**
     * Test that an ASN that is not blocked passes when IP2Location.io is the ASN source.
     */
    public function test_ip2location_allows_non_blocked_asn(): void
    {
        config()->set('nntmux.asn_lookup_provider', 'ip2location');

        Http::fake([
            'api.ip2location.io/*' => Http::response([
                'ip' => '8.8.8.8',
                'asn' => '15169',
                'as' => 'Google LLC',
            ], 200),
        ]);

        $response = $this->handleFromAddress('8.8.8.8');

        $this->assertEquals(200, $response->getStatusCode());
    }

    /**
     * Test that IP2Location.io answers without an ASN, or with an error, never block a request,
     * and that the failure is not looked up again on the next one.
     */
    public function test_ip2location_failures_allow_the_request(): void
    {
        config()->set('nntmux.asn_lookup_provider', 'ip2location');

        Http::fake([
            'api.ip2location.io/?ip=10.0.0.1' => Http::response(['ip' => '10.0.0.1', 'asn' => null, 'as' => null], 200),
            'api.ip2location.io/*' => Http::response(['error' => ['error_code' => 10000, 'error_message' => 'Invalid API key.']], 401),
        ]);

        $this->assertEquals(200, $this->handleFromAddress('10.0.0.1')->getStatusCode());
        $this->assertEquals(200, $this->handleFromAddress('129.146.10.50')->getStatusCode());
        $this->assertEquals(200, $this->handleFromAddress('129.146.10.50')->getStatusCode());
    }

    /**
     * Test that IP2Location.io lookups are cached like the others.
     */
    public function test_ip2location_lookups_are_cached(): void
    {
        config()->set('nntmux.asn_lookup_provider', 'ip2location');

        Http::fake([
            'api.ip2location.io/*' => Http::response([
                'asn' => '15169',
                'as' => 'Google LLC',
            ], 200),
        ]);

        $this->handleFromAddress('8.8.8.8');
        $this->handleFromAddress('8.8.8.8');

        Http::assertSentCount(1);
    }

    /**
     * Test that non-blocked ASNs pass through.
     */
    public function test_allows_non_blocked_asn(): void
    {
        Http::fake([
            'ip-api.com/*' => Http::response([
                'status' => 'success',
                'as' => 'AS15169 Google LLC',
                'org' => 'Google LLC',
            ], 200),
        ]);

        $request = Request::create('/api/test', 'GET');
        $request->headers->set('User-Agent', 'Mozilla/5.0');
        $request->server->set('REMOTE_ADDR', '8.8.8.8');

        $response = $this->middleware->handle($request, function ($req) {
            return new Response('OK', 200);
        });

        $this->assertEquals(200, $response->getStatusCode());
    }

    /**
     * Test that private IPs are allowed (skip ASN lookup).
     */
    public function test_allows_private_ips(): void
    {
        Http::fake(); // Should not be called

        $request = Request::create('/api/test', 'GET');
        $request->headers->set('User-Agent', 'Mozilla/5.0');
        $request->server->set('REMOTE_ADDR', '192.168.1.100');

        $response = $this->middleware->handle($request, function ($req) {
            return new Response('OK', 200);
        });

        $this->assertEquals(200, $response->getStatusCode());
        Http::assertNothingSent();
    }

    /**
     * Test that localhost is allowed.
     */
    public function test_allows_localhost(): void
    {
        Http::fake(); // Should not be called

        $request = Request::create('/api/test', 'GET');
        $request->headers->set('User-Agent', 'Mozilla/5.0');
        $request->server->set('REMOTE_ADDR', '127.0.0.1');

        $response = $this->middleware->handle($request, function ($req) {
            return new Response('OK', 200);
        });

        $this->assertEquals(200, $response->getStatusCode());
        Http::assertNothingSent();
    }

    /**
     * Test that API failures allow request to pass through.
     */
    public function test_allows_request_on_api_failure(): void
    {
        Http::fake([
            'ip-api.com/*' => Http::response(null, 500),
        ]);

        $request = Request::create('/api/test', 'GET');
        $request->headers->set('User-Agent', 'Mozilla/5.0');
        $request->server->set('REMOTE_ADDR', '8.8.8.8');

        $response = $this->middleware->handle($request, function ($req) {
            return new Response('OK', 200);
        });

        $this->assertEquals(200, $response->getStatusCode());
    }

    /**
     * A failed lookup is remembered, so the lookup service is not called on every request.
     */
    public function test_failed_asn_lookups_are_not_repeated_on_the_next_request(): void
    {
        Http::fake([
            'ip-api.com/*' => Http::response(['status' => 'fail', 'message' => 'reserved range'], 200),
        ]);
        $request = Request::create('/api/test', 'GET');
        $request->headers->set('User-Agent', 'Mozilla/5.0');
        $request->server->set('REMOTE_ADDR', '8.8.8.8');

        $first = $this->middleware->handle($request, fn ($req) => new Response('OK', 200));
        $second = $this->middleware->handle($request, fn ($req) => new Response('OK', 200));

        $this->assertSame(200, $first->getStatusCode());
        $this->assertSame(200, $second->getStatusCode());
        Http::assertSentCount(1);
    }

    /**
     * Test that ASN lookups are cached.
     */
    public function test_caches_asn_lookups(): void
    {
        Http::fake([
            'ip-api.com/*' => Http::response([
                'status' => 'success',
                'as' => 'AS15169 Google LLC',
                'org' => 'Google LLC',
            ], 200),
        ]);

        $request = Request::create('/api/test', 'GET');
        $request->headers->set('User-Agent', 'Mozilla/5.0');
        $request->server->set('REMOTE_ADDR', '8.8.8.8');

        // First request
        $this->middleware->handle($request, function ($req) {
            return new Response('OK', 200);
        });

        // Second request (should use cache)
        $this->middleware->handle($request, function ($req) {
            return new Response('OK', 200);
        });

        // API should only be called once
        Http::assertSentCount(1);
    }

    /**
     * Test that empty User-Agent is allowed.
     */
    public function test_allows_empty_user_agent(): void
    {
        Http::fake([
            'ip-api.com/*' => Http::response([
                'status' => 'success',
                'as' => 'AS15169 Google LLC',
                'org' => 'Google LLC',
            ], 200),
        ]);

        $request = Request::create('/api/test', 'GET');
        $request->server->set('REMOTE_ADDR', '8.8.8.8');

        $response = $this->middleware->handle($request, function ($req) {
            return new Response('OK', 200);
        });

        $this->assertEquals(200, $response->getStatusCode());
    }

    /**
     * Test response is JSON format.
     */
    public function test_blocked_response_is_json(): void
    {
        $request = Request::create('/api/test', 'GET');
        $request->headers->set('User-Agent', 'AIOStreams/1.0');
        $request->server->set('REMOTE_ADDR', '8.8.8.8');

        $response = $this->middleware->handle($request, function ($req) {
            return new Response('OK', 200);
        });

        $json = json_decode($response->getContent(), true);

        $this->assertIsArray($json);
        $this->assertArrayHasKey('error', $json);
        $this->assertArrayHasKey('message', $json);
        $this->assertTrue($json['error']);
    }

    /**
     * Test that a proxied NZB download is blocked when the block is enabled.
     */
    public function test_blocks_proxied_download_from_indexer_app(): void
    {
        config()->set('nntmux.block_proxy_indexer_apps', true);
        config()->set('nntmux.block_proxy_indexer_app_user_agents', 'Prowlarr/,NZBHydra2');

        $request = Request::create('/api/v1/api?t=get&id=release-guid', 'GET');
        $request->headers->set('User-Agent', 'Prowlarr/2.0.0');
        $request->server->set('REMOTE_ADDR', '127.0.0.1');

        $response = $this->middleware->handle($request, function ($req) {
            return new Response('OK', 200);
        });

        $this->assertEquals(403, $response->getStatusCode());
        $this->assertStringContainsString('Proxying NZB downloads through indexer apps is not allowed', $response->getContent());
    }

    /**
     * Test that a proxied search is allowed even when the block is enabled.
     */
    public function test_allows_proxied_search_from_indexer_app(): void
    {
        config()->set('nntmux.block_proxy_indexer_apps', true);
        config()->set('nntmux.block_proxy_indexer_app_user_agents', 'Prowlarr/,NZBHydra2');

        $request = Request::create('/api/v1/api?t=search&q=linux', 'GET');
        $request->headers->set('User-Agent', 'Prowlarr/2.0.0');
        $request->server->set('REMOTE_ADDR', '127.0.0.1');

        $response = $this->middleware->handle($request, function ($req) {
            return new Response('OK', 200);
        });

        $this->assertEquals(200, $response->getStatusCode());
    }

    /**
     * Test that a redirected download (download-client UA) is allowed.
     */
    public function test_allows_redirected_download_from_download_client(): void
    {
        config()->set('nntmux.block_proxy_indexer_apps', true);
        config()->set('nntmux.block_proxy_indexer_app_user_agents', 'Prowlarr/,NZBHydra2');

        $request = Request::create('/api/v1/api?t=get&id=release-guid', 'GET');
        $request->headers->set('User-Agent', 'SABnzbd/4.3.3');
        $request->server->set('REMOTE_ADDR', '127.0.0.1');

        $response = $this->middleware->handle($request, function ($req) {
            return new Response('OK', 200);
        });

        $this->assertEquals(200, $response->getStatusCode());
    }

    /**
     * Run a plain browser request from the given address through the middleware.
     */
    private function handleFromAddress(string $ip): Response
    {
        $request = Request::create('/api/test', 'GET');
        $request->headers->set('User-Agent', 'Mozilla/5.0');
        $request->server->set('REMOTE_ADDR', $ip);

        return $this->middleware->handle($request, function ($req) {
            return new Response('OK', 200);
        });
    }
}
