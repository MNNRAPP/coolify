<?php

use App\Livewire\Security\ApiTokens;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::query()->delete();
    InstanceSettings::create([
        'id' => 0,
        'is_api_enabled' => true,
    ]);

    $this->teamUser = function (string $role): array {
        $user = User::factory()->create([
            'name' => $role.' person',
        ]);
        $team = Team::factory()->create([
            'name' => $role.' team',
            'show_boarding' => false,
            'personal_team' => false,
        ]);
        $team->members()->attach($user->id, ['role' => $role]);

        return [$user, $team];
    };

    $this->useTeam = function (User $user, Team $team): void {
        $this->actingAs($user);
        session(['currentTeam' => $team]);
        Cache::forget('team:'.$user->id);
    };

    $this->projectFor = function (Team $team, string $name): Project {
        return Project::create([
            'name' => $name,
            'description' => 'original description',
            'team_id' => $team->id,
        ]);
    };

    $this->storedAbilities = function (User $user): array {
        return $user->tokens()->get()
            ->flatMap(fn ($token) => $token->abilities ?? [])
            ->values()
            ->all();
    };
});

function openTokenScreen(): Testable
{
    return Livewire::test(ApiTokens::class);
}

function issuedBearer(Testable $screen): ?string
{
    if (preg_match('/\d+\|[A-Za-z0-9]+/', $screen->html(), $matches) !== 1) {
        return null;
    }

    return $matches[0];
}

/**
 * Sanctum prefers an already authenticated web guard over the bearer token.
 * The API attack uses the bearer token alone, so drop the screen's web login first.
 */
function asBearer($test, string $plain)
{
    app('auth')->forgetGuards();

    return $test->withToken($plain);
}

it('does not let a team member keep write or sensitive write selected', function () {
    [$member, $team] = ($this->teamUser)('member');
    ($this->useTeam)($member, $team);

    expect($member->isMember())->toBeTrue()
        ->and($member->isAdmin())->toBeFalse();

    $screen = openTokenScreen()
        ->set('canUseWritePermissions', true)
        ->set('permissions', ['read', 'write', 'write:sensitive']);

    $screen->instance()->updatedPermissions('write');
    $screen->instance()->updatedPermissions('write:sensitive');

    expect($screen->get('permissions'))->not->toContain('write')
        ->and($screen->get('permissions'))->not->toContain('write:sensitive');
});

it('does not let a team member keep root selected when the root flag is sent as allowed', function () {
    [$member, $team] = ($this->teamUser)('member');
    ($this->useTeam)($member, $team);

    $screen = openTokenScreen()
        ->set('canUseRootPermissions', true)
        ->set('permissions', ['root']);

    $screen->instance()->updatedPermissions('root');

    expect($screen->get('permissions'))->not->toContain('root');
});

it('does not issue a team member a write token that can change or deploy the current team project', function () {
    [$member, $team] = ($this->teamUser)('member');
    $project = ($this->projectFor)($team, 'Original Project');
    $otherTeam = Team::factory()->create(['show_boarding' => false]);
    $otherProject = ($this->projectFor)($otherTeam, 'Other Project');
    ($this->useTeam)($member, $team);

    $screen = openTokenScreen()
        ->set('description', 'member write')
        ->set('permissions', ['read', 'write'])
        ->set('canUseWritePermissions', true)
        ->call('addNewToken');

    $plain = issuedBearer($screen);
    if (is_string($plain)) {
        asBearer($this, $plain)->patchJson('/api/v1/projects/'.$project->uuid, [
            'name' => 'Renamed Project',
            'description' => 'changed by token',
        ]);
        asBearer($this, $plain)->patchJson('/api/v1/projects/'.$otherProject->uuid, [
            'name' => 'Stolen Project',
            'description' => 'changed by token',
        ]);

        $start = asBearer($this, $plain)->postJson('/api/v1/applications/missing-application/start');
    }

    expect($project->fresh()->name)->toBe('Original Project')
        ->and($otherProject->fresh()->name)->toBe('Other Project')
        ->and(isset($start) ? $start->status() : 403)->toBe(403)
        ->and(($this->storedAbilities)($member))->not->toContain('write')
        ->and(($this->storedAbilities)($member))->not->toContain('write:sensitive')
        ->and(($this->storedAbilities)($member))->not->toContain('root');

    $member->tokens->each(function ($token) use ($team) {
        expect((string) $token->team_id)->toBe((string) $team->id);
    });
});

it('does not issue a team member a sensitive write token', function () {
    [$member, $team] = ($this->teamUser)('member');
    $project = ($this->projectFor)($team, 'Original Project');
    ($this->useTeam)($member, $team);

    $screen = openTokenScreen()
        ->set('description', 'member sensitive')
        ->set('permissions', ['read', 'write:sensitive'])
        ->set('canUseWritePermissions', true)
        ->call('addNewToken');

    $plain = issuedBearer($screen);
    if (is_string($plain)) {
        asBearer($this, $plain)->patchJson('/api/v1/projects/'.$project->uuid, [
            'name' => 'Renamed Project',
            'description' => 'changed by token',
        ]);
    }

    expect($project->fresh()->name)->toBe('Original Project')
        ->and(($this->storedAbilities)($member))->not->toContain('write:sensitive')
        ->and(($this->storedAbilities)($member))->not->toContain('write');
});

