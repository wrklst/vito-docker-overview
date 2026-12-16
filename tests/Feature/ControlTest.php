<?php

use App\Enums\UserRole;
use App\Facades\Notifier;
use App\Facades\SSH;
use App\Models\Server;
use App\Models\ServerLog;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Control\Operator;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Jobs\RunActionJob;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerAction;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Plugin;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Urls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

require_once __DIR__.'/../fixtures.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    SchemaManager::forget();
    $this->actingAs($this->user);
    $plugin = new Plugin;
    $plugin->install();
    $plugin->boot();
    Queue::fake();
    Cache::flush();
    Http::fake([
        'registry-1.docker.io/v2/library/postgres/manifests/18' => Http::response('', 200, ['Docker-Content-Digest' => DKO_POSTGRES_DIGEST]),
        'hub.docker.com/*' => Http::response(['next' => null, 'results' => []]),
        'ghcr.io/v2/*/tags/list*' => Http::response(['tags' => []]),
        '*' => Http::response('', 500),
    ]);
    $this->server->update(['name' => 'apps-one']);
    $this->record = dkoRecord($this->server, ['updates' => ['postgres:18' => dkoUpdate(DockerServer::OUTDATED)], 'updates_checked_at' => now()]);
});

/**
 * Whether a script of the plugin holds anything that removes containers, images, volumes or networks.
 */
function dkoRemoves(string $text): bool
{
    return preg_match('/\b(rm|rmi|prune|down|kill)\b|--(remove-orphans|volumes|rmi|force-recreate)\b/', $text) === 1;
}

test('a restart is queued and the container is shown as being restarted', function (): void {
    $this->post(Urls::container($this->server->id, 'calendar-app-1', 'restart'))->assertRedirect(Urls::index())->assertSessionHas('docker-overview.status');

    $action = DockerAction::query()->sole();

    expect($action)->scope->toBe('container')->target->toBe('calendar-app-1')->action->toBe('restart')->status->toBe(DockerAction::RUNNING)->user_id->toBe($this->user->id);
    Queue::assertPushed(RunActionJob::class, fn (RunActionJob $job): bool => $job->actionId === $action->id);

    $this->get(Urls::index())->assertOk()->assertSee('Restarting…')->assertSee('http-equiv="refresh"', false);

    // While it runs, nothing else is started on the container or on its project.
    $this->post(Urls::container($this->server->id, 'calendar-app-1', 'stop'))->assertRedirect();
    $this->post(Urls::project($this->server->id, 'calendar', 'update'))->assertRedirect();
    Queue::assertPushed(RunActionJob::class, 1);

    // Another project is not held up by it.
    $this->post(Urls::container($this->server->id, 'helpdesk-rails-1', 'stop'))->assertRedirect();
    Queue::assertPushed(RunActionJob::class, 2);
});

test('only containers and projects of the last listing are ever passed on', function (string $name): void {
    $this->post('/'.Urls::PREFIX."/servers/{$this->server->id}/containers/".rawurlencode($name).'/restart');
    $this->post('/'.Urls::PREFIX."/servers/{$this->server->id}/projects/".rawurlencode($name).'/restart');
    $this->post('/'.Urls::PREFIX."/servers/{$this->server->id}/projects/".rawurlencode($name).'/update');
    $this->get('/'.Urls::PREFIX."/servers/{$this->server->id}/containers/".rawurlencode($name).'/logs')->assertNotFound();

    Queue::assertNothingPushed();

    expect(DockerAction::query()->count())->toBe(0)
        ->and(app(Operator::class)->script($this->record, 'container', $name, 'restart'))->toBeNull()
        ->and(app(Operator::class)->script($this->record, 'project', $name, 'update'))->toBeNull()
        ->and(app(Operator::class)->logs($this->server, $this->record, $name, 10)['ok'])->toBeFalse();
})->with([
    'not on the server' => ['not-installed'],
    'a command after the name' => ['calendar-app-1; reboot'],
    'a command inside the name' => ['calendar-app-1$(reboot)'],
    'backticks' => ['`reboot`'],
    'an option' => ['--help'],
    'a quote' => ["calendar-app-1' -f '"],
    'a line break' => ["calendar-app-1\nreboot"],
    'a path' => ['../calendar'],
    'a pipe' => ['calendar|reboot'],
    'a space' => ['calendar-app-1 helpdesk-rails-1'],
]);

