<?php

use App\Facades\Notifier;
use App\Facades\SSH;
use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Inspector\ServerInspector;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Jobs\InspectServerJob;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Plugin;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Updates\UpdateChecker;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Urls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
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
    Http::preventStrayRequests();
});

/**
 * The images of the listing in the order the server is asked about them: by container name, the local one left out.
 */
const DKO_ASKED = ['ghcr.io/example/calendar:v4.20.3', 'postgres:18', 'redis:8-alpine', 'example/helpdesk:v6.2.0-arm', 'ghcr.io/example/tracker:2.7.1'];

/**
 * Registries that know no newer version of anything.
 */
function dkoQuietRegistries(array $more = []): void
{
    Http::fake([
        ...$more,
        'hub.docker.com/*' => Http::response(['next' => null, 'results' => []]),
        'ghcr.io/v2/*/tags/list*' => Http::response(['tags' => []]),
    ]);
}

function dkoCheck(TestCase $test, array $digests, array $recordAttributes = []): DockerServer
{
    $record = dkoRecord($test->server, $recordAttributes);
    SSH::fake(dkoDigests($digests));

    return app(UpdateChecker::class)->check($test->server, $record)->refresh();
}

test('a newer image for the same tag is found by comparing the digest docker recorded with the one of the registry', function (): void {
    dkoQuietRegistries();

    // Images of several architectures: the registry answers with the index, and its digest is what docker recorded.
    $record = dkoCheck($this, [dkoManifest(DKO_NEWER_DIGEST), dkoManifest(DKO_POSTGRES_DIGEST), dkoManifest(DKO_REDIS_DIGEST), dkoManifest(DKO_HELPDESK_DIGEST), dkoManifest(DKO_CALENDAR_DIGEST)]);

    expect($record->updates['ghcr.io/example/calendar:v4.20.3'])
        ->state->toBe(DockerServer::OUTDATED)
        ->local_digests->toBe([DKO_CALENDAR_DIGEST])
        ->remote_digest->toBe(DKO_NEWER_DIGEST)
        ->source->toBe('server')
        ->and($record->updates['postgres:18']['state'])->toBe(DockerServer::CURRENT)
        ->and($record->updates['redis:8-alpine']['state'])->toBe(DockerServer::CURRENT)
        ->and($record->updates['example/helpdesk:v6.2.0-arm']['state'])->toBe(DockerServer::CURRENT)
        ->and($record->outdatedProjects())->toBe(['calendar' => ['ghcr.io/example/calendar:v4.20.3']])
        ->and($record->updates_checked_at)->not->toBeNull();
});

test('the server is asked with buildx imagetools, never with a pull, and only about images of valid names', function (): void {
    dkoQuietRegistries();
    $record = dkoRecord($this->server);
    $ssh = SSH::fake(dkoDigests(array_fill(0, 5, dkoManifest(DKO_CALENDAR_DIGEST))));

    app(UpdateChecker::class)->check($this->server, $record);

    $ssh->assertExecutedContains("buildx imagetools inspect 'ghcr.io/example/calendar:v4.20.3' --format '{{json .Manifest}}'");
    $ssh->assertExecutedContains("imagetools inspect 'redis:8-alpine'");
    $ssh->assertNotExecutedContains('imgproxy-local');
    $ssh->assertNotExecutedContains(' pull');

    $script = app(UpdateChecker::class)->script(['redis:8-alpine', 'redis:8; reboot', 'ghcr.io/example/calendar:v4.20.3']);
    $file = tempnam(sys_get_temp_dir(), 'dko');
    file_put_contents($file, 'set -e; '.$script);
    exec('bash -n '.escapeshellarg($file).' 2>&1', $lines, $status);
    unlink($file);

    expect($status)->toBe(0, implode("\n", $lines))
        ->and($script)->not->toContain('reboot')->toContain('digest:0')->toContain('digest:2')->not->toContain('digest:1');
});

test('the script that asks for digests runs against docker and gives an answer per image', function (): void {
    $stubs = dkoStubs();
    $run = dkoRun(app(UpdateChecker::class)->script(['redis:8-alpine', 'postgres:18']), $stubs, ['DKO_NEEDS_ROOT' => '1']);
    dkoCleanUp($stubs);

    expect($run['status'])->toBe(0, $run['output'])
        ->and($run['calls'])->toContain('sudo -n docker buildx imagetools inspect redis:8-alpine --format {{json .Manifest}}')
        ->and(app(UpdateChecker::class)->parseManifest(explode("###dko:digest:1\n", $run['output'])[1]))->toBe(['digest' => 'sha256:'.sprintf('%064d', 7), 'reason' => null]);
});

