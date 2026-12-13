<?php

use App\Models\Application;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\User;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\FileBasedMaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Process;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->app->instance(MaintenanceMode::class, new FileBasedMaintenanceMode(storage_path('framework/testing-down')));
    Config::set('constants.ssh.mux_enabled', false);

    if (InstanceSettings::find(0) === null) {
        InstanceSettings::create(['id' => 0, 'is_registration_enabled' => true]);
    }

    Process::fake(fn () => Process::result(output: ''));
});

function scopeTestOwner(): array
{
    $user = User::factory()->create();
    $team = $user->teams()->first();
    $team->update(['show_boarding' => false]);

    return [$user, $team];
}

function scopeTestServer($team, string $name): array
{
    $key = PrivateKey::create([
        'name' => $name.'-key',
        'private_key' => generateSSHKey('ed25519')['private'],
        'team_id' => $team->id,
    ]);
    $server = Server::factory()->create([
        'name' => $name,
        'ip' => '192.0.2.'.random_int(2, 250),
        'team_id' => $team->id,
        'private_key_id' => $key->id,
    ]);
    $server->settings->update([
        'is_reachable' => true,
        'is_usable' => true,
        'force_disabled' => false,
        'is_terminal_enabled' => true,
    ]);

    return [$server->refresh(), $key];
}

function scopeTestEnvironment($team, string $name): array
{
    $project = Project::create(['name' => $name, 'team_id' => $team->id]);

    return [$project, $project->environments()->first()];
}

function scopeTestActAs(User $user): void
{
    test()->actingAs($user);
    session(['currentTeam' => $user->teams()->first()]);
    Cache::forget('team:'.$user->id);
}

function scopeTestNoRemoteUse(PrivateKey $key): void
{
    Process::assertDidntRun(fn ($process) => str_contains(
        is_array($process->command) ? implode(' ', $process->command) : (string) $process->command,
        $key->getKeyLocation()
    ));
}

function scopeTestVictimService(): array
{
    [, $victimTeam] = scopeTestOwner();
    [$server, $key] = scopeTestServer($victimTeam, 'victim-scope-service-server');
    [$project, $environment] = scopeTestEnvironment($victimTeam, 'victim-scope-service-project');
    $destination = $server->standaloneDockers()->first();
    $service = Service::create([
        'name' => 'victim-scope-service',
        'environment_id' => $environment->id,
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'docker_compose_raw' => "services:\n  app:\n    image: nginx\n",
    ]);
    ServiceApplication::create([
        'name' => 'victim-scope-service-app',
        'service_id' => $service->id,
        'status' => 'running:healthy',
        'image' => 'nginx:victim-scope',
    ]);

    return [$service, $project, $environment, $server, $key];
}

function scopeTestVictimApplication(): array
{
    [, $victimTeam] = scopeTestOwner();
    [$server, $key] = scopeTestServer($victimTeam, 'victim-scope-app-server');
    [$project, $environment] = scopeTestEnvironment($victimTeam, 'victim-scope-app-project');
    $destination = $server->standaloneDockers()->first();
    $application = Application::factory()->create([
        'name' => 'victim-scope-app',
        'environment_id' => $environment->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
    ]);

    return [$application, $project, $environment, $server, $key];
}

it('refuses another teams service terminal with matching or mismatched project uuids', function () {
    [$attacker, $attackerTeam] = scopeTestOwner();
    [$ownProject, $ownEnvironment] = scopeTestEnvironment($attackerTeam, 'attacker-scope-project');
    [$service, $project, $environment, $server, $key] = scopeTestVictimService();

    scopeTestActAs($attacker);

    foreach ([[$ownProject, $ownEnvironment], [$project, $environment]] as [$p, $e]) {
        $response = $this->get(route('project.service.command', [
            'project_uuid' => $p->uuid,
            'environment_uuid' => $e->uuid,
            'service_uuid' => $service->uuid,
        ]));

        expect($response->status())->toBeIn([403, 404]);
        expect($response->getContent())
            ->not->toContain('victim-scope-service-app')
            ->not->toContain($server->ip);
    }

    scopeTestNoRemoteUse($key);
});

it('refuses another teams application and service logs', function () {
    [$attacker, $attackerTeam] = scopeTestOwner();
    [$ownProject, $ownEnvironment] = scopeTestEnvironment($attackerTeam, 'attacker-scope-logs-project');
    [$application, $appProject, $appEnvironment, $appServer, $appKey] = scopeTestVictimApplication();
    [$service, $svcProject, $svcEnvironment, $svcServer, $svcKey] = scopeTestVictimService();

    scopeTestActAs($attacker);

    $requests = [];
    foreach ([[$ownProject, $ownEnvironment], [$appProject, $appEnvironment]] as [$p, $e]) {
        $requests[] = route('project.application.logs', [
            'project_uuid' => $p->uuid,
            'environment_uuid' => $e->uuid,
            'application_uuid' => $application->uuid,
        ]);
    }
    foreach ([[$ownProject, $ownEnvironment], [$svcProject, $svcEnvironment]] as [$p, $e]) {
        $requests[] = route('project.service.logs', [
            'project_uuid' => $p->uuid,
            'environment_uuid' => $e->uuid,
            'service_uuid' => $service->uuid,
        ]);
    }

    foreach ($requests as $url) {
        $response = $this->get($url);

        expect($response->status())->toBeIn([403, 404]);
        expect($response->getContent())
            ->not->toContain($appServer->ip)
            ->not->toContain($svcServer->ip)
            ->not->toContain('victim-scope-service-app');
    }

    scopeTestNoRemoteUse($appKey);
    scopeTestNoRemoteUse($svcKey);
});

it('still opens a team owners own service terminal and application logs', function () {
    [$owner, $team] = scopeTestOwner();
    [$server] = scopeTestServer($team, 'owner-scope-server');
    [$project, $environment] = scopeTestEnvironment($team, 'owner-scope-project');
    $destination = $server->standaloneDockers()->first();
    $application = Application::factory()->create([
        'environment_id' => $environment->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
    ]);
    $service = Service::create([
        'name' => 'owner-scope-service',
        'environment_id' => $environment->id,
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'docker_compose_raw' => "services:\n  app:\n    image: nginx\n",
    ]);

    scopeTestActAs($owner);

    $params = ['project_uuid' => $project->uuid, 'environment_uuid' => $environment->uuid];
    $this->get(route('project.service.command', $params + ['service_uuid' => $service->uuid]))->assertOk();
    $this->get(route('project.application.logs', $params + ['application_uuid' => $application->uuid]))->assertOk();
});