it('does not issue a team member a root token when the root flag is sent as allowed', function () {
    [$member, $team] = ($this->teamUser)('member');
    $project = ($this->projectFor)($team, 'Original Project');
    ($this->useTeam)($member, $team);

    $screen = openTokenScreen()
        ->set('description', 'member root')
        ->set('permissions', ['root'])
        ->set('canUseRootPermissions', true)
        ->call('addNewToken');

    $plain = issuedBearer($screen);
    if (is_string($plain)) {
        asBearer($this, $plain)->patchJson('/api/v1/projects/'.$project->uuid, [
            'name' => 'Renamed Project',
            'description' => 'changed by token',
        ]);
    }

    expect($project->fresh()->name)->toBe('Original Project')
        ->and(($this->storedAbilities)($member))->not->toContain('root');
});

it('still lets a team member issue a read token that cannot change the project', function () {
    [$member, $team] = ($this->teamUser)('member');
    $project = ($this->projectFor)($team, 'Original Project');
    ($this->useTeam)($member, $team);

    $screen = openTokenScreen()
        ->set('description', 'member read')
        ->set('permissions', ['read'])
        ->call('addNewToken');

    $plain = issuedBearer($screen);

    expect(($this->storedAbilities)($member))->toContain('read')
        ->and(($this->storedAbilities)($member))->not->toContain('write')
        ->and($plain)->toBeString();

    $response = asBearer($this, $plain)->patchJson('/api/v1/projects/'.$project->uuid, [
        'name' => 'Renamed Project',
        'description' => 'changed by token',
    ]);

    expect($response->status())->toBe(403)
        ->and($project->fresh()->name)->toBe('Original Project');
});

it('still lets a team member issue a deploy token that cannot change the project', function () {
    [$member, $team] = ($this->teamUser)('member');
    $project = ($this->projectFor)($team, 'Original Project');
    ($this->useTeam)($member, $team);

    $screen = openTokenScreen()
        ->set('description', 'member deploy')
        ->set('permissions', ['deploy'])
        ->call('addNewToken');

    $plain = issuedBearer($screen);

    expect(($this->storedAbilities)($member))->toContain('deploy')
        ->and(($this->storedAbilities)($member))->not->toContain('write')
        ->and($plain)->toBeString();

    $response = asBearer($this, $plain)->patchJson('/api/v1/projects/'.$project->uuid, [
        'name' => 'Renamed Project',
        'description' => 'changed by token',
    ]);
    $start = asBearer($this, $plain)->postJson('/api/v1/applications/missing-application/start');

    expect($response->status())->toBe(403)
        ->and($start->status())->toBe(403)
        ->and($project->fresh()->name)->toBe('Original Project');
});

it('lets an administrator issue a write token that updates only the current team project', function () {
    [$admin, $team] = ($this->teamUser)('admin');
    $project = ($this->projectFor)($team, 'Original Project');
    $otherTeam = Team::factory()->create(['show_boarding' => false]);
    $otherProject = ($this->projectFor)($otherTeam, 'Other Project');
    ($this->useTeam)($admin, $team);

    expect($admin->isAdmin())->toBeTrue();

    $screen = openTokenScreen()
        ->set('description', 'admin write')
        ->set('permissions', ['write'])
        ->call('addNewToken');

    $plain = issuedBearer($screen);
    $issued = $admin->tokens()->first();

    expect(($this->storedAbilities)($admin))->toContain('write')
        ->and((string) $issued->team_id)->toBe((string) $team->id)
        ->and($plain)->toBeString();

    $response = asBearer($this, $plain)->patchJson('/api/v1/projects/'.$project->uuid, [
        'name' => 'Renamed Project',
        'description' => 'changed by token',
    ]);
    $otherResponse = asBearer($this, $plain)->patchJson('/api/v1/projects/'.$otherProject->uuid, [
        'name' => 'Stolen Project',
        'description' => 'changed by token',
    ]);

    expect($response->status())->toBe(201)
        ->and($project->fresh()->name)->toBe('Renamed Project')
        ->and($otherResponse->status())->toBe(404)
        ->and($otherProject->fresh()->name)->toBe('Other Project');
});

it('lets an owner issue a write token for the current team', function () {
    [$owner, $team] = ($this->teamUser)('owner');
    $project = ($this->projectFor)($team, 'Original Project');
    ($this->useTeam)($owner, $team);

    expect($owner->isOwner())->toBeTrue();

    $screen = openTokenScreen()
        ->set('description', 'owner write')
        ->set('permissions', ['read', 'write', 'write:sensitive'])
        ->call('addNewToken');

    $plain = issuedBearer($screen);

    expect(($this->storedAbilities)($owner))->toContain('write')
        ->and(($this->storedAbilities)($owner))->toContain('write:sensitive')
        ->and($plain)->toBeString()
        ->and((string) $owner->tokens()->first()->team_id)->toBe((string) $team->id);

    $response = asBearer($this, $plain)->patchJson('/api/v1/projects/'.$project->uuid, [
        'name' => 'Renamed Project',
        'description' => 'changed by token',
    ]);

    expect($response->status())->toBe(201)
        ->and($project->fresh()->name)->toBe('Renamed Project');
});
