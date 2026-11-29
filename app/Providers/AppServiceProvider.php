<?php

declare(strict_types=1);

namespace App\Providers;

use App\Events\ReleaseNameFixed;
use App\Listeners\RecategorizeReleaseAfterNameFix;
use App\Models\AnidbInfo;
use App\Models\AnidbTitle;
use App\Models\BookInfo;
use App\Models\Category;
use App\Models\ConsoleInfo;
use App\Models\Content;
use App\Models\GamesInfo;
use App\Models\MovieInfo;
use App\Models\MusicInfo;
use App\Models\Release;
use App\Models\RolePromotion;
use App\Models\RootCategory;
use App\Models\SteamApp;
use App\Models\UsenetGroup;
use App\Models\User;
use App\Models\Video;
use App\Observers\AnidbInfoObserver;
use App\Observers\AnidbTitleObserver;
use App\Observers\BookInfoObserver;
use App\Observers\CategoryObserver;
use App\Observers\ConsoleInfoObserver;
use App\Observers\ContentObserver;
use App\Observers\GamesInfoObserver;
use App\Observers\MovieInfoObserver;
use App\Observers\MusicInfoObserver;
use App\Observers\ReleaseObserver;
use App\Observers\RolePromotionObserver;
use App\Observers\RootCategoryObserver;
use App\Observers\SteamAppObserver;
use App\Observers\UsenetGroupObserver;
use App\Observers\VideoObserver;
use App\Services\LogViewer\Index\LogIndex;
use App\Services\Monitoring\Collectors\ApplicationCollector;
use App\Services\Monitoring\Collectors\FailedJobsCollector;
use App\Services\Monitoring\Collectors\HorizonCollector;
use App\Services\Monitoring\Collectors\MetricsCollector;
use App\Services\Monitoring\Collectors\ServiceStatusCollector;
use App\Services\Monitoring\Collectors\TmuxSnapshotCollector;
use App\Services\Monitoring\Prometheus\TextFormatter;
use App\Services\Monitoring\PrometheusMetricsExporter;
use App\Services\Search\Support\ManticoreClientFactory;
use App\Services\Yenc\DecoderFactory;
use App\Services\YencService;
use App\View\Composers\AdminDataComposer;
use App\View\Composers\GlobalDataComposer;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Application;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use PragmaRX\Google2FALaravel\Listeners\LoginViaRemember;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->secureSessionCookiesOnHttps();
        $this->blockHorizonWhenDisabled();

        Paginator::useTailwind();

        // Share public-site global data with layouts that need menu/category data.
        // search.* needs direct registration because @section blocks are evaluated
        // before the layout composer runs.
        view()->composer([
            'layouts.main',
            'layouts.guest',
            'search.*',
        ], GlobalDataComposer::class);

        // Admin pages use a leaner composer and do not need public-site menu data.
        view()->composer([
            'layouts.admin',
            'admin.*',
        ], AdminDataComposer::class);

        Gate::define('viewPulse', function (User $user) {
            return $user->hasRole('Admin');
        });
        Event::listen(Login::class, LoginViaRemember::class);
        Event::listen(ReleaseNameFixed::class, RecategorizeReleaseAfterNameFix::class);

        // Register observers
        RolePromotion::observe(RolePromotionObserver::class);
        MovieInfo::observe(MovieInfoObserver::class);
        Video::observe(VideoObserver::class);
        Release::observe(ReleaseObserver::class);
        Category::observe(CategoryObserver::class);
        RootCategory::observe(RootCategoryObserver::class);
        UsenetGroup::observe(UsenetGroupObserver::class);
        MusicInfo::observe(MusicInfoObserver::class);
        BookInfo::observe(BookInfoObserver::class);
        GamesInfo::observe(GamesInfoObserver::class);
        ConsoleInfo::observe(ConsoleInfoObserver::class);
        SteamApp::observe(SteamAppObserver::class);
        AnidbTitle::observe(AnidbTitleObserver::class);
        AnidbInfo::observe(AnidbInfoObserver::class);
        Content::observe(ContentObserver::class);
    }

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(YencService::class, function (Application $app): YencService {
            $decoder = (new DecoderFactory($app['log']))->make(
                (string) $app['config']->get('yenc.decoder', 'auto'),
                (string) $app['config']->get('yenc.native_library', ''),
            );

            return new YencService($decoder);
        });

        $this->app->tag([
            ApplicationCollector::class,
            TmuxSnapshotCollector::class,
            HorizonCollector::class,
            FailedJobsCollector::class,
            ServiceStatusCollector::class,
        ], MetricsCollector::TAG);

        $this->app->bind(PrometheusMetricsExporter::class, static fn (Application $app): PrometheusMetricsExporter => new PrometheusMetricsExporter(
            $app->tagged(MetricsCollector::TAG),
            $app->make(TextFormatter::class),
        ));

        $this->app->singleton(LogIndex::class, static fn (Application $app): LogIndex => new LogIndex(
            ManticoreClientFactory::make((array) $app['config']->get('search.drivers.manticore', [])),
            (string) $app['config']->get('nntmux.log_viewer.index.table', 'app_logs_rt'),
            (bool) $app['config']->get('nntmux.log_viewer.index.enabled', true),
        ));
    }

    /**
     * When SESSION_SECURE_COOKIE is not set, send the session cookie over HTTPS only if the site URL is HTTPS.
     */
    private function secureSessionCookiesOnHttps(): void
    {
        if (config('session.secure') === null && str_starts_with((string) config('app.url'), 'https://')) {
            config(['session.secure' => true]);
        }
    }

    /**
     * Prevent Horizon commands from running when Horizon is disabled.
     */
    private function blockHorizonWhenDisabled(): void
    {
        if (! $this->app->runningInConsole() || (bool) config('horizon.enabled', true)) {
            return;
        }

        $command = $_SERVER['argv'][1] ?? null;
        if (! is_string($command) || ! str_starts_with($command, 'horizon')) {
            return;
        }

        throw new \RuntimeException('Horizon is disabled. Set HORIZON_ENABLED=true to run Horizon commands.');
    }
}