test('what can be done is restart, stop and start for a container and restart and update for a project', function (): void {
    $this->post(Urls::container($this->server->id, 'calendar-app-1', 'rm'))->assertNotFound();
    $this->post(Urls::container($this->server->id, 'calendar-app-1', 'kill'))->assertNotFound();
    $this->post(Urls::container($this->server->id, 'calendar-app-1', 'update'))->assertNotFound();
    $this->post(Urls::project($this->server->id, 'calendar', 'down'))->assertNotFound();
    $this->post(Urls::project($this->server->id, 'calendar', 'stop'))->assertNotFound();

    $operator = app(Operator::class);

    expect($operator->script($this->record, 'container', 'calendar-app-1', 'rm'))->toBeNull()
        ->and($operator->script($this->record, 'project', 'calendar', 'down'))->toBeNull()
        ->and($operator->script($this->record, 'volume', 'calendar', 'restart'))->toBeNull()
        // A project is not a container and the other way round.
        ->and($operator->script($this->record, 'container', 'calendar', 'restart'))->toBeNull()
        ->and($operator->script($this->record, 'project', 'calendar-app-1', 'restart'))->toBeNull();

    Queue::assertNothingPushed();
});

test('actions take write access to the project, reading does not', function (): void {
    $member = User::factory()->create();
    $this->server->project->users()->create(['user_id' => $member->id, 'role' => UserRole::USER]);
    $member->update(['current_project_id' => $this->server->project_id]);
    $this->actingAs($member);

    $this->get(Urls::index())->assertOk()->assertSee('calendar-app-1')->assertDontSee('>Logs</a>', false)
        ->assertDontSee('Restart all')->assertDontSee('>Pull and up</button>', false)->assertDontSee('data-confirm', false)->assertDontSee('Update all ( (')->assertDontSee('aria-pressed', false);

    $this->post(Urls::container($this->server->id, 'calendar-app-1', 'restart'))->assertForbidden();
    $this->post(Urls::container($this->server->id, 'calendar-app-1', 'stop'))->assertForbidden();
    // What a container writes can hold secrets, so its log takes what an action takes.
    $this->get(Urls::logs($this->server->id, 'calendar-app-1'))->assertForbidden();
    $this->post(Urls::project($this->server->id, 'calendar', 'restart'))->assertForbidden();
    $this->post(Urls::project($this->server->id, 'calendar', 'update'))->assertForbidden();
    $this->post(Urls::project($this->server->id, 'calendar', 'bulk'), ['exclude' => 1])->assertForbidden();
    $this->post(Urls::updateAll())->assertRedirect();
    // Checking only reads, so every member may.
    $this->post(Urls::check($this->server->id))->assertRedirect();

    Queue::assertNotPushed(RunActionJob::class);
    expect(DockerAction::query()->count())->toBe(0)->and($this->record->refresh()->manual_projects)->toBeNull();
});

test('the owner sees the actions, each disruptive one with a question first', function (): void {
    $html = $this->get(Urls::index())->assertOk()
        ->assertSee('Restart all')->assertSee('Pull and up')->assertSee('Update all (1)')->assertSee('Included')
        ->getContent();

    // Where one looks for it: the project with a newer image says "Update", and so does the row of that container.
    expect($html)->toContain('>Update</button>')->toContain('updated as a whole, migrated and checked')
        ->and(substr_count($html, '>Update</button>'))->toBeGreaterThanOrEqual(2);

    expect($html)
        ->toContain('data-confirm="Restart calendar-app-1 on apps-one?"')
        ->toContain('data-confirm="Stop calendar-app-1 on apps-one?')
        ->toContain('data-confirm="Restart all 3 containers of calendar on apps-one?')
        ->toContain('data-confirm="Update calendar on apps-one?')
        ->toContain('data-confirm="Update 1 project?')
        // A stopped container can be started; that needs no question.
        ->toContain(e(Urls::container($this->server->id, 'tracker', 'start')))
        ->not->toContain(e(Urls::container($this->server->id, 'tracker', 'stop')))
        // Containers outside compose have no project to restart or update.
        ->not->toContain('/projects//');
});

