<?php

use App\Livewire\Project\Shared\GetLogs;
use App\Models\Application;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\StandaloneDocker;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'constants.ssh.mux_enabled' => false,
        'constants.ssh.command_timeout' => 15,
        'constants.ssh.connection_timeout' => 3,
        'app.maintenance.store' => 'array',
    ]);

    installRemoteCommandStub();
    $this->withoutVite();

    if (InstanceSettings::find(0) === null) {
        InstanceSettings::create(['id' => 0]);
    }

    $this->attacker = onboardedUser('attacker');
    $this->victim = onboardedUser('victim');

    $this->attackerProject = Project::create([
        'name' => 'attacker-project',
        'team_id' => $this->attacker->teams()->first()->id,
    ]);
    $this->attackerEnvironment = $this->attackerProject->environments()->first();

    $this->victimProject = Project::create([
        'name' => 'victim-project',
        'team_id' => $this->victim->teams()->first()->id,
    ]);
    $this->victimEnvironment = $this->victimProject->environments()->first();

    $this->victimStack = runningStack($this->victim, '203.0.113.10', 'victim-server');
    $this->attackerStack = runningStack($this->attacker, '203.0.113.20', 'attacker-server');

    $this->victimApplication = applicationOn($this->victimEnvironment, $this->victimStack['destination'], 'victim-application');
    $this->attackerApplication = applicationOn($this->attackerEnvironment, $this->attackerStack['destination'], 'attacker-application');

    $this->victimService = serviceOn($this->victimEnvironment, $this->victimStack, 'victim-service');
    $this->attackerService = serviceOn($this->attackerEnvironment, $this->attackerStack, 'attacker-service');
});

afterEach(function () {
    @unlink(probePath());
});

it('lets the owning team open application logs', function () {
    $this->actingAs($this->victim);

    $this->get(applicationLogsUrl($this->victimProject, $this->victimEnvironment, $this->victimApplication))
        ->assertOk()
        ->assertSee($this->victimApplication->name);
});

it('lets the owning team open service logs', function () {
    $this->actingAs($this->victim);

    $this->get(serviceLogsUrl($this->victimProject, $this->victimEnvironment, $this->victimService))
        ->assertOk()
        ->assertSee($this->victimService->name);
});

it('does not open another team application logs from an unchecked uuid', function (string $projectSource) {
    [$project, $environment] = projectFor($projectSource, $this->attackerProject, $this->attackerEnvironment, $this->victimProject, $this->victimEnvironment);

    $this->actingAs($this->attacker);

    $response = $this->get(applicationLogsUrl($project, $environment, $this->victimApplication));

    expect($response->getContent())->not->toContain($this->victimApplication->name);
    expect($response->status())->toBe(404);
    expect($response->getContent())->not->toContain($this->victimStack['server']->name);
    expect(probeContents())->not->toContain($this->victimApplication->uuid);
})->with(['attacker project', 'victim project', 'unknown project']);

it('does not open another team service logs from an unchecked uuid', function (string $projectSource) {
    [$project, $environment] = projectFor($projectSource, $this->attackerProject, $this->attackerEnvironment, $this->victimProject, $this->victimEnvironment);

    $this->actingAs($this->attacker);

    $response = $this->get(serviceLogsUrl($project, $environment, $this->victimService));

    expect($response->getContent())->not->toContain($this->victimService->name);
    expect($response->status())->toBe(404);
    expect($response->getContent())->not->toContain($this->victimStack['server']->name);
    expect(probeContents())->not->toContain(serviceContainer($this->victimService));
})->with(['attacker project', 'victim project', 'unknown project']);

it('does not fetch another team application container logs', function () {
    $container = $this->victimApplication->uuid;

    $thrown = callGetLogs($this->attacker, $this->victimApplication, $this->victimStack['server'], $container);

    expect(probeContents())->not->toContain($container);
    expect($thrown)->toBeInstanceOf(HttpException::class);
    expect($thrown->getStatusCode())->toBe(404);
});

