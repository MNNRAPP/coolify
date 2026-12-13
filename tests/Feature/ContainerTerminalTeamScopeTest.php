<?php

use App\Models\Application;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\StandalonePostgresql;
use App\Models\User;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\FileBasedMaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

uses(RefreshDatabase::class);

beforeEach(function () {
    $GLOBALS['terminalScopeTest'] = $this;
    $this->withoutVite();
    $this->app->instance(MaintenanceMode::class, new FileBasedMaintenanceMode(
        storage_path('framework/testing-down')
    ));
    Config::set('constants.ssh.mux_enabled', false);

    if (InstanceSettings::find(0) === null) {
        InstanceSettings::create([
            'id' => 0,
            'is_registration_enabled' => true,
            'public_ipv4' => '192.0.2.1',
        ]);
    }

    $this->dockerPayloads = [];

    Process::fake(function ($process) {
        $command = processCommand($process);

        if (! str_contains($command, 'docker ps')) {
            return Process::result(output: '');
        }

        foreach ($this->dockerPayloads as $applicationId => $payload) {
            if (str_contains($command, 'coolify.applicationId='.$applicationId)) {
                return Process::result(output: $payload);
            }
        }

        return Process::result(output: '');
    });
});

function terminalTest(): mixed
{
    return $GLOBALS['terminalScopeTest'];
}

function processCommand(mixed $process): string
{
    $command = $process->command;

    return is_array($command) ? implode(' ', $command) : (string) $command;
}

function makeTeamOwner(string $name): array
{
    $user = User::factory()->create([
        'name' => $name,
    ]);
    $team = $user->teams()->first();
    $team->update(['show_boarding' => false]);

    return [$user, $team];
}

function makeTeamKey(int $teamId): PrivateKey
{
    $material = generateSSHKey('ed25519');

    $key = PrivateKey::create([
        'name' => 'terminal-scope-team-'.$teamId,
        'description' => 'generated during the terminal scope test',
        'private_key' => $material['private'],
        'team_id' => $teamId,
    ]);

    unset($material);

    return $key;
}

function makeFunctionalServer($team, PrivateKey $key, string $name, string $ip, bool $functional = true): Server
{
    $server = Server::factory()->create([
        'name' => $name,
        'ip' => $ip,
        'user' => 'deploy',
        'team_id' => $team->id,
        'private_key_id' => $key->id,
    ]);

    $server->settings->update([
        'is_reachable' => $functional,
        'is_usable' => $functional,
        'force_disabled' => false,
        'is_terminal_enabled' => true,
        'is_swarm_manager' => false,
        'is_swarm_worker' => false,
    ]);

    return $server->refresh();
}

function makeProjectEnvironment($team, string $projectName): array
{
    $project = Project::create([
        'name' => $projectName,
        'team_id' => $team->id,
    ]);
    $environment = $project->environments()->first();

    return [$project, $environment];
}

function makeHostedApplication($environment, Server $server, string $name): Application
{
    $destination = $server->standaloneDockers()->first();

    return Application::factory()->create([
        'name' => $name,
        'environment_id' => $environment->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'git_repository' => 'https://example.test/'.$name.'.git',
        'git_branch' => 'main',
    ]);
}

function publishContainerInspection(Application $application, string $token): array
{
    $inspection = [
        'name' => 'container-'.$token,
        'image' => 'registry.example.test/'.$token.':latest',
        'ports' => '192.0.2.10:'.$application->id.'->8080/tcp',
        'label' => 'sentinel-'.$token,
    ];

    $payloads = terminalTest()->dockerPayloads;
    $payloads[$application->id] = json_encode([
        'Names' => $inspection['name'],
        'Image' => $inspection['image'],
        'Ports' => $inspection['ports'],
        'Labels' => 'coolify.applicationId='.$application->id.',terminal.sentinel='.$inspection['label'],
        'State' => 'running',
    ], JSON_THROW_ON_ERROR);
    terminalTest()->dockerPayloads = $payloads;

    return $inspection;
}

function actAsTeamOwner(User $user): void
{
    $team = $user->teams()->first();
    terminalTest()->actingAs($user);
    session(['currentTeam' => $team]);
    Cache::forget('team:'.$user->id);
}

function openApplicationTerminal($project, $environment, Application $application)
{
    return terminalTest()->get(route('project.application.command', [
        'project_uuid' => $project->uuid,
        'environment_uuid' => $environment->uuid,
        'application_uuid' => $application->uuid,
    ]));
}

