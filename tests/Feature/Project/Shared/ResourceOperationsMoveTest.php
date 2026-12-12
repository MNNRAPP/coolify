<?php

use App\Livewire\Project\Shared\ResourceOperations;
use App\Models\Application;
use App\Models\Environment;
use App\Models\EnvironmentVariable;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\StandaloneDocker;
use App\Models\StandalonePostgresql;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * The planted marker is ordinary workload content, not a credential.
 */
const PLANTED_COMMAND = 'echo planted-workload';
const PLANTED_COMPOSE = "services:\n  planted:\n    image: nginx:alpine\n    command: echo planted-workload\n";
const PLANTED_RUN_OPTIONS = '--label planted=workload';
const PLANTED_VARIABLE = 'PLANTED_WORKLOAD';
const PLANTED_VARIABLE_VALUE = 'placeholder';

beforeEach(function () {
    Cache::flush();

    $this->attacker = User::factory()->create();
    $this->attackerTeam = Team::factory()->create();
    $this->attacker->teams()->attach($this->attackerTeam->id, ['role' => 'member']);

    $this->victimTeam = Team::factory()->create();
    $this->victimUser = User::factory()->create();
    $this->victimUser->teams()->attach($this->victimTeam->id, ['role' => 'owner']);

    $this->attackerProject = Project::create([
        'name' => 'attacker-project',
        'team_id' => $this->attackerTeam->id,
    ]);
    $this->sourceEnvironment = $this->attackerProject->environments()->firstOrFail();
    $this->sameTeamEnvironment = Environment::create([
        'name' => 'staging',
        'project_id' => $this->attackerProject->id,
    ]);

    $this->victimProject = Project::create([
        'name' => 'victim-project',
        'team_id' => $this->victimTeam->id,
    ]);
    $this->victimEnvironment = $this->victimProject->environments()->firstOrFail();

    $this->server = Server::create([
        'name' => 'attacker-host',
        'ip' => '203.0.113.10',
        'team_id' => $this->attackerTeam->id,
        'private_key_id' => 1,
    ]);
    $this->destination = StandaloneDocker::withoutEvents(fn () => StandaloneDocker::create([
        'name' => 'attacker-destination',
        'uuid' => (string) new \Visus\Cuid2\Cuid2,
        'network' => 'planted-'.$this->server->id,
        'server_id' => $this->server->id,
    ]));

    $this->actingAs($this->attacker);
    session(['currentTeam' => $this->attackerTeam]);
    Cache::flush();
});

dataset('movable resources', [
    'application',
    'service',
    'standalone-postgresql',
]);

it('moves a resource into another environment owned by the current team', function (string $kind) {
    ['resource' => $resource, 'relation' => $relation] = plantResource($kind, $this->sourceEnvironment, $this->destination);

    Livewire::test(ResourceOperations::class, ['resource' => $resource])
        ->call('moveTo', (string) $this->sameTeamEnvironment->id);

    $resource->refresh();

    expect($resource->environment_id)->toBe($this->sameTeamEnvironment->id)
        ->and($resource->environment->project->team_id)->toBe($this->attackerTeam->id)
        ->and($this->victimEnvironment->{$relation}()->whereKey($resource->id)->exists())->toBeFalse()
        ->and($this->sameTeamEnvironment->{$relation}()->whereKey($resource->id)->exists())->toBeTrue();

    expectPlantedPayload($resource);
})->with('movable resources');

it('rejects a move into an environment owned by another team', function (string $kind) {
    ['resource' => $resource, 'relation' => $relation] = plantResource($kind, $this->sourceEnvironment, $this->destination);

    expect($this->attacker->teams()->whereKey($this->victimTeam->id)->exists())->toBeFalse();

    Livewire::test(ResourceOperations::class, ['resource' => $resource])
        ->call('moveTo', (string) $this->victimEnvironment->id);

    $resource->refresh();

    expect($this->victimEnvironment->{$relation}()->whereKey($resource->id)->exists())->toBeFalse()
        ->and($resource->environment_id)->toBe($this->sourceEnvironment->id)
        ->and($resource->environment->project->team_id)->toBe($this->attackerTeam->id)
        ->and($this->sourceEnvironment->{$relation}()->whereKey($resource->id)->exists())->toBeTrue();

    expectPlantedPayload($resource);
})->with('movable resources');

it('rejects a move when the destination team changes after the destination is loaded', function (string $kind) {
    ['resource' => $resource, 'relation' => $relation] = plantResource($kind, $this->sourceEnvironment, $this->destination);
    $destination = $this->sameTeamEnvironment;

    $component = Livewire::test(ResourceOperations::class, ['resource' => $resource]);
    $stop = rewriteDestinationTeamOnSelect($destination, $this->victimProject);

    try {
        $component->call('moveTo', (string) $destination->id);
    } finally {
        $stop();
    }

    $resource->refresh();
    $destination->refresh();

    expect($resource->environment->project->team_id)->toBe($this->attackerTeam->id)
        ->and($this->victimEnvironment->{$relation}()->whereKey($resource->id)->exists())->toBeFalse();

    if ((int) $resource->environment_id === (int) $destination->id) {
        expect($destination->project->team_id)->toBe($this->attackerTeam->id);
    } else {
        expect($resource->environment_id)->toBe($this->sourceEnvironment->id);
    }

    expectPlantedPayload($resource);
})->with('movable resources');

