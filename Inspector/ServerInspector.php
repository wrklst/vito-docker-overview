<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Inspector;

use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Control\Shell;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use Throwable;

/**
 * Asks a server which containers it has: one SSH session, a handful of Docker commands, nothing changed.
 *
 * Docker is asked for its plain `docker inspect` answer and the fields are picked here, each one optional: a
 * container without a health check or an image without labels simply lacks that field. (Picking them on the
 * server with a --format template fails for the whole object when one key is missing.)
 *
 * That answer holds the environment and the command line of every container, and with them passwords. They are
 * read past: only the fields named in this class are taken, and only what is taken is ever stored. Nothing of a
 * listing is written to the logs of the server.
 */
class ServerInspector
{
    /** Where compose started a container from. Of all labels of a container only these are kept. */
    private const array LABELS = [
        'project' => 'com.docker.compose.project',
        'service' => 'com.docker.compose.service',
        'working_dir' => 'com.docker.compose.project.working_dir',
        'config_files' => 'com.docker.compose.project.config_files',
        'env_files' => 'com.docker.compose.project.environment_file',
    ];

    /**
     * What an image says about itself, in the labels the Open Container Initiative names for that. Of all labels
     * of an image only these are kept: a label can hold anything, also a token someone put there.
     */
    private const array IMAGE_LABELS = ['version', 'title', 'description', 'source', 'url', 'documentation', 'revision', 'created', 'licenses', 'vendor', 'authors', 'ref.name', 'base.name'];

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

        return <<<BASH
        {$locate}
        echo "{$marker}via"; if [ "\$SUDO" = "1" ]; then echo sudo; else echo user; fi
        ask version dk version --format '{{.Server.Version}}'
        ask compose dk compose version --short
        ask ps dk ps -a --no-trunc --format '{{json .}}'
        IDS=\$(dk ps -aq --no-trunc 2>/dev/null || true)
        if [ -n "\$IDS" ]; then
            ask containers dk inspect \$IDS
            IMAGES=\$(dk inspect --format '{{.Image}}' \$IDS 2>/dev/null | sort -u || true)
            if [ -n "\$IMAGES" ]; then ask images dk image inspect \$IMAGES; fi
        fi
        ask stats dkt 30 stats --no-stream --no-trunc --format '{{json .}}'
        ask df dkt 60 system df --format '{{json .}}'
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

        $none = ['docker_version' => null, 'compose_version' => null, 'via' => null, 'containers' => [], 'images' => [], 'disk' => [], 'warnings' => [], 'error' => null];
        $failed = fn (string $error): array => [...$none, 'status' => DockerServer::FAILED, 'error' => mb_substr($error, 0, 1000)];

        if (array_key_exists('no_docker', $sections)) {
            return [...$none, 'status' => DockerServer::NO_DOCKER];
        }

        if (array_key_exists('no_access', $sections)) {
            return $failed('Docker is installed, but it answers neither the SSH user nor sudo without a password. Is the daemon running, and may the user run "sudo -n docker"? '
                .'What the server said: '.Shell::reason($sections['no_access']));
        }

        if (! array_key_exists('end', $sections)) {
            return $failed('The listing could not be read: it was cut off before its end, after '.number_format(strlen($output)).' bytes.');
        }

        $version = trim($sections['version'] ?? '');

        if (array_key_exists('error:version', $sections) || preg_match('/^\\d+(\\.\\d+)+/', $version) !== 1) {
            return $failed('Docker could not be read: it did not report its version. '.Shell::reason($sections['error:version'] ?? $version));
        }

        // Without these there is no listing. What Docker said about a failure is shown, never half a list.
        foreach (['ps' => 'The containers could not be read: "docker ps" failed', 'containers' => 'The containers could not be read: "docker inspect" failed', 'images' => 'The images could not be read: "docker image inspect" failed'] as $section => $message) {
            if (array_key_exists("error:{$section}", $sections)) {
                return $failed($message.': '.Shell::reason($sections["error:{$section}"]));
            }
        }

        $inspected = Shell::jsonArray($sections['containers'] ?? '');
        $images = Shell::jsonArray($sections['images'] ?? '');

        if ($inspected === null || $images === null) {
            return $failed('The '.($inspected === null ? 'containers' : 'images').' could not be read: the answer of "docker inspect" is not complete JSON ('
                .number_format(strlen($sections[$inspected === null ? 'containers' : 'images'])).' bytes).');
        }

