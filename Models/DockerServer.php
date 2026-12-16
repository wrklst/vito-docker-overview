<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Models;

use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Control\SafeUpdate;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Updates\ImageReference;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Updates\TagShape;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What the last check found out about Docker on one Vito server.
 *
 * @property int $id
 * @property int $server_id
 * @property string $status
 * @property ?string $docker_version
 * @property ?string $compose_version
 * @property ?string $via
 * @property ?list<array<string, mixed>> $containers
 * @property ?array<string, array<string, mixed>> $images
 * @property ?list<array<string, mixed>> $disk
 * @property ?array<string, array<string, mixed>> $updates
 * @property ?list<string> $manual_projects
 * @property ?list<string> $warnings
 * @property ?string $error
 * @property ?Carbon $checked_at
 * @property ?Carbon $updates_checked_at
 * @property ?Server $server
 */
class DockerServer extends Model
{
    public const string PENDING = 'pending';

    public const string CHECKING = 'checking';

    public const string CHECKED = 'checked';

    public const string NO_DOCKER = 'no_docker';

    public const string FAILED = 'failed';

    /** The registry has another image for the tag than the one the container runs. */
    public const string OUTDATED = 'outdated';

    public const string CURRENT = 'current';

    /** Built on the server or loaded from a file: no registry knows it. */
    public const string LOCAL = 'local';

    /** The container names its image by digest, so there is nothing to compare. */
    public const string PINNED = 'pinned';

    public const string UNKNOWN = 'unknown';

    protected $table = SchemaManager::SERVERS;

    protected $guarded = [];

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function hasDocker(): bool
    {
        return $this->docker_version !== null && ! in_array($this->status, [self::NO_DOCKER, self::PENDING], true);
    }

    public function isStale(): bool
    {
        return $this->checked_at === null || $this->checked_at->lt(now()->subHours((int) config('docker-overview.stale_after_hours', 6)));
    }

