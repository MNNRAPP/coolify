<?php

use App\Models\EnvironmentVariable;
use App\Models\InstanceSettings;
use App\Models\LocalPersistentVolume;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\StandaloneClickhouse;
use App\Models\StandaloneDocker;
use App\Models\StandaloneDragonfly;
use App\Models\StandaloneKeydb;
use App\Models\StandaloneMariadb;
use App\Models\StandaloneMongodb;
use App\Models\StandaloneMysql;
use App\Models\StandalonePostgresql;
use App\Models\StandaloneRedis;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::query()->delete();
    InstanceSettings::create([
        'id' => 0,
    ]);

    $this->team = Team::factory()->create([
        'show_boarding' => false,
    ]);

    $this->owner = User::factory()->create();
    $this->admin = User::factory()->create();
    $this->member = User::factory()->create();

    $this->team->members()->attach($this->owner->id, ['role' => 'owner']);
    $this->team->members()->attach($this->admin->id, ['role' => 'admin']);
    $this->team->members()->attach($this->member->id, ['role' => 'member']);

    $this->server = createTeamServer($this->team, '10.1.0.10');
    $this->destination = $this->server->destinations()->first();
    $this->project = Project::create([
        'name' => 'team-project',
        'team_id' => $this->team->id,
    ]);
    $this->environment = $this->project->environments()->first();
});

it('lets an owner or admin create a database on a destination that belongs to the current team', function (string $role) {
    $user = $role === 'owner' ? $this->owner : $this->admin;
    $before = persistedWorkloadCount();

    $response = requestNewResource($user, $this->team, 'redis', $this->destination, $this->server);

    expect(StandaloneRedis::count())->toBe(1);
    $database = StandaloneRedis::first();
    expect($database->destination_id)->toBe($this->destination->id);
    expect($database->environment_id)->toBe($this->environment->id);
    expect($database->destination->server_id)->toBe($this->server->id);
    expect(persistedWorkloadCount())->toBeGreaterThan($before);
    expect($response->isRedirect())->toBeTrue();
    expect((string) $response->headers->get('Location'))->toContain('/database/'.$database->uuid);
})->with(['owner', 'admin']);

it('does not let a team member create a database on the team server', function (string $type, array $extra, string $model) {
    $before = persistedWorkloadCount();
    $configDirectories = configurationDirectorySnapshot();

    $response = requestNewResource($this->member, $this->team, $type, $this->destination, $this->server, $extra);

    expect($model::query()->where('destination_id', $this->destination->id)->exists())->toBeFalse();
    expect($model::query()->where('environment_id', $this->environment->id)->exists())->toBeFalse();
    expect(persistedWorkloadCount())->toBe($before);
    expect(configurationDirectorySnapshot())->toBe($configDirectories);
    expect(responseCreatesResource($response))->toBeFalse();
})->with([
    'postgresql' => ['postgresql', ['database_image' => 'postgres:16-alpine'], StandalonePostgresql::class],
    'redis' => ['redis', [], StandaloneRedis::class],
    'mongodb' => ['mongodb', [], StandaloneMongodb::class],
    'mysql' => ['mysql', [], StandaloneMysql::class],
    'mariadb' => ['mariadb', [], StandaloneMariadb::class],
    'keydb' => ['keydb', [], StandaloneKeydb::class],
    'dragonfly' => ['dragonfly', [], StandaloneDragonfly::class],
    'clickhouse' => ['clickhouse', [], StandaloneClickhouse::class],
]);

it('does not let a team member create a one-click service on the team server', function () {
    $before = persistedWorkloadCount();
    $configDirectories = configurationDirectorySnapshot();

    $response = requestNewResource(
        $this->member,
        $this->team,
        'one-click-service-memos',
        $this->destination,
        $this->server,
    );

    expect(Service::query()->where('server_id', $this->server->id)->exists())->toBeFalse();
    expect(Service::query()->where('destination_id', $this->destination->id)->exists())->toBeFalse();
    expect(Service::query()->where('environment_id', $this->environment->id)->exists())->toBeFalse();
    expect(persistedWorkloadCount())->toBe($before);
    expect(configurationDirectorySnapshot())->toBe($configDirectories);
    expect(responseCreatesResource($response))->toBeFalse();
});