        $compose = trim($sections['compose'] ?? '');
        $stats = collect(Shell::jsonLines($sections['stats'] ?? ''))->keyBy(fn (array $line): string => (string) ($line['ID'] ?? $line['Container'] ?? ''));
        $containers = $this->containers($inspected, Shell::jsonLines($sections['ps'] ?? ''));

        foreach ($containers as &$container) {
            $usage = $stats->get($container['id']) ?? $stats->first(fn (array $line): bool => ($line['Name'] ?? null) === $container['name']);

            $container['cpu'] = isset($usage['CPUPerc']) ? trim((string) $usage['CPUPerc']) : null;
            $container['memory'] = isset($usage['MemUsage']) ? trim(explode('/', (string) $usage['MemUsage'])[0]) : null;
            $container['memory_percent'] = isset($usage['MemPerc']) ? trim((string) $usage['MemPerc']) : null;
        }
        unset($container);

        // What is nice to have and could not be read is said next to the listing.
        $warnings = [];

        foreach (['stats' => 'CPU and memory could not be read', 'df' => 'The use of the disk could not be read'] as $section => $message) {
            if (array_key_exists("error:{$section}", $sections)) {
                $warnings[] = $message.': '.Shell::reason($sections["error:{$section}"]);
            }
        }

        return [
            'status' => DockerServer::CHECKED,
            'docker_version' => $version,
            // A server without the compose plugin answers with an error here, which is an answer.
            'compose_version' => preg_match('/^v?(\\d+(\\.\\d+)+\\S*)/', $compose, $match) === 1 ? $match[1] : null,
            'via' => trim($sections['via'] ?? '') === 'sudo' ? 'sudo' : 'user',
            'containers' => $containers,
            'images' => $this->images($images),
            'disk' => $this->disk(Shell::jsonLines($sections['df'] ?? '')),
            'warnings' => $warnings,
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
            $name = ltrim((string) data_get($item, 'Name', ''), '/');

            if (! Shell::validName($name)) {
                continue;
            }

            // Every field is optional: Docker leaves out what a container does not have.
            $labels = (array) data_get($item, 'Config.Labels', []);
            $health = data_get($item, 'State.Health.Status');

            $containers[(string) data_get($item, 'Id', $name)] = [
                'id' => (string) data_get($item, 'Id', ''),
                'name' => $name,
                'image' => (string) data_get($item, 'Config.Image', ''),
                'image_id' => (string) data_get($item, 'Image', ''),
                ...$this->compose($labels),
                'version_label' => $this->label($labels, 'org.opencontainers.image.version', 100),
                'state' => (string) data_get($item, 'State.Status', 'unknown'),
                'health' => is_string($health) && $health !== '' && $health !== 'none' ? $health : null,
                'exit_code' => (int) data_get($item, 'State.ExitCode', 0),
                'oom_killed' => data_get($item, 'State.OOMKilled') === true,
                'started_at' => $this->time(data_get($item, 'State.StartedAt')),
                'finished_at' => $this->time(data_get($item, 'State.FinishedAt')),
                'created_at' => $this->time(data_get($item, 'Created')),
                'restart_policy' => (string) data_get($item, 'HostConfig.RestartPolicy.Name', '') ?: 'no',
                'restart_count' => (int) data_get($item, 'RestartCount', 0),
                'ports' => $this->ports(data_get($item, 'NetworkSettings.Ports')),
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
                'version_label' => $this->label($labels, 'org.opencontainers.image.version', 100),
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
            $labels = (array) data_get($item, 'Config.Labels', []);
            $kept = [];

            foreach (self::IMAGE_LABELS as $name) {
                if (($value = $this->label($labels, "org.opencontainers.image.{$name}", 300)) !== null) {
                    $kept["org.opencontainers.image.{$name}"] = $value;
                }
            }

            $images[(string) data_get($item, 'Id', '')] = [
                'repo_tags' => array_values(array_filter((array) data_get($item, 'RepoTags', []), 'is_string')),
                'repo_digests' => array_values(array_filter((array) data_get($item, 'RepoDigests', []), 'is_string')),
                'created_at' => $this->time(data_get($item, 'Created')),
                'platform' => trim(data_get($item, 'Os', '').'/'.data_get($item, 'Architecture', ''), '/') ?: null,
                'labels' => $kept,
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
    private function label(array $labels, string $key, int $length = 2000): ?string
    {
        $value = $labels[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $length) : null;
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
