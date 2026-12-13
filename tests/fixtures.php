<?php

use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Inspector\ServerInspector;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use Illuminate\Support\Facades\File;

// What Docker prints on a server, for the tests: a calendar and a helpdesk as compose projects, and two containers
// outside compose. The lines have the form the plugin asks Docker for, see ServerInspector::CONTAINER and ::IMAGE.

const DKO_CALENDAR_DIGEST = 'sha256:1111111111111111111111111111111111111111111111111111111111111111';
const DKO_NEWER_DIGEST = 'sha256:9999999999999999999999999999999999999999999999999999999999999999';
const DKO_POSTGRES_DIGEST = 'sha256:2222222222222222222222222222222222222222222222222222222222222222';
const DKO_REDIS_DIGEST = 'sha256:3333333333333333333333333333333333333333333333333333333333333333';
const DKO_HELPDESK_DIGEST = 'sha256:4444444444444444444444444444444444444444444444444444444444444444';

function dkoId(string $name): string
{
    return hash('sha256', $name);
}

/**
 * One line of `docker inspect --format …` for a container.
 */
function dkoContainer(string $name, string $image, array $with = []): string
{
    $project = $with['project'] ?? null;
    $labels = $project === null ? [] : [
        'com.docker.compose.project' => $project,
        'com.docker.compose.service' => $with['service'] ?? $name,
        'com.docker.compose.project.working_dir' => $with['working_dir'] ?? "/srv/{$project}",
        'com.docker.compose.project.config_files' => $with['config_files'] ?? "/srv/{$project}/docker-compose.yml",
        'com.docker.compose.version' => '2.29.7',
        'com.docker.compose.oneoff' => 'False',
    ];

    return json_encode([
        'Id' => dkoId($name),
        'Name' => '/'.$name,
        'Image' => $image,
        'ImageId' => 'sha256:'.dkoId($with['image_id'] ?? $image),
        'Created' => '2026-11-02T08:15:00.123456789Z',
        'Labels' => [...$labels, ...($with['labels'] ?? [])],
        'Status' => $with['state'] ?? 'running',
        'ExitCode' => $with['exit_code'] ?? 0,
        'OOMKilled' => false,
        'StartedAt' => $with['started_at'] ?? '2026-12-10T06:00:00.987654321Z',
        'FinishedAt' => $with['finished_at'] ?? '0001-01-01T00:00:00Z',
        'Health' => $with['health'] ?? null,
        'RestartPolicy' => $with['restart_policy'] ?? 'unless-stopped',
        'RestartCount' => $with['restart_count'] ?? 0,
        'Ports' => $with['ports'] ?? (object) [],
    ], JSON_UNESCAPED_SLASHES);
}

/**
 * One line of `docker image inspect --format …`.
 */
function dkoImage(string $image, array $repoDigests, array $labels = [], ?string $id = null): string
{
    return json_encode([
        'Id' => 'sha256:'.dkoId($id ?? $image),
        'RepoTags' => [$image],
        'RepoDigests' => $repoDigests,
        'Created' => '2026-10-20T12:00:00.5Z',
        'Labels' => $labels === [] ? null : $labels,
        'Architecture' => 'arm64',
        'Os' => 'linux',
    ], JSON_UNESCAPED_SLASHES);
}

function dkoStats(string $name, string $cpu, string $memory, string $percent): string
{
    return json_encode(['BlockIO' => '12MB / 4.1MB', 'CPUPerc' => $cpu, 'Container' => dkoId($name), 'ID' => dkoId($name), 'MemPerc' => $percent, 'MemUsage' => "{$memory} / 7.57GiB", 'Name' => $name, 'NetIO' => '1.2MB / 3.4MB', 'PIDs' => '12'], JSON_UNESCAPED_SLASHES);
}

/**
 * One line of `docker ps -a --no-trunc --format '{{json .}}'`.
 */
function dkoPs(string $name, string $image, string $state = 'running', string $status = 'Up 3 days', string $labels = '', string $ports = ''): string
{
    return json_encode(['Command' => '"docker-entrypoint.sh"', 'CreatedAt' => '2026-11-02 08:15:00 +0000 UTC', 'ID' => dkoId($name), 'Image' => $image, 'Labels' => $labels, 'LocalVolumes' => '1', 'Mounts' => '', 'Names' => $name, 'Networks' => 'bridge', 'Ports' => $ports, 'RunningFor' => '5 weeks ago', 'Size' => '0B', 'State' => $state, 'Status' => $status], JSON_UNESCAPED_SLASHES);
}

/**
 * @return array{containers: list<string>, images: list<string>, stats: list<string>, ps: list<string>}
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
            // Built on the server: Docker recorded no registry for it.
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
 * What the listing script prints on a server with Docker.
 *
 * @param  array<string, list<string>>  $parts  Replaces parts of dkoServerParts().
 */