function assertNoRemoteUseOf(PrivateKey $key, ?int $applicationId = null): void
{
    Process::assertDidntRun(function ($process) use ($key, $applicationId) {
        $command = processCommand($process);
        $usesKey = str_contains($command, $key->getKeyLocation());
        $inspectsApplication = $applicationId !== null
            && str_contains($command, 'coolify.applicationId='.$applicationId);

        return $usesKey || $inspectsApplication;
    });
}

function assertResponseHides(object $response, array $markers): void
{
    $body = str_replace('\\/', '/', html_entity_decode($response->getContent(), ENT_QUOTES));

    foreach ($markers as $marker) {
        expect($body)->not->toContain($marker);
    }
}

it('shows a team owner the containers of their own application', function () {
    [$owner] = makeTeamOwner('Owned terminal');
    $team = $owner->teams()->first();
    $key = makeTeamKey($team->id);
    $server = makeFunctionalServer($team, $key, 'owned-server-term-scope', '192.0.2.10');
    [$project, $environment] = makeProjectEnvironment($team, 'owned-project-term-scope');
    $application = makeHostedApplication($environment, $server, 'owned-app-term-scope');
    $inspection = publishContainerInspection($application, 'owned-term-scope');

    actAsTeamOwner($owner);
    $response = openApplicationTerminal($project, $environment, $application);

    expect($response->status())->toBe(200);
    $body = str_replace('\\/', '/', html_entity_decode($response->getContent(), ENT_QUOTES));
    expect($body)->toContain($inspection['name'])
        ->toContain($inspection['image'])
        ->toContain($inspection['ports'])
        ->toContain($inspection['label']);

    Process::assertRan(function ($process) use ($key, $application) {
        $command = processCommand($process);

        return str_contains($command, 'docker ps')
            && str_contains($command, 'coolify.applicationId='.$application->id)
            && str_contains($command, $key->getKeyLocation());
    });
});

it('does not inspect another teams application when the terminal url names that application', function () {
    [$attacker] = makeTeamOwner('Attacker terminal');
    [$victim] = makeTeamOwner('Victim terminal');
    $victimTeam = $victim->teams()->first();
    $key = makeTeamKey($victimTeam->id);
    $server = makeFunctionalServer($victimTeam, $key, 'victim-server-term-scope', '192.0.2.20');
    [$project, $environment] = makeProjectEnvironment($victimTeam, 'victim-project-term-scope');
    $application = makeHostedApplication($environment, $server, 'victim-app-term-scope');
    $inspection = publishContainerInspection($application, 'victim-term-scope');

    actAsTeamOwner($attacker);
    $response = openApplicationTerminal($project, $environment, $application);

    expect($response->status())->toBeIn([403, 404]);
    assertResponseHides($response, [
        $inspection['name'],
        $inspection['image'],
        $inspection['ports'],
        $inspection['label'],
        $application->name,
        $server->name,
        $server->ip,
    ]);
    assertNoRemoteUseOf($key, $application->id);
});

it('does not inspect another teams application when only the application uuid is foreign', function () {
    [$attacker] = makeTeamOwner('Attacker mismatched terminal');
    $attackerTeam = $attacker->teams()->first();
    [$victim] = makeTeamOwner('Victim mismatched terminal');
    $victimTeam = $victim->teams()->first();

    $attackerKey = makeTeamKey($attackerTeam->id);
    makeFunctionalServer($attackerTeam, $attackerKey, 'attacker-server-term-scope', '192.0.2.11');
    [$attackerProject, $attackerEnvironment] = makeProjectEnvironment($attackerTeam, 'attacker-project-term-scope');

    $victimKey = makeTeamKey($victimTeam->id);
    $victimServer = makeFunctionalServer($victimTeam, $victimKey, 'victim-server-mismatch-term-scope', '192.0.2.21');
    [, $victimEnvironment] = makeProjectEnvironment($victimTeam, 'victim-project-mismatch-term-scope');
    $victimApplication = makeHostedApplication($victimEnvironment, $victimServer, 'victim-app-mismatch-term-scope');
    $inspection = publishContainerInspection($victimApplication, 'victim-mismatch-term-scope');

    actAsTeamOwner($attacker);
    $response = openApplicationTerminal($attackerProject, $attackerEnvironment, $victimApplication);

    expect($response->status())->toBeIn([403, 404]);
    assertResponseHides($response, [
        $inspection['name'],
        $inspection['image'],
        $inspection['ports'],
        $inspection['label'],
        $victimApplication->name,
        $victimServer->ip,
    ]);
    assertNoRemoteUseOf($victimKey, $victimApplication->id);
});

