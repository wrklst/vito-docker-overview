<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Inspector;

use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Control\Shell;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use Throwable;

/**
 * Asks a server which containers it has: one SSH session, a handful of Docker commands, nothing changed.
 *
 * Docker is asked for chosen fields only. The full answer of `docker inspect` holds the environment of every
 * container, and with it passwords; none of that leaves the server.
 */
class ServerInspector
{
    /** One line of JSON per container. */
    public const string CONTAINER = '{"Id":{{json .Id}},"Name":{{json .Name}},"Image":{{json .Config.Image}},"ImageId":{{json .Image}},"Created":{{json .Created}},'
        .'"Labels":{{json .Config.Labels}},"Status":{{json .State.Status}},"ExitCode":{{json .State.ExitCode}},"OOMKilled":{{json .State.OOMKilled}},'
        .'"StartedAt":{{json .State.StartedAt}},"FinishedAt":{{json .State.FinishedAt}},"Health":{{if .State.Health}}{{json .State.Health.Status}}{{else}}null{{end}},'
        .'"RestartPolicy":{{json .HostConfig.RestartPolicy.Name}},"RestartCount":{{json .RestartCount}},"Ports":{{json .NetworkSettings.Ports}}}';

    /** One line of JSON per image. */
    public const string IMAGE = '{"Id":{{json .Id}},"RepoTags":{{json .RepoTags}},"RepoDigests":{{json .RepoDigests}},"Created":{{json .Created}},'
        .'"Labels":{{if .Config}}{{json .Config.Labels}}{{else}}null{{end}},"Architecture":{{json .Architecture}},"Os":{{json .Os}}}';

    /** The labels that are kept: where compose started a container from, and what the image says about itself. */
    private const array LABELS = [
        'project' => 'com.docker.compose.project',
        'service' => 'com.docker.compose.service',
        'working_dir' => 'com.docker.compose.project.working_dir',
        'config_files' => 'com.docker.compose.project.config_files',
        'env_files' => 'com.docker.compose.project.environment_file',
    ];

    public function inspect(Server $server): DockerServer
    {
        $record = DockerServer::query()->firstOrNew(['server_id' => $server->id]);

        try {
            // No server log is written: with hourly checks of every server the logs would drown in them.
            $output = $server->ssh()->exec($this->script(), timeout: 120);
            $record->fill($this->parse($output));
        } catch (Throwable $exception) {
            $record->fill(['status' => DockerServer::FAILED, 'error' => mb_substr($exception->getMessage(), 0, 1000)]);
        }

        $record->checked_at = now();
        $record->save();

        return $record;
    }

    /**
     * The shell script that collects everything in one SSH session.
     */
    public function script(): string
    {
        $marker = Shell::MARKER;
        $locate = Shell::locateDocker();
        $container = escapeshellarg(self::CONTAINER);
        $image = escapeshellarg(self::IMAGE);

        return <<<BASH
        {$locate}
        echo "{$marker}via"; if [ "\$SUDO" = "1" ]; then echo sudo; else echo user; fi
        echo "{$marker}version"; dk version --format '{{.Server.Version}}' 2>/dev/null || true
        echo "{$marker}compose"; dk compose version --short 2>/dev/null || true
        echo "{$marker}ps"; dk ps -a --no-trunc --format '{{json .}}' 2>/dev/null || true
        IDS=\$(dk ps -aq --no-trunc 2>/dev/null || true)
        echo "{$marker}containers"
        if [ -n "\$IDS" ]; then dk inspect --format {$container} \$IDS 2>/dev/null || true; fi
        echo "{$marker}images"
        if [ -n "\$IDS" ]; then
            IMAGES=\$(dk inspect --format '{{.Image}}' \$IDS 2>/dev/null | sort -u || true)
            if [ -n "\$IMAGES" ]; then dk image inspect --format {$image} \$IMAGES 2>/dev/null || true; fi
        fi
        echo "{$marker}stats"; dkt 30 stats --no-stream --no-trunc --format '{{json .}}' 2>/dev/null || true
        echo "{$marker}df"; dkt 60 system df --format '{{json .}}' 2>/dev/null || true
        echo
        echo "{$marker}end"
        BASH;
    }