test('an update follows a routine: new images first, a checked backup, then the change, and a way back for images and data', function (): void {
    $operator = app(Operator::class);
    $script = $operator->script($this->record, 'project', 'helpdesk', 'update');

    $file = tempnam(sys_get_temp_dir(), 'dko');
    file_put_contents($file, 'set -e; '.$script);
    exec('bash -n '.escapeshellarg($file).' 2>&1', $lines, $status);
    unlink($file);

    $order = array_map(fn (string $step): int|false => strrpos($script, $step), ['say "pull"', 'say "stop"', 'say "backup"', 'CHANGED_DATA=1', 'say "up"', 'say "verify"', 'say "clean up"']);

    expect($status)->toBe(0, implode("\n", $lines))
        ->and($script)->toContain("dk compose -p 'helpdesk' --project-directory '/srv/helpdesk' -f '/srv/helpdesk/compose.yml' -f '/srv/helpdesk/compose.override.yml'")
        ->toContain("PROJECT='helpdesk'; DIR='/srv/helpdesk'")
        // Only what serves the application is stopped for the backup; what ran before has to run afterwards.
        ->toContain("SERVING=\"'helpdesk-rails-1'\"")->toContain("BEFORE=\"'helpdesk-rails-1'\"")
        ->toContain('pg_dump -U "${POSTGRES_USER:-postgres}" -Fc "$DB"')
        ->toContain('The backup failed, so nothing was changed.')
        ->toContain('dropdb -U "${POSTGRES_USER:-postgres}" --force "$DB"')
        ->toContain('vito-rollback/$PROJECT-$service:$TS')
        // Backups are written and old ones removed as root, inside a directory that may belong to the user of a
        // site: only into a real directory of root, never through a link.
        ->toContain('rooted "$dir" || { echo "$dir is not a directory that belongs to root alone')
        ->toContain('is a link now and is not written to')
        // What a project brings itself is run as root, so only when nobody but root can change it.
        ->toContain('trusted "$DIR/.vito/update"')->toContain('have to belong to root')
        ->and($order)->toBe(collect($order)->sort()->values()->all())
        ->and(in_array(false, $order, true))->toBeFalse()
        // Volumes and containers are never removed, and nothing is pruned.
        ->and(preg_match('/\b(prune|down|kill)\b|--(remove-orphans|volumes|rmi|force-recreate)\b|volume rm/', $script))->toBe(0)
        ->and(dkoRemoves($operator->script($this->record, 'project', 'calendar', 'restart')))->toBeFalse()
        ->and(dkoRemoves($operator->script($this->record, 'container', 'calendar-app-1', 'stop')))->toBeFalse()
        ->and(dkoRemoves('docker compose down -v'))->toBeTrue()
        ->and(dkoRemoves('docker system prune'))->toBeTrue();

    // Databases keep running while the application is stopped and they are dumped.
    $calendar = $operator->script($this->record, 'project', 'calendar', 'update');

    expect($calendar)->toContain("SERVING=\"'calendar-app-1'\"")->toContain("DATABASES=\"'calendar-db-1'\"")
        ->toContain("BEFORE=\"'calendar-app-1' 'calendar-db-1' 'calendar-redis-1'\"");
});

test('when the pull fails the project stays as it runs', function (): void {
    $stubs = dkoStubs();
    $run = dkoRun(app(Operator::class)->script($this->record, 'project', 'calendar', 'update'), $stubs, ['DKO_FAILS' => 'pull']);
    [$ok, $log] = app(Operator::class)->parse($run['output']);
    dkoCleanUp($stubs);

    expect($run['status'])->toBe(0, $run['output'])
        ->and($ok)->toBeFalse()
        ->and($log)->toContain('toomanyrequests')->toContain('✗ pull failed.')
        ->and($run['calls'])->toContain(' pull')->not->toContain(' up -d')->not->toContain('docker stop');
});

