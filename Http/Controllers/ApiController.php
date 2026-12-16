<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Control\Operator;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Control\Shell;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Jobs\InspectServerJob;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Jobs\RunActionJob;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerAction;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Support\Listing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The containers of a server over the API, with an API key of Vito: what the page shows, and what it can do.
 */
class ApiController extends Controller
{
    /**
     * What the last check found: Docker on the server, its containers by compose project, and the state of
     * their images. Nothing is asked on the server for this; `POST check` does that.
     */
    public function index(Project $project, Server $server): JsonResponse
    {
        $this->prepare($project, $server);
        $this->authorize('view', [$server]);

        $record = DockerServer::query()->where('server_id', $server->id)->first();
        $row = Listing::server($server, $record, Listing::lastActions([$server->id]), true);

        return response()->json([
            'server' => $server->id,
            'status' => $record === null ? DockerServer::PENDING : $record->status,
            'docker' => (bool) $record?->hasDocker(),
            'docker_version' => $record?->docker_version,
            'compose_version' => $record?->compose_version,
            'via' => $record?->via,
            'error' => $record?->error,
            'checked_at' => $record?->checked_at?->toIso8601String(),
            'updates_checked_at' => $record?->updates_checked_at?->toIso8601String(),
            'disk' => $record->disk ?? [],
            'projects' => array_map(fn (array $group): array => [
                'project' => $group['project'],
                'working_dir' => $group['working_dir'],
                'config_files' => $group['config_files'],
                'running' => $group['running'],
                'problems' => $group['problems'],
                'outdated_images' => $group['outdated'],
                // Service => the version an update moves it to.
                'version_moves' => (object) array_map(fn (array $move): array => ['image' => $move['image'], 'from' => $move['from'], 'to' => $move['to']], $group['moves']),
                'can_update' => $group['canUpdate'],
                'bulk_updates' => $group['project'] === null ? null : ! $group['manual'],
                'action' => $group['action'] ? self::actionData($group['action']) : null,
                'containers' => array_map(self::containerData(...), $group['containers']),
            ], $row['groups']),
        ]);
    }

    /**
     * List the containers again and ask the registries. Answers at once; `GET /` shows the result when the
     * status is no longer "checking".
     */
    public function check(Project $project, Server $server): JsonResponse
    {
        $this->prepare($project, $server);
        $this->authorize('view', [$server]);
        abort_unless($server->isReady(), 422, 'The server is not ready.');

        InspectServerJob::start($server, true);

        return response()->json(['server' => $server->id, 'status' => DockerServer::query()->where('server_id', $server->id)->value('status')], 202);
    }

    /**
     * Restart, stop or start a container.
     */
    public function container(Request $request, Project $project, Server $server, string $name, string $action): JsonResponse
    {
        abort_unless(in_array($action, DockerAction::CONTAINER_ACTIONS, true), 404);

        return $this->start($request, $project, $server, DockerAction::CONTAINER, $name, $action);
    }

    /**
     * Restart a compose project, or pull its images and bring it up again ("update").
     */
    public function project(Request $request, Project $project, Server $server, string $name, string $action): JsonResponse
    {
        abort_unless(in_array($action, DockerAction::PROJECT_ACTIONS, true), 404);

        return $this->start($request, $project, $server, DockerAction::PROJECT, $name, $action);
    }

    public function show(Project $project, Server $server, int $action): JsonResponse
    {
        $this->prepare($project, $server);
        $this->authorize('view', [$server]);

        $action = DockerAction::query()->where('server_id', $server->id)->findOrFail($action);

        return response()->json([...self::actionData($action), 'log' => $action->log]);
    }

