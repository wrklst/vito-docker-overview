<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Console\CheckCommand;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Control\Operator;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Control\Shell;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Jobs\InspectServerJob;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Jobs\RunActionJob;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerAction;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Support\Listing;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Urls;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class OverviewController extends Controller
{
    public function index(Request $request): View
    {
        app(SchemaManager::class)->ensureInstalled();

        // Opened for one server, from that server's menu, the page shows that server only.
        $only = $request->filled('server') ? $this->accessibleServers($request)->with('project')->findOrFail($request->integer('server')) : null;
        $servers = $only ? collect([$only]) : $this->accessibleServers($request)->with('project')->orderBy('name')->get();
        $records = $this->records($servers);

        // A server nobody looked at yet is looked at now, so it does not wait an hour for its first listing.
        $new = $servers->reject(fn (Server $server): bool => $records->has($server->id));

        if ($new->isNotEmpty()) {
            $new->each(fn (Server $server) => InspectServerJob::start($server));
            $records = $this->records($servers);
        }

        $actions = Listing::lastActions($servers->pluck('id')->all());
        $filter = in_array($request->query('show'), ['outdated', 'problems', 'failed'], true) ? $request->query('show') : 'all';

        $rows = $servers->map(fn (Server $server): array => Listing::server($server, $records->get($server->id), $actions, $this->canManage($request, $server)));
        $docker = $rows->filter(fn (array $row): bool => (bool) $row['record']?->hasDocker());
        // Whether such a server has Docker is not known before its first check is through.
        $unknown = fn (array $row): bool => $row['record'] === null
            || ($row['record']->docker_version === null && in_array($row['record']->status, [DockerServer::PENDING, DockerServer::CHECKING], true));

        $visible = match ($filter) {
            'outdated' => $docker->map(fn (array $row): array => Listing::only($row, fn (array $group): bool => $group['waiting']))->filter(fn (array $row): bool => $row['groups'] !== []),
            'problems' => $docker->map(fn (array $row): array => Listing::only($row, fn (array $group): bool => $group['problems'] > 0))->filter(fn (array $row): bool => $row['groups'] !== []),
            'failed' => $rows->filter(fn (array $row): bool => $row['record']?->status === DockerServer::FAILED),
            // In the list of all servers those without Docker are counted and left out. Asked for by itself, a
            // server is shown whatever it has, so it can say that it has no Docker.
            default => $only ? $rows : $rows->reject(fn (array $row): bool => $row['record']?->status === DockerServer::NO_DOCKER || $unknown($row)),
        };

        $groups = $docker->flatMap(fn (array $row): array => $row['groups']);
        $containers = $groups->flatMap(fn (array $group): array => $group['containers']);

        return $this->page($request, 'overview', [
            // Servers with newer images waiting first, then by name.
            'rows' => $visible->sortBy(fn (array $row): array => [collect($row['groups'])->contains(fn (array $group): bool => $group['waiting']) ? 0 : 1, $row['server']->name])->values(),
            'only' => $only,
            'filter' => $filter,
            'counts' => [
                'servers' => $docker->count(),
                'containers' => $containers->count(),
                'running' => $containers->where('state', 'running')->count(),
                'problems' => $containers->where('problem', true)->count(),
                'outdated' => $groups->filter(fn (array $group): bool => $group['waiting'])->count(),
                'versions' => $containers->filter(fn (array $container): bool => $container['newest'] !== null)->pluck('image')->unique()->count(),
                'failed' => $rows->filter(fn (array $row): bool => $row['record']?->status === DockerServer::FAILED)->count(),
                'unchecked' => $rows->filter($unknown)->count(),
                'other' => $rows->filter(fn (array $row): bool => $row['record']?->status === DockerServer::NO_DOCKER)->count(),
            ],
            'checking' => $rows->contains(fn (array $row): bool => $row['record']?->status === DockerServer::CHECKING),
            'acting' => $actions->contains(fn (DockerAction $action): bool => $action->isRunning()),
            'bulk' => $groups->filter(fn (array $group): bool => $group['inBulk'])->count(),
            // What "Update all" moves to another version, to be read before it is pressed.
            'bulkMoves' => $groups->filter(fn (array $group): bool => $group['inBulk'])->flatMap(fn (array $group): array => array_map(fn (array $move): string => "{$group['project']}: ".Str::afterLast($move['image'], '/')." {$move['from']} → {$move['to']}", array_values($group['moves'])))->unique()->values(),
            'lastCheck' => $records->max('checked_at'),
        ]);
    }

    public function checkAll(Request $request): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $servers = $this->accessibleServers($request)
            ->when($request->filled('server'), fn (Builder $query) => $query->whereKey($request->integer('server')))
            ->get();
        // Asked for by hand, a check also asks the registries, whatever the age of their last answer.
        $servers->each(fn (Server $server) => InspectServerJob::start($server, true));

        return $this->back($request, "Checking {$servers->count()} ".Str::plural('server', $servers->count()).'. This page refreshes until '.($servers->count() === 1 ? 'it is' : 'they are').' done.');
    }

    public function check(Request $request, int $server): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        InspectServerJob::start($this->accessibleServers($request)->findOrFail($server), true);

        return $this->back($request);
    }

    /**
     * Restart, stop or start one container.
     */
    public function container(Request $request, int $server, string $name, string $action): RedirectResponse
    {
        $server = $this->manageableServer($request, $server);

        abort_unless(in_array($action, DockerAction::CONTAINER_ACTIONS, true), 404);

        $started = Shell::validName($name) ? RunActionJob::start($server, DockerAction::CONTAINER, $name, $action, $request->user()?->id) : null;

        return $this->back($request, $started
            ? ucfirst($action)." of {$name} on {$server->name} was started. This page refreshes until it is done."
            : "Nothing was done: {$server->name} has no container of that name in its last listing, or something is already being done to it.");
    }

    /**
     * Restart a compose project, pull its images and bring it up again ("update"), or switch whether "Update all
     * projects" includes it ("bulk").
     */
    public function project(Request $request, int $server, string $name, string $action): RedirectResponse
    {
        $server = $this->manageableServer($request, $server);

        abort_unless(in_array($action, [...DockerAction::PROJECT_ACTIONS, 'bulk'], true), 404);

        if ($action === 'bulk') {
            $record = DockerServer::query()->where('server_id', $server->id)->first();
            abort_if($record === null || ! Shell::validName($name) || $record->project($name) === null, 404);

            $manual = array_values(array_diff($record->manual_projects ?? [], [$name]));
            $record->update(['manual_projects' => $request->boolean('exclude') ? [...$manual, $name] : $manual]);

            return $this->back($request);
        }

        $started = Shell::validName($name) ? RunActionJob::start($server, DockerAction::PROJECT, $name, $action, $request->user()?->id) : null;

        return $this->back($request, match (true) {
            $started === null => "Nothing was done: {$server->name} has no such project in its last listing, its compose files are not known, or something is already being done to it.",
            $action === 'update' => "Pulling the images of {$name} on {$server->name} and bringing it up again. This page refreshes until it is done.",
            default => "Restarting {$name} on {$server->name}. This page refreshes until it is done.",
        });
    }

    /**
     * Pull and bring up every project that has a newer image waiting and that the user may change, except the
     * projects taken out of this.
     */
    public function updateAll(Request $request): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $servers = $this->accessibleServers($request)
            ->when($request->filled('server'), fn (Builder $query) => $query->whereKey($request->integer('server')))
            ->with('project')->get();
        $records = $this->records($servers);
        $actions = Listing::lastActions($servers->pluck('id')->all());
        $started = 0;

        foreach ($servers as $server) {
            foreach (Listing::server($server, $records->get($server->id), $actions, $this->canManage($request, $server))['groups'] as $group) {
                if ($group['inBulk'] && RunActionJob::start($server, DockerAction::PROJECT, (string) $group['project'], 'update', $request->user()?->id) !== null) {
                    $started++;
                }
            }
        }

        return $this->back($request, $started === 0
            ? 'No project has a newer image waiting that can be pulled from here.'
            : "Updating {$started} ".Str::plural('project', $started).'. This page refreshes until '.($started === 1 ? 'it is' : 'they are').' done.');
    }

    /**
     * The last lines of a container's log, read from the server now.
     */
    public function logs(Request $request, Operator $operator, int $server, string $name): View
    {
        app(SchemaManager::class)->ensureInstalled();

        // What a container writes can hold what nobody but the people who run the server should read: addresses,
        // tokens in URLs, data of customers. So the log takes what an action takes.
        $server = $this->manageableServer($request, $server);
        $record = DockerServer::query()->where('server_id', $server->id)->first();

        abort_if($record === null || ! Shell::validName($name) || $record->container($name) === null, 404);

        $lines = max(10, min((int) $request->query('lines', (string) config('docker-overview.log_lines', 200)), (int) config('docker-overview.log_lines_max', 2000)));

        return $this->page($request, 'logs', [
            'server' => $server,
            'container' => $record->container($name),
            'lines' => $lines,
            'log' => $operator->logs($server, $record, $name, $lines),
        ]);
    }

    /**
     * The numbers for the entry in Vito's navigation.
     */
    public function summary(Request $request): JsonResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $records = DockerServer::query()->whereIn('server_id', $this->accessibleServers($request)->select('servers.id'))->get()
            ->filter(fn (DockerServer $record): bool => $record->hasDocker());

        return response()->json([
            'servers' => $records->count(),
            'containers' => $records->sum(fn (DockerServer $record): int => count($record->containerList())),
            // Projects, and containers outside compose, that have a newer image waiting for the tag they name.
            'outdated' => $records->sum(fn (DockerServer $record): int => count(array_unique([...array_keys($record->outdatedProjects()), ...array_keys(array_filter(array_diff_key($record->groups(), ['' => 1]), fn (array $group): bool => $record->versionMoves((string) $group['project']) !== []))]))
                + count(array_filter($record->groups()['']['containers'] ?? [], $record->isOutdated(...)))),
            'problems' => $records->sum(fn (DockerServer $record): int => count($record->problems())),
        ]);
    }

    public function asset(string $stamp, string $file): BinaryFileResponse
    {
        $path = dirname(__DIR__, 2).'/resources/assets/'.basename($file);

        abort_unless(is_file($path), 404);

        return response()->file($path, ['Content-Type' => 'text/javascript; charset=UTF-8', 'Cache-Control' => 'public, max-age=31536000, immutable']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function page(Request $request, string $view, array $data): View
    {
        $views = dirname(__DIR__, 2).'/resources/views';
        $embed = $request->boolean('embed');
        // What every address of the page carries on: the frame it runs in, the server it is about, the filter.
        $keep = array_filter(['embed' => $embed ? 1 : null, 'server' => $request->filled('server') ? $request->integer('server') : null]);

        return view()->file("{$views}/{$view}.blade.php", [
            ...$data,
            'embed' => $embed,
            'keep' => $keep,
            'head' => view()->file("{$views}/head.blade.php", [
                'embed' => $embed,
                'refresh' => ($data['checking'] ?? false) || ($data['acting'] ?? false),
                'title' => $view === 'logs' ? 'Log of '.$data['container']['name'] : 'Docker Overview',
            ])->render(),
        ]);
    }

    private function back(Request $request, ?string $message = null): RedirectResponse
    {
        $redirect = redirect()->to(Urls::index($request->only('show', 'embed', 'server')));

        return $message === null ? $redirect : $redirect->with('docker-overview.status', $message);
    }

    /**
     * @param  Collection<int, Server>  $servers
     * @return Collection<int, DockerServer>
     */
    private function records(Collection $servers): Collection
    {
        return DockerServer::query()->whereIn('server_id', $servers->pluck('id')->all())->get()->keyBy('server_id');
    }

    /**
     * Restarting and updating change what runs on a server, so they take what Vito asks for managing the server.
     */
    private function canManage(Request $request, Server $server): bool
    {
        return (bool) $request->user()?->can('manage', $server);
    }

    private function manageableServer(Request $request, int $id): Server
    {
        app(SchemaManager::class)->ensureInstalled();

        $server = $this->accessibleServers($request)->with('project')->findOrFail($id);

        abort_unless($this->canManage($request, $server), 403);

        return $server;
    }

    /**
     * The servers of all projects the user is a member of. Reading what runs needs no more than read access;
     * actions are checked on top of this, see canManage().
     *
     * @return Builder<Server>
     */
    private function accessibleServers(Request $request): Builder
    {
        return CheckCommand::checkableServers()->whereIn('servers.id', $request->user()->allServers()->select('servers.id'));
    }
}