test('newer version tags of the same kind are shown as information, from docker hub and from other registries', function (): void {
    Http::fake([
        'hub.docker.com/v2/repositories/library/postgres/tags*' => Http::response(['next' => null, 'results' => [['name' => 'latest'], ['name' => '19'], ['name' => '18'], ['name' => '18.1'], ['name' => '19-alpine'], ['name' => '17']]]),
        'hub.docker.com/v2/repositories/library/redis/tags*' => Http::response(['next' => null, 'results' => [['name' => '8-alpine'], ['name' => '9-alpine'], ['name' => '9'], ['name' => '8.2-alpine']]]),
        'hub.docker.com/v2/repositories/example/helpdesk/tags*' => Http::response(['next' => null, 'results' => [['name' => 'v6.2.0-arm'], ['name' => 'v6.2.0']]]),
        // A registry that wants a token, and hands one out to anyone.
        'ghcr.io/token*' => Http::response(['token' => 'anonymous-token']),
        'ghcr.io/v2/example/calendar/tags/list*' => fn (Request $request) => $request->hasHeader('Authorization', 'Bearer anonymous-token')
            ? Http::response(['name' => 'example/calendar', 'tags' => ['v4.19.0', 'v4.20.3', 'v4.20.5', 'v4.21.0', 'v4.21.0-rc1', 'latest', 'sha-3f2a1bc']])
            : Http::response(['errors' => [['code' => 'UNAUTHORIZED']]], 401, ['WWW-Authenticate' => 'Bearer realm="https://ghcr.io/token",service="ghcr.io",scope="repository:example/calendar:pull"']),
        'ghcr.io/v2/example/tracker/tags/list*' => Http::response(['tags' => ['2.7.1']]),
    ]);

    $record = dkoCheck($this, [dkoManifest(DKO_CALENDAR_DIGEST), dkoManifest(DKO_POSTGRES_DIGEST), dkoManifest(DKO_REDIS_DIGEST), dkoManifest(DKO_HELPDESK_DIGEST), dkoManifest(DKO_CALENDAR_DIGEST)]);

    expect($record->updates['ghcr.io/example/calendar:v4.20.3'])->state->toBe(DockerServer::CURRENT)->newest->toBe('v4.21.0')->newer->toBe(['v4.21.0', 'v4.20.5'])
        ->and($record->updates['postgres:18'])->newest->toBe('19')->newer->toBe(['19'])
        ->and($record->updates['redis:8-alpine'])->newest->toBe('9-alpine')
        ->and($record->updates['example/helpdesk:v6.2.0-arm'])->newest->toBeNull()->tags_reason->toBeNull()
        // A newer version is information. It does not make the image outdated: the compose file names the tag.
        ->and($record->outdatedProjects())->toBe([]);

    // Docker Hub is asked for the tags of the kind in use.
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'library/redis/tags') && str_contains($request->url(), 'name=alpine'));

    $this->get(Urls::index())->assertOk()->assertSee('v4.21.0 available')->assertSee('19 available')->assertSee('9-alpine available');
});

test('an image that only exists on the server is a local image and no registry is asked about it', function (): void {
    dkoQuietRegistries();
    $record = dkoCheck($this, array_fill(0, 5, dkoManifest(DKO_CALENDAR_DIGEST)));

    expect($record->updates['imgproxy-local:latest'])->state->toBe(DockerServer::LOCAL)->remote_digest->toBeNull()->newest->toBeNull();

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'imgproxy'));

    $this->get(Urls::index())->assertOk()->assertSee('Local image')->assertSee('imgproxy, built here')->assertSee('Built or loaded on the server');
});

