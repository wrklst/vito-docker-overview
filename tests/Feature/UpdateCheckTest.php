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
 * Where the registries are asked for the digest of each image of the listing, and what Docker recorded for it.
 */
const DKO_MANIFESTS = [
    'ghcr.io/example/calendar:v4.20.3' => ['ghcr.io/v2/example/calendar/manifests/v4.20.3', DKO_CALENDAR_DIGEST],
    'postgres:18' => ['registry-1.docker.io/v2/library/postgres/manifests/18', DKO_POSTGRES_DIGEST],
    'redis:8-alpine' => ['registry-1.docker.io/v2/library/redis/manifests/8-alpine', DKO_REDIS_DIGEST],
    'example/helpdesk:v6.2.0-arm' => ['registry-1.docker.io/v2/example/helpdesk/manifests/v6.2.0-arm', DKO_HELPDESK_DIGEST],
    'ghcr.io/example/tracker:2.7.1' => ['ghcr.io/v2/example/tracker/manifests/2.7.1', DKO_CALENDAR_DIGEST],
];

/**
 * Registries that answer the question for a digest: with what Docker recorded, unless the test says otherwise.
 * An answer is a digest or a status. The array is read at the time of the request, so a test can change it.
 *
 * @param  array<string, string|int>  $answers  By image.
 */
function dkoRegistries(array &$answers = [], array $more = [], bool $quietTags = true): void
{
    $stubs = $more;

    foreach (DKO_MANIFESTS as $image => [$url, $recorded]) {
        $stubs[$url] = function () use (&$answers, $image, $recorded) {
            $answer = $answers[$image] ?? $recorded;

            return is_int($answer) ? Http::response('', $answer) : Http::response('', 200, ['Docker-Content-Digest' => $answer]);
        };
    }

    Http::fake($quietTags ? [...$stubs, 'hub.docker.com/*' => Http::response(['next' => null, 'results' => []]), 'ghcr.io/v2/*/tags/list*' => Http::response(['tags' => []])] : $stubs);
}

function dkoManifestRequests(): int
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/manifests/'))->count();
}

test('a newer image for the same tag is found by comparing the digest docker recorded with the one of the registry', function (): void {
    $answers = ['ghcr.io/example/calendar:v4.20.3' => DKO_NEWER_DIGEST];
    dkoRegistries($answers);
    $ssh = SSH::fake();

    $record = app(UpdateChecker::class)->check($this->server, dkoRecord($this->server))->refresh();

    expect($record->updates['ghcr.io/example/calendar:v4.20.3'])
        ->state->toBe(DockerServer::OUTDATED)
        ->local_digests->toBe([DKO_CALENDAR_DIGEST])
        ->remote_digest->toBe(DKO_NEWER_DIGEST)
        ->source->toBe('registry')
        ->and($record->updates['postgres:18']['state'])->toBe(DockerServer::CURRENT)
        ->and($record->updates['redis:8-alpine']['state'])->toBe(DockerServer::CURRENT)
        ->and($record->updates['example/helpdesk:v6.2.0-arm']['state'])->toBe(DockerServer::CURRENT)
        ->and($record->outdatedProjects())->toBe(['calendar' => ['ghcr.io/example/calendar:v4.20.3']])
        ->and($record->updates_checked_at)->not->toBeNull()
        // Vito got every answer itself, so the server was not asked at all.
        ->and($ssh->getExecutedCommands())->toBe([]);

    // The index is asked for first: for an image of several architectures its digest is the one docker records.
    Http::assertSent(fn (Request $request): bool => $request->method() === 'HEAD' && str_contains($request->url(), 'manifests/18')
        && str_starts_with($request->header('Accept')[0], 'application/vnd.oci.image.index.v1+json'));
});

