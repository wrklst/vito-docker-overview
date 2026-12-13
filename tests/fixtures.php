<?php

// What Docker prints on a server, for the tests.
//
// tests/fixtures/listing.txt is what the listing script of the plugin printed on a real host (Ubuntu 26.04, Docker
// 29.10.2 with the containerd image store, Compose 5.8.1), unchanged except for two things: the password of its
// database was replaced by "planted-postgres-password-456", and the e-mail address in a label of the nginx image
// by one at example.test. The host was a rehearsal server with nothing of value on it.
//
// The other listings here (a calendar and a helpdesk as compose projects) are made up, but every container and
// image in them is a copy of a real one from that file with some fields changed, so they have the shape Docker
// really prints, with everything Docker really leaves out.

use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Control\Shell;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Inspector\ServerInspector;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Updates\Registry;
use Illuminate\Support\Facades\File;

// No test looks a name up in DNS. One name leads into a private network.
Registry::$resolver = static fn (string $name): array => $name === 'inside.example.com' ? ['10.0.0.5'] : ['93.184.216.34'];

const DKO_CALENDAR_DIGEST = 'sha256:1111111111111111111111111111111111111111111111111111111111111111';
const DKO_NEWER_DIGEST = 'sha256:9999999999999999999999999999999999999999999999999999999999999999';
const DKO_POSTGRES_DIGEST = 'sha256:2222222222222222222222222222222222222222222222222222222222222222';
const DKO_REDIS_DIGEST = 'sha256:3333333333333333333333333333333333333333333333333333333333333333';
const DKO_HELPDESK_DIGEST = 'sha256:4444444444444444444444444444444444444444444444444444444444444444';

// What the real registries had for the images of the real host when its listing was taken.
const DKO_REAL_DIGESTS = [
    'library/redis/manifests/7.2' => 'sha256:8ee762cfc4d740ebe5f1371b108487a129cf5fd68b40156d183fc17f0ae512dc',
    'library/postgres/manifests/16-alpine' => 'sha256:38fc304aa5b136f221507ef048367b45c83eb46f171b72bb944de128966a79d6',
    // The host ran an older image under this tag, so this is the case "newer image for the same tag".
    'library/nginx/manifests/1.27-alpine' => 'sha256:65645c7bb6a0661892a8b03b89d0743208a18dd2f3f17a54ef4b76fb8e2f2a10',
    'static-web-server/static-web-server/manifests/2.33.0' => 'sha256:04def7ef00cfb0dd7fb869e68a76140ce79cc607f0d5773b873c8d69d4f6fdbf',
];

// The start of what Docker Hub listed for these repositories, most recently pushed first, and the end of what
// ghcr.io listed, in the order it gives them.
const DKO_REAL_TAGS = [
    'redis' => ['alpine3.22', '8.6.10-trixie', '8.6.10-alpine3.23', '8.6.10-alpine', '8.6.10', '8.6-trixie', '8.6-alpine', '8.6', '8.4.10', '8.4', '8.2.13-alpine', '8.2-alpine', 'alpine', '8.8.6', '8.8', '8.12.2-alpine', '8.12-alpine', '8.10.5', '8.10', '8-alpine', 'trixie', 'latest', '8.12.2', '8.12', '8', 'bookworm', '8.2.13', '8.2', '7.4.9', '7.4', '7.2.14', '7.2', '7'],
    'nginx' => ['stable-alpine3.24-slim', 'stable-alpine-slim', '1.30.9-alpine3.24-slim', '1.30.9-alpine-slim', '1.30-alpine-slim', 'mainline-alpine-slim', 'alpine-slim', '1.31.11-alpine-slim', '1.31-alpine-slim', '1-alpine-slim', 'stable-alpine', 'alpine-perl', '1.31.11-alpine-perl', '1.31-alpine-perl', '1.30.9-alpine3.24', '1.30.9-alpine', '1.30-alpine3.24', '1.30-alpine', 'mainline-alpine', 'alpine', '1.31.11-alpine3.24', '1.31.11-alpine', '1.31-alpine', '1-alpine', '1.29-alpine', '1.28-alpine', '1.27-alpine', '1.27.5-alpine'],
    'postgres' => ['19-alpine', '19.1-alpine', '18-alpine', '18.4-alpine', '17-alpine', '17.10-alpine', '16-alpine', '16.14-alpine', '16', 'latest', 'alpine', '19-trixie'],
    'static-web-server' => ['2.20.0-alpine', '2.20-alpine', '2-alpine', '2.20.0', '2.20', '2', 'latest', '2.20.0-debian', '2.33.0', '2.33.0-alpine', '3.0.0-beta.3-debian', '2.44.2-fips-alpine', '2.44.2-alpine', '2.44.2-fips', '2.44.2', '2.44.2-debian', '2.44.3-fips-alpine', '2.44.3-alpine', '2.44.3-fips', '2.44.3', '2.44.3-debian', '3.0.0-beta.5-alpine', '3.0.0-beta.5', '3.0.0-beta.5-debian'],
];

