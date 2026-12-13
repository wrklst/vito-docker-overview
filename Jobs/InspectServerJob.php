<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Jobs;

use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Inspector\ServerInspector;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerAction;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Updates\UpdateChecker;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class InspectServerJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    /**
     * @param  bool  $askRegistries  Ask the registries whatever the age of their last answer. Without it they are
     *                               asked when that answer is older than a day.
     */
    public function __construct(public readonly int $serverId, public readonly bool $askRegistries = false)
    {
        $this->onQueue('ssh');
    }

    /**
     * Mark a server as being checked and queue the check.
     */
    public static function start(Server $server, bool $askRegistries = false): void
    {
        DockerServer::query()->updateOrCreate(['server_id' => $server->id], ['status' => DockerServer::CHECKING]);

        self::dispatch($server->id, $askRegistries);
    }

    public function handle(ServerInspector $inspector, UpdateChecker $checker): void
    {
        $server = Server::query()->find($this->serverId);

        if ($server === null) {
            DockerServer::query()->where('server_id', $this->serverId)->delete();
            DockerAction::query()->where('server_id', $this->serverId)->delete();

            return;
        }

        $record = $inspector->inspect($server);

        if ($this->askRegistries || $record->updatesAreDue()) {
            $checker->check($server, $record);
        }
    }

    public function failed(): void
    {
        DockerServer::query()->where('server_id', $this->serverId)->where('status', DockerServer::CHECKING)
            ->update(['status' => DockerServer::FAILED, 'error' => 'The check did not finish. See the server logs.', 'checked_at' => now()]);
    }
}
