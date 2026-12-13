<?php

use App\Facades\SSH;
use App\Models\ServerLog;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Control\Shell;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Inspector\ServerInspector;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Plugin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require_once __DIR__.'/../fixtures.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    SchemaManager::forget();
    $plugin = new Plugin;
    $plugin->install();
    $plugin->boot();
});

test('containers are read with their compose project, image, state, ports and use of cpu and memory', function (): void {
    $attributes = (new ServerInspector)->parse(dkoListing());
    $containers = collect($attributes['containers'])->keyBy('name');

    expect($attributes)
        ->status->toBe(DockerServer::CHECKED)
        ->docker_version->toBe('27.3.1')
        ->compose_version->toBe('2.29.7')
        ->via->toBe('user')
        ->and($containers)->toHaveCount(7)
        ->and($containers['calendar-app-1'])
        ->project->toBe('calendar')
        ->service->toBe('app')
        ->working_dir->toBe('/srv/calendar')
        ->config_files->toBe(['/srv/calendar/docker-compose.yml'])
        ->image->toBe('ghcr.io/example/calendar:v4.20.3')
        ->version_label->toBe('4.20.3')
        ->state->toBe('running')
        ->health->toBe('healthy')
        ->started_at->toBe('2026-12-10T06:00:00Z')
        ->finished_at->toBeNull()
        ->restart_policy->toBe('unless-stopped')
        // Published on localhost; the port that is only exposed inside Docker is left out.
        ->ports->toBe(['127.0.0.1:3000→3000/tcp'])
        ->cpu->toBe('0.42%')
        ->memory->toBe('312.5MiB')
        ->memory_percent->toBe('4.03%')
        ->and($containers['calendar-redis-1']['restart_count'])->toBe(2)
        // Published for IPv4 and IPv6 on every address: one entry.
        ->and($containers['helpdesk-rails-1']['ports'])->toBe(['8080→3000/tcp'])
        ->and($containers['helpdesk-rails-1']['config_files'])->toBe(['/srv/helpdesk/compose.yml', '/srv/helpdesk/compose.override.yml'])
        ->and($containers['helpdesk-sidekiq-1'])->state->toBe('exited')->exit_code->toBe(1)->cpu->toBeNull()->finished_at->toBe('2026-12-12T09:30:00Z')
        ->and($containers['imgproxy'])->project->toBeNull()->restart_policy->toBe('always');
});

test('containers are grouped by compose project, with those outside compose in a group of their own at the end', function (): void {
    $record = new DockerServer((new ServerInspector)->parse(dkoListing()));
    $groups = $record->groups();

    expect(array_keys($groups))->toBe(['calendar', 'helpdesk', ''])
        ->and(array_column($groups['calendar']['containers'], 'name'))->toBe(['calendar-app-1', 'calendar-db-1', 'calendar-redis-1'])
        ->and($groups['helpdesk']['config_files'])->toBe(['/srv/helpdesk/compose.yml', '/srv/helpdesk/compose.override.yml'])
        ->and($groups['']['project'])->toBeNull()
        ->and(array_column($groups['']['containers'], 'name'))->toBe(['imgproxy', 'tracker'])
        ->and($record->canUpdate('calendar'))->toBeTrue()
        ->and($record->canUpdate(''))->toBeFalse();
});

test('a container that ended with an error or is unhealthy needs a look, one that was stopped does not', function (): void {
    $record = new DockerServer((new ServerInspector)->parse(dkoListing()));

    expect(array_column($record->problems(), 'name'))->toBe(['helpdesk-sidekiq-1'])
        ->and(DockerServer::hasProblem(['state' => 'running', 'health' => 'unhealthy']))->toBeTrue()
        ->and(DockerServer::hasProblem(['state' => 'restarting']))->toBeTrue()
        ->and(DockerServer::hasProblem(['state' => 'exited', 'exit_code' => 137, 'oom_killed' => true]))->toBeTrue()
        ->and(DockerServer::hasProblem(['state' => 'exited', 'exit_code' => 143]))->toBeFalse()
        ->and(DockerServer::hasProblem(['state' => 'running', 'health' => 'healthy']))->toBeFalse();
});

