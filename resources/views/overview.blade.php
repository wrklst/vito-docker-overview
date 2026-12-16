@php
    use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
    use App\Vito\Plugins\Wrklst\VitoDockerOverview\Urls;

    $icon = fn (string $paths): \Illuminate\Support\HtmlString => new \Illuminate\Support\HtmlString('<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$paths.'</svg>');
    $icons = [
        'logs' => $icon('<path d="M4 6h16M4 12h16M4 18h10"/>'),
        'restart' => $icon('<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/>'),
        'stop' => $icon('<rect x="6" y="6" width="12" height="12" rx="1.5" fill="currentColor"/>'),
        'start' => $icon('<path d="M7 4.5v15l12-7.5z" fill="currentColor"/>'),
        'more' => $icon('<circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/>'),
    ];

    $updateQuestion = fn (string $project, string $server, array $moves): string => "Update {$project} on {$server}?\n\n"
        .($moves === [] ? '' : "New versions:\n".collect($moves)->map(fn (array $move): string => Str::afterLast($move['image'], '/')." {$move['from']} → {$move['to']}")->unique()->implode("\n")."\n\n")
        .'The project is saved first, updated, migrated and checked. If it does not come up again, it goes back to what it was, with its data.';

    // One word and one colour per container. What is fine is green, what was stopped is grey, only trouble is red.
    $state = fn (array $container): array => match (true) {
        $container['state'] === 'restarting' => ['Keeps restarting', 'bad'],
        $container['health'] === 'unhealthy' => ['Unhealthy', 'bad'],
        $container['state'] === 'running' && $container['health'] === 'starting' => ['Starting', 'busy'],
        $container['state'] === 'running' => ['Running', 'ok'],
        $container['state'] === 'exited' && $container['problem'] => ['Crashed', 'bad'],
        DockerServer::isOneOff($container) => ['Finished', 'off'],
        in_array($container['state'], ['exited', 'created'], true) => ['Stopped', 'off'],
        default => [ucfirst((string) $container['state']), $container['problem'] ? 'bad' : 'off'],
    };
    $doing = ['restart' => 'Restarting…', 'stop' => 'Stopping…', 'start' => 'Starting…', 'update' => 'Updating…'];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'system') === 'dark'])>
{!! $head !!}
<body>
<main>
    <div class="head">
        <div>
            <h1>{{ $only ? 'Docker on '.$only->name : 'Docker' }}</h1>
            @if ($checking) <p class="muted">Checking…</p>
            @elseif ($lastCheck) <p class="muted">Checked {{ $lastCheck->diffForHumans() }}</p>
            @endif
        </div>
        <div class="actions">
            @if ($only)
                <a class="btn" href="{{ Urls::index(array_diff_key($keep, ['server' => 1])) }}" @if ($embed) data-all-servers @endif>All servers</a>
            @elseif (! $embed)
                <a class="btn" href="{{ Urls::servers() }}">Back to servers</a>
            @endif
            <form method="POST" action="{{ Urls::checkAll($keep) }}">
                @csrf
                <button class="btn" type="submit" @disabled($checking)>Check for updates</button>
            </form>
            @if ($bulk > 0)
                <form method="POST" action="{{ Urls::updateAll($keep) }}"
                      data-confirm="{{ "Update {$bulk} ".Str::plural('project', $bulk)."?\n\n".($bulkMoves->isNotEmpty() ? "New versions:\n".$bulkMoves->take(15)->implode("\n").($bulkMoves->count() > 15 ? "\n… and ".($bulkMoves->count() - 15).' more' : '')."\n\n" : '').'Each project is saved first, updated, migrated and checked. One that does not come up again goes back to what it was, with its data.' }}">
                    @csrf
                    <button class="btn btn-primary" type="submit">Update all ({{ $bulk }})</button>
                </form>
            @endif
        </div>
    </div>

    {{-- What was started shows where it happens. Only an answer that shows nowhere else is said here. --}}
    @if (session('docker-overview.status') && ! $checking && ! $acting)
        <p class="notice" role="status">{{ session('docker-overview.status') }}</p>
    @endif

    @forelse ($rows as $row)
        @php
            /** @var DockerServer|null $record */
            $record = $row['record'];
            $server = $row['server'];
        @endphp
        <section class="server">
            {{-- Inside Vito's layout the page runs in a frame; the link has to leave it. --}}
            @if (! $only || $record?->isStale())
                <h2>
                    @if (! $only) <a href="{{ Urls::server($server->id) }}" target="_top">{{ $server->name }}</a> @endif
                    @if ($record?->isStale()) <span class="muted">as of {{ $record->checked_at?->diffForHumans() }}</span> @endif
                </h2>
            @endif

            @if ($record?->status === DockerServer::NO_DOCKER)
                <div class="card empty"><p>Docker is not installed on this server.</p></div>
            @elseif ($record?->status === DockerServer::FAILED)
                <div class="card empty">
                    <p>Docker could not be asked on this server.</p>
                    <p class="muted">{{ $record->error }}</p>
                </div>
            @elseif (! $record?->hasDocker())
                <div class="card empty"><p class="muted">Being checked for the first time…</p></div>
            @elseif ($row['groups'] === [])
                <div class="card empty"><p class="muted">No containers.</p></div>
            @endif

            <div class="cards">
                @foreach ($record?->hasDocker() && $record->status !== DockerServer::FAILED ? $row['groups'] : [] as $group)
                    @php
                        $project = $group['project'];
                        $services = array_count_values(array_filter(array_column($group['shown'], 'service')));
                        $running = $group['action']?->isRunning() ? $group['action'] : null;
                        $manage = $project !== null && $row['canManage'];
                    @endphp
                    <article class="card">
                        <header>
                            <h3>{{ $project ?? 'Single containers' }}</h3>
                            @if ($running)
                                <span class="state busy">{{ $running->isWaiting() ? 'Waiting…' : $doing[$running->action] }}</span>
                            @elseif ($manage)
                                @if ($group['canUpdate'] && $group['waiting'])
                                    <form method="POST" action="{{ Urls::project($server->id, $project, 'update', $keep) }}" data-confirm="{{ $updateQuestion($project, $server->name, $group['moves']) }}">
                                        @csrf
                                        <button class="btn btn-small btn-primary" type="submit" @disabled($group['busy']) aria-label="Update {{ $project }}">Update</button>
                                    </form>
                                @endif
                                @if (count($group['shown']) > 1)
                                    <form method="POST" action="{{ Urls::project($server->id, $project, 'restart', $keep) }}" data-confirm="{{ "Restart {$project} on {$server->name}?\n\nAll its services are away for a moment." }}">
                                        @csrf
                                        <button class="btn btn-small" type="submit" @disabled($group['busy']) aria-label="Restart {{ $project }}">Restart</button>
                                    </form>
                                @endif
                                @if ($group['canUpdate'])
                                    <details class="menu">
                                        <summary class="tool" title="More" aria-label="More for {{ $project }}">{{ $icons['more'] }}</summary>
                                        <div>
                                            @if (! $group['waiting'])
                                                <form method="POST" action="{{ Urls::project($server->id, $project, 'update', $keep) }}" data-confirm="{{ "Apply the compose file of {$project} on {$server->name}?\n\nIts images are pulled, and services whose image or settings changed are started anew." }}">
                                                    @csrf
                                                    <button type="submit" @disabled($group['busy'])>Apply compose file</button>
                                                </form>
                                            @endif
                                            <form method="POST" action="{{ Urls::project($server->id, $project, 'bulk', $keep) }}">
                                                @csrf
                                                <input type="hidden" name="exclude" value="{{ $group['manual'] ? 0 : 1 }}">
                                                <button type="submit">{{ $group['manual'] ? 'Include in "Update all"' : 'Leave out of "Update all"' }}</button>
                                            </form>
                                        </div>
                                    </details>
                                @endif
                            @endif
                        </header>

                        @if ($group['failure'])
                            <details class="failure">
                                <summary>{{ ucfirst($group['failure']->action) }} failed {{ ($group['failure']->finished_at ?? $group['failure']->created_at)?->diffForHumans() }}</summary>
                                <pre>{{ $group['failure']->tail(40) ?: 'The server gave no answer.' }}</pre>
                            </details>
                        @endif

                        <ul>
                            @foreach ($group['shown'] as $container)
                                @php
                                    $name = $container['name'];
                                    $busy = $container['action']?->isRunning() ? $container['action'] : null;
                                    [$label, $class] = $busy ? [$busy->isWaiting() ? 'Waiting…' : $doing[$busy->action], 'busy'] : $state($container);
                                    $up = in_array($container['state'], ['running', 'restarting', 'paused'], true);
                                @endphp
                                <li>
                                    <div class="service">
                                        <span class="dot {{ $class }}"></span>
                                        <span class="what">
                                            <b title="{{ $name }}">{{ $container['service'] && $services[$container['service']] === 1 ? $container['service'] : $name }}</b>
                                            @if ($container['moves_to']) <span class="new">{{ $container['tag'] }} → {{ $container['moves_to'] }}</span>
                                            @elseif ($group['canUpdate'] && $container['update'] === DockerServer::OUTDATED) <span class="new">{{ $container['tag'] }} · update available</span>
                                            @elseif ($container['tag'] && $container['tag'] !== 'latest') <span class="muted">{{ $container['tag'] }}</span>
                                            @endif
                                        </span>
                                        <span class="state {{ $class }}">{{ $label }}</span>
                                        @if ($row['canManage'])
                                            <span class="tools">
                                                <a class="tool" href="{{ Urls::logs($server->id, $name, $keep) }}" title="Log" aria-label="Log of {{ $name }}">{{ $icons['logs'] }}</a>
                                                @if ($up)
                                                    <form method="POST" action="{{ Urls::container($server->id, $name, 'restart', $keep) }}" data-confirm="{{ "Restart {$name} on {$server->name}?" }}">
                                                        @csrf
                                                        <button class="tool" type="submit" @disabled($container['busy']) title="Restart" aria-label="Restart {{ $name }}">{{ $icons['restart'] }}</button>
                                                    </form>
                                                    <form method="POST" action="{{ Urls::container($server->id, $name, 'stop', $keep) }}" data-confirm="{{ "Stop {$name} on {$server->name}?\n\nIt stays stopped until it is started again. Nothing is removed." }}">
                                                        @csrf
                                                        <button class="tool" type="submit" @disabled($container['busy']) title="Stop" aria-label="Stop {{ $name }}">{{ $icons['stop'] }}</button>
                                                    </form>
                                                @else
                                                    <form method="POST" action="{{ Urls::container($server->id, $name, 'start', $keep) }}">
                                                        @csrf
                                                        <button class="tool" type="submit" @disabled($container['busy']) title="Start" aria-label="Start {{ $name }}">{{ $icons['start'] }}</button>
                                                    </form>
                                                @endif
                                            </span>
                                        @endif
                                    </div>
                                    @if ($container['failure'])
                                        <details class="failure">
                                            <summary>{{ ucfirst($container['failure']->action) }} failed {{ ($container['failure']->finished_at ?? $container['failure']->created_at)?->diffForHumans() }}</summary>
                                            <pre>{{ $container['failure']->tail(40) ?: 'The server gave no answer.' }}</pre>
                                        </details>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </article>
                @endforeach
            </div>
        </section>
    @empty
        <div class="card empty" style="margin-top:24px"><p class="muted">{{ $checking ? 'Looking for Docker on your servers…' : 'None of your servers has Docker.' }}</p></div>
    @endforelse
</main>
<script>
    // Whatever stops or restarts something asks first. The question is text of the page, never code.
    document.addEventListener('submit', (event) => {
        const question = event.target.dataset ? event.target.dataset.confirm : null;
        if (question && !window.confirm(question)) event.preventDefault();
    });
    // A menu closes when something else is clicked.
    document.addEventListener('click', (event) => {
        document.querySelectorAll('details.menu[open]').forEach((menu) => menu.contains(event.target) || menu.removeAttribute('open'));
    });
</script>
@if ($embed)
    <script>
        // "All servers" leaves the page of the one server in Vito, too.
        document.querySelector('[data-all-servers]')?.addEventListener('click', (event) => {
            if (window.parent === window) return;
            event.preventDefault();
            window.parent.postMessage('docker-overview:all', location.origin);
        });
    </script>
@endif
</body>
</html>
