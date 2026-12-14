<?php

use App\Enums\ServerStatus;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Project;
use App\Models\Server;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Console\CheckCommand;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Http\Middleware\InjectNavigation;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Jobs\InspectServerJob;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerAction;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Plugin;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\ServerFeatures\OpenOverview;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Urls;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

require_once __DIR__.'/../fixtures.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    SchemaManager::forget();
    $this->actingAs($this->user);
    $plugin = new Plugin;
    $plugin->install();
    $plugin->boot();
    Queue::fake();
    $this->server->update(['name' => 'apps-one']);
});

test('the overview lists the containers by compose project with image, version, state and use', function (): void {
    dkoRecord($this->server, ['updates' => [
        'ghcr.io/example/calendar:v4.20.3' => dkoUpdate(DockerServer::OUTDATED, ['remote_digest' => DKO_NEWER_DIGEST, 'newer' => ['v4.21.0', 'v4.20.5'], 'newest' => 'v4.21.0']),
        'postgres:18' => dkoUpdate(DockerServer::CURRENT),
        'imgproxy-local:latest' => dkoUpdate(DockerServer::LOCAL),
    ], 'updates_checked_at' => now()]);

    $this->get(Urls::index())
        ->assertOk()
        ->assertSee('apps-one')
        ->assertSee('Docker 27.3.1')
        ->assertSee('Compose 2.29.7')
        ->assertSee('Images 5.9GB')
        ->assertSeeInOrder(['calendar', 'calendar-app-1', 'calendar-db-1', 'calendar-redis-1', 'helpdesk', 'helpdesk-rails-1', 'helpdesk-sidekiq-1', 'Containers outside compose', 'imgproxy', 'tracker'])
        ->assertSee('/srv/helpdesk/compose.yml, /srv/helpdesk/compose.override.yml')
        ->assertSee('ghcr.io/example/calendar')
        ->assertSee('v4.20.3')
        ->assertSee('8-alpine')
        ->assertSee('Healthy')
        ->assertSee('Exited (1)')
        ->assertSee('3 of 3 running')
        ->assertSee('1 of 2 running')
        ->assertSee('0.42% · 312.5MiB')
        ->assertSee('127.0.0.1:3000→3000/tcp')
        ->assertSee('Newer image')
        ->assertSee('v4.21.0 available')
        ->assertSee('v4.21.0, v4.20.5')
        ->assertSee('Current')
        ->assertSee('Local image')
        ->assertSee('Not asked yet')
        ->assertSee('restarted 2 times by Docker')
        ->assertSee('7</b>', false)
        ->assertSee('containers on 1 server')
        // Nothing that would remove a container, an image or a volume is offered.
        ->assertDontSee('Remove')
        ->assertDontSee('Delete')
        ->assertDontSee('Prune');
});

test('a server without docker says so on its own page and is left out of the list of all servers', function (): void {
    DockerServer::query()->create(['server_id' => $this->server->id, 'status' => DockerServer::NO_DOCKER, 'checked_at' => now()]);

    $this->get(Urls::index(['server' => $this->server->id]))
        ->assertOk()
        ->assertSee('Docker on apps-one')
        ->assertSee('Docker is not installed on this server')
        ->assertDontSee('could not be asked');

    $this->get(Urls::index())
        ->assertOk()
        ->assertDontSee('Docker is not installed on this server')
        ->assertSee('No server with Docker')
        ->assertSee('1 server has no Docker and is hidden');
});

test('docker that could not be asked is shown with the reason, not as an error page', function (): void {
    DockerServer::query()->create(['server_id' => $this->server->id, 'status' => DockerServer::FAILED, 'error' => 'Docker is installed, but it answers neither the SSH user nor sudo without a password.', 'checked_at' => now()]);

    $this->get(Urls::index())->assertOk()->assertSee('could not be asked')->assertSee('neither the SSH user nor sudo')->assertSee('Could not be checked (1)');
    $this->get(Urls::index(['show' => 'failed']))->assertOk()->assertSee('apps-one');
});