test('images are kept with their digests, their date and what they say about themselves', function (): void {
    $attributes = (new ServerInspector)->parse(dkoListing());
    $image = $attributes['images']['sha256:'.dkoId('ghcr.io/example/calendar:v4.20.3')];

    expect($image)
        ->repo_digests->toBe(['ghcr.io/example/calendar@'.DKO_CALENDAR_DIGEST])
        ->created_at->toBe('2026-10-20T12:00:00Z')
        ->platform->toBe('linux/arm64')
        // Only the labels of the Open Container Initiative are kept.
        ->labels->toBe(['org.opencontainers.image.version' => '4.20.3', 'org.opencontainers.image.source' => 'https://example.test/calendar'])
        ->and($attributes['images']['sha256:'.dkoId('imgproxy-local:latest')]['repo_digests'])->toBe([])
        ->and($attributes['disk'][0])->toBe(['type' => 'Images', 'count' => '9', 'active' => '6', 'size' => '5.9GB', 'reclaimable' => '1.2GB (20%)'])
        ->and($attributes['disk'])->toHaveCount(4);
});

test('a container docker inspect did not answer for is taken from docker ps', function (): void {
    $parts = dkoServerParts();
    $attributes = (new ServerInspector)->parse(dkoListing(['containers' => array_slice($parts['containers'], 1, 2)]));
    $containers = collect($attributes['containers'])->keyBy('name');

    expect($containers->keys()->all())->toBe(['calendar-app-1', 'calendar-db-1', 'calendar-redis-1', 'helpdesk-sidekiq-1'])
        ->and($containers['calendar-app-1'])->project->toBe('calendar')->service->toBe('app')->health->toBe('healthy')->ports->toBe(['127.0.0.1:3000->3000/tcp'])
        ->and($containers['helpdesk-sidekiq-1'])->state->toBe('exited')->exit_code->toBe(1);
});

test('a server without docker is recognised as such, and is not a failure', function (): void {
    expect((new ServerInspector)->parse("###dko:no_docker\n###dko:end\n"))
        ->status->toBe(DockerServer::NO_DOCKER)
        ->error->toBeNull()
        ->containers->toBe([]);
});

test('docker that cannot be reached or a listing that was cut off counts as a failed check', function (string $output, string $reason): void {
    $attributes = (new ServerInspector)->parse($output);

    expect($attributes['status'])->toBe(DockerServer::FAILED)->and($attributes['error'])->toContain($reason);
})->with([
    'neither the user nor sudo, as a real host said it' => ["###dko:no_access\npermission denied while trying to connect to the docker API at unix:///var/run/docker.sock\nsudo: a password is required\n###dko:end\n", 'sudo: a password is required'],
    'cut off' => ["###dko:via\nuser\n###dko:version\n27.3.1\n###dko:compose\n", 'cut off'],
    'no version' => ["###dko:via\nuser\n###dko:version\n\n###dko:end\n", 'did not report its version'],
]);

test('a server without the compose plugin and without containers is listed empty', function (): void {
    $attributes = (new ServerInspector)->parse(dkoListing(['containers' => [], 'images' => [], 'stats' => [], 'ps' => []], compose: ''));

    expect($attributes)->status->toBe(DockerServer::CHECKED)->compose_version->toBeNull()->containers->toBe([]);
});

test('names that could not be put into a command never enter the listing', function (): void {
    $attributes = (new ServerInspector)->parse(dkoListing([
        'containers' => [
            dkoContainer('fine', 'redis:8-alpine', ['project' => 'bad; rm -rf /', 'working_dir' => '/srv/$(reboot)']),
            [...dkoContainer('evil', 'redis:8-alpine'), 'Name' => '/evil;reboot'],
            dkoContainer('quoted', 'redis:8-alpine', ['project' => 'shop', 'working_dir' => "/srv/it's", 'config_files' => "/srv/it's/compose.yml,/srv/ok/compose.yml"]),
        ],
        'ps' => [],
    ]));

    expect(array_column($attributes['containers'], 'name'))->toBe(['fine', 'quoted'])
        // A project of such a name is not offered as a project.
        ->and($attributes['containers'][0])->project->toBeNull()->working_dir->toBeNull()
        // Without a usable directory the files are not used either.
        ->and($attributes['containers'][1])->project->toBe('shop')->working_dir->toBeNull()->config_files->toBe([]);
});