test('an image named by digest is pinned, and one that was tagged on the server under another name is local', function (): void {
    dkoQuietRegistries();
    $pinned = 'redis@'.DKO_REDIS_DIGEST;
    $record = dkoRecord($this->server, [], [
        'containers' => [dkoContainer('cache', $pinned), dkoContainer('copy', 'example/retagged:1.0.0')],
        'images' => [dkoImage($pinned, ['redis@'.DKO_REDIS_DIGEST]), dkoImage('example/retagged:1.0.0', ['redis@'.DKO_REDIS_DIGEST])],
        'ps' => [],
    ]);
    $ssh = SSH::fake(dkoDigests([]));

    $record = app(UpdateChecker::class)->check($this->server, $record)->refresh();

    expect($record->updates[$pinned]['state'])->toBe(DockerServer::PINNED)
        ->and($record->updates['example/retagged:1.0.0']['state'])->toBe(DockerServer::LOCAL)
        ->and($ssh->getExecutedCommands())->toBe([]);
});

test('where the server has no buildx vito asks the registry itself, with the token the registry hands out', function (): void {
    Http::fake([
        'auth.docker.io/token*' => Http::response(['token' => 'hub-token']),
        'registry-1.docker.io/v2/library/postgres/manifests/18' => fn (Request $request) => $request->hasHeader('Authorization', 'Bearer hub-token')
            ? Http::response('', 200, ['Docker-Content-Digest' => DKO_NEWER_DIGEST])
            : Http::response('', 401, ['WWW-Authenticate' => 'Bearer realm="https://auth.docker.io/token",service="registry.docker.io",scope="repository:library/postgres:pull"']),
        'registry-1.docker.io/v2/library/redis/manifests/8-alpine' => Http::response('', 200, ['Docker-Content-Digest' => DKO_REDIS_DIGEST]),
        'registry-1.docker.io/v2/example/helpdesk/manifests/*' => Http::response('', 404),
        'ghcr.io/v2/example/calendar/manifests/v4.20.3' => Http::response('', 200, ['Docker-Content-Digest' => DKO_CALENDAR_DIGEST]),
        'ghcr.io/v2/example/tracker/manifests/*' => Http::response('', 429),
        'hub.docker.com/*' => Http::response(['next' => null, 'results' => []]),
        'ghcr.io/v2/*/tags/list*' => Http::response(['tags' => []]),
    ]);

    $record = dkoRecord($this->server);
    SSH::fake("###dko:no_buildx\n###dko:end\n");
    $record = app(UpdateChecker::class)->check($this->server, $record)->refresh();

    expect($record->updates['postgres:18'])->state->toBe(DockerServer::OUTDATED)->source->toBe('registry')->remote_digest->toBe(DKO_NEWER_DIGEST)
        ->and($record->updates['redis:8-alpine']['state'])->toBe(DockerServer::CURRENT)
        ->and($record->updates['ghcr.io/example/calendar:v4.20.3']['state'])->toBe(DockerServer::CURRENT)
        ->and($record->updates['example/helpdesk:v6.2.0-arm'])->state->toBe(DockerServer::UNKNOWN)
        ->and($record->updates['example/helpdesk:v6.2.0-arm']['reason'])->toContain('no "docker buildx"')->toContain('does not know this image or tag')
        ->and($record->updates['ghcr.io/example/tracker:2.7.1']['reason'])->toContain('limits requests');

    // The index is asked for first: for an image of several architectures its digest is the one docker records.
    Http::assertSent(fn (Request $request): bool => $request->method() === 'HEAD' && str_contains($request->url(), 'manifests/18')
        && str_starts_with($request->header('Accept')[0], 'application/vnd.oci.image.index.v1+json'));
});

test('registries that fail or limit requests leave the state unknown with the reason, and the page still opens', function (): void {
    Http::fake([
        'hub.docker.com/*' => Http::response(['message' => 'Too Many Requests'], 429),
        'ghcr.io/v2/*/tags/list*' => Http::response('upstream down', 503),
        'registry-1.docker.io/*' => Http::response('', 429),
        'ghcr.io/v2/*/manifests/*' => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
    ]);

    $record = dkoCheck($this, [
        'ERROR: failed to do request: toomanyrequests: You have reached your pull rate limit.',
        'ERROR: unexpected status from HEAD request: 401 Unauthorized',
        '',
        'ERROR: docker.io/example/helpdesk:v6.2.0-arm: not found',
        dkoManifest(DKO_CALENDAR_DIGEST),
    ]);

    expect($record->updates['ghcr.io/example/calendar:v4.20.3'])->state->toBe(DockerServer::UNKNOWN)
        ->and($record->updates['ghcr.io/example/calendar:v4.20.3']['reason'])->toContain('limits the requests of the server')->toContain('could not be reached')
        ->and($record->updates['postgres:18']['reason'])->toContain('wants a sign-in the server does not have')
        ->and($record->updates['redis:8-alpine']['reason'])->toContain('did not answer the server in time')
        ->and($record->updates['example/helpdesk:v6.2.0-arm']['reason'])->toContain('does not know this image or tag')
        // The digest was answered; only the question for newer versions failed, and says why.
        ->and($record->updates['ghcr.io/example/tracker:2.7.1'])->state->toBe(DockerServer::CURRENT)->newest->toBeNull()
        ->and($record->updates['ghcr.io/example/tracker:2.7.1']['tags_reason'])->toContain('status 503')
        ->and($record->updates['postgres:18']['tags_reason'])->toContain('limits requests');

    $this->get(Urls::index())->assertOk()->assertSee('Unknown')->assertSee('limits the requests of the server');
});