test('docker without any container is an empty list, not a missing server', function (): void {
    dkoRecord($this->server, [], ['containers' => [], 'images' => [], 'stats' => [], 'ps' => []]);

    $this->get(Urls::index())->assertOk()->assertSee('apps-one')->assertSee('Docker runs, and has no containers');
});

test('a server nobody looked at yet is checked when the overview is opened', function (): void {
    $this->get(Urls::index())
        ->assertOk()
        ->assertSee('1 new server is being checked for the first time')
        ->assertSee('http-equiv="refresh"', false);

    Queue::assertPushed(InspectServerJob::class, fn (InspectServerJob $job): bool => $job->serverId === $this->server->id);
    expect(DockerServer::query()->where('server_id', $this->server->id)->value('status'))->toBe(DockerServer::CHECKING);

    // Once it is known, opening the page does not check it again.
    $this->get(Urls::index())->assertOk();
    Queue::assertPushed(InspectServerJob::class, 1);
});

test('the filters show the projects with newer images and the ones that need a look', function (): void {
    dkoRecord($this->server, ['updates' => ['postgres:18' => dkoUpdate(DockerServer::OUTDATED)], 'updates_checked_at' => now()]);

    $this->get(Urls::index(['show' => 'outdated']))->assertOk()->assertSee('calendar-db-1')->assertDontSee('helpdesk-rails-1')->assertDontSee('imgproxy');
    $this->get(Urls::index(['show' => 'problems']))->assertOk()->assertSee('helpdesk-sidekiq-1')->assertDontSee('calendar-db-1');
    $this->get(Urls::index(['show' => 'failed']))->assertOk()->assertSee('Nothing matches this filter');
    $this->get(Urls::index())->assertSee('Newer images (1)')->assertSee('Need a look (1)');
});

test('the overview is one list across servers that puts servers with newer images first, and can show one server', function (): void {
    dkoRecord($this->server);
    $other = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'zebra-two']);
    dkoRecord($other, ['updates' => ['postgres:18' => dkoUpdate(DockerServer::OUTDATED)], 'updates_checked_at' => now()]);

    $this->get(Urls::index())->assertOk()->assertSee('containers on 2 servers')->assertSeeInOrder(['zebra-two', 'apps-one'])->assertSee('Only this server');

    $this->get(Urls::index(['server' => $other->id]))->assertOk()
        ->assertSee('Docker on zebra-two')->assertDontSee('apps-one')->assertSee('All servers')->assertSee('containers on 1 server')
        // Every address the page leads to stays with that server.
        ->assertSee(e(Urls::check($other->id, ['server' => $other->id])), false)
        ->assertSee(e(Urls::index(['show' => 'outdated', 'server' => $other->id])), false);
});

test('servers of projects the user is not a member of are not shown and cannot be checked or changed', function (): void {
    $stranger = User::factory()->create();
    $project = Project::factory()->create();
    $foreign = Server::factory()->create(['user_id' => $stranger->id, 'project_id' => $project->id, 'name' => 'foreign-server']);
    dkoRecord($foreign);

    $this->get(Urls::index())->assertOk()->assertDontSee('foreign-server');
    $this->get(Urls::index(['server' => $foreign->id]))->assertNotFound();
    $this->post(Urls::check($foreign->id))->assertNotFound();
    $this->post(Urls::container($foreign->id, 'calendar-app-1', 'restart'))->assertNotFound();
    $this->post(Urls::project($foreign->id, 'calendar', 'update'))->assertNotFound();
    $this->get(Urls::logs($foreign->id, 'calendar-app-1'))->assertNotFound();
    $this->getJson(Urls::summary())->assertExactJson(['servers' => 0, 'containers' => 0, 'outdated' => 0, 'problems' => 0]);

    Queue::assertNotPushed(InspectServerJob::class, fn (InspectServerJob $job): bool => $job->serverId === $foreign->id);
    expect(DockerAction::query()->count())->toBe(0);
});

