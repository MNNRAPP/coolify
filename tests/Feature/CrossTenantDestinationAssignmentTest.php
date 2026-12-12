<?php

use App\Jobs\ApplicationDeploymentJob;
use App\Livewire\Project\Shared\Destination;
use App\Livewire\Project\Shared\ResourceOperations;
use App\Models\Application;
use App\Models\ApplicationDeploymentQueue;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->attacker = User::factory()->create();
    $this->attackerTeam = Team::factory()->create();
    $this->attacker->teams()->attach($this->attackerTeam->id, ['role' => 'member']);

    $this->victimTeam = Team::factory()->create();

    $this->actingAs($this->attacker);
    session(['currentTeam' => $this->attackerTeam]);
    cache()->forget('team:'.$this->attacker->id);

    InstanceSettings::updateOrCreate(
        ['id' => 0],
        ['fqdn' => 'https://coolify.example.com']
    );

    $this->ownServer = Server::factory()->create([
        'team_id' => $this->attackerTeam->id,
        'ip' => '192.0.2.10',
        'user' => 'root',
        'name' => 'Attacker server',
    ]);
    $this->ownNetwork = $this->ownServer->standaloneDockers()->firstOrFail();

    $this->victimServer = Server::factory()->create([
        'team_id' => $this->victimTeam->id,
        'ip' => '192.0.2.20',
        'user' => 'root',
        'name' => 'Victim server',
    ]);
    $this->victimNetwork = $this->victimServer->standaloneDockers()->firstOrFail();

    $this->project = Project::create([
        'name' => 'Attacker project',
        'team_id' => $this->attackerTeam->id,
    ]);
    $this->environment = $this->project->environments()->where('name', 'production')->firstOrFail();
    $this->application = Application::create([
        'name' => 'Attacker app',
        'git_repository' => 'https://example.com/attacker/app.git',
        'git_branch' => 'main',
        'build_pack' => 'dockerimage',
        'ports_exposes' => '3000',
        'environment_id' => $this->environment->id,
        'destination_id' => $this->ownNetwork->id,
        'destination_type' => StandaloneDocker::class,
    ]);
});

function callDestination(Application $application, string $method, int $networkId, int $serverId): void
{
    try {
        Livewire::test(Destination::class, ['resource' => $application])
            ->call($method, $networkId, $serverId);
    } catch (Throwable $e) {
        // A refusal may surface as an exception. Assertions check persisted state.
    }
}

function teamNetwork(Server $server): StandaloneDocker
{
    $network = new StandaloneDocker([
        'name' => 'team-extra',
        'uuid' => (string) new Cuid2,
        'network' => 'team-extra-'.$server->id,
        'server_id' => $server->id,
    ]);
    $network->saveQuietly();

    return $network;
}

function assertDestinationUnchanged(Application $application, StandaloneDocker $ownNetwork, Server $victimServer, StandaloneDocker $victimNetwork): void
{
    $fresh = $application->fresh();

    expect($fresh->destination_id)->toBe($ownNetwork->id)
        ->and($fresh->destination_type)->toBe(StandaloneDocker::class)
        ->and($fresh->destination->server_id)->toBe($ownNetwork->server_id)
        ->and($fresh->destination->server->team_id)->toBe($ownNetwork->server->team_id);

    $foreignPivot = DB::table('additional_destinations')
        ->where('application_id', $application->id)
        ->where(function ($query) use ($victimServer, $victimNetwork) {
            $query->where('server_id', $victimServer->id)
                ->orWhere('standalone_docker_id', $victimNetwork->id);
        })
        ->exists();
    $anyPivot = DB::table('additional_destinations')
        ->where('application_id', $application->id)
        ->exists();

    expect($foreignPivot)->toBeFalse()
        ->and($anyPivot)->toBeFalse();
}

it('does not promote an application onto another team docker network', function () {
    callDestination($this->application, 'promote', $this->victimNetwork->id, $this->victimServer->id);

    assertDestinationUnchanged($this->application, $this->ownNetwork, $this->victimServer, $this->victimNetwork);
});

it('does not promote a foreign network when the server id belongs to the current team', function () {
    callDestination($this->application, 'promote', $this->victimNetwork->id, $this->ownServer->id);

    assertDestinationUnchanged($this->application, $this->ownNetwork, $this->victimServer, $this->victimNetwork);
});

it('does not promote when the server id belongs to another team', function () {
    callDestination($this->application, 'promote', $this->ownNetwork->id, $this->victimServer->id);

    assertDestinationUnchanged($this->application, $this->ownNetwork, $this->victimServer, $this->victimNetwork);
});