test('restart, stop and start of a container and the restart of a project run against docker', function (): void {
    $operator = app(Operator::class);
    $stubs = dkoStubs();
    $restart = dkoRun($operator->script($this->record, 'container', 'calendar-app-1', 'restart'), $stubs);
    $stop = dkoRun($operator->script($this->record, 'container', 'calendar-app-1', 'stop'), $stubs);
    $start = dkoRun($operator->script($this->record, 'container', 'tracker', 'start'), $stubs);
    $project = dkoRun($operator->script($this->record, 'project', 'calendar', 'restart'), $stubs);
    $failing = dkoRun($operator->script($this->record, 'container', 'imgproxy', 'restart'), $stubs, ['DKO_FAILS' => 'imgproxy']);
    $without = dkoRun($operator->script($this->record, 'container', 'imgproxy', 'restart'), $stubs, withDocker: false);
    dkoCleanUp($stubs);

    expect($operator->parse($restart['output']))->toBe([true, "— restart\ncalendar-app-1"])
        ->and($operator->parse($stop['output'])[0])->toBeTrue()
        ->and($operator->parse($start['output'])[0])->toBeTrue()
        ->and($operator->parse($project['output'])[0])->toBeTrue()
        ->and($project['calls'])->toContain('docker restart calendar-app-1')->toContain('docker stop calendar-app-1')->toContain('docker start tracker')
        ->toContain('docker compose -p calendar --project-directory /srv/calendar -f /srv/calendar/docker-compose.yml restart')
        ->and($operator->parse($failing['output'])[0])->toBeFalse()
        ->and($operator->parse($failing['output'])[1])->toContain('No such container')->toContain('✗ restart failed.')
        ->and($operator->parse($without['output']))->toBe([false, 'Docker is not installed on the server.'])
        ->and(dkoRemoves($failing['calls']))->toBeFalse();
});

test('a project whose compose files are not known can be restarted, container by container, but not updated', function (): void {
    $record = dkoRecord(Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id]), [], [
        'containers' => [
            dkoContainer('old-web-1', 'redis:8-alpine', ['project' => 'old', 'service' => 'web', 'config_files' => '', 'working_dir' => '']),
            dkoContainer('old-db-1', 'postgres:18', ['project' => 'old', 'service' => 'db', 'config_files' => '', 'working_dir' => '']),
        ],
        'ps' => [],
    ]);
    $record->update(['compose_version' => null]);

    expect($record->canUpdate('old'))->toBeFalse()
        ->and(app(Operator::class)->script($record, 'project', 'old', 'update'))->toBeNull()
        ->and(app(Operator::class)->script($record, 'project', 'old', 'restart'))->toContain("dk restart 'old-db-1'")->toContain("dk restart 'old-web-1'")->not->toContain('compose');

    $this->get(Urls::index(['server' => $record->server_id]))->assertOk()->assertSee('The compose files of this project are not known.')->assertSee('Restart all')->assertDontSee('Pull and up');
});

test('an update is run, written to the logs of the server, and the server is read and asked again', function (): void {
    $this->post(Urls::project($this->server->id, 'calendar', 'update'))->assertRedirect(Urls::index());
    $action = DockerAction::query()->sole();

    $this->get(Urls::index())->assertOk()->assertSee('Waiting for its turn…');

    // The server answers the update, in the words compose 5 used on a real host, and then the new listing.
    $ssh = SSH::fake("###dko:step:pull\n Image postgres:18 Pulling\n 6a1f Pulling fs layer\n 6a1f Downloading [=====>   ] 12MB/90MB\r 6a1f Pull complete\n Image postgres:18 Pulled\n###dko:step:up\n Container calendar-db-1 Recreate\n Container calendar-db-1 Recreated\n Container calendar-db-1 Starting\n Container calendar-db-1 Started\n\n###dko:end\n"
        .dkoListing());

    (new RunActionJob($action->id))->handle(app(Operator::class));

    $ssh->assertExecutedContains("compose -p 'calendar' --project-directory '/srv/calendar' -f '/srv/calendar/docker-compose.yml'");
    $ssh->assertExecutedContains('compose up -d 2>&1 | tail -n 40');

    expect($action->refresh())
        ->status->toBe(DockerAction::DONE)
        ->finished_at->not->toBeNull()
        // The narration of every layer is left out; results stay.
        ->log->toBe("— pull\n Image postgres:18 Pulling\n Image postgres:18 Pulled\n— up\n Container calendar-db-1 Recreate\n Container calendar-db-1 Recreated\n Container calendar-db-1 Starting\n Container calendar-db-1 Started")
        ->and(ServerLog::query()->where('type', 'docker-update')->count())->toBe(1)
        // The action and the listing. The registry is asked by Vito.
        ->and($ssh->getExecutedCommands())->toHaveCount(2)
        // The image that was outdated before is the registry's present one now.
        ->and($this->record->refresh()->updates['postgres:18']['state'])->toBe(DockerServer::CURRENT)
        ->and($this->record->checked_at->diffInSeconds(now()))->toBeLessThan(5);

    $this->get(Urls::index())->assertOk()->assertSee('Pull and up of project calendar')->assertSee('Recreated')->assertDontSee('Updating…')->assertDontSee('http-equiv="refresh"', false);
});