test('guests cannot open the overview', function (): void {
    auth()->logout();

    $this->get(Urls::index())->assertRedirect();
    $this->post(Urls::checkAll())->assertRedirect();
    $this->getJson(Urls::summary())->assertUnauthorized();
});

test('checking all servers queues one check per server that also asks the registries, and marks them as being checked', function (): void {
    dkoRecord($this->server);

    $this->post(Urls::checkAll())->assertRedirect(Urls::index())->assertSessionHas('docker-overview.status');

    Queue::assertPushed(InspectServerJob::class, fn (InspectServerJob $job): bool => $job->serverId === $this->server->id && $job->askRegistries);

    // What was known stays on the page while the check runs.
    $this->get(Urls::index())->assertOk()->assertSee('Checking…')->assertSee('calendar-app-1')->assertSee('http-equiv="refresh"', false);

    $this->post(Urls::check($this->server->id, ['show' => 'outdated']))->assertRedirect(Urls::index(['show' => 'outdated']));
    Queue::assertPushed(InspectServerJob::class, 2);
});

test('the hourly command queues every ready server and forgets deleted ones', function (): void {
    Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'status' => ServerStatus::INSTALLING]);
    DockerServer::query()->create(['server_id' => 999999, 'status' => DockerServer::CHECKED]);
    DockerAction::query()->create(['server_id' => 999999, 'scope' => 'container', 'target' => 'x', 'action' => 'restart']);

    // Vito registers plugin commands when it boots the plugin; a test has to do that itself.
    app(Kernel::class)->registerCommand(app(CheckCommand::class));

    $this->artisan('docker-overview:check')->assertSuccessful();

    Queue::assertPushed(InspectServerJob::class, 1);
    Queue::assertPushed(InspectServerJob::class, fn (InspectServerJob $job): bool => $job->serverId === $this->server->id && ! $job->askRegistries);
    expect(DockerServer::query()->where('server_id', 999999)->exists())->toBeFalse()
        ->and(DockerAction::query()->count())->toBe(0);
});

test('all servers are listed every hour', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains($event->command ?? '', 'docker-overview:check'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('13 */1 * * *');
});

test('the server feature opens the overview of that server', function (): void {
    expect((new OpenOverview($this->server))->active())->toBeTrue();

    $this->withHeader('X-Inertia', 'true')
        ->post(route('server-features.action', ['server' => $this->server, 'feature' => Plugin::FEATURE, 'action' => 'open']))
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', Urls::inVito($this->server->id));

    expect(Urls::inVito($this->server->id))->toEndWith("/servers/{$this->server->id}?docker-overview={$this->server->id}")
        ->and(Urls::inVito())->toEndWith('/servers?docker-overview=all');
});

test('vito can list servers over the api with the plugin enabled', function (): void {
    Sanctum::actingAs($this->user, ['read', 'write']);

    $this->getJson(route('api.projects.servers', ['project' => $this->server->project_id]))->assertOk();
    $this->getJson(route('api.projects.servers.show', ['project' => $this->server->project_id, 'server' => $this->server->id]))
        ->assertOk()->assertJsonPath('features.'.Plugin::FEATURE.'.actions.open.active', true);
});

test('no address of the plugin is resolved by route name', function (): void {
    // Vito caches routes in production. Routes added by a plugin cannot be found by name there, and a failing
    // lookup inside an action form breaks every page that lists servers.
    $files = collect(File::allFiles(dirname(__DIR__, 2)))
        ->reject(fn ($file): bool => str_contains($file->getPathname(), '/tests/') || str_contains($file->getPathname(), '/vendor/'))
        ->filter(fn ($file): bool => in_array($file->getExtension(), ['php'], true));

    expect($files->count())->toBeGreaterThan(15);

    foreach ($files as $file) {
        expect($file->getContents())->not->toContain("route('")->not->toContain('->route(')->not->toContain('route(Urls');
    }
});