test('the server is only asked about images the registry refuses vito, with buildx imagetools and never with a pull', function (): void {
    // A private image: the registry wants a sign-in, which the server has.
    $answers = ['example/helpdesk:v6.2.0-arm' => 401];
    dkoRegistries($answers);
    $record = dkoRecord($this->server);
    $ssh = SSH::fake(dkoDigests([DKO_NEWER_DIGEST]));

    $record = app(UpdateChecker::class)->check($this->server, $record)->refresh();

    expect($record->updates['example/helpdesk:v6.2.0-arm'])->state->toBe(DockerServer::OUTDATED)->source->toBe('server')->remote_digest->toBe(DKO_NEWER_DIGEST)
        ->and($ssh->getExecutedCommands())->toHaveCount(1);

    $ssh->assertExecutedContains('buildx imagetools inspect --raw "$3"');
    $ssh->assertExecutedContains("digest 0 'docker.io' 'example/helpdesk:v6.2.0-arm'");
    $ssh->assertNotExecutedContains("'redis:8-alpine'");
    $ssh->assertNotExecutedContains('imgproxy-local');
    $ssh->assertNotExecutedContains(' pull');

    $script = app(UpdateChecker::class)->script(['redis:8-alpine', 'redis:8; reboot', 'ghcr.io/example/calendar:v4.20.3']);
    $file = tempnam(sys_get_temp_dir(), 'dko');
    file_put_contents($file, 'set -e; '.$script);
    exec('bash -n '.escapeshellarg($file).' 2>&1', $lines, $status);
    unlink($file);

    expect($status)->toBe(0, implode("\n", $lines))
        ->and($script)->not->toContain('reboot')->toContain('digest 0 ')->toContain('digest 2 ')->not->toContain('digest 1 ');
});

test('the script that asks for digests runs against docker and gives an answer per image', function (): void {
    $stubs = dkoStubs();
    $checker = app(UpdateChecker::class);
    $run = dkoRun($checker->script(['redis:8-alpine', 'example/limited:1', 'example/limited:2', 'ghcr.io/example/local:1']), $stubs, ['DKO_NEEDS_ROOT' => '1']);
    $calls = $run['calls'];
    dkoCleanUp($stubs);

    $answers = array_map($checker->parseAnswer(...), array_slice(preg_split('/###dko:digest:\d+\n/', explode('###dko:end', $run['output'])[0]) ?: [], 1));

    expect($run['status'])->toBe(0, $run['output'])
        ->and($calls)->toContain('sudo -n docker buildx imagetools inspect --raw redis:8-alpine')
        // The digest is the checksum of the manifest as the registry stores it.
        ->and($answers[0])->toBe(['digest' => 'sha256:'.hash('sha256', '{"schemaVersion":2,"mediaType":"application/vnd.oci.image.index.v1+json","manifests":[]}'), 'kind' => null, 'reason' => null])
        ->and($answers[1]['kind'])->toBe('rate_limited')
        // A registry that limits requests is not asked a second time in the same run.
        ->and($answers[2]['kind'])->toBe('rate_limited')
        ->and(substr_count($calls, "\ndocker buildx imagetools inspect --raw example/limited"))->toBe(1)
        ->and($answers[3]['kind'])->toBe('denied');
});