it('does not inspect another teams additional server for a foreign application', function () {
    [$attacker] = makeTeamOwner('Attacker additional terminal');
    [$victim] = makeTeamOwner('Victim additional terminal');
    $victimTeam = $victim->teams()->first();
    $primaryKey = makeTeamKey($victimTeam->id);
    $additionalKey = makeTeamKey($victimTeam->id);
    $primary = makeFunctionalServer($victimTeam, $primaryKey, 'victim-primary-term-scope', '192.0.2.30', functional: false);
    $additional = makeFunctionalServer($victimTeam, $additionalKey, 'victim-additional-term-scope', '192.0.2.31');
    [$project, $environment] = makeProjectEnvironment($victimTeam, 'victim-additional-project-term-scope');
    $application = makeHostedApplication($environment, $primary, 'victim-additional-app-term-scope');
    $additionalDestination = $additional->standaloneDockers()->first();
    $application->additional_servers()->attach($additional->id, [
        'standalone_docker_id' => $additionalDestination->id,
    ]);
    $inspection = publishContainerInspection($application, 'victim-additional-term-scope');

    actAsTeamOwner($attacker);
    $response = openApplicationTerminal($project, $environment, $application);

    expect($response->status())->toBeIn([403, 404]);
    assertResponseHides($response, [
        $inspection['name'],
        $inspection['image'],
        $inspection['label'],
        $additional->name,
        $additional->ip,
    ]);
    assertNoRemoteUseOf($additionalKey, $application->id);
    assertNoRemoteUseOf($primaryKey, $application->id);
});

it('keeps using the server loaded with the application when that destination changes before the remote call', function () {
    [$owner] = makeTeamOwner('Owner swap terminal');
    $ownerTeam = $owner->teams()->first();
    [$victim] = makeTeamOwner('Victim swap terminal');
    $victimTeam = $victim->teams()->first();

    $ownerKey = makeTeamKey($ownerTeam->id);
    $ownerServer = makeFunctionalServer($ownerTeam, $ownerKey, 'owner-swap-server-term-scope', '192.0.2.40');
    [$project, $environment] = makeProjectEnvironment($ownerTeam, 'owner-swap-project-term-scope');
    $application = makeHostedApplication($environment, $ownerServer, 'owner-swap-app-term-scope');
    publishContainerInspection($application, 'owner-swap-term-scope');

    $victimKey = makeTeamKey($victimTeam->id);
    $victimServer = makeFunctionalServer($victimTeam, $victimKey, 'victim-swap-server-term-scope', '192.0.2.41');
    $victimDestination = $victimServer->standaloneDockers()->first();

    $retargeted = false;
    Application::retrieved(function (Application $loaded) use (&$retargeted, $application, $victimDestination) {
        if ($retargeted || $loaded->id !== $application->id) {
            return;
        }

        $retargeted = true;
        DB::table('applications')->where('id', $application->id)->update([
            'destination_id' => $victimDestination->id,
            'destination_type' => $victimDestination->getMorphClass(),
        ]);
    });

    actAsTeamOwner($owner);
    $response = openApplicationTerminal($project, $environment, $application);

    expect($response->status())->toBe(200);
    expect($retargeted)->toBeTrue();
    assertNoRemoteUseOf($victimKey, null);

    Process::assertRan(function ($process) use ($ownerKey, $application) {
        $command = processCommand($process);

        return str_contains($command, 'docker ps')
            && str_contains($command, 'coolify.applicationId='.$application->id)
            && str_contains($command, $ownerKey->getKeyLocation());
    });
});

it('does not list another teams service containers', function () {
    [$attacker] = makeTeamOwner('Attacker service terminal');
    $attackerTeam = $attacker->teams()->first();
    [$victim] = makeTeamOwner('Victim service terminal');
    $victimTeam = $victim->teams()->first();

    $attackerKey = makeTeamKey($attackerTeam->id);
    makeFunctionalServer($attackerTeam, $attackerKey, 'attacker-service-server-term-scope', '192.0.2.50');
    [$attackerProject, $attackerEnvironment] = makeProjectEnvironment($attackerTeam, 'attacker-service-project-term-scope');

    $victimKey = makeTeamKey($victimTeam->id);
    $victimServer = makeFunctionalServer($victimTeam, $victimKey, 'victim-service-server-term-scope', '192.0.2.51');
    [, $victimEnvironment] = makeProjectEnvironment($victimTeam, 'victim-service-project-term-scope');
    $destination = $victimServer->standaloneDockers()->first();
    $service = Service::create([
        'name' => 'victim-service-term-scope',
        'environment_id' => $victimEnvironment->id,
        'server_id' => $victimServer->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'docker_compose_raw' => "services:\n  app:\n    image: nginx\n",
    ]);
    $serviceApplication = ServiceApplication::create([
        'name' => 'victim-service-app-term-scope',
        'service_id' => $service->id,
        'status' => 'running:healthy',
        'image' => 'nginx:sentinel-service-term-scope',
    ]);

    actAsTeamOwner($attacker);

    $mismatched = terminalTest()->get(route('project.service.command', [
        'project_uuid' => $attackerProject->uuid,
        'environment_uuid' => $attackerEnvironment->uuid,
        'service_uuid' => $service->uuid,
    ]));
    $matched = terminalTest()->get(route('project.service.command', [
        'project_uuid' => $victimEnvironment->project->uuid,
        'environment_uuid' => $victimEnvironment->uuid,
        'service_uuid' => $service->uuid,
    ]));

    foreach ([$mismatched, $matched] as $response) {
        expect($response->status())->toBeIn([403, 404]);
        assertResponseHides($response, [
            $service->name,
            $serviceApplication->name,
            $serviceApplication->name.'-'.$service->uuid,
            $serviceApplication->image,
            $victimServer->name,
            $victimServer->ip,
        ]);
    }
    file_put_contents('/tmp/term-service.txt', json_encode($serviceFlags));

    assertNoRemoteUseOf($victimKey);
});