    /**
     * Turn the output of the script into the attributes of the overview record.
     *
     * @return array<string, mixed>
     */
    public function parse(string $output): array
    {
        $sections = Shell::sections($output);

        $none = ['docker_version' => null, 'compose_version' => null, 'via' => null, 'containers' => [], 'images' => [], 'disk' => [], 'error' => null];

        if (array_key_exists('no_docker', $sections)) {
            return [...$none, 'status' => DockerServer::NO_DOCKER];
        }

        if (array_key_exists('no_access', $sections)) {
            return [...$none, 'status' => DockerServer::FAILED, 'error' => 'Docker is installed, but it answers neither the SSH user nor sudo without a password. Is the daemon running, and may the user run "sudo -n docker"?'];
        }

        $version = trim($sections['version'] ?? '');

        if (! array_key_exists('end', $sections) || preg_match('/^\d+(\.\d+)+/', $version) !== 1) {
            return [...$none, 'status' => DockerServer::FAILED, 'error' => 'Docker did not report its version. The listing was cut off or the daemon stopped answering.'];
        }

        $compose = trim($sections['compose'] ?? '');
        $stats = collect(Shell::jsonLines($sections['stats'] ?? ''))->keyBy(fn (array $line): string => (string) ($line['ID'] ?? $line['Container'] ?? ''));
        $containers = $this->containers(Shell::jsonLines($sections['containers'] ?? ''), Shell::jsonLines($sections['ps'] ?? ''));

        foreach ($containers as &$container) {
            $usage = $stats->get($container['id']) ?? $stats->first(fn (array $line): bool => ($line['Name'] ?? null) === $container['name']);

            $container['cpu'] = isset($usage['CPUPerc']) ? trim((string) $usage['CPUPerc']) : null;
            $container['memory'] = isset($usage['MemUsage']) ? trim(explode('/', (string) $usage['MemUsage'])[0]) : null;
            $container['memory_percent'] = isset($usage['MemPerc']) ? trim((string) $usage['MemPerc']) : null;
        }
        unset($container);

        return [
            'status' => DockerServer::CHECKED,
            'docker_version' => $version,
            'compose_version' => preg_match('/^v?(\d+(\.\d+)+\S*)/', $compose, $match) === 1 ? $match[1] : null,
            'via' => trim($sections['via'] ?? '') === 'sudo' ? 'sudo' : 'user',
            'containers' => $containers,
            'images' => $this->images(Shell::jsonLines($sections['images'] ?? '')),
            'disk' => $this->disk(Shell::jsonLines($sections['df'] ?? '')),
            'error' => null,
        ];
    }

