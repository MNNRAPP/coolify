<?php

use App\Livewire\Project\DeleteEnvironment;
use App\Livewire\Project\DeleteProject;
use App\Models\Application;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::query()->updateOrCreate(
        ['id' => 0],
        ['is_registration_enabled' => true],
    );
    LookupSwap::$callback = null;

    static $listening = false;
    if ($listening) {
        return;
    }
    $listening = true;

    $swap = function ($model) {
        $callback = LookupSwap::$callback;
        if (is_callable($callback)) {
            $callback($model);
        }
    };
    Environment::retrieved($swap);
    Project::retrieved($swap);
});

afterEach(function () {
    LookupSwap::$callback = null;
});

test('a signed-in user cannot delete another teams empty environment by changing the public id', function () {
    [$attacker, $victimEnvironment] = attackerAndForeignEnvironment('foreign-empty-environment');

    $payload = tamperAndDelete(
        attacker: $attacker,
        component: DeleteEnvironment::class,
        property: 'environment_id',
        mountedId: attackerEnvironmentId($attacker),
        tamperedId: $victimEnvironment->id,
    );

    expect(Environment::query()->whereKey($victimEnvironment->id)->exists())->toBeTrue()
        ->and($payload)->not->toContain('foreign-empty-environment');
});

test('a signed-in user cannot learn another teams environment name by deleting a non-empty environment', function () {
    [$attacker, $victimEnvironment] = attackerAndForeignEnvironment('foreign-busy-environment');
    Application::factory()->create([
        'environment_id' => $victimEnvironment->id,
        'destination_id' => null,
    ]);

    $payload = tamperAndDelete(
        attacker: $attacker,
        component: DeleteEnvironment::class,
        property: 'environment_id',
        mountedId: attackerEnvironmentId($attacker),
        tamperedId: $victimEnvironment->id,
    );

    expect(Environment::query()->whereKey($victimEnvironment->id)->exists())->toBeTrue()
        ->and(Application::query()->where('environment_id', $victimEnvironment->id)->exists())->toBeTrue()
        ->and($payload)->not->toContain('foreign-busy-environment');
});

test('environment deletion cannot act on a different row than the one it authorized', function () {
    [$attacker, $victimEnvironment] = attackerAndForeignEnvironment('foreign-swapped-environment');
    $mountedId = attackerEnvironmentId($attacker);

    $payload = tamperAndDelete(
        attacker: $attacker,
        component: DeleteEnvironment::class,
        property: 'environment_id',
        mountedId: $mountedId,
        tamperedId: null,
        swapTo: $victimEnvironment->id,
    );

    expect(Environment::query()->whereKey($victimEnvironment->id)->exists())->toBeTrue()
        ->and($payload)->not->toContain('foreign-swapped-environment');
});

test('a signed-in user cannot delete another teams empty project by changing the public id', function () {
    [$attacker, $victimProject] = attackerAndForeignProject('foreign-empty-project');

    $payload = tamperAndDelete(
        attacker: $attacker,
        component: DeleteProject::class,
        property: 'project_id',
        mountedId: attackerProjectId($attacker),
        tamperedId: $victimProject->id,
    );

    expect(Project::query()->whereKey($victimProject->id)->exists())->toBeTrue()
        ->and(Environment::query()->where('project_id', $victimProject->id)->exists())->toBeTrue()
        ->and($payload)->not->toContain('foreign-empty-project');
});

test('a signed-in user cannot learn another teams project name by deleting a non-empty project', function () {
    [$attacker, $victimProject] = attackerAndForeignProject('foreign-busy-project');
    $environment = $victimProject->environments()->first();
    Application::factory()->create([
        'environment_id' => $environment->id,
        'destination_id' => null,
    ]);

    $payload = tamperAndDelete(
        attacker: $attacker,
        component: DeleteProject::class,
        property: 'project_id',
        mountedId: attackerProjectId($attacker),
        tamperedId: $victimProject->id,
    );

    expect(Project::query()->whereKey($victimProject->id)->exists())->toBeTrue()
        ->and($payload)->not->toContain('foreign-busy-project');
});

