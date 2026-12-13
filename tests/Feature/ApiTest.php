<?php

use App\Enums\UserRole;
use App\Facades\SSH;
use App\Models\Project;
use App\Models\Server;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Jobs\InspectServerJob;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Jobs\RunActionJob;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerAction;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Plugin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

require_once __DIR__.'/../fixtures.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    SchemaManager::forget();
    $plugin = new Plugin;
    $plugin->install();
    $plugin->boot();
    Queue::fake();
    Sanctum::actingAs($this->user, ['read', 'write']);

    $this->base = "/api/projects/{$this->server->project_id}/servers/{$this->server->id}/docker";
});

test('the containers of a server are listed over the api with the state of their images', function (): void {
    dkoRecord($this->server, ['updates' => [
        'ghcr.io/example/calendar:v4.20.3' => dkoUpdate(DockerServer::OUTDATED, ['remote_digest' => DKO_NEWER_DIGEST, 'newer' => ['v4.21.0'], 'newest' => 'v4.21.0']),
        'imgproxy-local:latest' => dkoUpdate(DockerServer::LOCAL, ['local_digests' => []]),
        'postgres:18' => dkoUpdate(DockerServer::UNKNOWN, ['reason' => 'The registry limits requests at the moment.']),
    ], 'updates_checked_at' => now()]);

    $this->getJson($this->base)
        ->assertOk()
        ->assertJsonPath('server', $this->server->id)
        ->assertJsonPath('status', 'checked')
        ->assertJsonPath('docker', true)
        ->assertJsonPath('docker_version', '27.3.1')
        ->assertJsonPath('compose_version', '2.29.7')
        ->assertJsonPath('disk.0.type', 'Images')
        ->assertJsonCount(3, 'projects')
        ->assertJsonPath('projects.0.project', 'calendar')
        ->assertJsonPath('projects.0.config_files', ['/srv/calendar/docker-compose.yml'])
        ->assertJsonPath('projects.0.outdated_images', ['ghcr.io/example/calendar:v4.20.3'])
        ->assertJsonPath('projects.0.can_update', true)
        ->assertJsonPath('projects.0.bulk_updates', true)
        ->assertJsonPath('projects.0.containers.0.name', 'calendar-app-1')
        ->assertJsonPath('projects.0.containers.0.service', 'app')
        ->assertJsonPath('projects.0.containers.0.image', 'ghcr.io/example/calendar:v4.20.3')
        ->assertJsonPath('projects.0.containers.0.tag', 'v4.20.3')
        ->assertJsonPath('projects.0.containers.0.version', '4.20.3')
        ->assertJsonPath('projects.0.containers.0.state', 'running')
        ->assertJsonPath('projects.0.containers.0.health', 'healthy')
        ->assertJsonPath('projects.0.containers.0.ports', ['127.0.0.1:3000→3000/tcp'])
        ->assertJsonPath('projects.0.containers.0.cpu', '0.42%')
        ->assertJsonPath('projects.0.containers.0.update.state', 'outdated')
        ->assertJsonPath('projects.0.containers.0.update.remote_digest', DKO_NEWER_DIGEST)
        ->assertJsonPath('projects.0.containers.0.update.newest_version', 'v4.21.0')
        ->assertJsonPath('projects.0.containers.1.update.state', 'unknown')
        ->assertJsonPath('projects.0.containers.1.update.reason', 'The registry limits requests at the moment.')
        // Not asked yet.
        ->assertJsonPath('projects.0.containers.2.update.state', null)
        ->assertJsonPath('projects.1.project', 'helpdesk')
        ->assertJsonPath('projects.1.problems', 1)
        ->assertJsonPath('projects.1.containers.1.problem', true)
        ->assertJsonPath('projects.1.containers.1.exit_code', 1)
        // The containers outside compose.
        ->assertJsonPath('projects.2.project', null)
        ->assertJsonPath('projects.2.can_update', false)
        ->assertJsonPath('projects.2.containers.0.update.state', 'local')
        ->assertJsonPath('projects.2.containers.0.image_labels', ['org.opencontainers.image.title' => 'imgproxy, built here']);
});

test('a server that was never checked or has no docker answers with that, not with an error', function (): void {
    $this->getJson($this->base)->assertOk()->assertJsonPath('status', 'pending')->assertJsonPath('docker', false)->assertJsonPath('projects', []);

    DockerServer::query()->create(['server_id' => $this->server->id, 'status' => DockerServer::NO_DOCKER, 'checked_at' => now()]);

    $this->getJson($this->base)->assertOk()->assertJsonPath('status', 'no_docker')->assertJsonPath('docker', false)->assertJsonPath('projects', []);
});

test('a check is started over the api and asks the registries', function (): void {
    $this->postJson("{$this->base}/check")->assertStatus(202)->assertJsonPath('status', 'checking');

    Queue::assertPushed(InspectServerJob::class, fn (InspectServerJob $job): bool => $job->serverId === $this->server->id && $job->askRegistries);
});