// What the real host's own question for a digest ended with, as its script printed it.
const DKO_REAL_SERVER_DENIED = "failed 1\nERROR: pull access denied, repository does not exist or may require authorization: server message: insufficient_scope: authorization failed";
const DKO_REAL_SERVER_NOT_FOUND = "failed 1\nERROR: docker.io/library/nginx:9.99-nope: not found";

function dkoId(string $name): string
{
    return hash('sha256', $name);
}

/**
 * The real listing, as the script printed it, and cut into its parts.
 *
 * @return array{raw: string, containers: list<array<string, mixed>>, images: list<array<string, mixed>>, ps: list<string>, stats: list<string>, df: string}
 */
function dkoReal(): array
{
    static $real = null;

    if ($real === null) {
        $raw = (string) file_get_contents(__DIR__.'/fixtures/listing.txt');
        $sections = Shell::sections($raw);
        $lines = fn (string $section): array => array_values(array_filter(array_map('trim', explode("\n", $sections[$section]))));

        $real = [
            'raw' => $raw,
            'containers' => json_decode($sections['containers'], true, 64, JSON_THROW_ON_ERROR),
            'images' => json_decode($sections['images'], true, 64, JSON_THROW_ON_ERROR),
            'ps' => $lines('ps'),
            'stats' => $lines('stats'),
            'df' => trim($sections['df']),
        ];
    }

    return $real;
}

/**
 * A container as `docker inspect` prints it: the real database container of the host, which has no health check
 * and publishes no port, with some fields changed.
 *
 * @return array<string, mixed>
 */
function dkoContainer(string $name, string $image, array $with = []): array
{
    $container = collect(dkoReal()['containers'])->firstWhere('Name', '/stack-postgres-1');
    $project = $with['project'] ?? null;
    $labels = $project === null ? [] : [
        'com.docker.compose.project' => $project,
        'com.docker.compose.service' => $with['service'] ?? $name,
        'com.docker.compose.project.working_dir' => $with['working_dir'] ?? "/srv/{$project}",
        'com.docker.compose.project.config_files' => $with['config_files'] ?? "/srv/{$project}/docker-compose.yml",
        'com.docker.compose.version' => '5.8.1',
        'com.docker.compose.oneoff' => 'False',
    ];
    $state = $with['state'] ?? 'running';

    $container['Id'] = dkoId($name);
    $container['Name'] = '/'.$name;
    $container['Created'] = '2026-11-02T08:15:00.123456789Z';
    $container['Image'] = 'sha256:'.dkoId($with['image_id'] ?? $image);
    $container['RestartCount'] = $with['restart_count'] ?? 0;
    $container['Config']['Image'] = $image;
    $container['Config']['Labels'] = (object) [...$labels, ...($with['labels'] ?? [])];
    $container['State'] = [
        ...$container['State'],
        'Status' => $state,
        'Running' => $state === 'running',
        'Restarting' => $state === 'restarting',
        'ExitCode' => $with['exit_code'] ?? 0,
        'StartedAt' => $with['started_at'] ?? '2026-12-10T06:00:00.987654321Z',
        'FinishedAt' => $with['finished_at'] ?? '0001-01-01T00:00:00Z',
    ];
    $container['HostConfig']['RestartPolicy'] = ['Name' => $with['restart_policy'] ?? 'unless-stopped', 'MaximumRetryCount' => 0];
    $container['NetworkSettings']['Ports'] = (object) ($with['ports'] ?? []);

    // Docker has this key only for a container with a health check.
    if (isset($with['health'])) {
        $container['State']['Health'] = ['Status' => $with['health'], 'FailingStreak' => 0, 'Log' => [['Start' => '2026-12-13T10:00:00Z', 'End' => '2026-12-13T10:00:01Z', 'ExitCode' => 0, 'Output' => 'ok']]];
    }

    return $container;
}

