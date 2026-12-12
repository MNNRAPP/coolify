<?php

use App\Livewire\Project\DeleteEnvironment;
use App\Livewire\Project\DeleteProject;
use App\Models\Application;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    if (InstanceSettings::find(0) === null) {
        InstanceSettings::create(['id' => 0]);
    }

    $this->attackerTeam = Team::factory()->create(['show_boarding' => false]);
    $this->victimTeam = Team::factory()->create(['show_boarding' => false]);

    $this->attacker = User::factory()->create();
    $this->attackerTeam->members()->attach($this->attacker->id, ['role' => 'owner']);

    $this->attackerProject = createEmptyProject($this->attackerTeam, 'Attacker Project');
    $this->victimProject = createEmptyProject($this->victimTeam, 'QvxVictimProjectLabel');
    $this->victimEnvironment = $this->victimProject->environments()->first();
    $this->victimEnvironment->update(['name' => 'QvxVictimEnvironmentLabel']);
    $this->attackerEnvironment = $this->attackerProject->environments()->first();
});

function createEmptyProject(Team $team, string $name): Project
{
    return Project::create([
        'name' => $name,
        'description' => 'fixture',
        'team_id' => $team->id,
    ]);
}

function actAsMemberOf(User $user, Team $team): void
{
    test()->actingAs($user);
    session(['currentTeam' => $team]);
    cache()->forget('team:'.$user->id);
}

/**
 * One Livewire update, the same shape the browser posts to /livewire/update:
 * the checksum covers the original snapshot, then the public id is replaced
 * and delete runs.
 */
function tamperIdAndDelete(string $component, string $idProperty, int $mountedId, int $targetId): string
{
    actAsMemberOf(test()->attacker, test()->attackerTeam);

    $livewire = Livewire::test($component, [
        $idProperty => $mountedId,
    ]);

    return postLivewire($livewire, [
        $idProperty => $targetId,
    ]);
}

function callDeleteOn(string $component, string $idProperty, int $id, User $user, Team $team): string
{
    actAsMemberOf($user, $team);

    $livewire = Livewire::test($component, [
        $idProperty => $id,
    ]);

    return postLivewire($livewire, []);
}

function postLivewire($livewire, array $updates): string
{
    try {
        $response = test()->withHeader('X-Livewire', 'true')->postJson('/livewire/update', [
            'components' => [[
                'snapshot' => json_encode($livewire->snapshot),
                'updates' => $updates,
                'calls' => [[
                    'method' => 'delete',
                    'params' => [],
                    'path' => '',
                ]],
            ]],
        ]);

        return $response->getContent();
    } catch (Throwable $e) {
        return $e->getMessage();
    }
}

function giveEnvironmentAResource(Environment $environment): void
{
    Application::create([
        'name' => 'occupied-resource',
        'git_repository' => 'https://example.com/occupied.git',
        'git_branch' => 'main',
        'build_pack' => 'nixpacks',
        'ports_exposes' => '3000',
        'environment_id' => $environment->id,
    ]);
}

describe('project deletion', function () {
    test('an owner of another team cannot delete an empty project by replacing the public project id', function () {
        $evidence = tamperIdAndDelete(
            DeleteProject::class,
            'project_id',
            $this->attackerProject->id,
            $this->victimProject->id,
        );

        expect(Project::query()->find($this->victimProject->id))->not->toBeNull()
            ->and($this->victimProject->environments()->count())->toBeGreaterThan(0)
            ->and($evidence)->not->toContain($this->victimProject->name);
    });

    test('an owner of another team cannot learn the name of a project that still has resources', function () {
        giveEnvironmentAResource($this->victimEnvironment);

        $evidence = tamperIdAndDelete(
            DeleteProject::class,
            'project_id',
            $this->attackerProject->id,
            $this->victimProject->id,
        );

        expect(Project::query()->find($this->victimProject->id))->not->toBeNull()
            ->and($evidence)->not->toContain($this->victimProject->name);
    });

    test('a member of the owning team cannot delete that team empty project', function () {
        $member = User::factory()->create();
        $this->attackerTeam->members()->attach($member->id, ['role' => 'member']);

        callDeleteOn(DeleteProject::class, 'project_id', $this->attackerProject->id, $member, $this->attackerTeam);

        expect(Project::query()->find($this->attackerProject->id))->not->toBeNull();
    });

    test('a member of the victim team whose current team is a team they own cannot delete the victim project', function () {
        $this->victimTeam->members()->attach($this->attacker->id, ['role' => 'member']);

        $evidence = tamperIdAndDelete(
            DeleteProject::class,
            'project_id',
            $this->attackerProject->id,
            $this->victimProject->id,
        );

        expect(Project::query()->find($this->victimProject->id))->not->toBeNull()
            ->and($evidence)->not->toContain($this->victimProject->name);
    });

    test('an owner of the current team can delete that team empty project', function () {
        callDeleteOn(DeleteProject::class, 'project_id', $this->attackerProject->id, $this->attacker, $this->attackerTeam);

        expect(Project::query()->find($this->attackerProject->id))->toBeNull();
    });

    test('an admin of the current team can delete that team empty project', function () {
        $admin = User::factory()->create();
        $this->attackerTeam->members()->attach($admin->id, ['role' => 'admin']);

        callDeleteOn(DeleteProject::class, 'project_id', $this->attackerProject->id, $admin, $this->attackerTeam);

        expect(Project::query()->find($this->attackerProject->id))->toBeNull();
    });
});

describe('environment deletion', function () {
    test('an owner of another team cannot delete an empty environment by replacing the public environment id', function () {
        $evidence = tamperIdAndDelete(
            DeleteEnvironment::class,
            'environment_id',
            $this->attackerEnvironment->id,
            $this->victimEnvironment->id,
        );

        expect(Environment::query()->find($this->victimEnvironment->id))->not->toBeNull()
            ->and($evidence)->not->toContain($this->victimEnvironment->name);
    });

    test('an owner of another team cannot learn the name of an environment that still has resources', function () {
        giveEnvironmentAResource($this->victimEnvironment);

        $evidence = tamperIdAndDelete(
            DeleteEnvironment::class,
            'environment_id',
            $this->attackerEnvironment->id,
            $this->victimEnvironment->id,
        );

        expect(Environment::query()->find($this->victimEnvironment->id))->not->toBeNull()
            ->and($evidence)->not->toContain($this->victimEnvironment->name);
    });

    test('a member of the owning team cannot delete that team empty environment', function () {
        $member = User::factory()->create();
        $this->attackerTeam->members()->attach($member->id, ['role' => 'member']);

        callDeleteOn(DeleteEnvironment::class, 'environment_id', $this->attackerEnvironment->id, $member, $this->attackerTeam);

        expect(Environment::query()->find($this->attackerEnvironment->id))->not->toBeNull();
    });

    test('an owner of the current team can delete that team empty environment', function () {
        callDeleteOn(DeleteEnvironment::class, 'environment_id', $this->attackerEnvironment->id, $this->attacker, $this->attackerTeam);

        expect(Environment::query()->find($this->attackerEnvironment->id))->toBeNull();
        expect(Project::query()->find($this->attackerProject->id))->not->toBeNull();
    });
});