test('a container that ran before and does not run afterwards makes the action a failed one and the project is notified', function (): void {
    Notifier::shouldReceive('send')->once()->withArgs(fn ($server, $notification): bool => $server->is($this->server) && str_contains($notification->rawText(), 'Restart of calendar-app-1 failed on apps-one'));

    $parts = dkoServerParts();
    $parts['containers'][0] = dkoContainer('calendar-app-1', 'ghcr.io/example/calendar:v4.20.3', ['project' => 'calendar', 'service' => 'app', 'state' => 'restarting', 'exit_code' => 1]);
    SSH::fake("###dko:step:restart\ncalendar-app-1\n\n###dko:end\n".dkoListing($parts));

    $action = RunActionJob::start($this->server, 'container', 'calendar-app-1', 'restart');
    (new RunActionJob($action->id))->handle(app(Operator::class));

    expect($action->refresh())->status->toBe(DockerAction::FAILED)
        ->and($action->log)->toContain('Ran before and does not run now: calendar-app-1');

    $this->get(Urls::index())->assertOk()->assertSee('Restart of calendar-app-1 failed')->assertSee('Ran before and does not run now');
});

test('stopping a container is not a failure because it no longer runs, and an action the server refuses is', function (): void {
    Notifier::shouldReceive('send')->once();

    $parts = dkoServerParts();
    $parts['containers'][0] = dkoContainer('calendar-app-1', 'ghcr.io/example/calendar:v4.20.3', ['project' => 'calendar', 'service' => 'app', 'state' => 'exited', 'exit_code' => 143, 'finished_at' => '2026-12-13T10:00:00Z']);
    SSH::fake("###dko:step:stop\ncalendar-app-1\n\n###dko:end\n".dkoListing($parts));

    $stop = RunActionJob::start($this->server, 'container', 'calendar-app-1', 'stop');
    (new RunActionJob($stop->id))->handle(app(Operator::class));

    expect($stop->refresh()->status)->toBe(DockerAction::DONE)
        ->and(collect($this->record->refresh()->containers)->firstWhere('name', 'calendar-app-1')['state'])->toBe('exited');

    SSH::fake()->execWillFail();
    $start = RunActionJob::start($this->server, 'container', 'calendar-app-1', 'start');
    (new RunActionJob($start->id))->handle(app(Operator::class));

    expect($start->refresh())->status->toBe(DockerAction::FAILED)->and($start->log)->toContain('The action could not be run');
});

test('update all projects updates every project with a newer image except those left out of it', function (): void {
    $this->record->update(['updates' => [
        'postgres:18' => dkoUpdate(DockerServer::OUTDATED),
        'example/helpdesk:v6.2.0-arm' => dkoUpdate(DockerServer::OUTDATED),
        // Outside compose there is no project to pull.
        'ghcr.io/example/tracker:2.7.1' => dkoUpdate(DockerServer::OUTDATED),
    ]]);

    $this->post(Urls::project($this->server->id, 'helpdesk', 'bulk'), ['exclude' => 1])->assertRedirect(Urls::index());

    $this->get(Urls::index())->assertOk()->assertSee('Update all (1)')->assertSee('Manual only')->assertSee('Included');

    $this->post(Urls::updateAll())->assertRedirect(Urls::index());

    Queue::assertPushed(RunActionJob::class, 1);
    expect(DockerAction::query()->sole())->scope->toBe('project')->target->toBe('calendar')->action->toBe('update');

    // Left out of the bulk update, the project can still be updated on its own, and be put back.
    $this->post(Urls::project($this->server->id, 'helpdesk', 'update'));
    Queue::assertPushed(RunActionJob::class, 2);

    $this->post(Urls::project($this->server->id, 'helpdesk', 'bulk'), ['exclude' => 0]);
    expect($this->record->refresh()->manual_projects)->toBe([]);

    $this->post(Urls::project($this->server->id, 'not-a-project', 'bulk'), ['exclude' => 1])->assertNotFound();
});