test('the features of a server summarise its containers inside vito', function (): void {
    dkoRecord($this->server, ['updates' => ['postgres:18' => dkoUpdate(DockerServer::OUTDATED)], 'updates_checked_at' => now()]);
    Sanctum::actingAs($this->user, ['read']);

    $feature = $this->getJson(route('api.projects.servers.show', ['project' => $this->server->project_id, 'server' => $this->server->id]))
        ->assertOk()->json('features.'.Plugin::FEATURE);

    expect($feature['description'])->toStartWith('Docker 27.3.1: 7 containers in 2 projects, 5 running, 1 that needs a look, 1 image with a newer one waiting. Checked')
        // The projects that need a look come first.
        ->and($feature['actions']['open']['form'][0]['label'])->toBe('calendar')
        ->and($feature['actions']['open']['form'][0]['description'])->toBe('3 of 3 running. Newer image for: postgres:18.')
        ->and($feature['actions']['open']['form'][0]['options'])->toBe(['type' => 'warning'])
        ->and($feature['actions']['open']['form'][1]['description'])->toBe('1 of 2 running. Needs a look: helpdesk-sidekiq-1.')
        ->and($feature['actions']['open']['form'][2]['label'])->toBe('Containers outside compose')
        ->and($feature['actions']['open']['form'][3]['link']['url'])->toBe(Urls::inVito($this->server->id));
});

test('the features page of a server shows the status without opening anything', function (): void {
    DockerServer::query()->create(['server_id' => $this->server->id, 'status' => DockerServer::NO_DOCKER, 'checked_at' => now()]);

    $this->get(route('server-features', ['server' => $this->server]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('features.'.Plugin::FEATURE.'.description', 'Docker is not installed on this server.'));
});

test('vito still lists servers when the tables of the plugin are missing', function (): void {
    Schema::drop(SchemaManager::SERVERS);
    Schema::drop(SchemaManager::ACTIONS);
    Sanctum::actingAs($this->user, ['read']);

    $this->getJson(route('api.projects.servers', ['project' => $this->server->project_id]))->assertOk();
    $this->getJson(route('api.projects.servers.show', ['project' => $this->server->project_id, 'server' => $this->server->id]))->assertOk();
});

test('vito pages load the navigation script, also the sign-in page', function (): void {
    $this->get('/servers')->assertOk()
        ->assertSee(InjectNavigation::MARKER, false)
        ->assertSee(Urls::asset('navigation.js'), false)
        ->assertInertia(fn ($page) => $page->component('servers/index'));

    auth()->logout();

    $this->get('/login')->assertOk()->assertSee(InjectNavigation::MARKER, false);
});

test('the navigation script is served and is the file of the plugin', function (): void {
    auth()->logout();

    $response = $this->get(Urls::asset('navigation.js'))->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('text/javascript')
        ->and($response->baseResponse->getFile()->getPathname())->toBe(dirname(__DIR__, 2).'/resources/assets/navigation.js');

    $this->get('/'.Urls::PREFIX.'/assets/0123456789/..%2Fconfig.php')->assertNotFound();
    $this->get('/'.Urls::PREFIX.'/assets/0123456789/missing.js')->assertNotFound();
});

test('in-app navigations, api answers and the overview itself are left untouched', function (): void {
    $this->get(Urls::index())->assertOk()->assertDontSee(InjectNavigation::MARKER, false);
    $this->getJson(Urls::summary())->assertOk()->assertDontSee(InjectNavigation::MARKER, false);

    $inertia = $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request())])->get('/servers');

    expect($inertia->getContent())->not->toContain(InjectNavigation::MARKER);
});