test('project deletion cannot act on a different row than the one it authorized', function () {
    [$attacker, $victimProject] = attackerAndForeignProject('foreign-swapped-project');
    $mountedId = attackerProjectId($attacker);

    $payload = tamperAndDelete(
        attacker: $attacker,
        component: DeleteProject::class,
        property: 'project_id',
        mountedId: $mountedId,
        tamperedId: null,
        swapTo: $victimProject->id,
    );

    expect(Project::query()->whereKey($victimProject->id)->exists())->toBeTrue()
        ->and($payload)->not->toContain('foreign-swapped-project');
});

function attackerAndForeignEnvironment(string $foreignName): array
{
    $attacker = User::factory()->create();
    $victim = User::factory()->create();
    $project = Project::create([
        'name' => 'victim-project-shell',
        'team_id' => $victim->teams()->first()->id,
    ]);
    $environment = $project->environments()->first();
    $environment->name = $foreignName;
    $environment->save();

    Project::create([
        'name' => 'local-owned-project',
        'team_id' => $attacker->teams()->first()->id,
    ]);

    return [$attacker, $environment->fresh()];
}

function attackerAndForeignProject(string $foreignName): array
{
    $attacker = User::factory()->create();
    $victim = User::factory()->create();
    $project = Project::create([
        'name' => $foreignName,
        'team_id' => $victim->teams()->first()->id,
    ]);
    Project::create([
        'name' => 'local-owned-project',
        'team_id' => $attacker->teams()->first()->id,
    ]);

    return [$attacker, $project->fresh()];
}

function attackerEnvironmentId(User $attacker): int
{
    return (int) Project::query()
        ->where('team_id', $attacker->teams()->first()->id)
        ->first()
        ->environments()
        ->first()
        ->id;
}

function attackerProjectId(User $attacker): int
{
    return (int) Project::query()
        ->where('team_id', $attacker->teams()->first()->id)
        ->first()
        ->id;
}

function tamperAndDelete(User $attacker, string $component, string $property, int $mountedId, ?int $tamperedId, ?int $swapTo = null): string
{
    $team = $attacker->teams()->first();
    test()->actingAs($attacker);
    session(['currentTeam' => $team]);
    Cache::put('team:'.$attacker->id, $team, 3600);

    $livewire = Livewire::test($component, [$property => $mountedId]);

    if ($swapTo !== null) {
        LookupSwap::$callback = function ($model) use ($component, $property, $swapTo) {
            static $swapped = false;
            if ($swapped) {
                return;
            }
            $current = app('livewire')->current();
            if (! $current instanceof $component) {
                return;
            }
            if ((int) $current->{$property} === $swapTo) {
                return;
            }
            if ((int) $model->getKey() === $swapTo) {
                return;
            }
            $current->{$property} = $swapTo;
            $swapped = true;
        };
    }

    try {
        if ($tamperedId === null) {
            $livewire->call('delete');
        } else {
            $livewire->update(
                calls: [[
                    'method' => 'delete',
                    'params' => [],
                    'path' => '',
                ]],
                updates: [$property => $tamperedId],
            );
        }

        return livewirePayload($livewire);
    } catch (Throwable $e) {
        return $e::class.' '.$e->getMessage();
    } finally {
        LookupSwap::$callback = null;
    }
}

function livewirePayload(Testable $component): string
{
    $parts = [json_encode($component->effects), $component->html()];
    $state = (new ReflectionProperty($component, 'lastState'))->getValue($component);
    $response = (new ReflectionProperty($state, 'response'))->getValue($state);
    if (is_object($response) && method_exists($response, 'getContent')) {
        $parts[] = (string) $response->getContent();
    }

    return implode("\n", $parts);
}

final class LookupSwap
{
    public static $callback = null;
}
