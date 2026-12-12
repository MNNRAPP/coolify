<?php

use App\Jobs\DeleteResourceJob;
use App\Livewire\Project\Database\CreateScheduledBackup;
use App\Livewire\Project\Database\Heading;
use App\Livewire\Project\Database\Postgresql\General as PostgresqlGeneral;
use App\Livewire\Project\Database\Redis\General as RedisGeneral;
use App\Livewire\Project\Shared\Danger;
use App\Models\Environment;
use App\Models\EnvironmentVariable;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\ScheduledDatabaseBackup;
use App\Models\Server;
use App\Models\ServerSetting;
use App\Models\StandaloneDocker;
use App\Models\StandalonePostgresql;
use App\Models\StandaloneRedis;
use App\Models\Team;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

const ORIGINAL_PLACEHOLDER = 'original-placeholder';
const REPLACEMENT_PLACEHOLDER = 'replacement-placeholder';

beforeEach(function () {
    Cache::flush();

    InstanceSettings::unguarded(function () {
        InstanceSettings::query()->updateOrCreate(
            ['id' => 0],
            [
                'is_api_enabled' => true,
                'disable_two_step_confirmation' => true,
            ]
        );
    });

    $this->victimTeam = Team::factory()->create(['name' => 'Victim Team']);
    $this->otherTeam = Team::factory()->create(['name' => 'Other Team']);

    $this->member = User::factory()->create(['name' => 'Team Member']);
    $this->owner = User::factory()->create(['name' => 'Team Owner']);

    $this->victimTeam->members()->attach($this->member->id, ['role' => 'member']);
    $this->victimTeam->members()->attach($this->owner->id, ['role' => 'owner']);
    $this->otherTeam->members()->attach($this->member->id, ['role' => 'owner']);

    $this->victimProject = Project::create([
        'name' => 'Victim Project',
        'team_id' => $this->victimTeam->id,
    ]);
    $this->victimEnvironment = $this->victimProject->environments()->firstOrFail();

    $this->destination = databaseDestinationFor($this->victimTeam);
    $this->database = postgresqlDatabase($this->victimEnvironment, $this->destination, 'Victim Postgres');

    $this->otherProject = Project::create([
        'name' => 'Other Project',
        'team_id' => $this->otherTeam->id,
    ]);
    $this->otherEnvironment = $this->otherProject->environments()->firstOrFail();
    $this->otherDestination = databaseDestinationFor($this->otherTeam);
    $this->otherDatabase = postgresqlDatabase($this->otherEnvironment, $this->otherDestination, 'Other Postgres');
});

test('a team member can open the database page', function () {
    actAs($this->member, $this->victimTeam);
    $this->withoutVite();

    $this->get(route('project.database.configuration', [
        'project_uuid' => $this->victimProject->uuid,
        'environment_uuid' => $this->victimEnvironment->uuid,
        'database_uuid' => $this->database->uuid,
    ]))->assertSuccessful();
});

test('a team member cannot change the database password, public port, or init scripts', function () {
    actAs($this->member, $this->victimTeam);

    Livewire::test(PostgresqlGeneral::class, ['database' => $this->database])
        ->set('postgresPassword', REPLACEMENT_PLACEHOLDER)
        ->set('isPublic', true)
        ->set('publicPort', 55432)
        ->set('initScripts', [[
            'index' => 0,
            'filename' => 'init.sql',
            'content' => 'select 1;',
        ]])
        ->call('submit');

    $fresh = StandalonePostgresql::findOrFail($this->database->id);

    expect($fresh->postgres_password)->toBe(ORIGINAL_PLACEHOLDER)
        ->and($fresh->is_public)->toBeFalse()
        ->and($fresh->public_port)->toBeNull()
        ->and($fresh->init_scripts ?? [])->toBe([]);
});

test('a team member cannot add an init script', function () {
    actAs($this->member, $this->victimTeam);

    expect(fn () => Livewire::test(PostgresqlGeneral::class, ['database' => $this->database])
        ->set('new_filename', 'init.sql')
        ->set('new_content', 'select 1;')
        ->call('save_new_init_script'))->toThrow(AuthorizationException::class);

    expect(StandalonePostgresql::findOrFail($this->database->id)->init_scripts ?? [])->toBe([]);
});

test('an owner of another team cannot update a database they do not administer', function () {
    actAs($this->member, $this->otherTeam);

    Livewire::test(PostgresqlGeneral::class, ['database' => $this->database])
        ->set('postgresPassword', REPLACEMENT_PLACEHOLDER)
        ->set('isPublic', true)
        ->set('publicPort', 55432)
        ->call('submit');

    $victim = StandalonePostgresql::findOrFail($this->database->id);
    $other = StandalonePostgresql::findOrFail($this->otherDatabase->id);

    expect($victim->postgres_password)->toBe(ORIGINAL_PLACEHOLDER)
        ->and($victim->is_public)->toBeFalse()
        ->and($other->postgres_password)->toBe(ORIGINAL_PLACEHOLDER)
        ->and($other->is_public)->toBeFalse();
});

