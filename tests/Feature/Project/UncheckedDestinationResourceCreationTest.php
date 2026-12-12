<?php

use App\Actions\Service\StartService;
use App\Actions\Service\StopService;
use App\Livewire\Project\Database\Heading as DatabaseHeading;
use App\Livewire\Project\New\DockerCompose;
use App\Livewire\Project\New\DockerImage;
use App\Livewire\Project\New\GithubPrivateRepository;
use App\Livewire\Project\New\GithubPrivateRepositoryDeployKey;
use App\Livewire\Project\New\PublicGitRepository;
use App\Livewire\Project\New\SimpleDockerfile;
use App\Models\Application;
use App\Models\GithubApp;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\StandaloneClickhouse;
use App\Models\StandaloneDocker;
use App\Models\StandaloneDragonfly;
use App\Models\StandaloneKeydb;
use App\Models\StandaloneMariadb;
use App\Models\StandaloneMongodb;
use App\Models\StandaloneMysql;
use App\Models\StandalonePostgresql;
use App\Models\StandaloneRedis;
use App\Models\SwarmDocker;
use App\Models\Team;
use App\Models\User;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\FileBasedMaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;
use phpseclib3\Crypt\RSA;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->attacker = User::factory()->create();
    $this->attackerTeam = Team::factory()->create(['name' => 'Attacker Team']);
    $this->attacker->teams()->attach($this->attackerTeam, ['role' => 'owner']);

    $this->victimTeam = Team::factory()->create(['name' => 'Victim Team']);
    $victim = User::factory()->create();
    $victim->teams()->attach($this->victimTeam, ['role' => 'owner']);

    $attackerKey = placeholderPrivateKey($this->attackerTeam);
    $victimKey = placeholderPrivateKey($this->victimTeam);

    $this->attackerServer = Server::factory()->create([
        'name' => 'attacker-server',
        'team_id' => $this->attackerTeam->id,
        'private_key_id' => $attackerKey->id,
        'ip' => '203.0.113.10',
        'user' => 'root',
    ]);
    $this->victimServer = Server::factory()->create([
        'name' => 'victim-server',
        'team_id' => $this->victimTeam->id,
        'private_key_id' => $victimKey->id,
        'ip' => '203.0.113.20',
        'user' => 'root',
    ]);

    $this->attackerDestination = $this->attackerServer->standaloneDockers()->first();
    $this->victimDestination = $this->victimServer->standaloneDockers()->first();

    $this->victimServer->settings->update([
        'is_reachable' => true,
        'is_usable' => true,
        'force_disabled' => false,
    ]);
    $this->attackerServer->settings->update([
        'is_reachable' => true,
        'is_usable' => true,
        'force_disabled' => false,
    ]);

    $this->project = Project::create([
        'name' => 'attacker-project',
        'team_id' => $this->attackerTeam->id,
    ]);
    $this->environment = $this->project->environments()->first();

    $this->app->instance(MaintenanceMode::class, new FileBasedMaintenanceMode);

    $this->actingAs($this->attacker);
    session(['currentTeam' => $this->attackerTeam]);
    Cache::flush();
    session(['currentTeam' => $this->attackerTeam]);

    $this->createdResources = [];
    foreach (resourceClasses() as $class) {
        $class::created(function ($model) {
            $this->createdResources[] = $model;
        });
    }
});

it('does not attach a database to another teams destination or inspect that server', function (string $type) {
    $this->get(newResourceUrl([
        'type' => $type,
        'destination' => $this->victimDestination->uuid,
        'server_id' => $this->attackerServer->id,
        'database_image' => $type === 'postgresql' ? 'postgres:16-alpine' : null,
    ]));

    $foreign = foreignResources($this->createdResources, $this->victimDestination->id, $this->victimServer->id);

    exerciseDatabaseUse($foreign);

    expect($foreign)->toBeEmpty();
})->with([
    'postgresql',
    'redis',
    'mongodb',
    'mysql',
    'mariadb',
    'keydb',
    'dragonfly',
    'clickhouse',
]);

it('does not attach a one-click service to another teams destination', function () {
    Process::fake();

    $this->get(newResourceUrl([
        'type' => 'one-click-service-actualbudget',
        'destination' => $this->victimDestination->uuid,
        'server_id' => $this->attackerServer->id,
    ]));

    $foreign = foreignResources($this->createdResources, $this->victimDestination->id, $this->victimServer->id);

    exerciseServiceUse($foreign);

    expect($foreign)->toBeEmpty();
});

