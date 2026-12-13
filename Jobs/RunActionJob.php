<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Jobs;

use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Control\Operator;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerAction;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class RunActionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(public readonly int $actionId)
    {
        $this->onQueue('ssh');
    }

    /**
     * Record an action as started and queue it. Returns null where it cannot be run: the last listing of the
     * server has no such container or project, the project's compose files are not known, or something is
     * already being done to the same target.
     */
    public static function start(Server $server, string $scope, string $target, string $action, ?int $userId = null): ?DockerAction
    {
        $record = DockerServer::query()->where('server_id', $server->id)->first();

        if ($record === null || app(Operator::class)->script($record, $scope, $target, $action) === null || self::busy($server->id, $scope, $target, $record)) {
            return null;
        }

        $started = DockerAction::query()->create([
            'server_id' => $server->id,
            'user_id' => $userId,
            'scope' => $scope,
            'target' => $target,
            'action' => $action,
            'status' => DockerAction::RUNNING,
            'started_at' => now(),
        ]);

        self::dispatch($started->id);

        return $started;
    }

    /**
     * Whether something is being done to the target right now: to the container itself, to the project it
     * belongs to, or to a container of the project.
     */
    public static function busy(int $serverId, string $scope, string $target, DockerServer $record): bool
    {
        $project = $scope === DockerAction::PROJECT ? $target : (string) ($record->container($target)['project'] ?? '');
        $members = $scope === DockerAction::PROJECT ? array_column($record->project($target)['containers'] ?? [], 'name') : [];

        return DockerAction::query()->where('server_id', $serverId)->where('status', DockerAction::RUNNING)->get()
            ->filter(fn (DockerAction $action): bool => $action->isRunning())
            ->contains(fn (DockerAction $action): bool => ($action->scope === $scope && $action->target === $target)
                || ($action->scope === DockerAction::PROJECT && $project !== '' && $action->target === $project)
                || ($action->scope === DockerAction::CONTAINER && in_array($action->target, $members, true)));
    }

    public function handle(Operator $operator): void
    {
        $action = DockerAction::query()->find($this->actionId);

        if ($action === null || $action->status !== DockerAction::RUNNING) {
            return;
        }

        $server = Server::query()->find($action->server_id);

        if ($server === null) {
            $action->update(['status' => DockerAction::FAILED, 'log' => 'The server no longer exists.', 'finished_at' => now()]);

            return;
        }

        $operator->run($server, $action);
    }

    public function failed(): void
    {
        DockerAction::query()->whereKey($this->actionId)->where('status', DockerAction::RUNNING)
            ->update(['status' => DockerAction::FAILED, 'log' => 'The action did not finish. See the logs of the server; the project may be partly updated.', 'finished_at' => now()]);
    }
}