test('a server that cannot be reached for the question leaves everything unknown instead of failing', function (): void {
    dkoQuietRegistries(['registry-1.docker.io/*' => Http::response('', 500), 'ghcr.io/v2/*/manifests/*' => Http::response('', 500)]);
    $record = dkoRecord($this->server);
    SSH::fake()->execWillFail();

    $record = app(UpdateChecker::class)->check($this->server, $record)->refresh();

    expect(collect($record->updates)->except('imgproxy-local:latest')->pluck('state')->unique()->all())->toBe([DockerServer::UNKNOWN])
        ->and($record->updates['postgres:18']['reason'])->toContain('The server could not be asked');
});

test('registries on the own network are never asked from vito, and asking can be switched off', function (): void {
    Http::fake();
    $record = dkoRecord($this->server, [], [
        'containers' => [dkoContainer('one', 'localhost:5000/team/app:1.2.0'), dkoContainer('two', '10.0.0.5:5000/team/app:1.2.0'), dkoContainer('three', 'registry.internal/team/app:1.2.0')],
        'images' => [
            dkoImage('localhost:5000/team/app:1.2.0', ['localhost:5000/team/app@'.DKO_REDIS_DIGEST]),
            dkoImage('10.0.0.5:5000/team/app:1.2.0', ['10.0.0.5:5000/team/app@'.DKO_REDIS_DIGEST]),
            dkoImage('registry.internal/team/app:1.2.0', ['registry.internal/team/app@'.DKO_REDIS_DIGEST]),
        ],
        'ps' => [],
    ]);
    SSH::fake("###dko:no_buildx\n###dko:end\n");

    $record = app(UpdateChecker::class)->check($this->server, $record)->refresh();

    Http::assertNothingSent();
    expect($record->updates['localhost:5000/team/app:1.2.0'])->state->toBe(DockerServer::UNKNOWN)
        ->and($record->updates['localhost:5000/team/app:1.2.0']['reason'])->toContain('not a public one')
        ->and($record->updates['registry.internal/team/app:1.2.0']['tags_reason'])->toContain('not a public one');

    // The server itself can still tell: it reaches its registry.
    // In the order of the containers' names: one, three, two.
    SSH::fake(dkoDigests([dkoManifest(DKO_REDIS_DIGEST), dkoManifest(DKO_REDIS_DIGEST), dkoManifest(DKO_NEWER_DIGEST)]));
    $record = app(UpdateChecker::class)->check($this->server, $record)->refresh();

    expect($record->updates['localhost:5000/team/app:1.2.0']['state'])->toBe(DockerServer::CURRENT)
        ->and($record->updates['10.0.0.5:5000/team/app:1.2.0']['state'])->toBe(DockerServer::OUTDATED);

    config(['docker-overview.registry_lookups' => false]);
    $public = dkoCheck($this, array_fill(0, 5, ''), ['server_id' => Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id])->id]);

    Http::assertNothingSent();
    expect($public->updates['postgres:18']['reason'])->toContain('switched off');
});