test('newer version tags of the same kind are shown as information, from docker hub and from other registries', function (): void {
    $answers = [];
    dkoRegistries($answers, [
        'hub.docker.com/v2/repositories/library/postgres/tags*' => Http::response(['next' => null, 'results' => [['name' => 'latest'], ['name' => '19'], ['name' => '18'], ['name' => '18.1'], ['name' => '19-alpine'], ['name' => '17']]]),
        'hub.docker.com/v2/repositories/library/redis/tags*' => Http::response(['next' => null, 'results' => [['name' => '8-alpine'], ['name' => '9-alpine'], ['name' => '9'], ['name' => '8.2-alpine']]]),
        'hub.docker.com/v2/repositories/example/helpdesk/tags*' => Http::response(['next' => null, 'results' => [['name' => 'v6.2.0-arm'], ['name' => 'v6.2.0']]]),
        // A registry that wants a token, and hands one out to anyone.
        'ghcr.io/token*' => Http::response(['token' => 'anonymous-token']),
        'ghcr.io/v2/example/calendar/tags/list*' => fn (Request $request) => $request->hasHeader('Authorization', 'Bearer anonymous-token')
            ? Http::response(['name' => 'example/calendar', 'tags' => ['v4.19.0', 'v4.20.3', 'v4.20.5', 'v4.21.0', 'v4.21.0-rc1', 'latest', 'sha-3f2a1bc']])
            : Http::response(['errors' => [['code' => 'UNAUTHORIZED']]], 401, ['WWW-Authenticate' => 'Bearer realm="https://ghcr.io/token",service="ghcr.io",scope="repository:example/calendar:pull"']),
        'ghcr.io/v2/example/tracker/tags/list*' => Http::response(['tags' => ['2.7.1']]),
    ], quietTags: false);
    SSH::fake();

    $record = app(UpdateChecker::class)->check($this->server, dkoRecord($this->server))->refresh();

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

test('an image docker recorded no registry for is a local image and nobody is asked about it', function (): void {
    $answers = [];
    dkoRegistries($answers);
    $ssh = SSH::fake();

    $record = app(UpdateChecker::class)->check($this->server, dkoRecord($this->server))->refresh();

    expect($record->updates['imgproxy-local:latest'])->state->toBe(DockerServer::LOCAL)->remote_digest->toBeNull()->newest->toBeNull()
        ->and($ssh->getExecutedCommands())->toBe([]);

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'imgproxy'));

    $this->get(Urls::index())->assertOk()->assertSee('Local image')->assertSee('imgproxy, built here')->assertSee('Built or loaded on the server');
});

test('an image named by digest is pinned, and one no registry knows is local even though docker recorded a digest for it', function (): void {
    // With the containerd image store an image built or tagged on the server has a digest, too. Whether it is
    // a local one is what the registry says, and then the server.
    Http::fake([
        'registry-1.docker.io/v2/example/built-here/manifests/*' => Http::response('', 401),
        'hub.docker.com/*' => Http::response(['next' => null, 'results' => []], 404),
    ]);
    $pinned = 'redis@'.DKO_REDIS_DIGEST;
    $record = dkoRecord($this->server, [], [
        'containers' => [dkoContainer('cache', $pinned), dkoContainer('copy', 'example/built-here:1.0.0')],
        'images' => [dkoImage($pinned, ['redis@'.DKO_REDIS_DIGEST]), dkoImage('example/built-here:1.0.0', ['example/built-here@'.DKO_HELPDESK_DIGEST])],
        'ps' => [],
    ]);
    $ssh = SSH::fake(dkoDigests([DKO_REAL_SERVER_DENIED]));

    $record = app(UpdateChecker::class)->check($this->server, $record)->refresh();

    expect($record->updates[$pinned]['state'])->toBe(DockerServer::PINNED)
        ->and($record->updates['example/built-here:1.0.0'])->state->toBe(DockerServer::LOCAL)
        ->and($record->updates['example/built-here:1.0.0']['reason'])->toContain('No registry has this image under that name')
        ->and($ssh->getExecutedCommands())->toHaveCount(1);

    $ssh->assertNotExecutedContains(DKO_REDIS_DIGEST);
});

test('vito asks the registry with the token the registry hands out to anyone', function (): void {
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
        // The registry does not know it and the server has nothing to ask with: nobody has this image.
        ->and($record->updates['example/helpdesk:v6.2.0-arm'])->state->toBe(DockerServer::LOCAL)
        // A registry that limits requests says nothing about the image.
        ->and($record->updates['ghcr.io/example/tracker:2.7.1'])->state->toBe(DockerServer::UNKNOWN)
        ->and($record->updates['ghcr.io/example/tracker:2.7.1']['reason'])->toContain('limits requests');
});

