<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Models;

use App\Vito\Plugins\Wrklst\VitoDockerOverview\Database\SchemaManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Something that was done to a container or to a compose project from the overview, with what the server said.
 *
 * @property int $id
 * @property int $server_id
 * @property ?int $user_id
 * @property string $scope
 * @property string $target
 * @property string $action
 * @property string $status
 * @property ?string $log
 * @property ?Carbon $started_at
 * @property ?Carbon $finished_at
 * @property ?Carbon $created_at
 */
class DockerAction extends Model
{
    public const string CONTAINER = 'container';

    public const string PROJECT = 'project';

    public const string RUNNING = 'running';

    public const string DONE = 'done';

    public const string FAILED = 'failed';

    /** What can be done to a single container. */
    public const array CONTAINER_ACTIONS = ['restart', 'stop', 'start'];

    /** What can be done to a compose project. "update" is pull and up -d. */
    public const array PROJECT_ACTIONS = ['restart', 'update'];

    protected $table = SchemaManager::ACTIONS;

    protected $guarded = [];

    /**
     * An action that was asked for and has not reported back: it waits for its turn, or it runs. Actions of one
     * server run one after the other. One that has been running for longer than it may take counts as lost, so a
     * project cannot stay locked by a worker that died: an update may take an hour, anything else minutes.
     */
    public function isRunning(): bool
    {
        if ($this->status !== self::RUNNING) {
            return false;
        }

        if ($this->started_at === null) {
            return $this->created_at === null || $this->created_at->gt(now()->subHours(6));
        }

        return $this->started_at->gt(now()->subMinutes($this->action === 'update' ? 70 : 20));
    }

    /**
     * Whether the action still waits for another action on the same server to finish.
     */
    public function isWaiting(): bool
    {
        return $this->isRunning() && $this->started_at === null;
    }

    public function describe(): string
    {
        $what = match ($this->action) {
            'update' => 'Pull and up',
            default => ucfirst($this->action),
        };

        return "{$what} of ".($this->scope === self::PROJECT ? 'project ' : '').$this->target;
    }

    /**
     * The end of the output, which is where Docker says how it went.
     */
    public function tail(int $lines = 30): string
    {
        return implode("\n", array_slice(preg_split('/\R/', trim((string) $this->log)) ?: [], -$lines));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
