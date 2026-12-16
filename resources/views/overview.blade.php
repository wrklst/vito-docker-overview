@php
    use App\Vito\Plugins\Wrklst\VitoDockerOverview\Control\SafeUpdate;
    use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerAction;
    use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
    use App\Vito\Plugins\Wrklst\VitoDockerOverview\Urls;
    use Illuminate\Support\Carbon;

    // What a form comes back to: the same filter, the same server, in the same mode.
    $back = ($filter === 'all' ? [] : ['show' => $filter]) + $keep;

    $ago = fn (?string $time): ?string => $time ? Carbon::parse($time)->diffForHumans(short: true) : null;
    $since = fn (?string $time): ?string => $time ? Carbon::parse($time)->diffForHumans(syntax: Carbon::DIFF_ABSOLUTE, short: true) : null;
    $digest = fn (?string $value): string => $value ? substr($value, 0, 19).'…' : '–';

    // How the state of an image reads in the list: label, colour and the sentence behind it.
    $updateQuestion = fn (string $project, string $server, array $moves): string => "Update {$project} on {$server}?\n\n"
        .($moves === [] ? '' : "New versions:\n".collect($moves)->map(fn (array $move): string => Str::afterLast($move['image'], '/')." {$move['from']} → {$move['to']}")->unique()->implode("\n")."\n\n")
        .'The project is saved first, updated as a whole, migrated and checked. If it does not come up again, it goes back to what it was, with its data.';
    $updateBadge = function (array $container): array {
        return match ($container['update']) {
            DockerServer::OUTDATED => ['Newer image', 'warn', 'The registry has a newer image for the tag '.$container['tag'].'. "Update" installs it: the project is pulled and brought up again.'],
            DockerServer::CURRENT => ['Current', 'ok', 'The container runs the image the registry has for the tag '.$container['tag'].'.'],
            DockerServer::LOCAL => ['Local image', 'plain', 'Built or loaded on the server. No registry knows this image, so there is nothing to compare it with.'],
            DockerServer::PINNED => ['Pinned', 'plain', (string) $container['update_reason']],
            DockerServer::UNKNOWN => ['Unknown', 'info', (string) $container['update_reason']],
            default => ['Not asked yet', 'plain', 'The registry was not asked yet. "Check" asks it.'],
        };
    };

    $stateBadge = function (array $container): array {
        return match (true) {
            $container['health'] === 'unhealthy' => ['Unhealthy', 'bad'],
            $container['state'] === 'running' && $container['health'] === 'healthy' => ['Healthy', 'ok'],
            $container['state'] === 'running' && $container['health'] === 'starting' => ['Starting', 'info'],
            $container['state'] === 'running' => ['Running', 'ok'],
            $container['state'] === 'restarting' => ['Restarting', 'bad'],
            $container['state'] === 'exited' && $container['problem'] => ['Exited ('.$container['exit_code'].')', 'bad'],
            // Ran to its end by itself and is not meant to be restarted: a one-off of the project, such as a migration
            // or a service that only exists for others to inherit from. That is not a container somebody stopped.
            $container['state'] === 'exited' && (int) $container['exit_code'] === 0 && in_array($container['restart_policy'], ['no', '', null], true) => ['Finished', 'plain'],
            $container['state'] === 'exited' => ['Stopped', 'plain'],
            default => [ucfirst((string) $container['state']), $container['problem'] ? 'bad' : 'plain'],
        };
    };
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'system') === 'dark'])>
{!! $head !!}
<body>
<main>
    <div class="head">
        <div>
            <h1>{{ $only ? 'Docker on '.$only->name : 'Docker Overview' }}</h1>
            <p class="muted" style="margin-top:4px">
                @if ($only)
                    The containers of this server by compose project, with their versions and the state of their images.
                @else
                    All Docker containers across your servers and projects, with their versions and the state of their images.
                @endif
                @if ($lastCheck) Last check {{ $lastCheck->diffForHumans() }}. @endif
            </p>
        </div>
        <div class="actions">
            @if ($only)
                <a class="btn" href="{{ Urls::index(array_diff_key($keep, ['server' => 1])) }}" @if ($embed) data-all-servers @endif>All servers</a>
            @elseif (! $embed)
                <a class="btn" href="{{ Urls::servers() }}">Back to servers</a>
            @endif
            <form method="POST" action="{{ Urls::checkAll($keep) }}">
                @csrf
                <button class="btn {{ $bulk > 0 ? '' : 'btn-primary' }}" type="submit">{{ $only ? 'Check now' : 'Check all now' }}</button>
            </form>
            @if ($bulk > 0)
                <form method="POST" action="{{ Urls::updateAll($back) }}"
                      data-confirm="{{ "Update {$bulk} ".Str::plural('project', $bulk)."?\n\n".($bulkMoves->isNotEmpty() ? "New versions:\n".$bulkMoves->take(15)->implode("\n").($bulkMoves->count() > 15 ? "\n… and ".($bulkMoves->count() - 15).' more' : '')."\n\n" : '').'Each project is saved first, updated, migrated and checked. One that does not come up again goes back to what it was, with its data. Projects set to "Manual only" are left alone.' }}">
                    @csrf
                    <button class="btn btn-primary" type="submit">Update all ({{ $bulk }})</button>
                </form>
            @endif
        </div>
    </div>

    @if (session('docker-overview.status') || $checking || $acting)
        <p class="notice" role="status">{{ session('docker-overview.status') ?? ($acting ? 'Containers are being worked on. This page refreshes until that is done.' : 'Servers are being checked. This page refreshes until they are done.') }}</p>
    @endif

    <div class="stats">
        <div class="stat"><b>{{ $counts['containers'] }}</b><span class="muted">{{ Str::plural('container', $counts['containers']) }} on {{ $counts['servers'] }} {{ Str::plural('server', $counts['servers']) }}</span></div>
        <div class="stat"><b>{{ $counts['running'] }}</b><span class="muted">running</span></div>
        <div class="stat"><b>{{ $counts['problems'] }}</b><span class="muted">{{ $counts['problems'] === 1 ? 'needs' : 'need' }} a look</span></div>
        <div class="stat"><b>{{ $counts['outdated'] }}</b><span class="muted">{{ Str::plural('project', $counts['outdated']) }} to update</span></div>
        <div class="stat"><b>{{ $counts['versions'] }}</b><span class="muted">{{ Str::plural('image', $counts['versions']) }} with a newer version</span></div>
    </div>

    <nav class="tabs" aria-label="Filter containers">
        @foreach (['all' => 'All', 'outdated' => "Updates ({$counts['outdated']})", 'problems' => "Need a look ({$counts['problems']})", 'failed' => "Could not be checked ({$counts['failed']})"] as $key => $label)
            <a href="{{ Urls::index(($key === 'all' ? [] : ['show' => $key]) + $keep) }}" @if ($filter === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>

    @if ($counts['unchecked'] > 0 && ! $only)
        <p class="muted" style="margin-top:12px">{{ $counts['unchecked'] }} new {{ Str::plural('server', $counts['unchecked']) }} {{ $counts['unchecked'] === 1 ? 'is' : 'are' }} being checked for the first time. {{ $counts['unchecked'] === 1 ? 'It appears' : 'Those that run Docker appear' }} here when that is done; servers without Docker are never listed.</p>
    @endif

    @forelse ($rows as $row)
        @php
            /** @var DockerServer|null $record */
            $record = $row['record'];
            $server = $row['server'];
        @endphp
        <section class="server">
            <div class="server-head">
                <div>
                    <h2>
                        {{ $server->name }}
                        {{-- Inside Vito's layout the page runs in a frame; the link has to leave it. --}}
                        <a class="jump" href="{{ Urls::server($server->id) }}" target="_top" title="Open {{ $server->name }} in Vito" aria-label="Open {{ $server->name }} in Vito">↗</a>
                    </h2>
                    <div class="facts muted">
                        <span>Project {{ $server->project->name }}</span>
                        @if ($record?->hasDocker())
                            <span>Docker {{ $record->docker_version }}@if ($record->via === 'sudo'), asked with sudo @endif</span>
                            <span>{{ $record->compose_version ? 'Compose '.$record->compose_version : 'No docker compose' }}</span>
                            @foreach ($record->disk ?? [] as $use)
                                <span title="{{ $use['count'] }} in all, {{ $use['active'] }} in use, {{ $use['reclaimable'] }} not in use">{{ $use['type'] }} {{ $use['size'] }}</span>
                            @endforeach
                        @endif
                        <span>
                            @if ($record?->status === DockerServer::CHECKING) Checking…
                            @elseif ($record?->checked_at)
                                Listed {{ $record->checked_at->diffForHumans(short: true) }}
                                @if ($record->isStale()) <span class="badge warn">old</span> @endif
                                @if ($record->hasDocker()) · registries asked {{ $record->updates_checked_at?->diffForHumans(short: true) ?? 'never' }} @endif
                            @else Not checked yet @endif
                        </span>
                    </div>
                </div>
                <div class="actions">
                    @if (! $only)
                        <a class="btn btn-small" href="{{ Urls::index(['server' => $server->id] + $keep) }}">Only this server</a>
                    @endif
                    <form method="POST" action="{{ Urls::check($server->id, $back) }}">
                        @csrf
                        <button class="btn btn-small" type="submit" aria-label="Check {{ $server->name }} now">Check</button>
                    </form>
                </div>
            </div>

            @if ($record === null || ($record->docker_version === null && in_array($record->status, [DockerServer::PENDING, DockerServer::CHECKING], true)))
                <div class="card empty">
                    <p style="font-weight:600">Being checked for the first time</p>
                    <p class="muted" style="margin-top:4px">The containers of this server appear here in a moment.</p>
                </div>
            @elseif ($record->status === DockerServer::NO_DOCKER)
                <div class="card empty">
                    <p style="font-weight:600">Docker is not installed on this server</p>
                    <p class="muted" style="margin-top:4px">The server was asked {{ $record->checked_at?->diffForHumans() ?? 'just now' }} and has no <code>docker</code> command. Once Docker is installed, "Check" lists its containers.</p>
                </div>
            @elseif ($record->status === DockerServer::FAILED)
                <div class="card empty">
                    <p style="font-weight:600">Docker could not be asked on this server</p>
                    <p class="muted" style="margin-top:4px">{{ $record->error }}</p>
                </div>
            @elseif ($row['groups'] === [])
                <div class="card empty">
                    <p style="font-weight:600">{{ $filter === 'all' ? 'Docker runs, and has no containers' : 'Nothing matches this filter' }}</p>
                    <p class="muted" style="margin-top:4px">{{ $filter === 'all' ? 'Docker '.$record->docker_version.' answered and listed no container, running or stopped.' : 'Choose another filter above.' }}</p>
                </div>
            @endif

            @foreach ($record?->hasDocker() && $record->status !== DockerServer::FAILED ? $row['groups'] : [] as $group)
                @php
                    /** @var DockerAction|null $did */
                    $did = $group['action'];
                    $project = $group['project'];
                    $count = count($group['containers']);
                @endphp
                <div class="card">
                    <div class="group">
                        <div class="title">
                            <b>{{ $project ?? 'Containers outside compose' }}</b>
                            <span class="badge {{ $group['running'] === $count ? 'ok' : 'plain' }}">{{ $group['running'] }} of {{ $count }} running</span>
                            @if ($group['problems'] > 0) <span class="badge bad">{{ $group['problems'] }} {{ $group['problems'] === 1 ? 'needs' : 'need' }} a look</span> @endif
                            @if ($group['outdated'] !== []) <span class="badge warn">{{ count($group['outdated']) }} newer {{ Str::plural('image', count($group['outdated'])) }}</span> @endif
                            @if ($group['moves'] !== []) <span class="badge warn">{{ count($group['moves']) }} newer {{ Str::plural('version', count($group['moves'])) }}</span> @endif
                            @if ($did?->isRunning()) <span class="badge info">{{ $did->isWaiting() ? 'Waiting for its turn…' : ($did->action === 'update' ? 'Updating…' : 'Restarting…') }}</span>
                            @elseif ($did?->status === DockerAction::FAILED || ($did?->status === DockerAction::RUNNING)) <span class="badge bad">{{ $did->action === 'update' ? 'Update failed' : 'Restart failed' }}</span>
                            @endif
                            @if ($project)
                                <span class="where muted mono">{{ $group['config_files'] !== [] ? implode(', ', $group['config_files']) : 'The compose files of this project are not known.' }}</span>
                            @endif
                        </div>
                        @if ($project && $row['canManage'])
                            <div class="actions">
                                {{-- Visible in the list, not only in a detail: which projects "Update all" leaves alone. --}}
                                @if ($group['canUpdate'])
                                    <form method="POST" action="{{ Urls::project($server->id, $project, 'bulk', $back) }}">
                                        @csrf
                                        <input type="hidden" name="exclude" value="{{ $group['manual'] ? 0 : 1 }}">
                                        <button class="btn btn-small toggle {{ $group['manual'] ? 'off' : 'on' }}" type="submit" aria-pressed="{{ $group['manual'] ? 'false' : 'true' }}"
                                                title="{{ $group['manual'] ? 'Only updated on its own. Click to include it in "Update all" again.' : 'Updated by "Update all". Click to update this project only by hand.' }}"
                                                aria-label="{{ $project }}: {{ $group['manual'] ? 'manual updates only, include in bulk updates' : 'included in bulk updates, switch to manual only' }}">
                                            {{ $group['manual'] ? 'Manual only' : 'Included' }}
                                        </button>
                                    </form>
                                @endif
                                <form method="POST" action="{{ Urls::project($server->id, $project, 'restart', $back) }}"
                                      data-confirm="{{ "Restart all {$count} ".Str::plural('container', $count)." of {$project} on {$server->name}?\n\nThe project is away until its containers are up again." }}">
                                    @csrf
                                    <button class="btn btn-small" type="submit" @disabled($group['busy'])>Restart all</button>
                                </form>
                                @if ($group['canUpdate'])
                                    <form method="POST" action="{{ Urls::project($server->id, $project, 'update', $back) }}"
                                          data-confirm="{{ $group['waiting'] ? $updateQuestion($project, $server->name, $group['moves']) : "Pull the images of {$project} on {$server->name} and bring it up again?\n\nContainers whose image or settings changed are recreated and are away for a moment." }}">
                                        @csrf
                                        <button class="btn btn-small {{ $group['waiting'] ? 'btn-primary' : '' }}" type="submit" @disabled($group['busy'])
                                                title="{{ $group['waiting'] ? 'Installs what is newer for this project.' : 'Pulls the images of this project and brings it up again. Nothing newer is known right now.' }}">{{ $group['waiting'] ? 'Update' : 'Pull and up' }}</button>
                                    </form>
                                @endif
                            </div>
                        @elseif ($project && $group['canUpdate'])
                            <span class="muted">{{ $group['manual'] ? 'Manual only' : 'Included' }}</span>
                        @endif
                    </div>

                    {{-- A failed action stays in view: it is what needs to be read. --}}
                    @if ($did?->log || $did?->isRunning())
                        <details class="group-log" @if ($did->status !== DockerAction::DONE) open @endif>
                            <summary class="muted" style="padding:6px 0">
                                {{ $did->describe() }}:
                                {{ $did->isRunning() ? ($did->isWaiting() ? 'waits until the action before it on this server is done' : 'running since '.$did->started_at?->diffForHumans(short: true)) : ($did->status === DockerAction::DONE ? 'done' : 'failed') }}
                                @if ($did->finished_at) · {{ $did->finished_at->diffForHumans() }} @endif
                            </summary>
                            @if ($did->log) <pre>{{ $did->tail(40) }}</pre> @endif
                        </details>
                    @endif

                    <div class="row cols" aria-hidden="true">
                        <span>Container</span><span>Image</span><span>Version</span><span>State</span><span>Up</span><span>CPU / memory</span><span>Ports</span><span>Update</span><span></span>
                    </div>
                    @foreach ($group['containers'] as $container)
                        @php
                            /** @var DockerAction|null $done */
                            $done = $container['action'];
                            [$stateLabel, $stateClass] = $stateBadge($container);
                            [$updateLabel, $updateClass, $updateText] = $updateBadge($container);
                            $name = $container['name'];
                            $failed = $done !== null && ! $done->isRunning() && $done->status !== DockerAction::DONE;
                        @endphp
                        <details class="container" @if ($failed) open @endif>
                            <summary class="row">
                                <span class="name">
                                    {{ $name }}
                                    @if ($container['service'] && $container['service'] !== $name) <span class="muted">{{ $container['service'] }}</span> @endif
                                    <span class="only-narrow">{{ $container['repository'] }}:{{ $container['tag'] ?? '?' }} · {{ $stateLabel }} · {{ $updateLabel }}</span>
                                </span>
                                <span class="cell mono">{{ $container['repository'] }}</span>
                                <span class="cell num">
                                    {{ $container['tag'] ?? ($container['update'] === DockerServer::PINNED ? 'by digest' : '–') }}
                                    @if ($container['version_label'] && $container['version_label'] !== $container['tag'] && ltrim((string) $container['version_label'], 'v') !== ltrim((string) $container['tag'], 'v'))
                                        <span class="muted" title="What the image says about itself (org.opencontainers.image.version)">{{ Str::limit($container['version_label'], 28) }}</span>
                                    @endif
                                </span>
                                <span class="cell">
                                    @if ($done?->isRunning()) <span class="badge info">{{ ucfirst($done->action === 'stop' ? 'stopp' : $done->action) }}ing…</span>
                                    @else <span class="badge {{ $stateClass }}" @if ($stateLabel === 'Finished') title="Ran to its end without an error and is not set to restart: a one-off of the project. Nothing is wrong." @endif>{{ $stateLabel }}</span>
                                    @endif
                                </span>
                                <span class="cell muted num">
                                    @if ($container['state'] === 'running') {{ $since($container['started_at']) ?? '–' }}
                                    @elseif ($container['finished_at']) <span title="Stopped {{ $container['finished_at'] }}">off {{ $since($container['finished_at']) }}</span>
                                    @else – @endif
                                </span>
                                <span class="cell num">
                                    @if ($container['cpu'] !== null) {{ $container['cpu'] }} · {{ $container['memory'] }} @else <span class="muted" style="display:inline">–</span> @endif
                                </span>
                                <span class="cell mono">{{ $container['ports'] === [] ? '–' : implode(' ', $container['ports']) }}</span>
                                <span class="cell">
                                    <span class="badge {{ $updateClass }}" title="{{ $updateText }}">{{ $updateLabel }}</span>
                                    @if ($container['moves_to']) <span class="badge warn" title="&quot;Update&quot; moves the compose file from {{ $container['tag'] }} to this version and brings the project up with it.">→ {{ $container['moves_to'] }}</span>
                                    @elseif ($container['newest']) <span class="badge info" title="{{ SafeUpdate::isStore((string) $container['image']) ? 'The next major version of a database does not read the files of this one: it needs a dump and a restore by hand, so &quot;Update&quot; does not go there.' : 'Not moved from here: the version is not one this project can be moved to. Change it in the compose file, then pull and up.' }}">{{ $container['newest'] }} by hand</span> @endif
                                </span>
                                <span class="rowtools">
                                    @if ($row['canManage'])
                                        <a class="btn btn-small" href="{{ Urls::logs($server->id, $name, $keep) }}" aria-label="Log of {{ $name }}">Logs</a>
                                        <form method="POST" action="{{ Urls::container($server->id, $name, 'restart', $back) }}" data-confirm="{{ "Restart {$name} on {$server->name}?" }}">
                                            @csrf
                                            <button class="btn btn-small" type="submit" @disabled($container['busy']) aria-label="Restart {{ $name }}">Restart</button>
                                        </form>
                                        {{-- Where one looks for it: next to the container that has a newer image. A project is updated as a whole. --}}
                                        @if ($project && $group['canUpdate'] && ($container['update'] === DockerServer::OUTDATED || $container['moves_to']))
                                            <form method="POST" action="{{ Urls::project($server->id, $project, 'update', $back) }}"
                                                  data-confirm="{{ $updateQuestion($project, $server->name, $group['moves']) }}">
                                                @csrf
                                                <button class="btn btn-small btn-primary" type="submit" @disabled($group['busy']) aria-label="Update {{ $project }}, which {{ $name }} belongs to">Update</button>
                                            </form>
                                        @endif
                                    @endif
                                </span>
                            </summary>
                            <div class="detail">
                                @if ($done?->log)
                                    <div class="log">
                                        <h3>
                                            {{ $done->describe() }} {{ $done->status === DockerAction::DONE ? 'done' : 'failed' }}
                                            @if ($done->finished_at) · {{ $done->finished_at->diffForHumans() }} @endif
                                        </h3>
                                        <pre>{{ $done->tail(40) }}</pre>
                                    </div>
                                @endif
                                <div>
                                    <h3>Container</h3>
                                    <dl>
                                        <dt>State</dt>
                                        <dd>
                                            {{ $container['state'] }}@if ($container['health']), {{ $container['health'] }} @endif
                                            @if ($container['state'] !== 'running' && $container['finished_at']) · exit code {{ $container['exit_code'] }}@if ($container['oom_killed']), killed for using too much memory @endif @endif
                                        </dd>
                                        <dt>{{ $container['state'] === 'running' ? 'Started' : 'Last started' }}</dt>
                                        <dd>{{ $container['started_at'] ? Carbon::parse($container['started_at'])->toDayDateTimeString().' UTC ('.$ago($container['started_at']).')' : '–' }}</dd>
                                        <dt>Restart policy</dt>
                                        <dd>{{ $container['restart_policy'] ?? '–' }} · restarted {{ $container['restart_count'] ?? '?' }} {{ Str::plural('time', (int) $container['restart_count']) }} by Docker</dd>
                                        <dt>Ports</dt>
                                        <dd class="mono">{{ $container['ports'] === [] ? 'none published' : implode(', ', $container['ports']) }}</dd>
                                        <dt>CPU / memory</dt>
                                        <dd>{{ $container['cpu'] !== null ? $container['cpu'].' · '.$container['memory'].' ('.$container['memory_percent'].' of the limit)' : 'not running at the last listing' }}</dd>
                                        @if ($container['service'])
                                            <dt>Compose</dt>
                                            <dd>service {{ $container['service'] }} of {{ $container['project'] }}@if ($container['working_dir']) in <span class="mono">{{ $container['working_dir'] }}</span> @endif</dd>
                                        @endif
                                    </dl>
                                </div>
                                <div>
                                    <h3>Image</h3>
                                    <dl>
                                        <dt>Name</dt>
                                        <dd class="mono">{{ $container['image'] }}</dd>
                                        <dt>Built</dt>
                                        <dd>{{ $container['image_created_at'] ? Carbon::parse($container['image_created_at'])->toFormattedDateString().' ('.$ago($container['image_created_at']).')' : '–' }}@if ($container['platform']) · {{ $container['platform'] }} @endif</dd>
                                        <dt>Update</dt>
                                        <dd>
                                            {{ $updateText }}
                                            @if ($container['update'] === DockerServer::OUTDATED)
                                                <span class="muted mono" style="display:block">here {{ $digest($container['local_digests'][0] ?? null) }} · registry {{ $digest($container['remote_digest']) }}</span>
                                            @endif
                                        </dd>
                                        @if ($container['newer'] !== [])
                                            <dt>Newer versions</dt>
                                            <dd>{{ implode(', ', array_slice($container['newer'], 0, 6)) }}@if (count($container['newer']) > 6) and more @endif. <span class="muted">To move to one, change the tag in the compose file on the server, then "Pull and up".</span></dd>
                                        @elseif ($container['tags_reason'])
                                            <dt>Newer versions</dt>
                                            <dd class="muted">Unknown. {{ $container['tags_reason'] }}</dd>
                                        @endif
                                        @foreach ($container['image_labels'] as $label => $value)
                                            <dt>{{ Str::after($label, 'org.opencontainers.image.') }}</dt>
                                            <dd>{{ $value }}</dd>
                                        @endforeach
                                    </dl>
                                </div>
                                <div class="tools">
                                    @if ($row['canManage'])
                                        <a class="btn btn-small" href="{{ Urls::logs($server->id, $name, $keep) }}">Show log</a>
                                        @if ($container['state'] === 'running' || $container['state'] === 'restarting')
                                            <form method="POST" action="{{ Urls::container($server->id, $name, 'restart', $back) }}" data-confirm="{{ "Restart {$name} on {$server->name}?" }}">
                                                @csrf
                                                <button class="btn btn-small" type="submit" @disabled($container['busy'])>Restart</button>
                                            </form>
                                            <form method="POST" action="{{ Urls::container($server->id, $name, 'stop', $back) }}" data-confirm="{{ "Stop {$name} on {$server->name}?\n\nIt stays stopped until it is started again. Nothing is removed." }}">
                                                @csrf
                                                <button class="btn btn-small" type="submit" @disabled($container['busy'])>Stop</button>
                                            </form>
                                        @else
                                            <form method="POST" action="{{ Urls::container($server->id, $name, 'start', $back) }}">
                                                @csrf
                                                <button class="btn btn-small btn-primary" type="submit" @disabled($container['busy'])>Start</button>
                                            </form>
                                        @endif
                                    @endif
                                    <span class="muted">Container <span class="mono">{{ substr((string) $container['id'], 0, 12) }}</span></span>
                                </div>
                            </div>
                        </details>
                    @endforeach
                </div>
            @endforeach
        </section>
    @empty
        <div class="card empty" style="margin-top:20px">
            <p style="font-weight:600">{{ $filter === 'all' ? 'No server with Docker' : 'Nothing matches this filter' }}</p>
            <p class="muted" style="margin-top:4px">
                {{ $filter === 'all' ? 'Servers that are ready and have Docker installed are listed here with their containers.' : 'Choose another filter above.' }}
            </p>
        </div>
    @endforelse

    @if ($counts['other'] > 0 && $filter === 'all' && ! $only)
        <p class="muted" style="margin-top:16px">{{ $counts['other'] }} {{ Str::plural('server', $counts['other']) }} {{ $counts['other'] === 1 ? 'has' : 'have' }} no Docker and {{ $counts['other'] === 1 ? 'is' : 'are' }} hidden.</p>
    @endif
</main>
<script>
    // Whatever stops or restarts something asks first. The question is text of the page, never code.
    document.addEventListener('submit', (event) => {
        const question = event.target.dataset ? event.target.dataset.confirm : null;
        if (question && !window.confirm(question)) event.preventDefault();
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