test('registries that fail or limit requests leave the state unknown with the reason, are not asked again, and the page still opens', function (): void {
    $unanswered = 0;
    Http::fake([
        'hub.docker.com/*' => Http::response(['message' => 'Too Many Requests'], 429),
        'registry-1.docker.io/*' => Http::response('', 429, ['Retry-After' => '1200']),
        'ghcr.io/*' => function () use (&$unanswered) {
            $unanswered++;

            throw new ConnectionException('cURL error 28: Operation timed out');
        },
    ]);
    $ssh = SSH::fake();

    $record = app(UpdateChecker::class)->check($this->server, dkoRecord($this->server))->refresh();

    expect($record->updates['postgres:18'])->state->toBe(DockerServer::UNKNOWN)
        ->and($record->updates['postgres:18']['reason'])->toContain('limits requests')
        ->and($record->updates['redis:8-alpine']['reason'])->toContain('limits requests')
        ->and($record->updates['postgres:18']['tags_reason'])->toContain('limits requests')
        ->and($record->updates['ghcr.io/example/calendar:v4.20.3'])->state->toBe(DockerServer::UNKNOWN)
        ->and($record->updates['ghcr.io/example/calendar:v4.20.3']['reason'])->toContain('did not answer Vito in time')
        // Neither answer means that the image is unknown to the registry, so the server is not sent to ask as well.
        ->and($ssh->getExecutedCommands())->toBe([])
        // One request each told enough: three images of Docker Hub and two of the other registry were not asked one by one.
        ->and(Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'registry-1.docker.io'))->count())->toBe(1)
        ->and($unanswered)->toBe(1);

    $this->get(Urls::index())->assertOk()->assertSee('Unknown')->assertSee('limits requests');

    // The registry is left alone in the next check as well, until the time it named.
    app(UpdateChecker::class)->check($this->server, $record);
    expect(Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'registry-1.docker.io'))->count())->toBe(1);

    $this->travel(21)->minutes();
    app(UpdateChecker::class)->check($this->server, $record->refresh());
    expect(Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'registry-1.docker.io'))->count())->toBe(2);
});

test('what was known about an image stays when its registry limits requests', function (): void {
    $answers = ['postgres:18' => DKO_NEWER_DIGEST];
    dkoRegistries($answers);
    SSH::fake();
    $record = app(UpdateChecker::class)->check($this->server, dkoRecord($this->server))->refresh();

    expect($record->updates['postgres:18']['state'])->toBe(DockerServer::OUTDATED);

    $answers = ['postgres:18' => 429, 'redis:8-alpine' => 429, 'example/helpdesk:v6.2.0-arm' => 429];
    $record = app(UpdateChecker::class)->check($this->server, $record)->refresh();

    expect($record->updates['postgres:18'])->state->toBe(DockerServer::OUTDATED)->remote_digest->toBe(DKO_NEWER_DIGEST)
        ->and($record->updates['postgres:18']['reason'])->toContain('As of ')->toContain('limits requests')
        ->and($record->updates['redis:8-alpine']['state'])->toBe(DockerServer::CURRENT);
});

test('a server that cannot be reached for the question leaves the image unknown instead of failing', function (): void {
    $answers = ['postgres:18' => 401];
    dkoRegistries($answers);
    $record = dkoRecord($this->server);
    SSH::fake()->execWillFail();

    $record = app(UpdateChecker::class)->check($this->server, $record)->refresh();

    expect($record->updates['postgres:18'])->state->toBe(DockerServer::UNKNOWN)
        ->and($record->updates['postgres:18']['reason'])->toContain('The server could not be asked')
        ->and($record->updates['redis:8-alpine']['state'])->toBe(DockerServer::CURRENT);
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
    SSH::fake(dkoDigests([DKO_REDIS_DIGEST, DKO_REDIS_DIGEST, DKO_NEWER_DIGEST]));
    $record = app(UpdateChecker::class)->check($this->server, $record)->refresh();

    expect($record->updates['localhost:5000/team/app:1.2.0']['state'])->toBe(DockerServer::CURRENT)
        ->and($record->updates['10.0.0.5:5000/team/app:1.2.0']['state'])->toBe(DockerServer::OUTDATED);

    config(['docker-overview.registry_lookups' => false]);
    $other = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id]);
    SSH::fake(dkoDigests(array_fill(0, 5, '')));
    $public = app(UpdateChecker::class)->check($other, dkoRecord($other))->refresh();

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
    // Refused by the registry, and the server has nothing to ask with: for Vito nobody has this image.
    expect($record->updates['registry.example.com/team/app:1.2.0'])->state->toBe(DockerServer::LOCAL)
        ->and($record->updates['registry.example.com/team/app:1.2.0']['reason'])->toContain('private and the server is not signed in');
});