it('does not fetch another team service container logs', function () {
    $container = serviceContainer($this->victimService);

    $thrown = callGetLogs($this->attacker, $this->victimService, $this->victimStack['server'], $container);

    expect(probeContents())->not->toContain($container);
    expect($thrown)->toBeInstanceOf(HttpException::class);
    expect($thrown->getStatusCode())->toBe(404);
});

it('fetches the current team application container logs', function () {
    $container = $this->attackerApplication->uuid;

    $component = Livewire::actingAs($this->attacker)
        ->test(GetLogs::class, [
            'resource' => $this->attackerApplication,
            'server' => $this->attackerStack['server'],
            'container' => $container,
            'expandByDefault' => true,
        ])
        ->call('getLogs', true);

    expect($component->get('outputs'))->toContain('container-log-marker');
    expect($component->get('outputs'))->toContain($container);
    expect(probeContents())->toContain($container);
});

it('fetches the current team service container logs', function () {
    $container = serviceContainer($this->attackerService);

    $component = Livewire::actingAs($this->attacker)
        ->test(GetLogs::class, [
            'resource' => $this->attackerService,
            'server' => $this->attackerStack['server'],
            'container' => $container,
            'expandByDefault' => true,
        ])
        ->call('getLogs', true);

    expect($component->get('outputs'))->toContain('container-log-marker');
    expect($component->get('outputs'))->toContain($container);
});

it('does not save log settings on another team application', function () {
    $original = (bool) $this->victimApplication->settings->is_include_timestamps;

    $thrown = null;
    try {
        Livewire::actingAs($this->attacker)
            ->test(GetLogs::class, [
                'resource' => $this->victimApplication,
                'server' => $this->victimStack['server'],
                'container' => $this->victimApplication->uuid,
            ])
            ->set('showTimeStamps', ! $original)
            ->call('instantSave');
    } catch (HttpException $e) {
        $thrown = $e;
    }

    expect((bool) $this->victimApplication->settings()->first()->is_include_timestamps)->toBe($original);
    expect($thrown)->toBeInstanceOf(HttpException::class);
    expect($thrown->getStatusCode())->toBe(404);
});

it('does not list containers for another team application', function () {
    $this->actingAs($this->attacker);

    $response = $this->get(applicationLogsUrl($this->attackerProject, $this->attackerEnvironment, $this->victimApplication));

    if ($response->isOk()) {
        $this->withHeader('X-Livewire', 'true')->postJson('/livewire/update', [
            '_token' => session()->token(),
            'components' => [[
                'snapshot' => componentSnapshot($response->getContent(), 'project.shared.logs'),
                'updates' => [],
                'calls' => [[
                    'path' => '',
                    'method' => 'loadAllContainers',
                    'params' => [],
                ]],
            ]],
        ]);
    }

    expect(probeContents())->not->toContain('coolify.applicationId='.$this->victimApplication->id);
    expect($response->status())->toBe(404);
});

function onboardedUser(string $name): User
{
    $user = User::factory()->create(['name' => $name]);
    $team = $user->teams()->first();
    $team->update(['show_boarding' => false]);

    return $user;
}

function runningStack(User $user, string $ip, string $serverName): array
{
    $keyMaterial = generateSSHKey();
    $privateKey = PrivateKey::create([
        'name' => $serverName.'-key',
        'private_key' => $keyMaterial['private'],
        'team_id' => $user->teams()->first()->id,
    ]);

    $server = Server::create([
        'name' => $serverName,
        'ip' => $ip,
        'user' => 'root',
        'port' => 22,
        'team_id' => $user->teams()->first()->id,
        'private_key_id' => $privateKey->id,
    ]);
    $server->settings->update([
        'is_reachable' => true,
        'is_usable' => true,
        'force_disabled' => false,
    ]);

    $destination = StandaloneDocker::where('server_id', $server->id)->first();
    expect($destination)->not->toBeNull();
    expect($server->refresh()->isFunctional())->toBeTrue();

    return [
        'server' => $server->fresh(['settings']),
        'destination' => $destination,
    ];
}