test('the navigation script can be switched off', function (): void {
    config(['docker-overview.vito_navigation' => false]);

    $this->get('/servers')->assertOk()->assertDontSee(InjectNavigation::MARKER, false);

    expect(Urls::inVito())->toBe(Urls::index())
        ->and(Urls::inVito(5))->toBe(Urls::index(['server' => 5]));
});

test('a failure while adding the navigation script never costs vito its page', function (): void {
    $middleware = new InjectNavigation;
    $page = new Response('<html><head></head><body>Vito</body></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8']);

    app()->bind('url', fn () => throw new RuntimeException('no addresses today'));

    $response = $middleware->handle(Request::create('/servers'), fn () => $page);

    expect($response->getContent())->toBe('<html><head></head><body>Vito</body></html>');
});

test('the summary counts containers, projects with newer images and containers that need a look', function (): void {
    dkoRecord($this->server, ['updates' => [
        'postgres:18' => dkoUpdate(DockerServer::OUTDATED),
        'redis:8-alpine' => dkoUpdate(DockerServer::OUTDATED),
        'ghcr.io/example/tracker:2.7.1' => dkoUpdate(DockerServer::OUTDATED),
    ], 'updates_checked_at' => now()]);

    // Two images of the same project are one project; a container outside compose counts for itself.
    $this->getJson(Urls::summary())->assertOk()->assertExactJson(['servers' => 1, 'containers' => 7, 'outdated' => 2, 'problems' => 1]);
});

test('inside vito the overview keeps every address in the embedded mode', function (): void {
    dkoRecord($this->server);

    $this->get(Urls::index(['embed' => 1]))->assertOk()
        ->assertDontSee('Back to servers')
        ->assertSee(e(Urls::check($this->server->id, ['embed' => 1])), false)
        ->assertSee(e(Urls::index(['show' => 'outdated', 'embed' => 1])), false)
        ->assertSee(e(Urls::logs($this->server->id, 'calendar-app-1', ['embed' => 1])), false)
        ->assertSee(e(Urls::container($this->server->id, 'calendar-app-1', 'restart', ['embed' => 1])), false);

    $this->post(Urls::checkAll(['embed' => 1]))->assertRedirect(Urls::index(['embed' => 1]));
    $this->post(Urls::checkAll(['embed' => 1, 'server' => $this->server->id]))->assertRedirect(Urls::index(['embed' => 1, 'server' => $this->server->id]));
});

test('starting again with the feature already in the configuration does not fail', function (): void {
    // Vito switches a plugin off when its start throws. The feature is already in the configuration when it was
    // cached while the plugin was running.
    (new Plugin)->boot();

    expect(config('server.features.'.Plugin::FEATURE.'.actions'))->toHaveKey('open');
});

test('inside vito the overview takes its appearance from the page around it', function (): void {
    $this->get(Urls::index(['embed' => 1]))->assertOk()->assertSee('window.parent.document.documentElement', false);
    $this->get(Urls::index())->assertOk()->assertDontSee('window.parent.document.documentElement', false)->assertSee("localStorage.getItem('appearance')", false);
});

test('names on the page are text, also inside the questions before an action', function (): void {
    $this->server->update(['name' => "o'brien\"<script>alert(1)</script>"]);
    dkoRecord($this->server);

    $html = $this->get(Urls::index())->assertOk()->getContent();

    expect($html)->not->toContain('<script>alert(1)')->not->toContain('onsubmit=')
        ->toContain('data-confirm="Restart calendar-app-1 on o&#039;brien&quot;&lt;script&gt;');
});

test('a container that ran to its end by itself is shown as finished, not as stopped', function (): void {
    // "tracker" of the listing ended with 0 and is not set to restart; nobody stopped it and nothing is wrong.
    dkoRecord($this->server);

    $this->get(Urls::index())->assertOk()->assertSee('Finished')->assertSee('a one-off of the project')
        ->assertDontSee('>Stopped</span>', false);
});