test('only names docker itself allows count as names', function (string $name, bool $valid): void {
    expect(Shell::validName($name))->toBe($valid);
})->with([
    ['calendar-app-1', true],
    ['my_app.v2', true],
    ['a', true],
    ['', false],
    ['-rf', false],
    ['.hidden', false],
    ['app;reboot', false],
    ['app name', false],
    ['$(id)', false],
    ['`id`', false],
    ["app\nrm", false],
    ['app/../x', false],
    ["app'", false],
    [str_repeat('a', 129), false],
]);

test('the listing only reads and its script is valid', function (): void {
    $script = (new ServerInspector)->script();
    $file = tempnam(sys_get_temp_dir(), 'dko');
    file_put_contents($file, 'set -e; '.$script);
    exec('bash -n '.escapeshellarg($file).' 2>&1', $lines, $status);
    unlink($file);

    expect($status)->toBe(0, implode("\n", $lines))
        ->and($script)
        ->toContain('sudo -n docker')
        ->toContain('ask containers dk inspect $IDS')
        ->toContain('ask images dk image inspect $IMAGES')
        ->toContain('stats --no-stream')
        ->toContain('system df')
        // Fields are picked in PHP. A template on the server fails for every object that lacks one of its keys.
        ->not->toContain('{{json .Config')
        ->not->toContain('.State.Health')
        ->not->toContain(' rm ')
        ->not->toContain('prune')
        ->not->toContain(' pull')
        ->not->toContain(' down');
});

test('the listing of a real host is read: docker 29 with the containerd image store, as its script printed it', function (): void {
    $attributes = (new ServerInspector)->parse(dkoReal()['raw']);
    $containers = collect($attributes['containers'])->keyBy('name');

    expect($attributes)
        ->status->toBe(DockerServer::CHECKED)
        ->error->toBeNull()
        ->warnings->toBe([])
        ->docker_version->toBe('29.10.2')
        ->compose_version->toBe('5.8.1')
        ->via->toBe('sudo')
        ->and($containers->keys()->all())->toBe(['envproj-cache-1', 'failed-job', 'oldtag-web-1', 'pinned', 'stack-postgres-1', 'stack-web-1', 'sws'])
        // The container the first version lost: no health check, no published port, an image without labels.
        ->and($containers['stack-postgres-1'])
        ->image->toBe('postgres:16-alpine')
        ->image_id->toBe('sha256:38fc304aa5b136f221507ef048367b45c83eb46f171b72bb944de128966a79d6')
        ->project->toBe('stack')
        ->service->toBe('postgres')
        ->state->toBe('running')
        ->health->toBeNull()
        ->restart_policy->toBe('always')
        ->ports->toBe([])
        ->started_at->not->toBeNull()
        ->cpu->not->toBeNull()
        ->and($containers['stack-web-1'])
        ->image->toBe('desk-custom:v1')
        ->health->toBe('healthy')
        ->ports->toBe(['127.0.0.1:3003→80/tcp'])
        ->working_dir->toBe('/home/deskexample/desk.example/stack')
        ->config_files->toBe(['/home/deskexample/desk.example/stack/docker-compose.yml'])
        // A project that was started with --env-file: compose records the file.
        ->and($containers['envproj-cache-1'])
        ->project->toBe('envproj')
        ->config_files->toBe(['/home/vito/dko-test/envproj/compose.yaml'])
        ->env_files->toBe(['/home/vito/dko-test/envproj/custom.env'])
        ->and($containers['failed-job'])->state->toBe('exited')->exit_code->toBe(3)->project->toBeNull()->restart_policy->toBe('no')->cpu->toBeNull()
        ->and($containers['pinned']['image'])->toBe('redis@sha256:8ee762cfc4d740ebe5f1371b108487a129cf5fd68b40156d183fc17f0ae512dc')
        ->and($containers['sws'])->version_label->toBe('2.33.0')->ports->toBe(['127.0.0.1:3011→80/tcp'])
        ->and(array_column(DockerServer::make($attributes)->problems(), 'name'))->toBe(['failed-job'])
        ->and($attributes['images'])->toHaveCount(5)
        // With the containerd image store an image that was built on the server has a digest, too.
        ->and($attributes['images']['sha256:69f6b52920d800bbf368d7d2c9e51d3505b21be328a065f086fbafe046ce33dc'])
        ->repo_tags->toBe(['desk-custom:v1'])
        ->repo_digests->toBe(['desk-custom@sha256:69f6b52920d800bbf368d7d2c9e51d3505b21be328a065f086fbafe046ce33dc'])
        ->labels->toBe([])
        ->platform->toBe('linux/arm64')
        ->and($attributes['images']['sha256:04def7ef00cfb0dd7fb869e68a76140ce79cc607f0d5773b873c8d69d4f6fdbf']['labels'])->toHaveKey('org.opencontainers.image.version', '2.33.0')
        ->and(array_column($attributes['disk'], 'type'))->toBe(['Images', 'Containers', 'Local Volumes', 'Build Cache']);
});