test('two containers of the same name that run different images are outdated, whichever the registry has', function (): void {
    Http::fake([
        'registry-1.docker.io/v2/library/redis/manifests/8-alpine' => Http::response('', 200, ['Docker-Content-Digest' => DKO_NEWER_DIGEST]),
        'hub.docker.com/*' => Http::response(['next' => null, 'results' => []]),
    ]);
    $record = dkoRecord($this->server, [], [
        'containers' => [dkoContainer('web-1', 'redis:8-alpine'), dkoContainer('web-2', 'redis:8-alpine', ['image_id' => 'the image before the pull'])],
        'images' => [dkoImage('redis:8-alpine', ['redis@'.DKO_NEWER_DIGEST]), dkoImage('<none>', ['redis@'.DKO_REDIS_DIGEST], id: 'the image before the pull')],
        'ps' => [],
    ]);
    SSH::fake();

    expect(app(UpdateChecker::class)->check($this->server, $record)->refresh()->updates['redis:8-alpine']['state'])->toBe(DockerServer::OUTDATED);
});

test('the scheduled check lists the containers every time and asks the registries at most once a day', function (): void {
    $answers = ['postgres:18' => DKO_NEWER_DIGEST];
    dkoRegistries($answers);
    $run = function (bool $asked = false): void {
        SSH::fake(dkoListing());
        (new InspectServerJob($this->server->id, $asked))->handle(app(ServerInspector::class), app(UpdateChecker::class));
    };

    $run();
    $first = DockerServer::query()->where('server_id', $this->server->id)->sole();
    expect($first->status)->toBe(DockerServer::CHECKED)->and($first->updates_checked_at)->not->toBeNull()->and(dkoManifestRequests())->toBe(5);

    $this->travel(2)->hours();
    $run();

    $second = DockerServer::query()->where('server_id', $this->server->id)->sole();
    expect(dkoManifestRequests())->toBe(5)
        ->and($second->updates_checked_at->eq($first->updates_checked_at))->toBeTrue()
        ->and($second->checked_at->gt($first->checked_at))->toBeTrue()
        // What the registries said is kept with the listing.
        ->and($second->updates['postgres:18']['state'])->toBe(DockerServer::OUTDATED);

    // Asked for by hand, the registries are asked whatever the age of their answer.
    $run(asked: true);
    expect(dkoManifestRequests())->toBe(10);

    // And after a day by the schedule again.
    $this->travel(24)->hours();
    $run();
    expect(dkoManifestRequests())->toBe(15);
});

test('the project is notified about images that became outdated since the last check, but not at the first check', function (): void {
    $answers = ['ghcr.io/example/calendar:v4.20.3' => DKO_NEWER_DIGEST];
    dkoRegistries($answers);
    SSH::fake();
    Notifier::shouldReceive('send')->once()->withArgs(fn ($server, $notification): bool => $server->is($this->server)
        && str_contains($notification->rawText(), 'postgres:18')
        && ! str_contains($notification->rawText(), 'calendar'));

    $record = dkoRecord($this->server);
    app(UpdateChecker::class)->check($this->server, $record);

    $answers['postgres:18'] = DKO_NEWER_DIGEST;
    app(UpdateChecker::class)->check($this->server, $record->refresh());
});

test('a public name that leads to an address inside a network is not asked', function (): void {
    Http::fake();
    $record = dkoRecord($this->server, [], [
        'containers' => [dkoContainer('one', 'inside.example.com/team/app:1.2.0')],
        'images' => [dkoImage('inside.example.com/team/app:1.2.0', ['inside.example.com/team/app@'.DKO_REDIS_DIGEST])],
        'ps' => [],
    ]);
    SSH::fake("###dko:no_buildx\n###dko:end\n");

    $record = app(UpdateChecker::class)->check($this->server, $record)->refresh();

    Http::assertNothingSent();
    expect($record->updates['inside.example.com/team/app:1.2.0'])->state->toBe(DockerServer::UNKNOWN)
        ->and($record->updates['inside.example.com/team/app:1.2.0']['reason'])->toContain('leads to an address that is not public');
});