/**
 * An image as `docker image inspect` prints it: the real postgres image of the host, which has no labels, with
 * some fields changed.
 *
 * @return array<string, mixed>
 */
function dkoImage(string $image, array $repoDigests, array $labels = [], ?string $id = null): array
{
    $template = collect(dkoReal()['images'])->first(fn (array $real): bool => in_array('postgres:16-alpine', $real['RepoTags'] ?? [], true));

    $template['Id'] = 'sha256:'.dkoId($id ?? $image);
    $template['RepoTags'] = [$image];
    $template['RepoDigests'] = $repoDigests;
    $template['Created'] = '2026-10-20T12:00:00.5Z';

    // Docker has this key only for an image with labels.
    if ($labels !== []) {
        $template['Config']['Labels'] = $labels;
    }

    return $template;
}

function dkoStats(string $name, string $cpu, string $memory, string $percent): string
{
    return json_encode(['BlockIO' => '12MB / 4.1MB', 'CPUPerc' => $cpu, 'Container' => dkoId($name), 'ID' => dkoId($name), 'MemPerc' => $percent, 'MemUsage' => "{$memory} / 7.57GiB", 'Name' => $name, 'NetIO' => '1.2MB / 3.4MB', 'PIDs' => '12'], JSON_UNESCAPED_SLASHES);
}

/**
 * One line of `docker ps -a --no-trunc --format '{{json .}}'`, with the keys Docker 29 prints.
 */
function dkoPs(string $name, string $image, string $state = 'running', string $status = 'Up 3 days', string $labels = '', string $ports = ''): string
{
    return json_encode(['Command' => '"docker-entrypoint.sh"', 'CreatedAt' => '2026-11-02 08:15:00 +0000 UTC', 'HealthStatus' => 'none', 'ID' => dkoId($name), 'Image' => $image, 'Labels' => $labels, 'LocalVolumes' => '1', 'Mounts' => '', 'Names' => $name, 'Networks' => 'bridge', 'Platform' => ['architecture' => 'arm64', 'os' => 'linux'], 'Ports' => $ports, 'RunningFor' => '5 weeks ago', 'Size' => '0B', 'State' => $state, 'Status' => $status], JSON_UNESCAPED_SLASHES);
}

/**
 * @return array{containers: list<array<string, mixed>>, images: list<array<string, mixed>>, stats: list<string>, ps: list<string>}
 */