test('nothing that can hold a secret is kept: not the environment, not the command line, not a label someone put a token in', function (): void {
    $real = dkoReal();

    // The real listing holds the environment of every container, with the password of the database.
    expect($real['raw'])->toContain('POSTGRES_PASSWORD=planted-postgres-password-456')->toContain('APP_SECRET=planted-env-secret-123');

    $containers = $real['containers'];
    $containers[0]['Config']['Cmd'] = ['server', '--token=planted-cmd-secret-789'];
    $containers[0]['Args'] = ['--token=planted-cmd-secret-789'];
    $containers[0]['Config']['Entrypoint'] = ['/run.sh', '--password', 'planted-entrypoint-secret'];
    $containers[0]['Config']['Labels']['API_TOKEN'] = 'planted-label-secret-000';
    $containers[0]['Config']['Labels']['org.opencontainers.image.secret'] = 'planted-label-secret-111';
    $containers[0]['Config']['Labels']['traefik.http.middlewares.auth.basicauth.users'] = 'admin:planted-label-secret-222';
    $containers[0]['HostConfig']['Binds'] = ['/srv/planted-secret-path:/data'];
    $images = $real['images'];
    $images[0]['Config']['Env'] = ['BUILD_TOKEN=planted-image-secret-333'];
    $images[0]['Config']['Labels'] = ['org.opencontainers.image.version' => '1.0', 'DEPLOY_KEY' => 'planted-image-secret-444', 'org.opencontainers.image.token' => 'planted-image-secret-555'];

    $attributes = (new ServerInspector)->parse(dkoListing(['containers' => $containers, 'images' => $images, 'ps' => $real['ps'], 'stats' => $real['stats']]));
    $record = DockerServer::query()->create(['server_id' => $this->server->id, ...$attributes, 'checked_at' => now()]);
    $stored = json_encode(DB::table($record->getTable())->get());

    expect($attributes['status'])->toBe(DockerServer::CHECKED)
        ->and($attributes['containers'])->toHaveCount(7)
        ->and($stored)->toContain('stack-postgres-1')
        ->not->toContain('planted')
        ->not->toContain('POSTGRES_PASSWORD')
        ->not->toContain('APP_SECRET')
        ->not->toContain('API_TOKEN')
        ->not->toContain('PG_SHA256')
        ->not->toContain('basicauth')
        // What an image says about itself in the labels meant for that is kept.
        ->toContain('org.opencontainers.image.version');
});

test('a check writes nothing to the logs of the server and keeps no secret, whatever docker printed', function (): void {
    SSH::fake(dkoReal()['raw']);

    $record = (new ServerInspector)->inspect($this->server);

    expect($record->status)->toBe(DockerServer::CHECKED)
        ->and(ServerLog::query()->count())->toBe(0)
        ->and(json_encode(DB::table($record->getTable())->get()))->not->toContain('planted')->not->toContain('PASSWORD');
});

