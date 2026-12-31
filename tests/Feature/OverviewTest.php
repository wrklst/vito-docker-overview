<?php

use App\Enums\ServerStatus;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Project;
use App\Models\Server;
use App\Models\User;
use App\Plugins\RegisterNavigationItem;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Console\CheckCommand;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Http\Middleware\InjectNavigation;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Inspector\ServerInspector;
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

test('the overview shows a card per compose project with its services, their state and what can be updated, and nothing else', function (): void {
    dkoRecord($this->server, ['updates' => [
        'ghcr.io/example/calendar:v4.20.3' => dkoUpdate(DockerServer::CURRENT, ['newer' => ['v4.21.0', 'v4.20.5'], 'newest' => 'v4.21.0']),
        'postgres:18' => dkoUpdate(DockerServer::CURRENT, ['newer' => ['19'], 'newest' => '19']),
        'redis:8-alpine' => dkoUpdate(DockerServer::OUTDATED),
        'imgproxy-local:latest' => dkoUpdate(DockerServer::LOCAL),
    ], 'updates_checked_at' => now()]);

    $html = $this->get(Urls::index())
        ->assertOk()
        ->assertSee('apps-one')
        ->assertSeeInOrder(['<h3>calendar</h3>', '>app</b>', '>db</b>', '>redis</b>', '<h3>helpdesk</h3>', '>rails</b>', '>sidekiq</b>', '<h3>Single containers</h3>', '>imgproxy</b>', '>tracker</b>'], false)
        ->assertSee('v4.20.3 → v4.21.0')
        ->assertSee('8-alpine · update available')
        ->assertSee('Crashed')
        ->assertSee('Stopped')
        // Nothing that looks as if somebody had to do something: the next major version of a database, how an image came
        // to the server, digests, use of the machine, paths.
        ->assertDontSee('by hand')->assertDontSee('Local')->assertDontSee('Pinned')->assertDontSee('Not asked')->assertDontSee('sha256')
        ->assertDontSee('0.42%')->assertDontSee('/srv/helpdesk')->assertDontSee('27.3.1')
        // Nothing that would remove a container, an image or a volume is offered.
        ->assertDontSee('Remove')->assertDontSee('Delete')->assertDontSee('Prune')
        ->getContent();

    expect(substr_count($html, '<article class="card">'))->toBe(3);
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
        ->assertDontSee('apps-one')
        ->assertSee('None of your servers has Docker.');
});

test('docker that could not be asked is shown with the reason, not as an error page', function (): void {
    DockerServer::query()->create(['server_id' => $this->server->id, 'status' => DockerServer::FAILED, 'error' => 'Docker is installed, but it answers neither the SSH user nor sudo without a password.', 'checked_at' => now()]);

    $this->get(Urls::index())->assertOk()->assertSee('could not be asked')->assertSee('neither the SSH user nor sudo')->assertSee('apps-one');
});

test('docker without any container is an empty list, not a missing server', function (): void {
    dkoRecord($this->server, [], ['containers' => [], 'images' => [], 'stats' => [], 'ps' => []]);

    $this->get(Urls::index())->assertOk()->assertSee('apps-one')->assertSee('No containers.');
});

test('a server nobody looked at yet is checked when the overview is opened', function (): void {
    $this->get(Urls::index())
        ->assertOk()
        ->assertSee('Looking for Docker on your servers…')
        ->assertSee('http-equiv="refresh"', false);

    Queue::assertPushed(InspectServerJob::class, fn (InspectServerJob $job): bool => $job->serverId === $this->server->id);
    expect(DockerServer::query()->where('server_id', $this->server->id)->value('status'))->toBe(DockerServer::CHECKING);

    // Once it is known, opening the page does not check it again.
    $this->get(Urls::index())->assertOk();
    Queue::assertPushed(InspectServerJob::class, 1);
});

test('what ran to its end at once is no service and is not shown, what somebody stopped stays', function (): void {
    $base = fn (array $with): array => dkoContainer('helpdesk-base-1', 'example/helpdesk:v6.2.0-arm', ['project' => 'helpdesk', 'service' => 'base', 'state' => 'exited', 'exit_code' => 0, 'restart_policy' => 'no', 'started_at' => '2026-12-14T07:07:51Z', 'finished_at' => '2026-12-14T07:07:52Z', ...$with]);
    $record = dkoRecord($this->server, [], ['containers' => [...dkoServerParts()['containers'], $base([])]]);
    $show = fn () => $this->get(Urls::index())->assertOk();

    $show()->assertDontSee('>base</b>', false)->assertSee('>rails</b>', false);

    // It ran for hours before it ended: somebody stopped it, and has to find it to start it again.
    $record->update((new ServerInspector)->parse(dkoListing(['containers' => [...dkoServerParts()['containers'], $base(['finished_at' => '2026-12-14T12:07:52Z'])]])));
    $show()->assertSee('>base</b>', false);

    // Stopped here right after it was started.
    $record->update((new ServerInspector)->parse(dkoListing(['containers' => [...dkoServerParts()['containers'], $base([])]])));
    DockerAction::query()->create(['server_id' => $this->server->id, 'scope' => 'container', 'target' => 'helpdesk-base-1', 'action' => 'stop', 'status' => DockerAction::DONE, 'started_at' => now(), 'finished_at' => now()]);
    $show()->assertSee('>base</b>', false);
});

