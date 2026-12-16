<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Support;

use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerAction;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Updates\ImageReference;
use Illuminate\Support\Collection;

/**
 * The containers of a server the way the page and the API show them: by compose project, each container with
 * the state of its image and with what was last done to it.
 */
class Listing
{
    /**
     * What was last done to each container and project of the servers, by "server:scope:target".
     *
     * @param  array<int, int|string>  $serverIds
     * @return Collection<string, DockerAction>
     */
    public static function lastActions(array $serverIds): Collection
    {
        return DockerAction::query()->whereIn('server_id', $serverIds)->where('created_at', '>', now()->subDays(7))
            ->orderByDesc('id')->limit(500)->get()
            ->unique(fn (DockerAction $action): string => self::key($action->server_id, $action->scope, $action->target))
            ->keyBy(fn (DockerAction $action): string => self::key($action->server_id, $action->scope, $action->target));
    }

    public static function key(int $serverId, string $scope, string $target): string
    {
        return "{$serverId}:{$scope}:{$target}";
    }

    /**
     * @param  Collection<string, DockerAction>  $actions
     * @return array{server: Server, record: ?DockerServer, canManage: bool, groups: list<array<string, mixed>>}
     */
    public static function server(Server $server, ?DockerServer $record, Collection $actions, bool $canManage): array
    {
        $groups = [];

        foreach ($record?->hasDocker() ? $record->groups() : [] as $name => $group) {
            $action = $name === '' ? null : $actions->get(self::key($server->id, DockerAction::PROJECT, $name));
            $containers = array_map(fn (array $container): array => self::container($server, $record, $container, $actions, $action), $group['containers']);
            $outdated = array_values(array_unique(array_column(array_filter($containers, fn (array $container): bool => $container['update'] === DockerServer::OUTDATED), 'image')));
            $busy = (bool) $action?->isRunning() || collect($containers)->contains(fn (array $container): bool => $container['busy']);
            $canUpdate = $name !== '' && $record->canUpdate($name);
            $moves = $canUpdate ? $record->versionMoves($name) : [];
            $containers = array_map(fn (array $container): array => [...$container, 'moves_to' => $moves[(string) ($container['service'] ?? '')]['to'] ?? null], $containers);

            $groups[] = [
                'project' => $group['project'],
                'working_dir' => $group['working_dir'],
                'config_files' => $group['config_files'],
                'containers' => $containers,
                'running' => count(array_filter($containers, fn (array $container): bool => $container['state'] === 'running')),
                'problems' => count(array_filter($containers, fn (array $container): bool => $container['problem'])),
                'outdated' => $outdated,
                // Service => the version an update moves it to, by changing the tag the compose files name.
                'moves' => $moves,
                // Whether an update has something to do here.
                'waiting' => $outdated !== [] || $moves !== [],
                'canUpdate' => $canUpdate,
                'manual' => $name !== '' && $record->isManual($name),
                'busy' => $busy,
                'action' => $action,
                // Whether "Update all" would update this one.
                'inBulk' => $canManage && $canUpdate && ($outdated !== [] || $moves !== []) && ! $busy && ! $record->isManual($name),
            ];
        }

        return ['server' => $server, 'record' => $record, 'canManage' => $canManage, 'groups' => $groups];
    }

    /**
     * The same server with only the projects a filter lets through.
     *
     * @param  array{server: Server, record: ?DockerServer, canManage: bool, groups: list<array<string, mixed>>}  $row
     * @param  callable(array<string, mixed>): bool  $keep
     * @return array{server: Server, record: ?DockerServer, canManage: bool, groups: list<array<string, mixed>>}
     */
    public static function only(array $row, callable $keep): array
    {
        return [...$row, 'groups' => array_values(array_filter($row['groups'], $keep))];
    }

    /**
     * @param  array<string, mixed>  $container
     * @param  Collection<string, DockerAction>  $actions
     * @return array<string, mixed>
     */
    private static function container(Server $server, DockerServer $record, array $container, Collection $actions, ?DockerAction $projectAction): array
    {
        $reference = ImageReference::parse((string) $container['image']);
        $update = $record->updateOf($container);
        $image = $record->image($container);
        $action = $actions->get(self::key($server->id, DockerAction::CONTAINER, (string) $container['name']));

        return [
            ...$container,
            'repository' => $reference?->name() ?? (string) $container['image'],
            'tag' => $reference?->tag,
            'problem' => DockerServer::hasProblem($container),
            // Null until the registries were asked for the first time.
            'update' => $update['state'] ?? null,
            'update_reason' => $update['reason'] ?? null,
            'update_source' => $update['source'] ?? null,
            'remote_digest' => $update['remote_digest'] ?? null,
            'local_digests' => $update['local_digests'] ?? [],
            'newer' => array_values((array) ($update['newer'] ?? [])),
            'newest' => $record->newerVersion($container),
            'tags_reason' => $update['tags_reason'] ?? null,
            'image_created_at' => $image['created_at'] ?? null,
            'image_labels' => $image['labels'] ?? [],
            'platform' => $image['platform'] ?? null,
            'action' => $action,
            'busy' => (bool) $action?->isRunning() || (bool) $projectAction?->isRunning(),
        ];
    }
}