test('a docker command that fails is shown with what it said, never as half a listing', function (string $section, string $said, string $expected): void {
    $attributes = (new ServerInspector)->parse(dkoListing(errors: [$section => $said]));

    expect($attributes)
        ->status->toBe(DockerServer::FAILED)
        ->containers->toBe([])
        ->and($attributes['error'])->toContain('could not be read')->toContain($expected);
})->with([
    'inspect, as on docker 29 with a template' => ['containers', 'template parsing error: template: :1:363: executing "" at <.State.Health>: map has no entry for key "Health"', 'map has no entry for key "Health"'],
    'image inspect' => ['images', 'Error response from daemon: No such image: sha256:38fc', 'No such image'],
    'ps' => ['ps', 'Cannot connect to the Docker daemon at unix:///var/run/docker.sock. Is the docker daemon running?', 'Is the docker daemon running?'],
    'version' => ['version', 'Error response from daemon: client version 1.57 is too new', 'client version 1.57 is too new'],
]);

test('what is only nice to have and fails is said next to the listing', function (): void {
    $attributes = (new ServerInspector)->parse(dkoListing(['stats' => []], errors: ['stats' => 'no answer within the time limit', 'df' => 'Error response from daemon: a disk usage operation is already running']));

    expect($attributes)->status->toBe(DockerServer::CHECKED)
        ->and($attributes['containers'])->toHaveCount(7)
        ->and($attributes['warnings'])->toBe([
            'CPU and memory could not be read: no answer within the time limit',
            'The use of the disk could not be read: Error response from daemon: a disk usage operation is already running',
        ]);
});

test('an answer that was cut off is a failed check that says so, also inside the json of docker inspect', function (): void {
    $listing = dkoListing();
    $inside = substr($listing, 0, strpos($listing, '###dko:images') - 400)."\n###dko:images\n[]\n###dko:stats\n###dko:df\n###dko:end\n";

    expect((new ServerInspector)->parse(substr($listing, 0, 9000)))->status->toBe(DockerServer::FAILED)
        ->and((new ServerInspector)->parse(substr($listing, 0, 9000))['error'])->toContain('cut off')->toContain('9,000 bytes')
        ->and((new ServerInspector)->parse($inside))->status->toBe(DockerServer::FAILED)
        ->and((new ServerInspector)->parse($inside)['error'])->toContain('not complete JSON');
});

test('a server with hundreds of containers is read in one piece', function (): void {
    $containers = [];
    $stats = [];

    for ($number = 1; $number <= 400; $number++) {
        $containers[] = dkoContainer("worker-{$number}", 'redis:8-alpine', ['project' => 'project-'.($number % 20), 'service' => "worker-{$number}"]);
        $stats[] = dkoStats("worker-{$number}", '0.10%', '10MiB', '0.1%');
    }

    $listing = dkoListing(['containers' => $containers, 'images' => [dkoImage('redis:8-alpine', ['redis@'.DKO_REDIS_DIGEST])], 'stats' => $stats, 'ps' => []]);
    $started = microtime(true);
    $attributes = (new ServerInspector)->parse($listing);

    expect(strlen($listing))->toBeGreaterThan(3_000_000)
        ->and($attributes)->status->toBe(DockerServer::CHECKED)
        ->and($attributes['containers'])->toHaveCount(400)
        ->and($attributes['containers'][399]['cpu'])->toBe('0.10%')
        ->and(microtime(true) - $started)->toBeLessThan(5.0)
        // What is kept of it is small.
        ->and(strlen(json_encode($attributes['containers'])))->toBeLessThan(400_000);
});

