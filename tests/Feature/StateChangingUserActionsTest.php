<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\WatchlistType;
use App\Http\Controllers\WatchlistController;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StateChangingUserActionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        DB::purge();
        DB::statement('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
    }

    public function test_get_cannot_mutate_watchlists(): void
    {
        foreach (['movie/1234567', 'tv/7'] as $target) {
            foreach (['add' => 'create', 'edit' => 'edit'] as $action => $method) {
                $route = app('router')->getRoutes()->match(Request::create("/watchlist/{$target}/{$action}"));
                $this->assertSame($method, $route->getActionMethod());
            }
            $this->get("/watchlist/{$target}/remove")->assertStatus(405);
        }
    }

    #[DataProvider('mutationUrls')]
    public function test_mutations_require_csrf_protection(string $url): void
    {
        $request = Request::create($url, 'POST');
        $request->setLaravelSession(app('session.store'));
        $request->session()->put('_token', 'valid-session-token');
        $route = app('router')->getRoutes()->match($request);
        $middleware = app('router')->resolveMiddleware($route->gatherMiddleware());
        $this->assertContains(PreventRequestForgery::class, $middleware);

        // Exercise the production check that Laravel skips during tests.
        $csrf = new class(app(), app('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        };

        try {
            $csrf->handle($request, function () {
                $this->fail('Mutation ran without a CSRF token.');
            });
            $this->fail('Missing CSRF token was accepted.');
        } catch (TokenMismatchException) {
            $request->headers->set('X-CSRF-TOKEN', 'valid-session-token');
            $response = $csrf->handle($request, fn () => response('accepted'));
            $this->assertSame('accepted', $response->getContent());
        }
    }

    /** @return array<string, array{string}> */
    public static function mutationUrls(): array
    {
        return [
            'cart add' => ['/cart/add'],
            'cart delete' => ['/cart/delete/test-guid'],
            'shows' => ['/watchlist/tv/7/remove'],
            'movies' => ['/watchlist/movie/1234567/remove'],
            'add' => ['/watchlist/tv/7/add'],
            'edit' => ['/watchlist/movie/1234567/edit'],
        ];
    }

    #[DataProvider('watchlistReturnUrls')]
    public function test_watchlist_posts_only_redirect_to_same_origin_urls(string $from, ?string $expected): void
    {
        DB::statement('CREATE TABLE watchlist_items (id INTEGER PRIMARY KEY, users_id INTEGER, videos_id INTEGER, imdbid TEXT)');
        $user = new User;
        $user->forceFill(['id' => 1])->setRelation('permissions', collect([['name' => 'view movies'], ['name' => 'view tv']]));
        $controller = app(WatchlistController::class);
        $controller->userdata = $user;
        foreach (WatchlistType::cases() as $type) {
            $request = Request::create('https://indexer.example/watchlist', 'POST', ['from' => $from]);
            $response = $controller->destroy($request, $type, '1234567');
            $this->assertSame($expected ?? url('/watchlist'), $response->getTargetUrl());
        }
    }

    /** @return array<string, array{string, string|null}> */
    public static function watchlistReturnUrls(): array
    {
        return [
            'protocol relative' => ['//external.example/path', null],
            'backslashes' => ['\\\\external.example/path', null],
            'mixed slashes' => ['/\\external.example/path', null],
            'external absolute' => ['https://external.example/path', null],
            'different scheme' => ['http://indexer.example/path', null],
            'different port' => ['https://indexer.example:8443/path', null],
            'credentials' => ['https://user@indexer.example/path', null],
            'script scheme' => ['javascript:alert(1)', null],
            'control characters' => ["/\texternal.example", null],
            'same origin' => ['https://indexer.example/path?q=1#watchlist', 'https://indexer.example/path?q=1#watchlist'],
            'explicit default port' => ['https://indexer.example:443/path', 'https://indexer.example:443/path'],
            'local path' => ['/browse?q=1', 'http://localhost/browse?q=1'],
            'relative path' => ['browse?q=1', 'http://localhost/browse?q=1'],
        ];
    }
}
