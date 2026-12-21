<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Api\RSS;
use App\Http\Middleware\Google2FAMiddleware;
use App\Http\Middleware\TrustedDevice2FAMiddleware;
use App\Jobs\UpdateUserApiAccess;
use App\Models\PasswordSecurity;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Services\Admin\ApiTokenRegenerator;
use App\Support\Google2FAAuthenticator;
use App\View\Composers\GlobalDataComposer;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\Support\CreatesContentTable;
use Tests\TestCase;

class NzbAndRssAccessTest extends TestCase
{
    use CreatesContentTable;

    private string $databasePath;

    /**
     * @var array<string, string|false>
     */
    private array $originalEnvironment = [];

    public function createApplication()
    {
        $this->databasePath = sys_get_temp_dir().'/nntmux-nzb-rss-access-test.sqlite';

        $this->originalEnvironment = [
            'APP_ENV' => getenv('APP_ENV'),
            'DB_CONNECTION' => getenv('DB_CONNECTION'),
            'DB_DATABASE' => getenv('DB_DATABASE'),
        ];

        if (file_exists($this->databasePath)) {
            unlink($this->databasePath);
        }

        $pdo = new PDO('sqlite:'.$this->databasePath);

        $this->setEnvironmentValue('APP_ENV', 'testing');
        $this->setEnvironmentValue('DB_CONNECTION', 'sqlite');
        $this->setEnvironmentValue('DB_DATABASE', $this->databasePath);

        $app = require __DIR__.'/../../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $this->databasePath,
            'mail.from.address' => 'noreply@example.test',
            'mail.from.name' => 'NNTmux Tests',
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
        ]);

        DB::purge();
        DB::reconnect();
        Cache::flush();

        $this->createSchema();
        $this->registerTestRoutes();
        $this->resetGlobalComposerState();
    }

    protected function tearDown(): void
    {
        if ($this->databasePath !== '' && file_exists($this->databasePath)) {
            unlink($this->databasePath);
        }

        parent::tearDown();

        foreach ($this->originalEnvironment as $key => $value) {
            $this->setEnvironmentValue($key, $value === false ? null : $value);
        }
    }

    public function test_getnzb_without_token_returns_api_error_instead_of_login_redirect(): void
    {
        $response = $this->get('/getnzb?id=test-guid');

        $response->assertBadRequest();
        $response->assertSee('<error code="200" description="Missing parameter"/>', false);
        $response->assertDontSee('name="login"', false);
        $response->assertDontSee('<title>Login', false);
    }

    public function test_legacy_api_get_without_apikey_returns_api_error_instead_of_login_redirect(): void
    {
        $response = $this->get('/api/v1/api?t=get&id=test-guid');

        $response->assertBadRequest();
        $response->assertSee('<error code="200" description="Missing parameter (apikey)"/>', false);
        $response->assertDontSee('name="login"', false);
        $response->assertDontSee('<title>Login', false);
    }

    public function test_api_v2_getnzb_without_api_token_returns_json_error_instead_of_login_redirect(): void
    {
        $response = $this->getJson('/api/v2/getnzb?id=test-guid');

        $response->assertBadRequest();
        $response->assertJson([
            'error' => 'Missing parameter (api_token)',
        ]);
        $response->assertDontSee('name="login"', false);
        $response->assertDontSee('<title>Login', false);
    }

    public function test_getnzb_with_unverified_token_returns_api_credentials_error(): void
    {
        DB::table('users')->insert([
            'username' => 'unverified-nzb-user',
            'email' => 'unverified-nzb@example.test',
            'password' => 'secret',
            'api_token' => 'unverified-nzb-token',
            'verified' => 0,
            'email_verified_at' => null,
        ]);

        $response = $this->get('/getnzb?r=unverified-nzb-token&id=test-guid');

        $response->assertUnauthorized();
        $response->assertSee('<error code="100" description="Incorrect user credentials"/>', false);
        $response->assertDontSee('name="login"', false);
        $response->assertDontSee('<title>Login', false);
    }

    public function test_logged_in_unverified_user_cannot_download_nzb_via_session(): void
    {
        $userId = DB::table('users')->insertGetId([
            'username' => 'unverified-session-nzb-user',
            'email' => 'unverified-session-nzb@example.test',
            'password' => 'secret',
            'api_token' => 'unverified-session-nzb-token',
            'verified' => 0,
            'email_verified_at' => null,
        ]);
        $user = User::query()->findOrFail($userId);

        $response = $this->actingAs($user)->get('/getnzb?id=test-guid');

        $response->assertUnauthorized();
        $response->assertSee('<error code="100" description="Incorrect user credentials"/>', false);
        $response->assertDontSee('name="login"', false);
        $response->assertDontSee('<title>Login', false);
    }

    public function test_logged_in_unverified_user_is_redirected_away_from_site_pages(): void
    {
        $userId = DB::table('users')->insertGetId([
            'username' => 'unverified-site-user',
            'email' => 'unverified-site@example.test',
            'password' => 'secret',
            'api_token' => 'unverified-site-token',
            'verified' => 0,
            'email_verified_at' => null,
        ]);
        $user = User::query()->findOrFail($userId);

        $this->actingAs($user)
            ->get('/profile')
            ->assertRedirect(route('verification.notice'));
    }

    public function test_legacy_api_rejects_unverified_users(): void
    {
        DB::table('users')->insert([
            'username' => 'unverified-api-user',
            'email' => 'unverified-api@example.test',
            'password' => 'secret',
            'api_token' => 'unverified-api-token',
            'verified' => 0,
            'email_verified_at' => null,
        ]);

        $response = $this->get('/api/v1/api?t=search&apikey=unverified-api-token');

        $response->assertUnauthorized();
        $response->assertSee('<error code="100" description="Incorrect user credentials (wrong API key)"/>', false);
        $response->assertDontSee('name="login"', false);
        $response->assertDontSee('<title>Login', false);
    }

    public function test_api_v2_rejects_unverified_users(): void
    {
        DB::table('users')->insert([
            'username' => 'unverified-api-v2-user',
            'email' => 'unverified-api-v2@example.test',
            'password' => 'secret',
            'api_token' => 'unverified-api-v2-token',
            'verified' => 0,
            'email_verified_at' => null,
        ]);

        $response = $this->getJson('/api/v2/search?api_token=unverified-api-v2-token&id=test');

        $response->assertUnauthorized();
        $response->assertJson([
            'error' => 'Incorrect user credentials',
        ]);
        $response->assertDontSee('name="login"', false);
        $response->assertDontSee('<title>Login', false);
    }

    public function test_release_mediainfo_requires_a_logged_in_user(): void
    {
        $this->getJson('/api/release/1/mediainfo')->assertUnauthorized();
    }

    public function test_rss_health_endpoint_is_public_for_status_monitoring(): void
    {
        $this->getJson('/rss/health')
            ->assertOk()
            ->assertJson([
                'status' => 'ok',
                'service' => 'rss',
            ]);
    }

    public function test_personal_feed_uses_token_quota_and_combined_parameters_and_retires_old_urls(): void
    {
        $feed = $this->fakeRssFeed();
        $this->get('/rss/watchlist')->assertStatus(400);
        foreach (['myshows', 'mymovies'] as $old) {
            $this->get('/rss/'.$old)->assertStatus(410);
            $this->post('/rss/'.$old)->assertStatus(410);
        }
        $this->rssUser('watchlist-token', 2, [2040]);
        $this->get('/rss/watchlist?api_token=watchlist-token&num=150')->assertOk()->assertSee('<rss>ok</rss>', false);
        $this->post('/rss/watchlist', ['api_token' => 'watchlist-token', 'limit' => 7, 'o' => 'json'])->assertOk()->assertJson(['format' => 'json']);
        $this->assertSame([100, 7], $feed->requestedLimits);
        $this->assertSame([[2040], [2040]], $feed->requestedExclusions);
        $this->get('/rss/watchlist?api_token=watchlist-token')->assertStatus(429);
    }

    public function test_rss_feed_without_api_token_returns_api_error_instead_of_login_redirect(): void
    {
        $response = $this->get('/rss/full-feed');

        $response->assertBadRequest();
        $response->assertJson([
            'error' => 'Missing parameter (api_token)',
        ]);
        $response->assertDontSee('name="login"', false);
        $response->assertDontSee('<title>Login', false);
    }

    public function test_rss_feed_rejects_unverified_users(): void
    {
        DB::table('users')->insert([
            'username' => 'unverified-rss-user',
            'email' => 'unverified-rss@example.test',
            'password' => 'secret',
            'api_token' => 'unverified-rss-token',
            'verified' => 0,
            'email_verified_at' => null,
        ]);

        $response = $this->get('/rss/full-feed?api_token=unverified-rss-token');

        $response->assertUnauthorized();
        $response->assertJson([
            'error' => 'Incorrect user credentials',
        ]);
        $response->assertDontSee('name="login"', false);
        $response->assertDontSee('<title>Login', false);
    }

    public function test_regeneration_rejects_the_cached_token_on_rss_and_nzb_downloads(): void
    {
        $id = $this->rssUser('prior-rss-token');
        $this->fakeRssFeed();
        $this->get('/rss/full-feed?api_token=prior-rss-token')->assertOk();
        app(ApiTokenRegenerator::class)->selected(999, [$id], false);
        $this->get('/rss/full-feed?api_token=prior-rss-token')->assertUnauthorized();
        $this->get('/getnzb?r=prior-rss-token&id=test-guid')->assertUnauthorized();
        // The observer also evicted the cached exclusions supplied by rssUser().
        Cache::put(User::categoryExclusionCacheKey($id), [], 300);
        $this->get('/rss/full-feed?api_token='.User::findOrFail($id)->api_token)->assertOk();
    }

    public function test_authenticated_rss_feed_returns_output_response_body(): void
    {
        $this->rssUser('valid-rss-token');
        $this->fakeRssFeed();

        $this->get('/rss/full-feed?api_token=valid-rss-token')
            ->assertOk()
            ->assertSee('<rss>ok</rss>', false);

        $this->assertSame(1, DB::table('user_requests')->count());
        $loggedRequest = (string) DB::table('user_requests')->value('request');
        $this->assertStringStartsWith('/rss/full-feed', $loggedRequest);
        $this->assertStringNotContainsString('valid-rss-token', $loggedRequest);
    }

    public function test_rss_num_parameter_is_the_number_of_items_not_an_offset(): void
    {
        $this->rssUser('num-rss-token');
        $feed = $this->fakeRssFeed();

        $this->get('/rss/category?api_token=num-rss-token&id=2040&num=30')->assertOk();

        $this->assertSame([30], $feed->requestedLimits);
    }

    public function test_rss_category_feed_is_given_the_categories_hidden_from_the_user(): void
    {
        $this->rssUser('restricted-rss-token', excludedCategories: [6010, 6020]);
        $feed = $this->fakeRssFeed();

        $this->get('/rss/category?api_token=restricted-rss-token&id=6000')->assertOk();

        $this->assertSame([[6010, 6020]], $feed->requestedExclusions);
    }

    public function test_rss_feed_refuses_a_user_who_has_used_the_daily_request_quota(): void
    {
        $userId = $this->rssUser('quota-rss-token', apiRequests: 1);
        $this->fakeRssFeed();
        DB::table('user_requests')->insert(['users_id' => $userId, 'request' => '/rss/full-feed', 'timestamp' => now()->subMinutes(5)]);

        $this->get('/rss/full-feed?api_token=quota-rss-token')
            ->assertStatus(429)
            ->assertJsonPath('error', 'Request limit reached');

        $this->assertSame(1, DB::table('user_requests')->count(), 'A refused request is not counted.');
    }

    public function test_rss_feed_leaves_the_last_access_update_to_the_queued_job(): void
    {
        Queue::fake();
        config(['nntmux.api.async_audit' => true]);
        $userId = $this->rssUser('queued-rss-token');
        $this->fakeRssFeed();

        $this->get('/rss/full-feed?api_token=queued-rss-token')->assertOk();

        Queue::assertPushed(UpdateUserApiAccess::class, static fn (UpdateUserApiAccess $job): bool => $job->userId === $userId);
        $this->assertNull(DB::table('users')->where('id', $userId)->value('apiaccess'));
    }

    public function test_contact_form_is_publicly_accessible_to_guests(): void
    {
        $response = $this->get('/contact-us');

        $response->assertOk();
        $response->assertSee('Contact '.config('app.name'));
        $response->assertDontSee('name="login"', false);
        $response->assertDontSee('<title>Login', false);
    }

    public function test_api_v2_rate_limit_uses_each_users_configured_rate_limit(): void
    {
        DB::table('users')->insert([
            [
                'username' => 'low-limit-user',
                'email' => 'low@example.test',
                'password' => 'secret',
                'api_token' => 'low-limit-token',
                'rate_limit' => 1,
                'verified' => 1,
            ],
            [
                'username' => 'high-limit-user',
                'email' => 'high@example.test',
                'password' => 'secret',
                'api_token' => 'high-limit-token',
                'rate_limit' => 3,
                'verified' => 1,
            ],
        ]);

        $this->getJson('/api/test-rate-limit?api_token=low-limit-token')
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', '1')
            ->assertHeader('X-RateLimit-Remaining', '0');

        $this->getJson('/api/test-rate-limit?api_token=low-limit-token')
            ->assertStatus(429)
            ->assertJsonPath('error', 'Request limit reached');

        $this->getJson('/api/test-rate-limit?api_token=high-limit-token')
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', '3')
            ->assertHeader('X-RateLimit-Remaining', '2');

        $this->getJson('/api/test-rate-limit?api_token=high-limit-token')
            ->assertOk()
            ->assertHeader('X-RateLimit-Remaining', '1');

        $this->getJson('/api/test-rate-limit?api_token=high-limit-token')
            ->assertOk()
            ->assertHeader('X-RateLimit-Remaining', '0');

        $this->getJson('/api/test-rate-limit?api_token=high-limit-token')
            ->assertStatus(429)
            ->assertJsonPath('error', 'Request limit reached');
    }

    public function test_api_rate_limit_accepts_legacy_apikey_parameter(): void
    {
        DB::table('users')->insert([
            'username' => 'legacy-low-limit-user',
            'email' => 'legacy-low@example.test',
            'password' => 'secret',
            'api_token' => 'legacy-low-limit-token',
            'rate_limit' => 1,
            'verified' => 1,
        ]);

        $this->getJson('/api/test-rate-limit?apikey=legacy-low-limit-token')
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', '1')
            ->assertHeader('X-RateLimit-Remaining', '0');

        $this->getJson('/api/test-rate-limit?apikey=legacy-low-limit-token')
            ->assertStatus(429)
            ->assertJsonPath('error', 'Request limit reached');
    }

    public function test_api_v2_enforces_daily_role_request_quota(): void
    {
        DB::table('roles')->insert([
            'id' => 10,
            'name' => 'Limited',
            'guard_name' => 'web',
            'apirequests' => 1,
            'downloadrequests' => 10,
        ]);

        $userId = DB::table('users')->insertGetId([
            'username' => 'quota-v2-user',
            'email' => 'quota-v2@example.test',
            'password' => 'secret',
            'roles_id' => 10,
            'api_token' => 'quota-v2-token',
            'rate_limit' => 60,
            'verified' => 1,
            'email_verified_at' => now(),
        ]);

        DB::table('user_requests')->insert([
            ['users_id' => $userId, 'request' => '/api/v2/search?api_token=quota-v2-token&id=one', 'timestamp' => now()->subMinutes(10)],
            ['users_id' => $userId, 'request' => '/api/v2/search?api_token=quota-v2-token&id=two', 'timestamp' => now()->subMinutes(5)],
        ]);

        $this->getJson('/api/v2/search?api_token=quota-v2-token&id=test')
            ->assertStatus(429)
            ->assertHeader('X-NNTmux', 'API ERROR [500] Request limit reached')
            ->assertJsonPath('error', 'Request limit reached');
    }

    public function test_forged_trusted_device_cookie_does_not_pass_2fa_without_stored_token(): void
    {
        config(['google2fa.session_var' => 'google2fa']);

        $userId = DB::table('users')->insertGetId([
            'username' => 'forged-2fa-cookie-user',
            'email' => 'forged-2fa-cookie@example.test',
            'password' => 'secret',
            'api_token' => 'forged-2fa-cookie-token',
            'verified' => 1,
            'email_verified_at' => now(),
        ]);
        $user = User::query()->findOrFail($userId);
        Auth::login($user);

        $forgedCookie = json_encode([
            'user_id' => $user->id,
            'token' => 'client-forged-token-only',
            'expires_at' => time() + 3600,
        ], JSON_THROW_ON_ERROR);

        $request = Request::create('/trusted-device-check', 'GET', [], [
            '2fa_trusted_device' => $forgedCookie,
        ]);
        $request->setLaravelSession(app('session.store'));

        (new TrustedDevice2FAMiddleware)->handle($request, fn () => response('ok'));

        $this->assertFalse((bool) $request->session()->get('google2fa.auth_passed', false));
    }

    public function test_stored_trusted_device_cookie_passes_2fa(): void
    {
        config(['google2fa.session_var' => 'google2fa']);

        $userId = DB::table('users')->insertGetId([
            'username' => 'stored-2fa-cookie-user',
            'email' => 'stored-2fa-cookie@example.test',
            'password' => 'secret',
            'api_token' => 'stored-2fa-cookie-token',
            'verified' => 1,
            'email_verified_at' => now(),
        ]);
        $user = User::query()->findOrFail($userId);
        Auth::login($user);

        $trustedDevice = TrustedDevice::issueForUser($user, '127.0.0.1', 'Feature Test');
        $cookieValue = json_encode([
            'user_id' => $user->id,
            'token' => $trustedDevice['plain'],
            'expires_at' => $trustedDevice['device']->expires_at->getTimestamp(),
        ], JSON_THROW_ON_ERROR);

        $request = Request::create('/trusted-device-check', 'GET', [], [
            '2fa_trusted_device' => $cookieValue,
        ]);
        $request->setLaravelSession(app('session.store'));

        (new TrustedDevice2FAMiddleware)->handle($request, fn () => response('ok'));

        $this->assertTrue((bool) $request->session()->get('google2fa.auth_passed', false));
    }

    #[DataProvider('trustedCookieStates')]
    public function test_both_2fa_middlewares_require_a_valid_stored_device(string $state, bool $allowed): void
    {
        config(['google2fa.enabled' => true, 'google2fa.session_var' => 'google2fa']);
        $user = User::factory()->make(['id' => 42]);
        $user->setRelation('passwordSecurity', new PasswordSecurity([
            'google2fa_enable' => true,
            'google2fa_secret' => 'JBSWY3DPEHPK3PXP',
        ]));
        Auth::setUser($user);
        $issued = TrustedDevice::issueForUser($user);
        $cookie = [
            'user_id' => $user->id,
            'token' => $issued['plain'],
            'expires_at' => $issued['device']->expires_at->getTimestamp(),
        ];
        if ($state === 'revoked') {
            $issued['device']->delete();
        } elseif ($state === 'expired in database') {
            $issued['device']->update(['expires_at' => now()->subMinute()]);
        } elseif ($state === 'expired cookie') {
            $cookie['expires_at'] = time() - 60;
        } elseif ($state === 'wrong user') {
            $cookie['user_id'] = 43;
        } elseif ($state === 'forged token') {
            $cookie['token'] = 'forged';
        } elseif ($state === 'malformed token') {
            $cookie['token'] = ['invalid'];
        }

        $request = Request::create('/trusted-device-check', 'GET', [], [
            '2fa_trusted_device' => json_encode($cookie, JSON_THROW_ON_ERROR),
        ]);
        $request->setLaravelSession(app('session.store'));
        $request->session()->forget('google2fa');
        $this->app->instance('request', $request);

        (new TrustedDevice2FAMiddleware)->handle($request, fn () => response('ok'));
        $this->assertSame($allowed, (bool) $request->session()->get('google2fa.auth_passed', false));
        $request->session()->forget('google2fa');

        $this->partialMock(Google2FAAuthenticator::class, function ($mock) use ($allowed): void {
            $mock->shouldReceive('makeRequestOneTimePasswordResponse')
                ->times($allowed ? 0 : 1)->andReturn(response('otp required', 403));
        });
        $response = (new Google2FAMiddleware)->handle($request, fn () => response('ok'));
        $this->assertSame($allowed ? 200 : 403, $response->getStatusCode());
        $this->assertSame($allowed, (bool) $request->session()->get('google2fa.auth_passed', false));
    }

    /** @return array<string, array{string, bool}> */
    public static function trustedCookieStates(): array
    {
        return [
            'valid' => ['valid', true],
            'revoked' => ['revoked', false],
            'expired in database' => ['expired in database', false],
            'expired cookie' => ['expired cookie', false],
            'wrong user' => ['wrong user', false],
            'forged token' => ['forged token', false],
            'malformed token' => ['malformed token', false],
        ];
    }

    public function test_revoking_a_trusted_device_invalidates_the_session_it_authenticated(): void
    {
        config(['google2fa.enabled' => true]);
        $user = User::factory()->make(['id' => 42]);
        $user->setRelation('passwordSecurity', new PasswordSecurity([
            'google2fa_enable' => true,
            'google2fa_secret' => 'JBSWY3DPEHPK3PXP',
        ]));
        Auth::setUser($user);
        $issued = TrustedDevice::issueForUser($user);
        $request = Request::create('/trusted-device-check', 'GET', [], [
            '2fa_trusted_device' => json_encode([
                'user_id' => $user->id,
                'token' => $issued['plain'],
                'expires_at' => $issued['device']->expires_at->getTimestamp(),
            ], JSON_THROW_ON_ERROR),
        ]);
        $request->setLaravelSession(app('session.store'));
        $this->app->instance('request', $request);
        $authenticator = app(Google2FAAuthenticator::class)->boot($request);
        $this->assertTrue($authenticator->isAuthenticated());
        $this->assertTrue($request->session()->get('google2fa.auth_passed'));

        $issued['device']->delete();

        $this->assertFalse($authenticator->isAuthenticated());
        $this->assertFalse($request->session()->has('google2fa.auth_passed'));
    }

    /**
     * A verified user whose role allows the given number of API requests a day.
     *
     * @param  list<int>  $excludedCategories  Stored as the user's cached exclusions; this schema has no permission tables to derive them from.
     */
    private function rssUser(string $apiToken, int $apiRequests = 100, array $excludedCategories = []): int
    {
        $roleId = DB::table('roles')->insertGetId([
            'name' => 'Role '.$apiToken,
            'guard_name' => 'web',
            'apirequests' => $apiRequests,
            'downloadrequests' => 10,
        ]);

        $userId = DB::table('users')->insertGetId([
            'username' => $apiToken,
            'email' => $apiToken.'@example.test',
            'password' => 'secret',
            'roles_id' => $roleId,
            'api_token' => $apiToken,
            'rate_limit' => 60,
            'verified' => 1,
            'email_verified_at' => now(),
        ]);
        Cache::put(User::categoryExclusionCacheKey($userId), $excludedCategories, 300);

        return $userId;
    }

    /**
     * Replaces the feed's release queries and XML output, and records the item count and hidden categories each feed asked for.
     */
    private function fakeRssFeed(): RSS
    {
        $feed = new class extends RSS
        {
            /** @var list<int> */
            public array $requestedLimits = [];

            /** @var list<array<int, int|string>> */
            public array $requestedExclusions = [];

            public function __construct() {}

            public function getWatchlistRss(int $limit, int $userID, array $excludedCats = [], int $airDate = -1): Collection
            {
                $this->requestedLimits[] = $limit;
                $this->requestedExclusions[] = $excludedCats;

                return new Collection;
            }

            public function getRss(array $cat, int $videosId, int $aniDbID, int $userID = 0, int $airDate = -1, int $limit = 100, array $excludedCats = []): Collection
            {
                $this->requestedLimits[] = $limit;
                $this->requestedExclusions[] = $excludedCats;

                return new Collection;
            }

            public function output(mixed $data, array $params, bool $xml, int $offset, string $type = '', array $headers = [])
            {
                if (! $xml) {
                    return response()->json(['format' => 'json']);
                }

                return response('<rss>ok</rss>', 200, array_merge(['Content-type' => 'text/xml'], $headers));
            }
        };
        $this->app->instance(RSS::class, $feed);

        return $feed;
    }

    private function setEnvironmentValue(string $key, ?string $value): void
    {
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);

            return;
        }

        putenv($key.'='.$value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    private function createSchema(): void
    {
        $this->createContentTable();

        if (! Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table): void {
                $table->increments('id');
                $table->string('username')->unique();
                $table->string('email')->unique();
                $table->string('password');
                $table->unsignedInteger('roles_id')->default(1);
                $table->string('api_token')->nullable()->index();
                $table->integer('rate_limit')->default(60);
                $table->boolean('verified')->default(true);
                $table->timestamp('apiaccess')->nullable();
                $table->string('host')->nullable();
                $table->timestamp('email_verified_at')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('roles')) {
            Schema::create('roles', function (Blueprint $table): void {
                $table->increments('id');
                $table->string('name');
                $table->string('guard_name')->default('web');
                $table->integer('apirequests')->default(0);
                $table->integer('downloadrequests')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('model_has_roles')) {
            Schema::create('model_has_roles', function (Blueprint $table): void {
                $table->unsignedInteger('role_id');
                $table->string('model_type');
                $table->unsignedInteger('model_id');

                $table->primary(['role_id', 'model_id', 'model_type']);
            });
        }

        if (! Schema::hasTable('user_requests')) {
            Schema::create('user_requests', function (Blueprint $table): void {
                $table->increments('id');
                $table->unsignedInteger('users_id');
                $table->text('request')->nullable();
                $table->timestamp('timestamp')->nullable();
            });
        }

        if (! Schema::hasTable('user_downloads')) {
            Schema::create('user_downloads', function (Blueprint $table): void {
                $table->increments('id');
                $table->unsignedInteger('users_id');
                $table->timestamp('timestamp')->nullable();
            });
        }

        if (! Schema::hasTable('trusted_devices')) {
            Schema::create('trusted_devices', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('user_id');
                $table->string('token_hash', 64)->unique();
                $table->timestamp('expires_at');
                $table->timestamp('last_used_at')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->string('user_agent', 500)->nullable();
                $table->timestamps();
            });
        }
    }

    private function registerTestRoutes(): void
    {
        if (! Route::has('tests.api-rate-limit')) {
            Route::middleware('apiRateLimit')
                ->get('/api/test-rate-limit', fn () => response()->json(['ok' => true]))
                ->name('tests.api-rate-limit');
        }
    }

    private function resetGlobalComposerState(): void
    {
        $reflection = new ReflectionClass(GlobalDataComposer::class);
        $property = $reflection->getProperty('resolvedData');
        $property->setValue(null, null);
    }
}