test('an action that got lost does not lock the project for good', function (): void {
    DockerAction::query()->create(['server_id' => $this->server->id, 'scope' => 'project', 'target' => 'calendar', 'action' => 'update', 'status' => DockerAction::RUNNING, 'started_at' => now()->subMinutes(80)]);

    // An update may take an hour; after that it is lost.
    $this->get(Urls::index())->assertOk()->assertSee('Update failed')->assertDontSee('Updating…')->assertDontSee('http-equiv="refresh"', false);

    $this->post(Urls::project($this->server->id, 'calendar', 'update'));
    Queue::assertPushed(RunActionJob::class, 1);

    (new RunActionJob(DockerAction::query()->latest('id')->first()->id))->failed();
    expect(DockerAction::query()->latest('id')->first())->status->toBe(DockerAction::FAILED)->log->toContain('did not finish');
});

test('the log of a container is read from the server and shown, with a refresh and a choice of lines', function (): void {
    $ssh = SSH::fake("###dko:logs\n2026-12-13T10:00:00.000000000Z listening on port 3000\n2026-12-13T10:00:01.000000000Z \e[31mGET /health 200\e[0m <b>fast</b>\n###dko:end is only text here\n\n###dko:end\n");

    $this->get(Urls::logs($this->server->id, 'calendar-app-1', ['lines' => 50]))
        ->assertOk()
        ->assertSee('Log of calendar-app-1')
        ->assertSee('listening on port 3000')
        ->assertSee('GET /health 200 <b>fast</b>')
        ->assertDontSee('<b>fast</b>', false)
        // Whatever the container wrote is its log, also something that looks like the plugin's own marker.
        ->assertSee('###dko:end is only text here')
        ->assertSee('Refresh')
        ->assertSee('Back to the containers');

    $ssh->assertExecutedContains("logs --timestamps --tail 50 'calendar-app-1'");
    expect(ServerLog::query()->count())->toBe(0);

    // The number of lines is a number within limits, whatever is sent.
    $ssh = SSH::fake("###dko:logs\n\n###dko:end\n");
    $this->get(Urls::logs($this->server->id, 'calendar-app-1', ['lines' => '999999; reboot']))->assertOk()->assertSee('The container wrote nothing');
    $ssh->assertExecutedContains("--tail 2000 'calendar-app-1'");
    $ssh->assertNotExecutedContains('reboot');

    $this->get(Urls::logs($this->server->id, 'not-a-container'))->assertNotFound();
});

test('a log that cannot be read says why instead of failing, and the script runs against docker', function (): void {
    SSH::fake()->execWillFail();
    $this->get(Urls::logs($this->server->id, 'calendar-app-1'))->assertOk()->assertSee('The server could not be asked');

    SSH::fake("###dko:no_access\n###dko:end\n");
    $this->get(Urls::logs($this->server->id, 'calendar-app-1', ['embed' => 1]))->assertOk()->assertSee('neither the SSH user nor sudo')
        ->assertSee(e(Urls::index(['embed' => 1])), false);

    // The same script, run for real against the stand-in for docker.
    $captured = SSH::fake("###dko:logs\nx\n###dko:end\n");
    app(Operator::class)->logs($this->server, $this->record, 'calendar-app-1', 25);
    $stubs = dkoStubs();
    $run = dkoRun($captured->getExecutedCommands()[0], $stubs, ['DKO_NEEDS_ROOT' => '1']);
    dkoCleanUp($stubs);

    expect($run['status'])->toBe(0, $run['output'])
        ->and($run['calls'])->toContain('sudo -n docker logs --timestamps --tail 25 calendar-app-1')
        ->and($run['output'])->toContain("###dko:logs\n2026-12-13T10:00:00.000000000Z listening on port 3000");
});