function dkoServerParts(): array
{
    return [
        'containers' => [
            dkoContainer('calendar-app-1', 'ghcr.io/example/calendar:v4.20.3', ['project' => 'calendar', 'service' => 'app', 'health' => 'healthy', 'labels' => ['org.opencontainers.image.version' => '4.20.3'],
                'ports' => ['3000/tcp' => [['HostIp' => '127.0.0.1', 'HostPort' => '3000']], '9229/tcp' => null]]),
            dkoContainer('calendar-db-1', 'postgres:18', ['project' => 'calendar', 'service' => 'db', 'health' => 'healthy', 'ports' => ['5432/tcp' => null]]),
            dkoContainer('calendar-redis-1', 'redis:8-alpine', ['project' => 'calendar', 'service' => 'redis', 'restart_count' => 2]),
            dkoContainer('helpdesk-rails-1', 'example/helpdesk:v6.2.0-arm', ['project' => 'helpdesk', 'service' => 'rails', 'config_files' => '/srv/helpdesk/compose.yml,/srv/helpdesk/compose.override.yml',
                'ports' => ['3000/tcp' => [['HostIp' => '0.0.0.0', 'HostPort' => '8080'], ['HostIp' => '::', 'HostPort' => '8080']]]]),
            dkoContainer('helpdesk-sidekiq-1', 'example/helpdesk:v6.2.0-arm', ['project' => 'helpdesk', 'service' => 'sidekiq', 'config_files' => '/srv/helpdesk/compose.yml,/srv/helpdesk/compose.override.yml',
                'state' => 'exited', 'exit_code' => 1, 'finished_at' => '2026-12-12T09:30:00Z']),
            dkoContainer('imgproxy', 'imgproxy-local:latest', ['restart_policy' => 'always', 'ports' => ['8080/tcp' => [['HostIp' => '127.0.0.1', 'HostPort' => '8081']]]]),
            dkoContainer('tracker', 'ghcr.io/example/tracker:2.7.1', ['state' => 'exited', 'exit_code' => 0, 'finished_at' => '2026-12-01T10:00:00Z', 'restart_policy' => 'no']),
        ],
        'images' => [
            dkoImage('ghcr.io/example/calendar:v4.20.3', ['ghcr.io/example/calendar@'.DKO_CALENDAR_DIGEST], ['org.opencontainers.image.version' => '4.20.3', 'org.opencontainers.image.source' => 'https://example.test/calendar', 'maintainer' => 'someone']),
            dkoImage('postgres:18', ['postgres@'.DKO_POSTGRES_DIGEST]),
            dkoImage('redis:8-alpine', ['redis@'.DKO_REDIS_DIGEST]),
            dkoImage('example/helpdesk:v6.2.0-arm', ['example/helpdesk@'.DKO_HELPDESK_DIGEST]),
            // Built on a server with Docker's older image store: no digest was recorded for it.
            dkoImage('imgproxy-local:latest', [], ['org.opencontainers.image.title' => 'imgproxy, built here']),
            dkoImage('ghcr.io/example/tracker:2.7.1', ['ghcr.io/example/tracker@'.DKO_CALENDAR_DIGEST]),
        ],
        'stats' => [
            dkoStats('calendar-app-1', '0.42%', '312.5MiB', '4.03%'),
            dkoStats('calendar-db-1', '0.03%', '88.1MiB', '1.14%'),
            dkoStats('calendar-redis-1', '0.21%', '9.7MiB', '0.13%'),
            dkoStats('helpdesk-rails-1', '1.80%', '611MiB', '7.88%'),
            dkoStats('imgproxy', '0.00%', '41MiB', '0.53%'),
        ],
        'ps' => [
            dkoPs('calendar-app-1', 'ghcr.io/example/calendar:v4.20.3', 'running', 'Up 3 days (healthy)', 'com.docker.compose.project=calendar,com.docker.compose.service=app', '127.0.0.1:3000->3000/tcp, 9229/tcp'),
            dkoPs('helpdesk-sidekiq-1', 'example/helpdesk:v6.2.0-arm', 'exited', 'Exited (1) 26 hours ago', 'com.docker.compose.project=helpdesk,com.docker.compose.service=sidekiq'),
        ],
    ];
}

/**
 * `docker inspect` prints one JSON document over many lines.
 *
 * @param  list<array<string, mixed>>  $objects
 */