test('an owner of the database team can update that database', function () {
    actAs($this->owner, $this->victimTeam);

    Livewire::test(PostgresqlGeneral::class, ['database' => $this->database])
        ->set('postgresPassword', REPLACEMENT_PLACEHOLDER)
        ->set('isPublic', true)
        ->set('publicPort', 55432)
        ->call('submit');

    $fresh = StandalonePostgresql::findOrFail($this->database->id);

    expect($fresh->postgres_password)->toBe(REPLACEMENT_PLACEHOLDER)
        ->and($fresh->is_public)->toBeTrue()
        ->and($fresh->public_port)->toBe(55432)
        ->and(StandalonePostgresql::findOrFail($this->otherDatabase->id)->postgres_password)->toBe(ORIGINAL_PLACEHOLDER);
});

test('a team member cannot stop or restart the database', function () {
    actAs($this->member, $this->victimTeam);
    Queue::fake();

    $heading = new Heading;
    $heading->database = $this->database;
    $heading->docker_cleanup = true;
    $heading->stop();

    $dispatched = collect(\Livewire\store($heading)->get('dispatched') ?? [])->map(fn ($event) => $event->serialize()['name']);
    expect($dispatched->all())->not->toContain('info');
    Queue::assertNothingPushed();
});

test('a team member cannot restart the database', function () {
    actAs($this->member, $this->victimTeam);

    $restart = new Heading;
    $restart->database = $this->database;

    expect(fn () => $restart->restart())->toThrow(AuthorizationException::class);
});

test('a team member cannot delete the database', function () {
    actAs($this->member, $this->victimTeam);
    bindDatabaseRoute('project.database.danger', $this->victimProject, $this->victimEnvironment, $this->database);
    Queue::fake();

    Livewire::test(Danger::class, ['resource' => $this->database])
        ->call('delete', null);

    Queue::assertNotPushed(DeleteResourceJob::class);
    expect(StandalonePostgresql::find($this->database->id))->not->toBeNull();
});

test('a team member cannot create a scheduled backup', function () {
    actAs($this->member, $this->victimTeam);

    Livewire::test(CreateScheduledBackup::class, ['database' => $this->database])
        ->set('frequency', '0 0 * * *')
        ->set('saveToS3', false)
        ->call('submit');

    expect(ScheduledDatabaseBackup::query()->where('database_id', $this->database->id)->count())->toBe(0);
});

test('a team member cannot replace redis credentials through the environment action', function () {
    actAs($this->member, $this->victimTeam);
    $redis = redisDatabase($this->victimEnvironment, $this->destination);

    $redis->runtime_environment_variables()->create([
        'key' => 'REDIS_PASSWORD',
        'value' => ORIGINAL_PLACEHOLDER,
        'is_runtime' => true,
    ]);
    $redis->runtime_environment_variables()->create([
        'key' => 'REDIS_USERNAME',
        'value' => 'default',
        'is_runtime' => true,
    ]);

    Livewire::test(RedisGeneral::class, ['database' => $redis])
        ->set('redisPassword', REPLACEMENT_PLACEHOLDER)
        ->call('submit');

    $stored = EnvironmentVariable::query()
        ->where('resourceable_id', $redis->id)
        ->where('resourceable_type', $redis->getMorphClass())
        ->where('key', 'REDIS_PASSWORD')
        ->firstOrFail();

    expect($stored->value)->toBe(ORIGINAL_PLACEHOLDER);
});

test('a team member api token cannot update the database', function () {
    $token = apiTokenFor($this->member, $this->victimTeam);
    Queue::fake();

    $this->withToken($token)->patchJson('/api/v1/databases/'.$this->database->uuid, [
        'postgres_password' => REPLACEMENT_PLACEHOLDER,
        'is_public' => true,
        'public_port' => 55432,
    ])->assertForbidden();

    $fresh = StandalonePostgresql::findOrFail($this->database->id);
    expect($fresh->postgres_password)->toBe(ORIGINAL_PLACEHOLDER)
        ->and($fresh->is_public)->toBeFalse()
        ->and($fresh->public_port)->toBeNull();
});

test('a team member api token cannot delete the database', function () {
    $token = apiTokenFor($this->member, $this->victimTeam);
    Queue::fake();

    $this->withToken($token)->deleteJson('/api/v1/databases/'.$this->database->uuid)->assertForbidden();

    Queue::assertNotPushed(DeleteResourceJob::class);
    expect(StandalonePostgresql::find($this->database->id))->not->toBeNull();
});