    /**
     * The containers as the overview keeps them. `docker inspect` is the source; a container it did not answer
     * for is taken from `docker ps`, with what that knows.
     *
     * @param  list<array<string, mixed>>  $inspected
     * @param  list<array<string, mixed>>  $listed
     * @return list<array<string, mixed>>
     */
    private function containers(array $inspected, array $listed): array
    {
        $containers = [];

        foreach ($inspected as $item) {
            $name = ltrim((string) ($item['Name'] ?? ''), '/');

            if (! Shell::validName($name)) {
                continue;
            }

            $labels = is_array($item['Labels'] ?? null) ? $item['Labels'] : [];

            $containers[(string) ($item['Id'] ?? $name)] = [
                'id' => (string) ($item['Id'] ?? ''),
                'name' => $name,
                'image' => (string) ($item['Image'] ?? ''),
                'image_id' => (string) ($item['ImageId'] ?? ''),
                ...$this->compose($labels),
                'version_label' => $this->label($labels, 'org.opencontainers.image.version'),
                'state' => (string) ($item['Status'] ?? 'unknown'),
                'health' => is_string($item['Health'] ?? null) && $item['Health'] !== '' && $item['Health'] !== 'none' ? $item['Health'] : null,
                'exit_code' => (int) ($item['ExitCode'] ?? 0),
                'oom_killed' => ($item['OOMKilled'] ?? false) === true,
                'started_at' => $this->time($item['StartedAt'] ?? null),
                'finished_at' => $this->time($item['FinishedAt'] ?? null),
                'created_at' => $this->time($item['Created'] ?? null),
                'restart_policy' => (string) ($item['RestartPolicy'] ?? '') ?: 'no',
                'restart_count' => (int) ($item['RestartCount'] ?? 0),
                'ports' => $this->ports($item['Ports'] ?? null),
            ];
        }

        foreach ($listed as $item) {
            $id = (string) ($item['ID'] ?? '');
            $name = (string) ($item['Names'] ?? '');

            if (isset($containers[$id]) || ! Shell::validName($name)) {
                continue;
            }

            $labels = [];

            foreach (explode(',', (string) ($item['Labels'] ?? '')) as $pair) {
                [$key, $value] = explode('=', $pair, 2) + [1 => ''];
                $labels[$key] = $value;
            }

            $containers[$id] = [
                'id' => $id,
                'name' => $name,
                'image' => (string) ($item['Image'] ?? ''),
                'image_id' => '',
                ...$this->compose($labels),
                'version_label' => $this->label($labels, 'org.opencontainers.image.version'),
                'state' => (string) ($item['State'] ?? 'unknown'),
                'health' => preg_match('/\((healthy|unhealthy|health: starting)\)/', (string) ($item['Status'] ?? ''), $match) === 1 ? str_replace('health: ', '', $match[1]) : null,
                'exit_code' => preg_match('/^Exited \((\d+)\)/', (string) ($item['Status'] ?? ''), $match) === 1 ? (int) $match[1] : 0,
                'oom_killed' => false,
                'started_at' => null,
                'finished_at' => null,
                'created_at' => null,
                'restart_policy' => null,
                'restart_count' => null,
                'ports' => array_values(array_filter(array_map('trim', explode(',', (string) ($item['Ports'] ?? ''))), fn (string $port): bool => str_contains($port, '->'))),
            ];
        }

        usort($containers, fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $containers;
    }

    /**
     * @param  array<string, mixed>  $labels
     * @return array{project: ?string, service: ?string, working_dir: ?string, config_files: list<string>, env_files: list<string>}
     */
    private function compose(array $labels): array
    {
        $project = $this->label($labels, self::LABELS['project']);
        $directory = $this->label($labels, self::LABELS['working_dir']);
        $paths = fn (string $key): array => array_values(array_filter(
            array_map('trim', explode(',', (string) $this->label($labels, self::LABELS[$key]))),
            fn (string $path): bool => Shell::validPath($path),
        ));

        // A project whose name could not be put into a command is listed with the containers outside compose.
        if ($project === null || ! Shell::validName($project)) {
            return ['project' => null, 'service' => null, 'working_dir' => null, 'config_files' => [], 'env_files' => []];
        }

        return [
            'project' => $project,
            'service' => $this->label($labels, self::LABELS['service']),
            'working_dir' => Shell::validPath($directory) ? $directory : null,
            'config_files' => Shell::validPath($directory) ? $paths('config_files') : [],
            'env_files' => $paths('env_files'),
        ];
    }

    /**
     * The published ports, such as "8080→80/tcp" or "127.0.0.1:5432→5432/tcp". Ports that are only exposed inside
     * Docker's networks are left out.
     *
     * @return list<string>
     */
    private function ports(mixed $ports): array
    {
        $published = [];

        foreach (is_array($ports) ? $ports : [] as $inside => $bindings) {
            foreach (is_array($bindings) ? $bindings : [] as $binding) {
                $address = (string) ($binding['HostIp'] ?? '');
                $port = (string) ($binding['HostPort'] ?? '');

                if ($port === '') {
                    continue;
                }

                // Bound to every address, for IPv4 and for IPv6: one entry.
                $published[(in_array($address, ['', '0.0.0.0', '::'], true) ? '' : $address.':').$port.'→'.$inside] = true;
            }
        }

        return array_keys($published);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, array<string, mixed>>
     */
    private function images(array $lines): array
    {
        $images = [];

        foreach ($lines as $item) {
            $labels = is_array($item['Labels'] ?? null) ? $item['Labels'] : [];

            $images[(string) ($item['Id'] ?? '')] = [
                'repo_tags' => array_values(array_filter((array) ($item['RepoTags'] ?? []), 'is_string')),
                'repo_digests' => array_values(array_filter((array) ($item['RepoDigests'] ?? []), 'is_string')),
                'created_at' => $this->time($item['Created'] ?? null),
                'platform' => trim(($item['Os'] ?? '').'/'.($item['Architecture'] ?? ''), '/') ?: null,
                // What the image says about itself, in the labels the Open Container Initiative names for that.
                'labels' => collect($labels)
                    ->filter(fn (mixed $value, string $key): bool => str_starts_with($key, 'org.opencontainers.image.') && is_string($value) && $value !== '')
                    ->map(fn (string $value): string => mb_substr($value, 0, 300))
                    ->take(12)->all(),
            ];
        }

        unset($images['']);

        return $images;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{type: string, count: string, active: string, size: string, reclaimable: string}>
     */
    private function disk(array $lines): array
    {
        return array_values(array_map(fn (array $line): array => [
            'type' => (string) $line['Type'],
            'count' => (string) ($line['TotalCount'] ?? ''),
            'active' => (string) ($line['Active'] ?? ''),
            'size' => (string) $line['Size'],
            'reclaimable' => (string) ($line['Reclaimable'] ?? ''),
        ], array_filter($lines, fn (array $line): bool => isset($line['Type'], $line['Size']))));
    }

    /**
     * @param  array<string, mixed>  $labels
     */
    private function label(array $labels, string $key): ?string
    {
        $value = $labels[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 2000) : null;
    }

    /**
     * Docker gives the year 1 for "never", and nanoseconds PHP does not read.
     */
    private function time(mixed $value): ?string
    {
        if (! is_string($value) || $value === '' || str_starts_with($value, '0001-')) {
            return null;
        }

        $time = strtotime((string) preg_replace('/(\.\d{1,6})\d*/', '$1', $value));

        return $time === false ? null : gmdate('Y-m-d\TH:i:s\Z', $time);
    }
}