it('does not attach another team server as an extra destination', function () {
    callDestination($this->application, 'addServer', $this->victimNetwork->id, $this->victimServer->id);

    assertDestinationUnchanged($this->application, $this->ownNetwork, $this->victimServer, $this->victimNetwork);
});

it('does not attach a foreign network when the server id belongs to the current team', function () {
    callDestination($this->application, 'addServer', $this->victimNetwork->id, $this->ownServer->id);

    assertDestinationUnchanged($this->application, $this->ownNetwork, $this->victimServer, $this->victimNetwork);
});

it('does not attach a foreign server id with the current team network', function () {
    callDestination($this->application, 'addServer', $this->ownNetwork->id, $this->victimServer->id);

    assertDestinationUnchanged($this->application, $this->ownNetwork, $this->victimServer, $this->victimNetwork);
});

it('still promotes a docker network that belongs to the current team', function () {
    $extra = teamNetwork($this->ownServer);

    Livewire::test(Destination::class, ['resource' => $this->application->fresh()])
        ->call('promote', $extra->id, $this->ownServer->id);

    $fresh = $this->application->fresh();

    expect($fresh->destination_id)->toBe($extra->id)
        ->and($fresh->destination->server_id)->toBe($this->ownServer->id)
        ->and($fresh->destination->server->team_id)->toBe($this->attackerTeam->id);
});

it('still adds a docker network that belongs to the current team', function () {
    $extra = teamNetwork($this->ownServer);

    Livewire::test(Destination::class, ['resource' => $this->application->fresh()])
        ->call('addServer', $extra->id, $this->ownServer->id);

    $attached = DB::table('additional_destinations')
        ->where('application_id', $this->application->id)
        ->where('standalone_docker_id', $extra->id)
        ->where('server_id', $this->ownServer->id)
        ->exists();

    expect($attached)->toBeTrue()
        ->and($this->application->fresh()->destination_id)->toBe($this->ownNetwork->id);
});

it('queues the next deployment on the current team server after a cross-team promote', function () {
    callDestination($this->application, 'promote', $this->victimNetwork->id, $this->victimServer->id);

    $application = $this->application->fresh();

    try {
        queue_application_deployment(
            application: $application,
            deployment_uuid: (string) new Cuid2,
            commit: 'cross-tenant-check',
            no_questions_asked: true,
        );
    } catch (Throwable $e) {
        // A non-functional server stops the job before any remote command.
    }

    $queue = ApplicationDeploymentQueue::query()
        ->where('application_id', $application->id)
        ->where('commit', 'cross-tenant-check')
        ->first();

    expect($queue)->not->toBeNull();

    $job = new ApplicationDeploymentJob($queue->id);
    $serverProperty = new ReflectionProperty(ApplicationDeploymentJob::class, 'server');
    $destinationProperty = new ReflectionProperty(ApplicationDeploymentJob::class, 'destination');
    $boundServer = $serverProperty->getValue($job);
    $boundDestination = $destinationProperty->getValue($job);

    expect([
        'destination_id' => $application->destination_id,
        'destination_server_team_id' => $application->destination->server->team_id,
        'queue_server_id' => (int) $queue->server_id,
        'queue_destination_id' => (int) $queue->destination_id,
        'job_server_id' => $boundServer->id,
        'job_server_team_id' => $boundServer->team_id,
        'job_destination_id' => $boundDestination->id,
    ])->toBe([
        'destination_id' => $this->ownNetwork->id,
        'destination_server_team_id' => $this->attackerTeam->id,
        'queue_server_id' => $this->ownServer->id,
        'queue_destination_id' => $this->ownNetwork->id,
        'job_server_id' => $this->ownServer->id,
        'job_server_team_id' => $this->attackerTeam->id,
        'job_destination_id' => $this->ownNetwork->id,
    ]);
});

it('does not clone an application onto another team docker network', function () {
    $route = new Illuminate\Routing\Route('GET', '/project/{project_uuid}/environment/{environment_uuid}', fn () => 'ok');
    $route->bind(request());
    $route->setParameter('project_uuid', $this->project->uuid);
    $route->setParameter('environment_uuid', $this->environment->uuid);
    request()->setRouteResolver(fn () => $route);

    try {
        Livewire::test(ResourceOperations::class, ['resource' => $this->application->fresh()])
            ->call('cloneTo', $this->victimNetwork->id);
    } catch (Throwable $e) {
        // A refusal may surface as an exception. The clone must not be stored.
    }

    $clonedOntoVictim = Application::query()
        ->where('destination_id', $this->victimNetwork->id)
        ->where('destination_type', StandaloneDocker::class)
        ->where('id', '!=', $this->application->id)
        ->exists();

    expect($clonedOntoVictim)->toBeFalse()
        ->and($this->application->fresh()->destination_id)->toBe($this->ownNetwork->id);
});