function applicationOn(Environment $environment, StandaloneDocker $destination, string $name): Application
{
    return Application::create([
        'name' => $name,
        'git_repository' => 'https://example.com/'.$name.'.git',
        'git_branch' => 'main',
        'build_pack' => 'nixpacks',
        'ports_exposes' => '3000',
        'environment_id' => $environment->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'status' => 'running:healthy',
    ]);
}

function serviceOn(Environment $environment, array $stack, string $name): Service
{
    $service = Service::create([
        'name' => $name,
        'environment_id' => $environment->id,
        'server_id' => $stack['server']->id,
        'destination_id' => $stack['destination']->id,
        'destination_type' => $stack['destination']->getMorphClass(),
        'docker_compose_raw' => "services:\n  web:\n    image: nginx:alpine\n",
    ]);

    ServiceApplication::create([
        'name' => 'web',
        'service_id' => $service->id,
        'status' => 'running:healthy',
    ]);

    return $service->fresh();
}

function applicationLogsUrl(Project $project, Environment $environment, Application $application): string
{
    return route('project.application.logs', [
        'project_uuid' => $project->uuid,
        'environment_uuid' => $environment->uuid,
        'application_uuid' => $application->uuid,
    ]);
}

function serviceLogsUrl(Project $project, Environment $environment, Service $service): string
{
    return route('project.service.logs', [
        'project_uuid' => $project->uuid,
        'environment_uuid' => $environment->uuid,
        'service_uuid' => $service->uuid,
    ]);
}

function projectFor(string $source, Project $attackerProject, Environment $attackerEnvironment, Project $victimProject, Environment $victimEnvironment): array
{
    if ($source === 'attacker project') {
        return [$attackerProject, $attackerEnvironment];
    }

    if ($source === 'victim project') {
        return [$victimProject, $victimEnvironment];
    }

    $project = new Project;
    $project->uuid = 'unknown-project-uuid';
    $environment = new Environment;
    $environment->uuid = 'unknown-environment-uuid';

    return [$project, $environment];
}

function serviceContainer(Service $service): string
{
    return 'web-'.$service->uuid;
}

function callGetLogs(User $actor, Application|Service $resource, Server $server, string $container): ?HttpException
{
    try {
        Livewire::actingAs($actor)
            ->test(GetLogs::class, [
                'resource' => $resource,
                'server' => $server,
                'container' => $container,
                'expandByDefault' => true,
            ])
            ->call('getLogs', true);
    } catch (HttpException $e) {
        return $e;
    }

    return null;
}

function probePath(): string
{
    return sys_get_temp_dir().'/coolify-deployment-log-probes';
}

function probeContents(): string
{
    $path = probePath();

    return is_file($path) ? (string) file_get_contents($path) : '';
}

function installRemoteCommandStub(): void
{
    $directory = sys_get_temp_dir().'/coolify-log-ssh-stub';
    if (! is_dir($directory)) {
        mkdir($directory, 0755, true);
    }

    $probe = probePath();
    file_put_contents($probe, '');

    $script = <<<BASH
#!/bin/bash
input=\$(cat)
printf '%s\\n' "\$input" >> {$probe}
if printf '%s' "\$input" | grep -q 'docker logs'; then
    container=\$(printf '%s' "\$input" | awk '{print \$NF}')
    printf 'container-log-marker %s\\n' "\$container"
    exit 0
fi
if printf '%s' "\$input" | grep -q 'docker ps'; then
    printf 'container-log-marker %s\\n' "\$input"
    exit 0
fi
exit 1
BASH;

    file_put_contents($directory.'/ssh', $script);
    chmod($directory.'/ssh', 0755);

    $path = $directory.':'.getenv('PATH');
    putenv('PATH='.$path);
    $_ENV['PATH'] = $path;
    $_SERVER['PATH'] = $path;
}

function componentSnapshot(string $html, string $name): string
{
    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);

    foreach ($matches[1] as $encoded) {
        $snapshot = htmlspecialchars_decode($encoded, ENT_QUOTES | ENT_SUBSTITUTE);
        $decoded = json_decode($snapshot, true);
        if (data_get($decoded, 'memo.name') === $name) {
            return $snapshot;
        }
    }

    throw new RuntimeException('Livewire snapshot for '.$name.' was not rendered.');
}