function dkoListing(array $parts = [], string $via = 'user', string $compose = '2.29.7'): string
{
    $parts = [...dkoServerParts(), ...$parts];
    $df = implode("\n", [
        '{"Active":"6","Reclaimable":"1.2GB (20%)","Size":"5.9GB","TotalCount":"9","Type":"Images"}',
        '{"Active":"5","Reclaimable":"12MB (1%)","Size":"340MB","TotalCount":"7","Type":"Containers"}',
        '{"Active":"4","Reclaimable":"0B (0%)","Size":"2.1GB","TotalCount":"4","Type":"Local Volumes"}',
        '{"Active":"0","Reclaimable":"800MB","Size":"800MB","TotalCount":"31","Type":"Build Cache"}',
    ]);

    return "###dko:via\n{$via}\n###dko:version\n27.3.1\n###dko:compose\n{$compose}\n###dko:ps\n".implode("\n", $parts['ps'])
        ."\n###dko:containers\n".implode("\n", $parts['containers'])
        ."\n###dko:images\n".implode("\n", $parts['images'])
        ."\n###dko:stats\n".implode("\n", $parts['stats'])
        ."\n###dko:df\n{$df}\n\n###dko:end\n";
}

/**
 * What `docker buildx imagetools inspect --format '{{json .Manifest}}'` prints for an image of several
 * architectures: the index, with its own digest and the manifests of the platforms.
 */
function dkoManifest(string $digest): string
{
    return json_encode([
        'schemaVersion' => 2,
        'mediaType' => 'application/vnd.oci.image.index.v1+json',
        'digest' => $digest,
        'size' => 1609,
        'manifests' => [
            ['mediaType' => 'application/vnd.oci.image.manifest.v1+json', 'digest' => 'sha256:'.str_repeat('a', 64), 'size' => 2372, 'platform' => ['architecture' => 'amd64', 'os' => 'linux']],
            ['mediaType' => 'application/vnd.oci.image.manifest.v1+json', 'digest' => 'sha256:'.str_repeat('b', 64), 'size' => 2372, 'platform' => ['architecture' => 'arm64', 'os' => 'linux']],
        ],
    ], JSON_UNESCAPED_SLASHES);
}

/**
 * What the script that asks for digests prints: one answer per image, in the order the images were asked.
 *
 * @param  list<string>  $answers
 */
function dkoDigests(array $answers): string
{
    $output = '';

    foreach ($answers as $index => $answer) {
        $output .= "###dko:digest:{$index}\n{$answer}\n";
    }

    return $output."###dko:end\n";
}

/**
 * Stand-ins for `docker` and `sudo` in a directory of their own, so the scripts of the plugin can really be run.
 * The stand-in answers the listing like dkoServerParts() and writes down every call.
 *
 * @return array{bin: string, calls: string}
 */
function dkoStubs(): array
{
    $bin = sys_get_temp_dir().'/dko-'.bin2hex(random_bytes(6));
    mkdir($bin, 0700);
    $parts = dkoServerParts();
    $ids = implode("\n", array_map(fn (string $line): string => json_decode($line, true)['Id'], $parts['containers']));
    $imageIds = implode("\n", array_map(fn (string $line): string => json_decode($line, true)['ImageId'], $parts['containers']));

    foreach (['containers', 'images', 'stats', 'ps'] as $part) {
        file_put_contents("{$bin}/{$part}.txt", implode("\n", $parts[$part])."\n");
    }

    file_put_contents("{$bin}/ids.txt", $ids."\n");
    file_put_contents("{$bin}/image-ids.txt", $imageIds."\n");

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
        "inspect --format") if [ "$3" = "{{.Image}}" ]; then cat "$HERE/image-ids.txt"; else cat "$HERE/containers.txt"; fi ;;
        "image inspect") cat "$HERE/images.txt" ;;
        "stats --no-stream") cat "$HERE/stats.txt" ;;
        "system df") echo '{"Active":"6","Reclaimable":"1.2GB (20%)","Size":"5.9GB","TotalCount":"9","Type":"Images"}' ;;
        "buildx version") echo "github.com/docker/buildx v0.17.1" ;;
        "buildx imagetools") echo "{\"mediaType\":\"application/vnd.oci.image.index.v1+json\",\"digest\":\"sha256:$(printf '%064d' 7)\",\"size\":1609}" ;;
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
 * What a check of the registries would have stored for an image.
 */
function dkoUpdate(string $state, array $with = []): array
{
    return ['state' => $state, 'reason' => null, 'local_digests' => [DKO_CALENDAR_DIGEST], 'remote_digest' => null, 'source' => 'server', 'newer' => [], 'newest' => null, 'tags_reason' => null, 'checked_at' => now()->toIso8601String(), ...$with];
}