test('a token is only fetched from a public address over https', function (): void {
    Http::fake([
        'registry.example.com/v2/*' => Http::response('', 401, ['WWW-Authenticate' => 'Bearer realm="http://169.254.169.254/latest/meta-data",service="registry"']),
        '*' => Http::response('', 500),
    ]);
    $record = dkoRecord($this->server, [], [
        'containers' => [dkoContainer('one', 'registry.example.com/team/app:1.2.0')],
        'images' => [dkoImage('registry.example.com/team/app:1.2.0', ['registry.example.com/team/app@'.DKO_REDIS_DIGEST])],
        'ps' => [],
    ]);
    SSH::fake("###dko:no_buildx\n###dko:end\n");

    $record = app(UpdateChecker::class)->check($this->server, $record)->refresh();

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '169.254'));
    expect($record->updates['registry.example.com/team/app:1.2.0'])->state->toBe(DockerServer::UNKNOWN)
        ->and($record->updates['registry.example.com/team/app:1.2.0']['reason'])->toContain('wants a sign-in');
});

test('two containers of the same name that run different images are outdated, whichever the registry has', function (): void {
    dkoQuietRegistries();
    $record = dkoRecord($this->server, [], [
        'containers' => [dkoContainer('web-1', 'redis:8-alpine'), dkoContainer('web-2', 'redis:8-alpine', ['image_id' => 'the image before the pull'])],
        'images' => [dkoImage('redis:8-alpine', ['redis@'.DKO_NEWER_DIGEST]), dkoImage('<none>', ['redis@'.DKO_REDIS_DIGEST], id: 'the image before the pull')],
        'ps' => [],
    ]);
    SSH::fake(dkoDigests([dkoManifest(DKO_NEWER_DIGEST)]));

    expect(app(UpdateChecker::class)->check($this->server, $record)->refresh()->updates['redis:8-alpine']['state'])->toBe(DockerServer::OUTDATED);
});

test('the scheduled check lists the containers every time and asks the registries at most once a day', function (): void {
    dkoQuietRegistries();
    $listing = dkoListing().dkoDigests(array_fill(0, 5, dkoManifest(DKO_CALENDAR_DIGEST)));

    $ssh = SSH::fake($listing);
    (new InspectServerJob($this->server->id))->handle(app(ServerInspector::class), app(UpdateChecker::class));

    $first = DockerServer::query()->where('server_id', $this->server->id)->sole();
    expect($first->status)->toBe(DockerServer::CHECKED)->and($first->updates_checked_at)->not->toBeNull()->and($ssh->getExecutedCommands())->toHaveCount(2);

    $this->travel(2)->hours();
    $ssh = SSH::fake($listing);
    (new InspectServerJob($this->server->id))->handle(app(ServerInspector::class), app(UpdateChecker::class));

    $second = DockerServer::query()->where('server_id', $this->server->id)->sole();
    expect($ssh->getExecutedCommands())->toHaveCount(1)
        ->and($second->updates_checked_at->eq($first->updates_checked_at))->toBeTrue()
        ->and($second->checked_at->gt($first->checked_at))->toBeTrue()
        // What the registries said is kept with the listing.
        ->and($second->updates['postgres:18']['state'])->toBe(DockerServer::OUTDATED);

    // Asked for by hand, the registries are asked whatever the age of their answer.
    $ssh = SSH::fake($listing);
    (new InspectServerJob($this->server->id, true))->handle(app(ServerInspector::class), app(UpdateChecker::class));
    expect($ssh->getExecutedCommands())->toHaveCount(2);

    // And after a day by the schedule again.
    $this->travel(24)->hours();
    $ssh = SSH::fake($listing);
    (new InspectServerJob($this->server->id))->handle(app(ServerInspector::class), app(UpdateChecker::class));
    expect($ssh->getExecutedCommands())->toHaveCount(2);
});

test('the project is notified about images that became outdated since the last check, but not at the first check', function (): void {
    dkoQuietRegistries();
    Notifier::shouldReceive('send')->once()->withArgs(fn ($server, $notification): bool => $server->is($this->server)
        && str_contains($notification->rawText(), 'postgres:18')
        && ! str_contains($notification->rawText(), 'calendar'));

    $record = dkoRecord($this->server);
    $answers = [dkoManifest(DKO_NEWER_DIGEST), dkoManifest(DKO_POSTGRES_DIGEST), dkoManifest(DKO_REDIS_DIGEST), dkoManifest(DKO_HELPDESK_DIGEST), dkoManifest(DKO_CALENDAR_DIGEST)];

    SSH::fake(dkoDigests($answers));
    app(UpdateChecker::class)->check($this->server, $record);

    $answers[1] = dkoManifest(DKO_NEWER_DIGEST);
    SSH::fake(dkoDigests($answers));
    app(UpdateChecker::class)->check($this->server, $record->refresh());
});