it('does not open another teams server terminal', function () {
    [$attacker] = makeTeamOwner('Attacker server terminal');
    [$victim] = makeTeamOwner('Victim server terminal');
    $victimTeam = $victim->teams()->first();
    $key = makeTeamKey($victimTeam->id);
    $server = makeFunctionalServer($victimTeam, $key, 'victim-server-page-term-scope', '192.0.2.60');

    actAsTeamOwner($attacker);
    $response = terminalTest()->get(route('server.command', [
        'server_uuid' => $server->uuid,
    ]));

    expect($response->status())->toBeIn([403, 404]);
    assertResponseHides($response, [
        $server->name,
        $server->ip,
    ]);
    assertNoRemoteUseOf($key);
});

it('shows a team owner their own server terminal', function () {
    [$owner] = makeTeamOwner('Owner server terminal');
    $team = $owner->teams()->first();
    $key = makeTeamKey($team->id);
    $server = makeFunctionalServer($team, $key, 'owned-server-page-term-scope', '192.0.2.61');

    actAsTeamOwner($owner);
    $response = terminalTest()->get(route('server.command', [
        'server_uuid' => $server->uuid,
    ]));

    expect($response->status())->toBe(200);
    expect($response->getContent())->toContain($server->name);
    assertNoRemoteUseOf($key);
});

it('does not open another teams database terminal', function () {
    [$attacker] = makeTeamOwner('Attacker database terminal');
    $attackerTeam = $attacker->teams()->first();
    [$victim] = makeTeamOwner('Victim database terminal');
    $victimTeam = $victim->teams()->first();

    $attackerKey = makeTeamKey($attackerTeam->id);
    makeFunctionalServer($attackerTeam, $attackerKey, 'attacker-db-server-term-scope', '192.0.2.70');
    [$attackerProject, $attackerEnvironment] = makeProjectEnvironment($attackerTeam, 'attacker-db-project-term-scope');

    $victimKey = makeTeamKey($victimTeam->id);
    $victimServer = makeFunctionalServer($victimTeam, $victimKey, 'victim-db-server-term-scope', '192.0.2.71');
    [, $victimEnvironment] = makeProjectEnvironment($victimTeam, 'victim-db-project-term-scope');
    $destination = $victimServer->standaloneDockers()->first();
    $database = StandalonePostgresql::create([
        'name' => 'victim-db-term-scope',
        'environment_id' => $victimEnvironment->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'postgres_user' => 'placeholder-user',
        'postgres_password' => 'placeholder-not-a-secret',
        'postgres_db' => 'placeholder_db',
        'status' => 'running:healthy',
    ]);

    actAsTeamOwner($attacker);

    $mismatched = terminalTest()->get(route('project.database.command', [
        'project_uuid' => $attackerProject->uuid,
        'environment_uuid' => $attackerEnvironment->uuid,
        'database_uuid' => $database->uuid,
    ]));
    $matched = terminalTest()->get(route('project.database.command', [
        'project_uuid' => $victimEnvironment->project->uuid,
        'environment_uuid' => $victimEnvironment->uuid,
        'database_uuid' => $database->uuid,
    ]));

    foreach ([$mismatched, $matched] as $response) {
        expect($response->status())->toBeIn([403, 404]);
        assertResponseHides($response, [
            $database->name,
            $victimServer->name,
            $victimServer->ip,
        ]);
    }

    assertNoRemoteUseOf($victimKey);
});
