<?php

use App\Vito\Plugins\Wrklst\VitoDockerOverview\Control\Shell;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Inspector\ServerInspector;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Plugin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

require_once __DIR__.'/../fixtures.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    (new Plugin)->boot();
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
    'neither the user nor sudo' => ["###dko:no_access\n###dko:end\n", 'neither the SSH user nor sudo'],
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
            str_replace('"/evil"', '"/evil;reboot"', dkoContainer('evil', 'redis:8-alpine')),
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

test('the listing only reads, asks docker for chosen fields and never for the environment of a container', function (): void {
    $script = (new ServerInspector)->script();
    $file = tempnam(sys_get_temp_dir(), 'dko');
    file_put_contents($file, 'set -e; '.$script);
    exec('bash -n '.escapeshellarg($file).' 2>&1', $lines, $status);
    unlink($file);

    expect($status)->toBe(0, implode("\n", $lines))
        ->and($script)
        ->toContain('sudo -n docker')
        ->toContain('stats --no-stream')
        ->toContain('system df')
        ->not->toContain('.Config.Env')
        ->not->toContain('{{json .}}\' $IDS')
        ->not->toContain(' rm ')
        ->not->toContain('prune')
        ->not->toContain(' pull')
        ->not->toContain(' down');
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