function dkoJson(array $objects): string
{
    return json_encode($objects, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}

/**
 * What the listing script prints on a server with Docker.
 *
 * @param  array<string, list<mixed>>  $parts  Replaces parts of dkoServerParts().
 * @param  array<string, string>  $errors  What a command of that section wrote when it failed.
 */
function dkoListing(array $parts = [], string $via = 'user', string $compose = '2.29.7', array $errors = []): string
{
    $parts = [...dkoServerParts(), ...$parts];
    $df = implode("\n", [
        '{"Active":"6","Reclaimable":"1.2GB (20%)","Size":"5.9GB","TotalCount":"9","Type":"Images"}',
        '{"Active":"5","Reclaimable":"12MB (1%)","Size":"340MB","TotalCount":"7","Type":"Containers"}',
        '{"Active":"4","Reclaimable":"0B (0%)","Size":"2.1GB","TotalCount":"4","Type":"Local Volumes"}',
        '{"Active":"0","Reclaimable":"800MB","Size":"800MB","TotalCount":"31","Type":"Build Cache"}',
    ]);
    $failed = '';

    foreach ($errors as $section => $said) {
        $failed .= "###dko:error:{$section}\n{$said}\n";
    }

    $inspected = $parts['containers'] === []
        ? ''
        : "###dko:containers\n".dkoJson($parts['containers'])."\n\n###dko:images\n".dkoJson($parts['images'])."\n\n";

    return "###dko:via\n{$via}\n###dko:version\n27.3.1\n\n###dko:compose\n{$compose}\n\n###dko:ps\n".implode("\n", $parts['ps'])."\n\n"
        .$inspected
        ."###dko:stats\n".implode("\n", $parts['stats'])
        ."\n\n###dko:df\n{$df}\n\n{$failed}###dko:end\n";
}

/**
 * What the script that has the server ask for digests prints: one answer per image, in the order asked. An
 * answer is a digest, or what the server said instead.
 *
 * @param  list<string>  $answers
 */
function dkoDigests(array $answers): string
{
    $output = '';

    foreach ($answers as $index => $answer) {
        $output .= "###dko:digest:{$index}\n".(str_starts_with($answer, 'sha256:') ? "digest {$answer}" : $answer)."\n\n";
    }

    return $output."###dko:end\n";
}

function dkoStubs(): array
{
    $bin = sys_get_temp_dir().'/dko-'.bin2hex(random_bytes(6));
    mkdir($bin, 0700);
    $parts = dkoServerParts();

    file_put_contents("{$bin}/containers.json", dkoJson($parts['containers'])."\n");
    file_put_contents("{$bin}/images.json", dkoJson($parts['images'])."\n");
    file_put_contents("{$bin}/stats.txt", implode("\n", $parts['stats'])."\n");
    file_put_contents("{$bin}/ps.txt", implode("\n", $parts['ps'])."\n");
    file_put_contents("{$bin}/ids.txt", implode("\n", array_column($parts['containers'], 'Id'))."\n");
    file_put_contents("{$bin}/image-ids.txt", implode("\n", array_column($parts['containers'], 'Image'))."\n");
    // A manifest as a registry stores it, without a line break at its end.
    file_put_contents("{$bin}/manifest.json", '{"schemaVersion":2,"mediaType":"application/vnd.oci.image.index.v1+json","manifests":[]}');

    file_put_contents("{$bin}/docker", <<<'BASH'
    #!/bin/bash
    HERE="$(cd "$(dirname "$0")" && pwd)"
    if [ "$DKO_NEEDS_ROOT" = "1" ] && [ "$DKO_IS_ROOT" != "1" ]; then
        echo "permission denied while trying to connect to the Docker daemon socket at unix:///var/run/docker.sock" >&2
        exit 1
    fi
    echo "docker $*" >> "$HERE/calls.txt"
    case "$1 $2" in
        "version --format") echo "27.3.1" ;;
        "compose version") echo "2.29.7" ;;
        "ps -a") cat "$HERE/ps.txt" ;;
        "ps -aq") cat "$HERE/ids.txt" ;;
        "inspect --format") cat "$HERE/image-ids.txt" ;;
        "inspect "*) if [ "$DKO_FAILS" = "inspect" ]; then echo "Error response from daemon: No such object: $2" >&2; exit 1; fi; cat "$HERE/containers.json" ;;
        "image inspect") cat "$HERE/images.json" ;;
        "stats --no-stream") if [ "$DKO_FAILS" = "stats" ]; then echo "Error response from daemon: stats are not available" >&2; exit 1; fi; cat "$HERE/stats.txt" ;;
        "system df") echo '{"Active":"6","Reclaimable":"1.2GB (20%)","Size":"5.9GB","TotalCount":"9","Type":"Images"}' ;;
        "buildx version") echo "github.com/docker/buildx v0.17.1" ;;
        "buildx imagetools")
            case "$5" in
                *limited*) echo "ERROR: failed to do request: 429 Too Many Requests - toomanyrequests: You have reached your unauthenticated pull rate limit." >&2; exit 1 ;;
                *local*) echo "ERROR: pull access denied, repository does not exist or may require authorization: server message: insufficient_scope: authorization failed" >&2; exit 1 ;;
                *) cat "$HERE/manifest.json" ;;
            esac ;;
        "restart "*|"stop "*|"start "*) if [ "$2" = "$DKO_FAILS" ]; then echo "Error response from daemon: No such container: $2" >&2; exit 1; fi; echo "$2" ;;
        "logs --timestamps") echo "2026-12-13T10:00:00.000000000Z listening on port 3000"; echo "2026-12-13T10:00:01.000000000Z ###dko:end is only text here" ;;
        "compose pull") if [ "$3" = "--help" ]; then echo "      --ignore-buildable   Ignore images that can be built"; fi ;;
        "compose -p")
            case "$*" in
                *" pull"*) if [ "$DKO_FAILS" = "pull" ]; then echo "Error response from daemon: toomanyrequests: You have reached your pull rate limit." >&2; exit 1; fi; echo " app Pulled" ;;
                *" up -d") echo " Container calendar-app-1  Recreated"; echo " Container calendar-app-1  Started" ;;
                *" restart") echo " Container calendar-app-1  Started" ;;
                *" ps -a") echo "NAME             IMAGE   STATUS" ; echo "calendar-app-1   x       Up 2 seconds" ;;
            esac ;;
        *) echo "unexpected: docker $*" >&2; exit 64 ;;
    esac
    BASH);

    file_put_contents("{$bin}/sudo", <<<'BASH'
    #!/bin/bash
    HERE="$(cd "$(dirname "$0")" && pwd)"
    echo "sudo $*" >> "$HERE/calls.txt"
    if [ "$1" != "-n" ]; then echo "sudo: a password is required" >&2; exit 1; fi
    shift
    if [ "$DKO_NO_SUDO" = "1" ]; then echo "sudo: a password is required" >&2; exit 1; fi
    DKO_IS_ROOT=1 exec "$@"
    BASH);

    chmod("{$bin}/docker", 0755);
    chmod("{$bin}/sudo", 0755);
    touch("{$bin}/calls.txt");

    return ['bin' => $bin, 'calls' => "{$bin}/calls.txt"];
}

