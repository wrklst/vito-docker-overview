<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Jobs;

use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Control\Operator;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerAction;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

class RunActionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Waiting for its turn puts the job back in the queue; that is not a failed attempt. */
    public int $tries = 0;

    public int $maxExceptions = 1;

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
            // Set when its turn has come: until then it waits for the actions before it on the same server.
            'started_at' => null,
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

        // One action at a time on a server, in the order they were asked for: two updates at once would pull,
        // stop and back up at the same moment, and routines that projects bring themselves expect to be alone.
        $first = DockerAction::query()->where('server_id', $server->id)->where('status', DockerAction::RUNNING)->orderBy('id')->get()
            ->first(fn (DockerAction $other): bool => $other->isRunning());
        $lock = Cache::lock("docker-overview:server:{$server->id}", 3700);

        if (($first !== null && $first->id !== $action->id) || ! $lock->get()) {
            $this->release(15);

            return;
        }

        try {
            $action->update(['started_at' => now()]);
            $operator->run($server, $action);
        } finally {
            $lock->release();
        }
    }

    /**
     * How long an action may wait for its turn.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    public function failed(): void
    {
        DockerAction::query()->whereKey($this->actionId)->where('status', DockerAction::RUNNING)
            ->update(['status' => DockerAction::FAILED, 'log' => 'The action did not finish. See the logs of the server; the project may be partly updated.', 'finished_at' => now()]);
    }
}