it('does not create a database on a destination the signed-in user does not administer', function (string $role) {
    $user = $role === 'member' ? $this->member : $this->admin;
    $otherTeam = Team::factory()->create(['show_boarding' => false]);
    $otherServer = createTeamServer($otherTeam, '10.2.0.10');
    $otherDestination = $otherServer->destinations()->first();
    $before = persistedWorkloadCount();

    $response = requestNewResource($user, $this->team, 'redis', $otherDestination, $otherServer);

    expect(StandaloneRedis::query()->where('destination_id', $otherDestination->id)->exists())->toBeFalse();
    expect(StandaloneRedis::query()->where('environment_id', $this->environment->id)->exists())->toBeFalse();
    expect(Service::query()->where('server_id', $otherServer->id)->exists())->toBeFalse();
    expect(persistedWorkloadCount())->toBe($before);
    expect(responseCreatesResource($response))->toBeFalse();
})->with(['member', 'admin']);

it('does not create a one-click service on a server the signed-in user does not administer', function () {
    $otherTeam = Team::factory()->create(['show_boarding' => false]);
    $otherServer = createTeamServer($otherTeam, '10.3.0.10');
    $otherDestination = $otherServer->destinations()->first();
    $before = persistedWorkloadCount();
    $configDirectories = configurationDirectorySnapshot();

    $response = requestNewResource(
        $this->admin,
        $this->team,
        'one-click-service-memos',
        $otherDestination,
        $otherServer,
    );

    expect(Service::query()->where('server_id', $otherServer->id)->exists())->toBeFalse();
    expect(Service::query()->where('destination_id', $otherDestination->id)->exists())->toBeFalse();
    expect(Service::query()->where('environment_id', $this->environment->id)->exists())->toBeFalse();
    expect(persistedWorkloadCount())->toBe($before);
    expect(configurationDirectorySnapshot())->toBe($configDirectories);
    expect(responseCreatesResource($response))->toBeFalse();
});

it('does not let a user create a resource in a project owned by another team', function () {
    $outsider = User::factory()->create();
    $outsiderTeam = Team::factory()->create(['show_boarding' => false]);
    $outsiderTeam->members()->attach($outsider->id, ['role' => 'admin']);
    $before = persistedWorkloadCount();

    $response = requestNewResource($outsider, $outsiderTeam, 'redis', $this->destination, $this->server, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
    ]);

    expect(StandaloneRedis::query()->exists())->toBeFalse();
    expect(persistedWorkloadCount())->toBe($before);
    expect(responseCreatesResource($response))->toBeFalse();
});

function createTeamServer(Team $team, string $ip): Server
{
    $keyId = DB::table('private_keys')->insertGetId([
        'uuid' => (string) str()->uuid(),
        'name' => 'placeholder-key-'.$ip,
        'description' => null,
        'private_key' => 'placeholder-not-a-real-key',
        'is_git_related' => false,
        'team_id' => $team->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return Server::factory()->create([
        'team_id' => $team->id,
        'private_key_id' => $keyId,
        'ip' => $ip,
    ]);
}

function requestNewResource(User $user, Team $team, string $type, StandaloneDocker $destination, Server $server, array $extra = []): TestResponse
{
    test()->actingAs($user);
    session(['currentTeam' => $team]);
    Cache::forget('team:'.$user->id);

    $projectUuid = $extra['project_uuid'] ?? test()->project->uuid;
    $environmentUuid = $extra['environment_uuid'] ?? test()->environment->uuid;
    unset($extra['project_uuid'], $extra['environment_uuid']);

    return test()->get(route('project.resource.create', array_merge([
        'project_uuid' => $projectUuid,
        'environment_uuid' => $environmentUuid,
        'type' => $type,
        'destination' => $destination->uuid,
        'server_id' => $server->id,
    ], $extra)));
}

function persistedWorkloadCount(): int
{
    $models = [
        StandalonePostgresql::class,
        StandaloneRedis::class,
        StandaloneMongodb::class,
        StandaloneMysql::class,
        StandaloneMariadb::class,
        StandaloneKeydb::class,
        StandaloneDragonfly::class,
        StandaloneClickhouse::class,
        Service::class,
        ServiceApplication::class,
        LocalPersistentVolume::class,
        EnvironmentVariable::class,
    ];

    return array_sum(array_map(fn (string $model) => $model::count(), $models));
}

function configurationDirectorySnapshot(): array
{
    $snapshot = [];
    foreach (['/data/coolify/databases', '/data/coolify/services', '/data/coolify/applications'] as $directory) {
        $snapshot[$directory] = is_dir($directory) ? scandir($directory) : [];
    }

    return $snapshot;
}

function responseCreatesResource(TestResponse $response): bool
{
    $location = (string) $response->headers->get('Location');

    return str_contains($location, '/database/') || str_contains($location, '/service/');
}