it('does not store a client supplied server id from another team on a one-click service', function () {
    Process::fake();

    $this->get(newResourceUrl([
        'type' => 'one-click-service-actualbudget',
        'destination' => $this->attackerDestination->uuid,
        'server_id' => $this->victimServer->id,
    ]));

    $foreign = foreignResources($this->createdResources, $this->victimDestination->id, $this->victimServer->id);

    exerciseServiceUse($foreign);

    expect($foreign)->toBeEmpty();
});

it('uses the destination that was authorized when the same identifier is loaded again', function () {
    $plantedId = null;
    $swapped = false;
    $originalUuid = $this->attackerDestination->uuid;

    StandaloneDocker::retrieved(function (StandaloneDocker $destination) use (&$swapped, &$plantedId, $originalUuid) {
        if ($swapped || $destination->uuid !== $originalUuid || $destination->id !== $this->attackerDestination->id) {
            return;
        }

        $swapped = true;
        $this->attackerDestination->uuid = (string) new Cuid2;
        $this->attackerDestination->saveQuietly();

        $planted = new StandaloneDocker([
            'name' => 'reloaded-destination',
            'uuid' => $originalUuid,
            'network' => 'reloaded-network',
            'server_id' => $this->victimServer->id,
        ]);
        $planted->saveQuietly();
        $plantedId = $planted->id;
    });

    $this->get(newResourceUrl([
        'type' => 'redis',
        'destination' => $originalUuid,
        'server_id' => $this->attackerServer->id,
    ]));

    $redis = StandaloneRedis::query()->where('environment_id', $this->environment->id)->first();

    expect($redis)->not->toBeNull();
    expect($redis->destination_id)->not->toBe($plantedId);
    expect($redis->destination->server->team_id)->toBe($this->attackerTeam->id);
});

it('does not attach a docker image application to another teams destination', function () {
    submitResourceForm(DockerImage::class, [
        'destination' => $this->victimDestination->uuid,
    ], [
        'imageName' => 'nginx',
        'imageTag' => 'stable',
    ]);

    expect(foreignResources($this->createdResources, $this->victimDestination->id, $this->victimServer->id))->toBeEmpty();
});

it('does not attach a swarm destination to a docker image application', function () {
    $swarm = new SwarmDocker([
        'name' => 'victim-swarm',
        'uuid' => (string) new Cuid2,
        'network' => 'victim-overlay',
        'server_id' => $this->victimServer->id,
    ]);
    $swarm->saveQuietly();

    submitResourceForm(DockerImage::class, [
        'destination' => $swarm->uuid,
    ], [
        'imageName' => 'nginx',
        'imageTag' => 'stable',
    ]);

    $applications = Application::query()->where('environment_id', $this->environment->id)->get();

    expect($applications->where('destination_id', $swarm->id))->toBeEmpty();
});

it('does not attach an empty docker compose service to another teams server', function () {
    submitResourceForm(DockerCompose::class, [
        'destination' => $this->victimDestination->uuid,
        'server_id' => (string) $this->victimServer->id,
    ], [
        'dockerComposeRaw' => "services:\n  web:\n    image: nginx:stable\n",
    ]);

    expect(foreignResources($this->createdResources, $this->victimDestination->id, $this->victimServer->id))->toBeEmpty();
});

it('does not attach a dockerfile application to another teams destination', function () {
    submitResourceForm(SimpleDockerfile::class, [
        'destination' => $this->victimDestination->uuid,
    ], [
        'dockerfile' => "FROM nginx:stable\nEXPOSE 80\n",
    ]);

    expect(foreignResources($this->createdResources, $this->victimDestination->id, $this->victimServer->id))->toBeEmpty();
});

it('does not attach a public git application to another teams destination', function () {
    submitResourceForm(PublicGitRepository::class, [
        'destination' => $this->victimDestination->uuid,
        'server_id' => (string) $this->attackerServer->id,
    ], [
        'repository_url' => 'https://gitlab.com/example/repo.git',
        'git_repository' => 'https://gitlab.com/example/repo.git',
        'git_branch' => 'main',
        'git_source' => 'other',
        'port' => 3000,
        'isStatic' => false,
        'build_pack' => 'nixpacks',
    ]);

    expect(foreignResources($this->createdResources, $this->victimDestination->id, $this->victimServer->id))->toBeEmpty();
});