    /**
     * Whether the registries should be asked again by the scheduled check.
     */
    public function updatesAreDue(): bool
    {
        return $this->updates_checked_at === null
            || $this->updates_checked_at->lt(now()->subHours(max(1, (int) config('docker-overview.update_check_interval_hours', 24)))->addMinutes(5));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function containerList(): array
    {
        return array_values(array_filter($this->containers ?? [], 'is_array'));
    }

    /**
     * The container of that name, if the last listing had it. Only such a name is ever passed to the server.
     *
     * @return array<string, mixed>|null
     */
    public function container(string $name): ?array
    {
        foreach ($this->containerList() as $container) {
            if (($container['name'] ?? null) === $name) {
                return $container;
            }
        }

        return null;
    }

    /**
     * The containers by compose project, projects by name, and the containers outside compose last under the
     * key "".
     *
     * @return array<string, array{project: ?string, working_dir: ?string, config_files: list<string>, env_files: list<string>, containers: list<array<string, mixed>>}>
     */
    public function groups(): array
    {
        $groups = [];

        foreach ($this->containerList() as $container) {
            $project = (string) ($container['project'] ?? '');

            $groups[$project] ??= ['project' => $project === '' ? null : $project, 'working_dir' => null, 'config_files' => [], 'env_files' => [], 'containers' => []];
            $groups[$project]['containers'][] = $container;

            // One container that knows where the project lives is enough.
            if ($project !== '' && $groups[$project]['config_files'] === [] && ($container['config_files'] ?? []) !== []) {
                $groups[$project]['working_dir'] = $container['working_dir'] ?? null;
                $groups[$project]['config_files'] = array_values($container['config_files']);
                $groups[$project]['env_files'] = array_values($container['env_files'] ?? []);
            }
        }

        foreach ($groups as &$group) {
            usort($group['containers'], fn (array $a, array $b): int => strcmp((string) ($a['service'] ?? $a['name']), (string) ($b['service'] ?? $b['name'])));
        }
        unset($group);

        uksort($groups, fn (string $a, string $b): int => [$a === '', $a] <=> [$b === '', $b]);

        return $groups;
    }

    /**
     * @return array{project: ?string, working_dir: ?string, config_files: list<string>, env_files: list<string>, containers: list<array<string, mixed>>}|null
     */
    public function project(string $name): ?array
    {
        return $name === '' ? null : ($this->groups()[$name] ?? null);
    }

    /**
     * What is known about the image of a container: where it came from and when it was built.
     *
     * @param  array<string, mixed>  $container
     * @return array<string, mixed>
     */
    public function image(array $container): array
    {
        return ($this->images ?? [])[(string) ($container['image_id'] ?? '')] ?? [];
    }

    /**
     * What the registry said about the image of a container.
     *
     * @param  array<string, mixed>  $container
     * @return array<string, mixed>
     */
    public function updateOf(array $container): array
    {
        return ($this->updates ?? [])[(string) ($container['image'] ?? '')] ?? [];
    }

    /**
     * @param  array<string, mixed>  $container
     */
    public function isOutdated(array $container): bool
    {
        return ($this->updateOf($container)['state'] ?? null) === self::OUTDATED;
    }

    /**
     * The newest version tag of the same kind, when the registry has one above the tag the container names.
     *
     * @param  array<string, mixed>  $container
     */
    public function newerVersion(array $container): ?string
    {
        $newest = $this->updateOf($container)['newest'] ?? null;

        return is_string($newest) && $newest !== '' ? $newest : null;
    }

    /**
     * A container that needs a look: unhealthy, in a restart loop, killed for memory, or ended with an error.
     * One that was stopped, or that did its work and left, is not.
     *
     * @param  array<string, mixed>  $container
     */
    public static function hasProblem(array $container): bool
    {
        $state = (string) ($container['state'] ?? '');

        return ($container['health'] ?? null) === 'unhealthy'
            || in_array($state, ['restarting', 'dead'], true)
            || ($state === 'exited' && (($container['oom_killed'] ?? false) === true || ! in_array((int) ($container['exit_code'] ?? 0), [0, 137, 143], true)));
    }

    /**
     * A container that did its work and left without an error, and that nothing starts again.
     *
     * @param  array<string, mixed>  $container
     */
    public static function hasFinished(array $container): bool
    {
        return ($container['state'] ?? '') === 'exited'
            && is_numeric($container['exit_code'] ?? null) && (int) $container['exit_code'] === 0
            && in_array($container['restart_policy'] ?? null, ['no', '', null], true)
            && ! self::hasProblem($container);
    }

    /**
     * A finished container that was done within minutes: a migration, or an entry of the compose file that only holds
     * what others share. A service somebody stopped can look finished too, but it ran for longer.
     *
     * @param  array<string, mixed>  $container
     */
    public static function isOneOff(array $container): bool
    {
        if (! self::hasFinished($container) || blank($container['started_at'] ?? null) || blank($container['finished_at'] ?? null)) {
            return false;
        }

        return abs(Carbon::parse($container['started_at'])->diffInSeconds(Carbon::parse($container['finished_at']))) < 300;
    }

    /**
     * The compose projects that have a newer image waiting for a tag they name, by project name.
     *
     * @return array<string, list<string>> Project => the images that have a newer one.
     */
    public function outdatedProjects(): array
    {
        $outdated = [];

        foreach ($this->groups() as $name => $group) {
            $images = array_values(array_unique(array_map(
                fn (array $container): string => (string) $container['image'],
                array_filter($group['containers'], fn (array $container): bool => $this->isOutdated($container)),
            )));

            if ($name !== '' && $images !== []) {
                $outdated[$name] = $images;
            }
        }

        return $outdated;
    }

    /**
     * Every image that has a newer one waiting, also those of containers outside compose.
     *
     * @return list<string>
     */
    public function outdatedImages(): array
    {
        return array_values(array_unique(array_map(
            fn (array $container): string => (string) $container['image'],
            array_filter($this->containerList(), fn (array $container): bool => $this->isOutdated($container)),
        )));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function problems(): array
    {
        return array_values(array_filter($this->containerList(), self::hasProblem(...)));
    }

    /**
     * The versions an update moves a project to: for every service whose image names a version tag and whose
     * registry has a newer one of the same kind, the newest. A data store (PostgreSQL, MySQL, Redis and their kin)
     * only moves within its major version: the next one does not read the files of the one before.
     *
     * @return array<string, array{image: string, from: string, to: string}> By service.
     */
    public function versionMoves(string $project): array
    {
        $moves = [];

        if (! config('docker-overview.move_versions', true)) {
            return $moves;
        }

        foreach ($this->project($project)['containers'] ?? [] as $container) {
            $reference = ImageReference::parse((string) ($container['image'] ?? ''));
            $service = $container['service'] ?? null;
            $newer = array_values(array_filter((array) ($this->updateOf($container)['newer'] ?? []), 'is_string'));
            $from = $reference?->tag;

            if ($reference === null || ! is_string($service) || ! is_string($from) || $newer === [] || str_contains((string) $container['image'], '@sha256:')) {
                continue;
            }

            if (SafeUpdate::isStore((string) $container['image'])) {
                $major = TagShape::parse($from)['numbers'][0] ?? null;
                $newer = array_values(array_filter($newer, fn (string $tag): bool => count(TagShape::parse($from)['numbers'] ?? []) > 1 && (TagShape::parse($tag)['numbers'][0] ?? null) === $major));
            }

            $image = (string) preg_replace('/:'.preg_quote($from, '/').'\z/', '', (string) preg_replace('/@sha256:.*\z/', '', (string) $container['image']));
            $safe = fn (string $value): bool => preg_match('/\A[A-Za-z0-9][A-Za-z0-9._\/:-]{0,200}\z/', $value) === 1;

            if ($newer !== [] && $safe($image) && $safe($from) && $safe($newer[0]) && ! str_contains($newer[0], '/') && ! str_contains($newer[0], ':')
                && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,127}\z/', $service) === 1) {
                $moves[$service] = ['image' => $image, 'from' => $from, 'to' => $newer[0]];
            }
        }

        return $moves;
    }

    /**
     * Whether a newer version waits for a store that is not moved from here: its next major version.
     *
     * @param  array<string, mixed>  $container
     */
    public function staysByHand(array $container): bool
    {
        return $this->newerVersion($container) !== null && ! isset($this->versionMoves((string) ($container['project'] ?? ''))[(string) ($container['service'] ?? '')]);
    }

    public function isManual(string $project): bool
    {
        return in_array($project, $this->manual_projects ?? [], true);
    }

    /**
     * Whether "pull and up" can be run for a project: compose has to be there, the files it was started from
     * have to be known, and at least one of its images has to come from a registry.
     */
    public function canUpdate(string $project): bool
    {
        return $this->compose_version !== null && ($this->project($project)['config_files'] ?? []) !== [] && $this->pullableServices($project) !== [];
    }

    /**
     * The services of a project whose image a registry can be asked for. An image that only exists on the
     * server cannot be pulled, and compose gives up on the whole project when one pull fails; so such a service
     * is left out of the pull and keeps its image.
     *
     * @return list<string>
     */
    public function pullableServices(string $project): array
    {
        $services = [];

        foreach ($this->project($project)['containers'] ?? [] as $container) {
            $service = $container['service'] ?? null;

            if (is_string($service) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,127}\z/', $service) === 1 && ($this->updateOf($container)['state'] ?? null) !== self::LOCAL) {
                $services[$service] = true;
            }
        }

        return array_keys($services);
    }

    /**
     * The services of a project that are left out of a pull, because their image is a local one.
     *
     * @return list<string>
     */
    public function localServices(string $project): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn (array $container): ?string => ($this->updateOf($container)['state'] ?? null) === self::LOCAL ? ($container['service'] ?? null) : null,
            $this->project($project)['containers'] ?? [],
        ))));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'containers' => 'array',
            'images' => 'array',
            'disk' => 'array',
            'updates' => 'array',
            'manual_projects' => 'array',
            'warnings' => 'array',
            'checked_at' => 'datetime',
            'updates_checked_at' => 'datetime',
        ];
    }
}