/**
 * Run a script of the plugin the way Vito's SSH does, with "set -e" in front, against the stand-ins.
 *
 * @param  array{bin: string, calls: string}  $stubs
 * @param  array<string, string>  $environment
 * @return array{output: string, status: int, calls: string}
 */
function dkoRun(string $script, array $stubs, array $environment = [], bool $withDocker = true): array
{
    $file = "{$stubs['bin']}/script-".bin2hex(random_bytes(4)).'.sh';
    file_put_contents($file, 'set -e; '.$script);

    // Without Docker the path holds nothing but the basics, wherever the tests run.
    $path = $withDocker ? "{$stubs['bin']}:/usr/bin:/bin" : (function () use ($stubs): string {
        $bare = "{$stubs['bin']}/bare";
        @mkdir($bare);

        return $bare;
    })();

    $variables = '';

    foreach (['PATH' => $path, ...$environment] as $key => $value) {
        $variables .= $key.'='.escapeshellarg($value).' ';
    }

    exec("env -i {$variables} /bin/bash ".escapeshellarg($file).' 2>&1', $lines, $status);

    return ['output' => implode("\n", $lines)."\n", 'status' => $status, 'calls' => (string) file_get_contents($stubs['calls'])];
}

function dkoCleanUp(array $stubs): void
{
    File::deleteDirectory($stubs['bin']);
}

/**
 * The record of a server whose containers were listed, as the inspector would have stored it.
 */
function dkoRecord(Server $server, array $attributes = [], array $parts = []): DockerServer
{
    return DockerServer::query()->create([
        'server_id' => $server->id,
        ...(new ServerInspector)->parse(dkoListing($parts)),
        'checked_at' => now(),
        ...$attributes,
    ]);
}

/**
 * The record of the real host, from its real listing.
 */
function dkoRealRecord(Server $server, array $attributes = []): DockerServer
{
    return DockerServer::query()->create(['server_id' => $server->id, ...(new ServerInspector)->parse(dkoReal()['raw']), 'checked_at' => now(), ...$attributes]);
}

/**
 * What a check of the registries would have stored for an image.
 */
function dkoUpdate(string $state, array $with = []): array
{
    return ['state' => $state, 'reason' => null, 'local_digests' => [DKO_CALENDAR_DIGEST], 'remote_digest' => null, 'source' => 'registry', 'newer' => [], 'newest' => null, 'tags_reason' => null, 'checked_at' => now()->toIso8601String(), ...$with];
}