it('does not move a resource when the environment id does not exist', function () {
    ['resource' => $resource] = plantResource('application', $this->sourceEnvironment, $this->destination);

    try {
        Livewire::test(ResourceOperations::class, ['resource' => $resource])
            ->call('moveTo', '999999999');
    } catch (Throwable $e) {
        expect($e)->not->toBeNull();
    }

    expect($resource->fresh()->environment_id)->toBe($this->sourceEnvironment->id);
});

function plantResource(string $kind, Environment $environment, StandaloneDocker $destination): array
{
    $resource = match ($kind) {
        'application' => Application::create([
            'name' => 'planted-application',
            'git_repository' => 'example/planted',
            'git_branch' => 'main',
            'build_pack' => 'dockerfile',
            'ports_exposes' => '80',
            'environment_id' => $environment->id,
            'docker_compose_raw' => PLANTED_COMPOSE,
            'pre_deployment_command' => PLANTED_COMMAND,
            'custom_docker_run_options' => PLANTED_RUN_OPTIONS,
        ]),
        'service' => Service::create([
            'name' => 'planted-service',
            'environment_id' => $environment->id,
            'server_id' => $destination->server_id,
            'destination_id' => $destination->id,
            'destination_type' => $destination->getMorphClass(),
            'docker_compose_raw' => PLANTED_COMPOSE,
        ]),
        'standalone-postgresql' => StandalonePostgresql::create([
            'name' => 'planted-database',
            'postgres_password' => PLANTED_VARIABLE_VALUE,
            'environment_id' => $environment->id,
            'destination_id' => $destination->id,
            'destination_type' => $destination->getMorphClass(),
            'custom_docker_run_options' => PLANTED_RUN_OPTIONS,
        ]),
        default => throw new InvalidArgumentException($kind),
    };

    EnvironmentVariable::create([
        'key' => PLANTED_VARIABLE,
        'value' => PLANTED_VARIABLE_VALUE,
        'is_multiline' => false,
        'is_literal' => true,
        'is_buildtime' => false,
        'is_runtime' => true,
        'is_preview' => false,
        'resourceable_type' => $resource->getMorphClass(),
        'resourceable_id' => $resource->id,
    ]);

    $relation = match ($kind) {
        'application' => 'applications',
        'service' => 'services',
        'standalone-postgresql' => 'postgresqls',
        default => throw new InvalidArgumentException($kind),
    };

    return ['resource' => $resource->fresh(), 'relation' => $relation];
}

function expectPlantedPayload(object $resource): void
{
    $resource->refresh();

    $variable = $resource->environment_variables()->where('key', PLANTED_VARIABLE)->first();
    expect($variable)->not->toBeNull()
        ->and($variable->value)->toBe(PLANTED_VARIABLE_VALUE);

    if ($resource instanceof Application) {
        expect($resource->docker_compose_raw)->toBe(PLANTED_COMPOSE)
            ->and($resource->pre_deployment_command)->toBe(PLANTED_COMMAND)
            ->and($resource->custom_docker_run_options)->toBe(PLANTED_RUN_OPTIONS);
    }

    if ($resource instanceof Service) {
        expect($resource->docker_compose_raw)->toBe(PLANTED_COMPOSE);
    }

    if ($resource instanceof StandalonePostgresql) {
        expect($resource->custom_docker_run_options)->toBe(PLANTED_RUN_OPTIONS)
            ->and($resource->postgres_password)->toBe(PLANTED_VARIABLE_VALUE);
    }
}

/**
 * If moveTo loads the destination and only later writes that id, change the
 * destination's project as soon as that select returns. A write that is not
 * conditional on the current team then lands the resource on the victim team.
 */
function rewriteDestinationTeamOnSelect(Environment $destination, Project $victimProject): Closure
{
    $active = true;
    $wroteEnvironmentId = false;
    $guard = false;

    DB::listen(function ($query) use (&$active, &$wroteEnvironmentId, &$guard, $destination, $victimProject) {
        if (! $active || $guard) {
            return;
        }

        $sql = strtolower($query->sql);

        if (str_starts_with(ltrim($sql), 'update') && str_contains($sql, 'environment_id')) {
            $wroteEnvironmentId = true;

            return;
        }

        if ($wroteEnvironmentId || ! str_starts_with(ltrim($sql), 'select')) {
            return;
        }

        if (! str_contains($sql, 'environments') || ! str_contains($sql, '"id"')) {
            return;
        }

        if (! queryBindingsContainId($query->bindings, $destination->id)) {
            return;
        }

        $guard = true;
        DB::table('environments')->where('id', $destination->id)->update([
            'project_id' => $victimProject->id,
        ]);
        $guard = false;
    });

    return function () use (&$active) {
        $active = false;
    };
}

function queryBindingsContainId(array $bindings, int $id): bool
{
    foreach ($bindings as $binding) {
        if (is_int($binding) && $binding === $id) {
            return true;
        }
        if (is_string($binding) && ctype_digit($binding) && (int) $binding === $id) {
            return true;
        }
    }

    return false;
}
