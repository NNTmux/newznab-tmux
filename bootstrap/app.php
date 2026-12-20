<?php

use App\Exceptions\SearchUnavailableException;
use App\Http\Middleware\BlockAbusiveServices;
use App\Http\Middleware\ClearanceMiddleware;
use App\Http\Middleware\ContentSecurityPolicy;
use App\Http\Middleware\DecorateHttpQueryResponses;
use App\Http\Middleware\DegradeWhenRedisUnreachable;
use App\Http\Middleware\DenyBlockedIps;
use App\Http\Middleware\EnforceSessionToken;
use App\Http\Middleware\ForceJsonOnAPI;
use App\Http\Middleware\Google2FAMiddleware;
use App\Http\Middleware\LogoutDisabledUsers;
use App\Http\Middleware\MeasureApiPerformance;
use App\Http\Middleware\NoCacheForAuthenticatedUsers;
use App\Http\Middleware\ThrottleApiRequestsByToken;
use App\Http\Middleware\TrustedDevice2FAMiddleware;
use App\Http\Middleware\TrustProxies as AppTrustProxies;
use App\Http\Middleware\ValidateHttpQueryInput;
use App\Services\Monitoring\GrafanaJwtIssuer;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Http\Middleware\TrustProxies as BaseTrustProxies;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;
use Laravel\Tinker\TinkerServiceProvider;
use Sentry\Laravel\Integration;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withProviders([
        TinkerServiceProvider::class,
    ])
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: static function (): void {
            Route::middleware('api')
                ->prefix('rss')
                ->group(base_path('routes/rss.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->redirectTo(
            guests: fn () => route('login'),
            users: '/',
        );

        $middleware->validateCsrfTokens(except: [
            'btcpay/webhook',
        ]);

        // Read by the web server, not Laravel (Grafana cookie-mode login).
        $middleware->encryptCookies(except: [
            GrafanaJwtIssuer::COOKIE,
        ]);

        $middleware->prepend(DegradeWhenRedisUnreachable::class);
        // Prepended last so it is outermost and decorates every QUERY response.
        $middleware->prepend(DecorateHttpQueryResponses::class);

        $middleware->append([
            PreventRequestsDuringMaintenance::class,
            ForceJsonOnAPI::class,
            DenyBlockedIps::class, // Refuse addresses on the IP block list before anything else runs
            BlockAbusiveServices::class, // Block AIOStreams, Oracle Cloud, UsenetStreamer, Cloudflare WARP
            MeasureApiPerformance::class,
        ]);

        $middleware->replace(
            BaseTrustProxies::class,
            AppTrustProxies::class
        );

        $middleware->web([
            AuthenticateSession::class,
            EnforceSessionToken::class,
            LogoutDisabledUsers::class, // End sessions of users disabled after login
            TrustedDevice2FAMiddleware::class, // Add our new trusted device middleware
            ContentSecurityPolicy::class, // Add CSP middleware for security
            NoCacheForAuthenticatedUsers::class, // Prevent Cloudflare/CDN caching of authenticated pages
        ]);

        $middleware->throttleApi('60,1');

        $middleware->alias([
            '2fa' => Google2FAMiddleware::class,
            'bindings' => SubstituteBindings::class,
            'clearance' => ClearanceMiddleware::class,
            'acceptQuery' => ValidateHttpQueryInput::class,
            'apiRateLimit' => ThrottleApiRequestsByToken::class,
            'isVerified' => EnsureEmailIsVerified::class,
            'permission' => PermissionMiddleware::class,
            'role' => RoleMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->dontFlash(['current-password', 'one_time_password', 'verify-code', 'token', 'api_token', 'apikey']);
        // A search-engine blip fails every API search at once: one report a minute is enough.
        $exceptions->throttle(static fn (Throwable $e): ?Limit => $e instanceof SearchUnavailableException
            ? Limit::perMinute(1)
            : null);
        Integration::handles($exceptions);
    })->create();