test('containers and projects are controlled over the api and the action can be followed', function (): void {
    dkoRecord($this->server);

    $id = $this->postJson("{$this->base}/containers/calendar-app-1/restart")
        ->assertStatus(202)
        ->assertJsonPath('scope', 'container')->assertJsonPath('target', 'calendar-app-1')->assertJsonPath('action', 'restart')->assertJsonPath('status', 'running')
        ->json('id');

    Queue::assertPushed(RunActionJob::class, fn (RunActionJob $job): bool => $job->actionId === $id);

    // The same container again, or its project, while that runs.
    $this->postJson("{$this->base}/containers/calendar-app-1/stop")->assertStatus(409);
    $this->postJson("{$this->base}/projects/calendar/update")->assertStatus(409);

    $this->postJson("{$this->base}/projects/helpdesk/update")->assertStatus(202)->assertJsonPath('scope', 'project')->assertJsonPath('action', 'update');
    $this->postJson("{$this->base}/containers/tracker/start")->assertStatus(202);

    DockerAction::query()->whereKey($id)->update(['status' => DockerAction::DONE, 'log' => "— restart\ncalendar-app-1", 'finished_at' => now()]);

    $this->getJson("{$this->base}/actions/{$id}")->assertOk()->assertJsonPath('status', 'done')->assertJsonPath('log', "— restart\ncalendar-app-1")->assertJsonPath('tail', "— restart\ncalendar-app-1");
    $this->getJson($this->base)->assertOk()->assertJsonPath('projects.0.containers.0.action.status', 'done')->assertJsonPath('projects.1.action.status', 'running');
    $this->getJson("{$this->base}/actions/999999")->assertNotFound();
});

test('the api refuses what the last listing does not have and what is not an action', function (): void {
    dkoRecord($this->server);

    $this->postJson("{$this->base}/containers/not-installed/restart")->assertNotFound();
    $this->postJson("{$this->base}/containers/".rawurlencode('calendar-app-1; reboot').'/restart')->assertNotFound();
    $this->postJson("{$this->base}/containers/".rawurlencode('$(reboot)').'/restart')->assertNotFound();
    $this->postJson("{$this->base}/containers/calendar-app-1/rm")->assertNotFound();
    $this->postJson("{$this->base}/projects/calendar/down")->assertNotFound();
    $this->postJson("{$this->base}/projects/calendar-app-1/restart")->assertNotFound();
    // The containers outside compose are not a project.
    $this->postJson("{$this->base}/projects/imgproxy/update")->assertNotFound();
    $this->getJson("{$this->base}/containers/not-installed/logs")->assertNotFound();

    Queue::assertNothingPushed();
    expect(DockerAction::query()->count())->toBe(0);
});

test('a project whose compose files are not known cannot be updated over the api', function (): void {
    dkoRecord($this->server, [], ['containers' => [dkoContainer('old-web-1', 'redis:8-alpine', ['project' => 'old', 'service' => 'web', 'config_files' => ''])], 'ps' => []]);

    $this->postJson("{$this->base}/projects/old/update")->assertStatus(422);
    $this->postJson("{$this->base}/projects/old/restart")->assertStatus(202);
});

test('the log of a container is read over the api', function (): void {
    dkoRecord($this->server);
    $ssh = SSH::fake("###dko:logs\n2026-12-13T10:00:00.000000000Z listening on port 3000\n\n###dko:end\n");

    $this->getJson("{$this->base}/containers/calendar-app-1/logs?lines=20")
        ->assertOk()->assertJsonPath('container', 'calendar-app-1')->assertJsonPath('lines', 20)->assertJsonPath('ok', true)
        ->assertJsonPath('log', '2026-12-13T10:00:00.000000000Z listening on port 3000');

    $ssh->assertExecutedContains("--tail 20 'calendar-app-1'");

    SSH::fake()->execWillFail();
    $this->getJson("{$this->base}/containers/calendar-app-1/logs")->assertStatus(502)->assertJsonPath('ok', false);
});

test('reading takes a token that may read, actions one that may write', function (): void {
    dkoRecord($this->server);
    Sanctum::actingAs($this->user, ['read']);

    $this->getJson($this->base)->assertOk();
    $this->postJson("{$this->base}/check")->assertStatus(202);
    $this->postJson("{$this->base}/containers/calendar-app-1/restart")->assertForbidden();
    $this->postJson("{$this->base}/projects/calendar/update")->assertForbidden();

    Queue::assertNotPushed(RunActionJob::class);
});

test('a member who may only read the project cannot control containers, whatever the token', function (): void {
    dkoRecord($this->server);
    $member = User::factory()->create();
    $this->server->project->users()->create(['user_id' => $member->id, 'role' => UserRole::USER]);
    Sanctum::actingAs($member, ['read', 'write']);

    $this->getJson($this->base)->assertOk()->assertJsonPath('projects.0.project', 'calendar');
    $this->postJson("{$this->base}/containers/calendar-app-1/restart")->assertForbidden();
    $this->postJson("{$this->base}/projects/calendar/update")->assertForbidden();

    Queue::assertNotPushed(RunActionJob::class);
});

test('servers of other projects are not reachable over the api, and nothing is without a token', function (): void {
    $stranger = User::factory()->create();
    $project = Project::factory()->create();
    $foreign = Server::factory()->create(['user_id' => $stranger->id, 'project_id' => $project->id]);
    dkoRecord($foreign);

    $this->getJson("/api/projects/{$project->id}/servers/{$foreign->id}/docker")->assertForbidden();
    $this->postJson("/api/projects/{$project->id}/servers/{$foreign->id}/docker/containers/calendar-app-1/restart")->assertForbidden();
    // A server of another project under the own project's address.
    $this->getJson("/api/projects/{$this->server->project_id}/servers/{$foreign->id}/docker")->assertNotFound();
    $this->postJson("/api/projects/{$this->server->project_id}/servers/{$foreign->id}/docker/containers/calendar-app-1/restart")->assertNotFound();

    Queue::assertNothingPushed();

    $this->app['auth']->forgetGuards();
    $this->getJson($this->base)->assertUnauthorized();
});
