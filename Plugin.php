<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview;

use App\Plugins\AbstractPlugin;
use App\Plugins\RegisterCommand;
use App\Plugins\RegisterServerFeature;
use App\Plugins\RegisterServerFeatureAction;
use App\Plugins\RegisterViews;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Console\CheckCommand;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Http\Controllers\ApiController;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Http\Controllers\OverviewController;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Http\Middleware\InjectNavigation;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\ServerFeatures\OpenOverview;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Support\FeatureDescriptions;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

class Plugin extends AbstractPlugin
{
    /** Vito from 4.4 on. */
    private const string NAVIGATION_ITEM = 'App\\Plugins\\RegisterNavigationItem';

    public const string VIEW_NAMESPACE = 'vito-docker-overview';

    public const string FEATURE = 'docker-overview';

    protected string $name = 'Docker Overview';

    protected string $description = 'See the Docker containers of all servers, whether their images have updates, and restart or update them.';

    public function boot(): void
    {
        config(['docker-overview' => array_replace(require __DIR__.'/config.php', config('docker-overview', []))]);

        RegisterViews::make(self::VIEW_NAMESPACE)->path(__DIR__.'/resources/views')->register();
        RegisterCommand::make(CheckCommand::class)->register();

        $this->registerRoutes();
        $this->registerNavigation();
        $this->registerFeatures();
        $this->registerSchedule();

        // Show the current status in the description line of the feature, see FeatureDescriptions.
        Event::listen(RouteMatched::class, static fn (RouteMatched $event) => FeatureDescriptions::apply($event->route));
    }

    public function install(): void
    {
        app(SchemaManager::class)->ensureInstalled();
    }

    public function enable(): void
    {
        app(SchemaManager::class)->ensureInstalled();
    }

    public function uninstall(): void
    {
        app(SchemaManager::class)->uninstall();
    }

    /**
     * Whether Vito lists plugin entries in its own navigation (from 4.4 on). Up to 4.3 the navigation script adds the
     * entries itself.
     */
    public static function hasNativeNavigation(): bool
    {
        return class_exists(self::NAVIGATION_ITEM);
    }

    /**
     * The entries "Docker" in Vito's main navigation (after "Sites") and in the menu of a server (after "Services"). They lead to the overview's own page; the navigation script adds the plugin's icon and the number and opens the overview inside Vito's layout instead.
     */
    private function registerNavigation(): void
    {
        if (! self::hasNativeNavigation() || ! config('docker-overview.vito_navigation', true)) {
            return;
        }

        $item = self::NAVIGATION_ITEM;
        // Vito starts its plugins anew with an empty list, but a plugin that is started twice must not fail.
        $registered = $item::get();

        if (! array_key_exists('docker-overview', $registered)) {
            $item::make('docker-overview')->label('Docker')->url('/'.Urls::PREFIX)->icon('container')->order(170)->register();
        }
        if (! array_key_exists('docker-overview-server', $registered)) {
            $item::make('docker-overview-server')->label('Docker')->url('/'.Urls::PREFIX.'?server={server}')->icon('container')->order(560)->server()->register();
        }
    }

    private function registerRoutes(): void
    {
        // The exact rule for names is Shell::validName(); a route only keeps out what could never be one.
        $name = '[A-Za-z0-9][A-Za-z0-9_.-]*';

        Route::middleware(['web', 'auth', 'has-project'])
            ->prefix(Urls::PREFIX)
            ->group(function () use ($name): void {
                Route::get('/', [OverviewController::class, 'index']);
                Route::get('/summary', [OverviewController::class, 'summary']);
                Route::post('/check', [OverviewController::class, 'checkAll']);
                Route::post('/update', [OverviewController::class, 'updateAll']);
                Route::post('/servers/{server}/check', [OverviewController::class, 'check'])->whereNumber('server');
                Route::get('/servers/{server}/containers/{name}/logs', [OverviewController::class, 'logs'])->whereNumber('server')->where('name', $name);
                Route::post('/servers/{server}/containers/{name}/{action}', [OverviewController::class, 'container'])->whereNumber('server')->where('name', $name)->where('action', '[a-z]+');
                Route::post('/servers/{server}/projects/{name}/{action}', [OverviewController::class, 'project'])->whereNumber('server')->where('name', $name)->where('action', '[a-z]+');
            });

        // The same middleware and abilities as the endpoints of Vito's own API.
        Route::middleware(['api', 'auth:sanctum', 'can-see-project'])->prefix(Urls::API)->group(function () use ($name): void {
            Route::get('/', [ApiController::class, 'index'])->middleware('ability:read');
            Route::post('/check', [ApiController::class, 'check'])->middleware('ability:read');
            Route::get('/actions/{action}', [ApiController::class, 'show'])->middleware('ability:read')->whereNumber('action');
            Route::get('/containers/{name}/logs', [ApiController::class, 'logs'])->middleware('ability:read')->where('name', $name);
            Route::post('/containers/{name}/{action}', [ApiController::class, 'container'])->middleware('ability:write')->where('name', $name)->where('action', '[a-z]+');
            Route::post('/projects/{name}/{action}', [ApiController::class, 'project'])->middleware('ability:write')->where('name', $name)->where('action', '[a-z]+');
        });

        // The navigation script is also loaded on the sign-in page (see InjectNavigation), so it is served without
        // a session. It is the same file as in the public repository.
        Route::middleware(['web'])
            ->get(Urls::PREFIX.'/assets/{stamp}/{file}', [OverviewController::class, 'asset'])
            ->where(['stamp' => '[a-f0-9]{10}', 'file' => '[a-z-]+\.js']);

        app('router')->pushMiddlewareToGroup('web', InjectNavigation::class);

        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();
    }

    /**
     * Vito refuses a feature that is registered twice, and it switches a plugin off whose start fails. The feature
     * is already there when the configuration was cached while the plugin was running, so it is added only where
     * it is missing.
     */
    private function registerFeatures(): void
    {
        if (config('server.features.'.self::FEATURE) !== null) {
            return;
        }

        RegisterServerFeature::make(self::FEATURE)
            ->label('Docker Overview')
            ->description('See the Docker containers of this server, their versions and whether newer images are waiting')
            ->register();

        RegisterServerFeatureAction::make(self::FEATURE, 'open')
            ->label('Status')
            ->handler(OpenOverview::class)
            ->register();
    }

    /**
     * List the containers of every server regularly, every hour unless configured otherwise, so the overview is
     * current without anyone asking for it. The registries are asked by the same run, at most once a day.
     */
    private function registerSchedule(): void
    {
        $register = static function (Schedule $schedule): void {
            $minutes = max(5, (int) config('docker-overview.check_interval_minutes', 60));

            // Thirteen minutes past, to stay clear of the jobs Vito itself starts on the hour.
            $expression = $minutes >= 60 ? '13 */'.max(1, intdiv($minutes, 60)).' * * *' : "*/{$minutes} * * * *";

            $schedule->command('docker-overview:check')->cron($expression)->withoutOverlapping();
        };

        app()->resolved(Schedule::class) ? $register(app(Schedule::class)) : app()->afterResolving(Schedule::class, $register);
    }
}