test('a failure is told as long as it matters', function (): void {
    dkoRecord($this->server);
    $failed = fn (string $target): DockerAction => DockerAction::query()->create(['server_id' => $this->server->id, 'scope' => 'container', 'target' => $target, 'action' => 'restart', 'status' => DockerAction::FAILED, 'log' => "the log of {$target}", 'started_at' => now()->subHours(2), 'finished_at' => now()->subHours(2)]);

    // It runs by now, so nobody has to do anything about it.
    $failed('calendar-app-1');
    $this->get(Urls::index())->assertOk()->assertDontSee('Restart failed')->assertDontSee('the log of calendar-app-1');

    // This one still does not run.
    $failed('helpdesk-sidekiq-1');
    $this->get(Urls::index())->assertOk()->assertSee('Restart failed')->assertSee('the log of helpdesk-sidekiq-1');
});

test('the overview is one list across servers by name, and can show one server', function (): void {
    dkoRecord($this->server);
    $other = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'zebra-two']);
    dkoRecord($other, ['updates' => ['postgres:18' => dkoUpdate(DockerServer::OUTDATED)], 'updates_checked_at' => now()]);

    $this->get(Urls::index())->assertOk()->assertSeeInOrder(['apps-one', 'zebra-two']);

    $this->get(Urls::index(['server' => $other->id]))->assertOk()
        ->assertSee('Docker on zebra-two')->assertDontSee('apps-one')->assertSee('All servers')
        // Every address the page leads to stays with that server.
        ->assertSee(e(Urls::checkAll(['server' => $other->id])), false)
        ->assertSee(e(Urls::project($other->id, 'calendar', 'update', ['server' => $other->id])), false);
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

    $this->post(Urls::check($this->server->id, ['server' => $this->server->id]))->assertRedirect(Urls::index(['server' => $this->server->id]));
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

test('from vito 4.4 on the entries are in vito\'s own navigation, and the script only adds to them', function (): void {
    $page = $this->get('/servers')->assertOk()->assertSee('data-page="/'.Urls::PREFIX.'"', false);

    if (! Plugin::hasNativeNavigation()) {
        $page->assertDontSee('data-native', false);

        return;
    }

    $page->assertSee('data-native', false);
    $items = RegisterNavigationItem::get();
    expect($items['docker-overview'])->toMatchArray(['label' => 'Docker', 'url' => '/'.Urls::PREFIX, 'icon' => 'container', 'order' => 170, 'location' => 'main'])
        ->and($items['docker-overview-server'])->toMatchArray(['label' => 'Docker', 'url' => '/'.Urls::PREFIX.'?server={server}', 'icon' => 'container', 'order' => 560, 'location' => 'server']);

    // The address of the server's entry opens the overview of that server.
    $this->get(str_replace('{server}', (string) $this->server->id, $items['docker-overview-server']['url']))->assertOk();

    // Started again, it neither fails nor adds more entries.
    (new Plugin)->boot();
    expect(array_keys(RegisterNavigationItem::get()))->toBe(['docker-overview', 'docker-overview-server']);

    // Switched off, there are none.
    config([RegisterNavigationItem::CONFIG_KEY => [], 'docker-overview.vito_navigation' => false]);
    (new Plugin)->boot();
    expect(RegisterNavigationItem::get())->toBe([]);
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

    // Two images of the same project are one project. A container outside compose cannot be updated from here, so the
    // number does not ask for it.
    $this->getJson(Urls::summary())->assertOk()->assertExactJson(['servers' => 1, 'containers' => 7, 'outdated' => 1, 'problems' => 1]);

    // Nor for a project that was left out of "Update all".
    DockerServer::query()->update(['manual_projects' => json_encode(['calendar'])]);
    $this->getJson(Urls::summary())->assertOk()->assertJson(['outdated' => 0]);
});

test('inside vito the overview keeps every address in the embedded mode', function (): void {
    dkoRecord($this->server);

    $this->get(Urls::index(['embed' => 1]))->assertOk()
        ->assertDontSee('Back to servers')
        ->assertSee(e(Urls::checkAll(['embed' => 1])), false)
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
