<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Console;

use App\Enums\ServerStatus;
use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Jobs\InspectServerJob;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerAction;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class CheckCommand extends Command
{
    protected $signature = 'docker-overview:check {--server= : Only check the server with this ID} {--updates : Ask the registries now, whatever the age of their last answer}';

    protected $description = 'Queue a listing of the Docker containers of all servers (runs every hour by default; registries are asked once a day)';

    public function handle(): int
    {
        app(SchemaManager::class)->ensureInstalled();

        $servers = self::checkableServers()->when($this->option('server'), fn (Builder $query, string $id) => $query->whereKey($id))->get();

        $servers->each(fn (Server $server) => InspectServerJob::start($server, (bool) $this->option('updates')));

        // Servers that were deleted in Vito leave the overview.
        DockerServer::query()->whereNotIn('server_id', Server::query()->select('id'))->delete();
        DockerAction::query()->whereNotIn('server_id', Server::query()->select('id'))->delete();
        // What was done is kept for a month.
        DockerAction::query()->where('created_at', '<', now()->subDays(30))->delete();

        $this->info("Queued the check of {$servers->count()} servers.");

        return self::SUCCESS;
    }

    /**
     * The servers that can be asked: those that are set up and reachable.
     *
     * @return Builder<Server>
     */
    public static function checkableServers(): Builder
    {
        return Server::query()->where('status', ServerStatus::READY);
    }
}