test('a team member api token cannot create a database', function () {
    $token = apiTokenFor($this->member, $this->victimTeam);
    Queue::fake();
    $before = StandalonePostgresql::count();

    $this->withToken($token)->postJson('/api/v1/databases/postgresql', [
        'name' => 'Should Not Exist',
        'project_uuid' => $this->victimProject->uuid,
        'environment_name' => $this->victimEnvironment->name,
        'server_uuid' => $this->destination->server->uuid,
        'destination_uuid' => $this->destination->uuid,
        'instant_deploy' => false,
        'postgres_user' => 'appuser',
        'postgres_password' => ORIGINAL_PLACEHOLDER,
        'postgres_db' => 'appdb',
    ])->assertForbidden();

    expect(StandalonePostgresql::count())->toBe($before);
});

test('an owner api token can update the database on their team', function () {
    $token = apiTokenFor($this->owner, $this->victimTeam);

    $this->withToken($token)->patchJson('/api/v1/databases/'.$this->database->uuid, [
        'postgres_password' => REPLACEMENT_PLACEHOLDER,
        'is_public' => false,
    ])->assertSuccessful();

    expect(StandalonePostgresql::findOrFail($this->database->id)->postgres_password)->toBe(REPLACEMENT_PLACEHOLDER)
        ->and(StandalonePostgresql::findOrFail($this->otherDatabase->id)->postgres_password)->toBe(ORIGINAL_PLACEHOLDER);
});

function apiTokenFor(User $user, Team $team): string
{
    session(['currentTeam' => $team]);
    $plainTextToken = $user->createToken('api', ['write'])->plainTextToken;
    auth()->logout();
    session()->flush();
    Cache::flush();

    return $plainTextToken;
}

function actAs(User $user, Team $team): void
{
    $user->unsetRelation('teams');
    test()->actingAs($user);
    session(['currentTeam' => $team]);
    Cache::forget('team:'.$user->id);
}

function bindDatabaseRoute(string $name, Project $project, Environment $environment, StandalonePostgresql $database): void
{
    $url = route($name, [
        'project_uuid' => $project->uuid,
        'environment_uuid' => $environment->uuid,
        'database_uuid' => $database->uuid,
    ]);
    $request = Request::create($url, 'GET');
    $route = app('router')->getRoutes()->match($request);
    $request->setRouteResolver(fn () => $route);
    app()->instance('request', $request);
}

function databaseDestinationFor(Team $team): StandaloneDocker
{
    $keyMaterial = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    openssl_pkey_export($keyMaterial, $exportedKey);

    $privateKey = PrivateKey::create([
        'name' => 'Destination key '.$team->id,
        'description' => 'Generated for this test',
        'private_key' => $exportedKey,
        'team_id' => $team->id,
    ]);

    $server = Server::withoutEvents(function () use ($team, $privateKey) {
        $server = new Server;
        $server->forceFill([
            'uuid' => (string) new Cuid2,
            'name' => 'Destination server '.$team->id,
            'ip' => '192.0.2.'.random_int(1, 254),
            'user' => 'root',
            'port' => 22,
            'team_id' => $team->id,
            'private_key_id' => $privateKey->id,
        ]);
        $server->save();

        return $server;
    });

    ServerSetting::create([
        'server_id' => $server->id,
        'is_reachable' => false,
        'is_usable' => false,
    ]);

    return StandaloneDocker::withoutEvents(function () use ($server) {
        return StandaloneDocker::create([
            'uuid' => (string) new Cuid2,
            'name' => 'coolify',
            'network' => 'coolify-'.$server->id,
            'server_id' => $server->id,
        ]);
    });
}

function postgresqlDatabase(Environment $environment, StandaloneDocker $destination, string $name): StandalonePostgresql
{
    return StandalonePostgresql::create([
        'name' => $name,
        'postgres_user' => 'appuser',
        'postgres_password' => ORIGINAL_PLACEHOLDER,
        'postgres_db' => 'appdb',
        'image' => 'postgres:15-alpine',
        'is_public' => false,
        'is_log_drain_enabled' => false,
        'enable_ssl' => false,
        'ssl_mode' => 'prefer',
        'environment_id' => $environment->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'init_scripts' => [],
    ]);

    return $database->refresh();
}

function redisDatabase(Environment $environment, StandaloneDocker $destination): StandaloneRedis
{
    return StandaloneRedis::create([
        'name' => 'Victim Redis',
        'image' => 'redis:7.2',
        'is_public' => false,
        'is_log_drain_enabled' => false,
        'enable_ssl' => false,
        'environment_id' => $environment->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
    ]);

    return $database->refresh();
}