test('docker is asked as the ssh user where that works', function (): void {
    $stubs = dkoStubs();
    $run = dkoRun((new ServerInspector)->script(), $stubs);
    $attributes = (new ServerInspector)->parse($run['output']);
    dkoCleanUp($stubs);

    expect($run['status'])->toBe(0, $run['output'])
        ->and($run['calls'])->not->toContain('sudo')
        ->and($attributes)->status->toBe(DockerServer::CHECKED)->via->toBe('user')->docker_version->toBe('27.3.1')->compose_version->toBe('2.29.7')
        ->and($attributes['containers'])->toHaveCount(7)
        ->and(collect($attributes['containers'])->firstWhere('name', 'calendar-app-1'))->cpu->toBe('0.42%')->project->toBe('calendar')
        ->and($attributes['images'])->toHaveCount(6);
});

test('where the ssh user may not talk to docker, sudo without a password is used', function (): void {
    $stubs = dkoStubs();
    $run = dkoRun((new ServerInspector)->script(), $stubs, ['DKO_NEEDS_ROOT' => '1']);
    $attributes = (new ServerInspector)->parse($run['output']);
    dkoCleanUp($stubs);

    expect($run['status'])->toBe(0, $run['output'])
        ->and($run['calls'])->toContain('sudo -n docker ps -a')
        ->and($attributes)->status->toBe(DockerServer::CHECKED)->via->toBe('sudo')
        ->and($attributes['containers'])->toHaveCount(7);
});

test('where neither works the server says so instead of failing', function (): void {
    $stubs = dkoStubs();
    $run = dkoRun((new ServerInspector)->script(), $stubs, ['DKO_NEEDS_ROOT' => '1', 'DKO_NO_SUDO' => '1']);
    $attributes = (new ServerInspector)->parse($run['output']);
    dkoCleanUp($stubs);

    expect($run['status'])->toBe(0, $run['output'])
        ->and($attributes)->status->toBe(DockerServer::FAILED)
        ->and($attributes['error'])->toContain('sudo -n docker');
});

test('a server without a docker command ends the script as a server without docker', function (): void {
    $stubs = dkoStubs();
    $run = dkoRun((new ServerInspector)->script(), $stubs, withDocker: false);
    dkoCleanUp($stubs);

    expect($run['status'])->toBe(0, $run['output'])
        ->and($run['calls'])->toBe('')
        ->and((new ServerInspector)->parse($run['output'])['status'])->toBe(DockerServer::NO_DOCKER);
});

test('when docker inspect fails on the server the listing says what docker said', function (): void {
    $stubs = dkoStubs();
    $run = dkoRun((new ServerInspector)->script(), $stubs, ['DKO_FAILS' => 'inspect']);
    $attributes = (new ServerInspector)->parse($run['output']);
    dkoCleanUp($stubs);

    expect($run['status'])->toBe(0, $run['output'])
        ->and($attributes['status'])->toBe(DockerServer::FAILED)
        ->and($attributes['error'])->toContain('"docker inspect" failed')->toContain('No such object');
});

test('when docker stats fails on the server the containers are still listed, with a note', function (): void {
    $stubs = dkoStubs();
    $run = dkoRun((new ServerInspector)->script(), $stubs, ['DKO_FAILS' => 'stats']);
    $attributes = (new ServerInspector)->parse($run['output']);
    dkoCleanUp($stubs);

    expect($attributes['status'])->toBe(DockerServer::CHECKED)
        ->and($attributes['containers'])->toHaveCount(7)
        ->and($attributes['warnings'])->toBe(['CPU and memory could not be read: Error response from daemon: stats are not available']);
});

test('the environment of containers, where passwords live, is not in what is kept of a listing', function (): void {
    $real = dkoReal();

    // The real listing holds the password of a database, as docker inspect prints the environment.
    expect($real['raw'])->toContain('POSTGRES_PASSWORD=');

    $password = (string) collect($real['containers'])->flatMap(fn (array $container): array => (array) data_get($container, 'Config.Env', []))
        ->first(fn (string $entry): bool => str_starts_with($entry, 'POSTGRES_PASSWORD='));
    $kept = json_encode((new ServerInspector)->parse($real['raw']), JSON_THROW_ON_ERROR);

    expect($password)->not->toBe('')
        ->and($kept)->not->toContain('POSTGRES_PASSWORD')->not->toContain($password)->not->toContain('"Env"')->not->toContain('"Cmd"')->not->toContain('Entrypoint');
});