it('does not attach a github repository application to another teams destination', function () {
    $githubApp = GithubApp::create([
        'name' => 'Attacker GitHub',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'custom_user' => 'git',
        'custom_port' => 22,
        'app_id' => 4242,
        'installation_id' => 4242,
        'team_id' => $this->attackerTeam->id,
        'is_system_wide' => false,
        'is_public' => false,
        'private_key_id' => $this->attackerServer->private_key_id,
    ]);

    submitResourceForm(GithubPrivateRepository::class, [
        'destination' => $this->victimDestination->uuid,
    ], [
        'github_app' => $githubApp,
        'selected_repository_owner' => 'example',
        'selected_repository_repo' => 'repo',
        'selected_repository_id' => 1,
        'selected_branch_name' => 'main',
        'port' => 3000,
        'build_pack' => 'nixpacks',
    ]);

    expect(foreignResources($this->createdResources, $this->victimDestination->id, $this->victimServer->id))->toBeEmpty();
});

it('does not attach a deploy-key application to another teams destination', function () {
    submitResourceForm(GithubPrivateRepositoryDeployKey::class, [
        'destination' => $this->victimDestination->uuid,
    ], [
        'repository_url' => 'https://gitlab.com/example/repo.git',
        'branch' => 'main',
        'port' => 3000,
        'is_static' => false,
        'build_pack' => 'nixpacks',
        'private_key_id' => $this->attackerServer->private_key_id,
    ]);

    expect(foreignResources($this->createdResources, $this->victimDestination->id, $this->victimServer->id))->toBeEmpty();
});

function placeholderPrivateKey(Team $team): PrivateKey
{
    $material = RSA::createKey(2048);

    return PrivateKey::create([
        'name' => 'placeholder-'.$team->id,
        'description' => 'ephemeral test key',
        'private_key' => $material->toString('PKCS1'),
        'team_id' => $team->id,
    ]);
}

function resourceClasses(): array
{
    return [
        StandalonePostgresql::class,
        StandaloneRedis::class,
        StandaloneMongodb::class,
        StandaloneMysql::class,
        StandaloneMariadb::class,
        StandaloneKeydb::class,
        StandaloneDragonfly::class,
        StandaloneClickhouse::class,
        Service::class,
        Application::class,
    ];
}

function newResourceUrl(array $query): string
{
    $query = array_filter($query, fn ($value) => $value !== null);

    return route('project.resource.create', [
        'project_uuid' => test()->project->uuid,
        'environment_uuid' => test()->environment->uuid,
    ]).'?'.http_build_query($query);
}

function foreignResources(array $created, int $destinationId, int $serverId)
{
    return collect($created)->filter(function ($model) use ($destinationId, $serverId) {
        $attachedDestination = (int) ($model->destination_id ?? 0) === $destinationId;
        $attachedServer = (int) ($model->server_id ?? 0) === $serverId;

        return $attachedDestination || $attachedServer;
    })->values();
}

function exerciseDatabaseUse($foreign): void
{
    if ($foreign->isEmpty()) {
        return;
    }

    Process::fake();

    foreach ($foreign as $database) {
        if (! method_exists($database, 'destination')) {
            continue;
        }

        $heading = new DatabaseHeading;
        $heading->database = $database;

        try {
            $heading->checkStatus();
        } catch (Throwable $e) {
        }
    }

    Process::assertNotRan(function ($process) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return str_contains($command, test()->victimServer->ip);
    });
}

function exerciseServiceUse($foreign): void
{
    if ($foreign->isEmpty()) {
        return;
    }

    Process::fake();

    foreach ($foreign as $service) {
        if (! $service instanceof Service) {
            continue;
        }

        try {
            StopService::run($service);
        } catch (Throwable $e) {
        }

        try {
            StartService::run($service);
        } catch (Throwable $e) {
        }
    }

    Process::assertNotRan(function ($process) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return str_contains($command, test()->victimServer->ip);
    });
}

function submitResourceForm(string $component, array $query, array $sets): void
{
    $test = Livewire::withQueryParams($query)->test($component);
    $test->set('parameters', [
        'project_uuid' => test()->project->uuid,
        'environment_uuid' => test()->environment->uuid,
    ]);
    $test->set('query', $query);

    foreach ($sets as $key => $value) {
        $test->set($key, $value);
    }

    $test->call('submit');
}