test('a service whose image only exists on the server is left out of the pull, as compose gives up on the whole project otherwise', function (): void {
    // What a real host answered to "compose pull" for a project with such an image:
    // "Image desk-custom:v1 Error pull access denied for desk-custom, repository does not exist or may require 'docker login'"
    $real = dkoRealRecord(Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id]), ['updates' => [
        'desk-custom:v1' => dkoUpdate(DockerServer::LOCAL),
        'postgres:16-alpine' => dkoUpdate(DockerServer::CURRENT),
    ]]);
    $operator = app(Operator::class);

    expect($real->pullableServices('stack'))->toBe(['postgres'])
        ->and($real->localServices('stack'))->toBe(['web'])
        ->and($operator->script($real, 'project', 'stack', 'update'))
        ->toContain("--project-directory '/home/deskexample/desk.example/stack' -f '/home/deskexample/desk.example/stack/docker-compose.yml'")
        ->toContain("compose pull \$BUILDABLE 'postgres' 2>&1")
        ->toContain('compose up -d 2>&1 | tail -n 40')
        // A project that was started with --env-file is called with it again.
        ->and($operator->script($real, 'project', 'envproj', 'update'))
        ->toContain("-f '/home/vito/dko-test/envproj/compose.yaml' --env-file '/home/vito/dko-test/envproj/custom.env'")
        ->toContain('compose pull $BUILDABLE 2>&1');

    // A project of nothing but local images has nothing to pull.
    $real->update(['updates' => ['desk-custom:v1' => dkoUpdate(DockerServer::LOCAL), 'postgres:16-alpine' => dkoUpdate(DockerServer::LOCAL)]]);

    expect($real->canUpdate('stack'))->toBeFalse()
        ->and($operator->script($real, 'project', 'stack', 'update'))->toBeNull()
        ->and($operator->script($real, 'project', 'stack', 'restart'))->not->toBeNull();
});

test('a container that ends right after it was started makes the start a failed one, as a real one did', function (): void {
    Notifier::shouldReceive('send')->once();
    $server = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id]);
    dkoRealRecord($server);
    // "docker start" was content, and the listing afterwards shows the container exited with code 3.
    SSH::fake("###dko:step:start\nfailed-job\n\n###dko:end\n".dkoReal()['raw']);

    $action = RunActionJob::start($server, 'container', 'failed-job', 'start');
    (new RunActionJob($action->id))->handle(app(Operator::class));

    expect($action->refresh())->status->toBe(DockerAction::FAILED)
        ->and($action->log)->toContain('It does not run after this: its state is "exited", exit code 3.');
});

test('a container that runs to its end without an error is no failed restart', function (string $policy, int $code, string $status, string $says): void {
    Notifier::shouldReceive('send')->times($status === DockerAction::FAILED ? 1 : 0);
    // Such as a service that only holds what others share: compose creates it all the same, and it ends at once.
    $parts = dkoServerParts();
    $parts['containers'][0] = dkoContainer('calendar-app-1', 'ghcr.io/example/calendar:v4.20.3', ['project' => 'calendar', 'service' => 'app', 'state' => 'exited', 'exit_code' => $code, 'finished_at' => '2026-12-14T07:07:51Z', 'restart_policy' => $policy]);
    $this->record->update(['containers' => collect($this->record->containers)->map(fn (array $container): array => $container['name'] === 'calendar-app-1' ? [...$container, 'state' => 'exited'] : $container)->all()]);
    SSH::fake("###dko:step:restart\ncalendar-app-1\n\n###dko:end\n".dkoListing($parts));

    $action = RunActionJob::start($this->server, 'container', 'calendar-app-1', 'restart');
    (new RunActionJob($action->id))->handle(app(Operator::class));

    expect($action->refresh())->status->toBe($status)->and($action->log)->toContain($says);
})->with([
    'finished' => ['no', 0, DockerAction::DONE, 'It ran to its end without an error'],
    'meant to keep running' => ['always', 0, DockerAction::FAILED, 'It does not run after this'],
    'ended with an error' => ['no', 3, DockerAction::FAILED, 'It does not run after this'],
]);

test('actions on the same server run one after the other, in the order they were asked for', function (): void {
    $this->post(Urls::project($this->server->id, 'calendar', 'update'))->assertRedirect();
    $this->post(Urls::project($this->server->id, 'helpdesk', 'restart'))->assertRedirect();
    [$first, $second] = DockerAction::query()->orderBy('id')->get()->all();

    // Both are asked for; neither has started.
    expect($first->isWaiting())->toBeTrue()->and($second->isWaiting())->toBeTrue();
    $this->get(Urls::index())->assertOk()->assertSee('Waiting for its turn…');

    // The worker picks the second one up first: it is not its turn, so nothing is sent to the server.
    $ssh = SSH::fake("###dko:step:restart\n###dko:end\n".dkoListing());
    (new RunActionJob($second->id))->handle(app(Operator::class));

    expect($ssh->getExecutedCommands())->toBe([])
        ->and($second->refresh())->status->toBe(DockerAction::RUNNING)->started_at->toBeNull();

    (new RunActionJob($first->id))->handle(app(Operator::class));
    expect($first->refresh())->status->not->toBe(DockerAction::RUNNING)->started_at->not->toBeNull();

    // Now it is.
    (new RunActionJob($second->id))->handle(app(Operator::class));
    expect($second->refresh())->status->toBe(DockerAction::DONE)->started_at->not->toBeNull();

    // Another server does not wait for this one.
    $other = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id]);
    dkoRecord($other);
    $busy = RunActionJob::start($this->server, DockerAction::PROJECT, 'calendar', 'restart');
    $elsewhere = RunActionJob::start($other, DockerAction::PROJECT, 'calendar', 'restart');
    SSH::fake("###dko:step:restart\n###dko:end\n".dkoListing());
    (new RunActionJob($elsewhere->id))->handle(app(Operator::class));

    expect($elsewhere->refresh()->status)->toBe(DockerAction::DONE)->and($busy->refresh()->started_at)->toBeNull();
});