    /**
     * The last lines of a container's log, read from the server now. `lines` says how many.
     */
    public function logs(Request $request, Operator $operator, Project $project, Server $server, string $name): JsonResponse
    {
        $this->prepare($project, $server);
        // Logs can hold what only the people who run the server should read.
        $this->authorize('manage', [$server]);

        $record = DockerServer::query()->where('server_id', $server->id)->first();
        abort_if($record === null || ! Shell::validName($name) || $record->container($name) === null, 404, 'The last listing of the server has no container of that name.');

        $lines = max(1, min((int) $request->query('lines', (string) config('docker-overview.log_lines', 200)), (int) config('docker-overview.log_lines_max', 2000)));
        $log = $operator->logs($server, $record, $name, $lines);

        return response()->json(['container' => $name, 'lines' => $lines, 'ok' => $log['ok'], 'log' => $log['text']], $log['ok'] ? 200 : 502);
    }

    private function start(Request $request, Project $project, Server $server, string $scope, string $name, string $action): JsonResponse
    {
        $this->prepare($project, $server);
        $this->authorize('manage', [$server]);

        $record = DockerServer::query()->where('server_id', $server->id)->first();
        $known = $record !== null && Shell::validName($name) && ($scope === DockerAction::PROJECT ? $record->project($name) !== null : $record->container($name) !== null);

        abort_unless($known, 404, "The last listing of the server has no {$scope} of that name.");
        abort_if($action === 'update' && ! $record->canUpdate($name), 422, 'The project cannot be pulled: its compose files are not known, the server has no docker compose, or all of its images are local ones.');
        abort_if(RunActionJob::busy($server->id, $scope, $name, $record), 409, "Something is already being done to this {$scope}.");

        $started = RunActionJob::start($server, $scope, $name, $action, $request->user()?->id);
        abort_if($started === null, 422, 'The action cannot be run.');

        return response()->json(self::actionData($started->refresh()), 202);
    }

    /**
     * @return array<string, mixed>
     */
    public static function actionData(DockerAction $action): array
    {
        return [
            'id' => $action->id,
            'scope' => $action->scope,
            'target' => $action->target,
            'action' => $action->action,
            'status' => $action->status === DockerAction::RUNNING && ! $action->isRunning() ? DockerAction::FAILED : $action->status,
            'tail' => $action->log === null ? null : $action->tail(15),
            'started_at' => $action->started_at?->toIso8601String(),
            'finished_at' => $action->finished_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $container
     * @return array<string, mixed>
     */
    public static function containerData(array $container): array
    {
        return [
            'name' => $container['name'],
            'id' => $container['id'],
            'project' => $container['project'],
            'service' => $container['service'],
            'image' => $container['image'],
            'repository' => $container['repository'],
            'tag' => $container['tag'],
            'version' => $container['version_label'],
            'state' => $container['state'],
            'health' => $container['health'],
            'problem' => $container['problem'],
            'exit_code' => $container['exit_code'],
            'started_at' => $container['started_at'],
            'finished_at' => $container['finished_at'],
            'restart_policy' => $container['restart_policy'],
            'restart_count' => $container['restart_count'],
            'ports' => $container['ports'],
            'cpu' => $container['cpu'] ?? null,
            'memory' => $container['memory'] ?? null,
            'memory_percent' => $container['memory_percent'] ?? null,
            'update' => [
                // current, outdated, local, pinned or unknown; null until the registries were asked.
                'state' => $container['update'],
                'reason' => $container['update_reason'],
                'local_digests' => $container['local_digests'],
                'remote_digest' => $container['remote_digest'],
                'newest_version' => $container['newest'],
                'newer_versions' => $container['newer'],
                'versions_reason' => $container['tags_reason'],
            ],
            'image_created_at' => $container['image_created_at'],
            'image_labels' => (object) $container['image_labels'],
            'action' => $container['action'] ? self::actionData($container['action']) : null,
        ];
    }

    private function prepare(Project $project, Server $server): void
    {
        abort_unless($project->id === $server->project_id, 404, 'Server not found in project');

        app(SchemaManager::class)->ensureInstalled();
    }
}