test('an update moves pinned versions, databases only within their major version', function (): void {
    $this->record->update(['updates' => [
        'ghcr.io/example/calendar:v4.20.3' => dkoUpdate(DockerServer::CURRENT, ['newer' => ['v4.21.0', 'v4.20.9'], 'newest' => 'v4.21.0']),
        'postgres:18' => dkoUpdate(DockerServer::CURRENT, ['newer' => ['19'], 'newest' => '19']),
    ]]);

    $moves = $this->record->versionMoves('calendar');
    expect(collect($moves)->pluck('to')->unique()->values()->all())->toBe(['v4.21.0'])
        ->and(collect($moves)->pluck('image')->unique()->values()->all())->toBe(['ghcr.io/example/calendar']);

    // Nothing but a newer version is waiting, and that is enough for "Update" and "Update all".
    $html = $this->get(Urls::index())->assertOk()->assertSee('Update all (1)')->assertSee('→ v4.21.0')->assertSee('v4.20.3 → v4.21.0')->assertSee('Updates (1)')->getContent();
    expect($html)->toContain('>Update</button>');

    $script = resolve(Operator::class)->script($this->record, 'project', 'calendar', 'update');
    expect($script)->toContain("'ghcr.io/example/calendar' 'v4.20.3' 'v4.21.0'")->toContain("FILES=('/srv/calendar/docker-compose.yml'")
        ->not->toContain("move_version 'postgres'")
        // A search that ends early would count as a failure of what it reads from.
        ->and(preg_match('/compose config --images[^\n]*\|\s*grep -q/', (string) $script))->toBe(0);

    $this->post(Urls::updateAll())->assertRedirect();
    expect(DockerAction::query()->sole())->target->toBe('calendar')->action->toBe('update');

    config(['docker-overview.move_versions' => false]);
    expect($this->record->versionMoves('calendar'))->toBe([]);
});

test('a database moves to a newer version of the same major version, and its next one is marked as work by hand', function (): void {
    $listing = fn (string $image, array $newer): DockerServer => tap($this->record)->update([
        'containers' => [['name' => 'shop-db-1', 'project' => 'shop', 'service' => 'db', 'image' => $image, 'image_id' => 'x', 'state' => 'running', 'config_files' => ['/srv/shop/compose.yml'], 'working_dir' => '/srv/shop']],
        'updates' => [$image => dkoUpdate(DockerServer::CURRENT, ['newer' => $newer, 'newest' => $newer[0]])],
    ]);

    expect($listing('postgres:16.3', ['18.1', '17.2', '16.6', '16.4'])->versionMoves('shop'))->toBe(['db' => ['image' => 'postgres', 'from' => '16.3', 'to' => '16.6']])
        ->and($listing('postgres:16', ['18', '17'])->versionMoves('shop'))->toBe([])
        ->and($listing('redis:7.2.0-alpine', ['8.0.1-alpine', '7.4.1-alpine'])->versionMoves('shop')['db']['to'])->toBe('7.4.1-alpine')
        ->and($listing('localhost:5000/shop/db:1.0.0', ['1.1.0'])->versionMoves('shop')['db']['image'])->toBe('localhost:5000/shop/db')
        // An image that is pinned by its digest stays.
        ->and($listing('nginx:1.27.0@sha256:'.str_repeat('a', 64), ['1.27.5'])->versionMoves('shop'))->toBe([]);
});
