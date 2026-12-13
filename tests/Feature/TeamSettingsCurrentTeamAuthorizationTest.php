<?php

use App\Livewire\SharedVariables\Team\Index as TeamSharedVariables;
use App\Livewire\Team\Index as TeamSettings;
use App\Models\InstanceSettings;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::query()->delete();
    InstanceSettings::create(['id' => 0]);

    $this->member = User::factory()->create();
    $this->personalTeam = $this->member->teams()->where('personal_team', true)->firstOrFail();

    $this->sharedOwner = User::factory()->create();
    $this->sharedTeam = Team::factory()->create([
        'name' => 'Shared Original',
        'description' => 'Original description',
    ]);
    $this->sharedTeam->members()->attach($this->sharedOwner->id, ['role' => 'owner']);
    $this->sharedTeam->members()->attach($this->member->id, ['role' => 'member']);
});

function selectTeam(User $user, Team $team): void
{
    test()->actingAs($user);
    Cache::forget('team:'.$user->id);
    session(['currentTeam' => $team]);
    test()->withSession(['currentTeam' => $team]);
}

function sharedTeamUnchanged(): void
{
    $shared = test()->sharedTeam->fresh();

    expect($shared->name)->toBe('Shared Original')
        ->and($shared->description)->toBe('Original description')
        ->and($shared->environment_variables()->pluck('key')->all())->toBe([]);
}

function postLivewireUpdate(array $snapshot, array $updates, array $calls = [])
{
    return test()->withoutMiddleware()->withHeaders(['X-Livewire' => 'true'])->postJson('/livewire/update', [
        'components' => [[
            'snapshot' => json_encode($snapshot),
            'updates' => $updates,
            'calls' => $calls,
        ]],
    ]);
}

function snapshotFor(string $component): array
{
    return Livewire::test($component)->snapshot;
}

describe('team settings authorization', function () {
    test('owner of the selected team can rename it and change its description', function () {
        selectTeam($this->sharedOwner, $this->sharedTeam);

        Livewire::test(TeamSettings::class)
            ->set('name', 'Owner Rename')
            ->set('description', 'Owner description')
            ->call('submit')
            ->assertHasNoErrors();

        $shared = $this->sharedTeam->fresh();
        expect($shared->name)->toBe('Owner Rename')
            ->and($shared->description)->toBe('Owner description');
    });

    test('member cannot rename the team while that team is selected', function () {
        selectTeam($this->member, $this->sharedTeam);

        try {
            Livewire::test(TeamSettings::class)
                ->set('name', 'Member Rename')
                ->set('description', 'Member description')
                ->call('submit');
        } catch (Throwable) {
        }

        sharedTeamUnchanged();
    });

    test('member cannot rename a shared team by replaying its snapshot after switching to their personal team', function () {
        selectTeam($this->member, $this->sharedTeam);
        $snapshot = snapshotFor(TeamSettings::class);
        expect($snapshot['data']['team'][1]['key'])->toBe($this->sharedTeam->id);

        refreshSession($this->personalTeam);
        expect(currentTeam()->id)->toBe($this->personalTeam->id)
            ->and($this->member->fresh()->isAdmin())->toBeTrue()
            ->and($this->member->teams()->where('teams.id', $this->sharedTeam->id)->first()->pivot->role)->toBe('member');

        postLivewireUpdate($snapshot, [
            'name' => 'Replayed rename',
            'description' => 'Replayed description',
        ], [['method' => 'submit', 'params' => [], 'path' => '']]);

        sharedTeamUnchanged();
    });

    test('member cannot point the team settings form at another team with an update payload', function () {
        selectTeam($this->member, $this->personalTeam);
        $snapshot = snapshotFor(TeamSettings::class);

        postLivewireUpdate($snapshot, [
            'team' => [null, ['class' => Team::class, 'key' => $this->sharedTeam->id, 's' => 'mdl']],
            'name' => 'Payload rename',
            'description' => 'Payload description',
        ], [['method' => 'submit', 'params' => [], 'path' => '']]);

        postLivewireUpdate($snapshot, [
            'team' => $this->sharedTeam->id,
            'name' => 'Payload rename',
            'description' => 'Payload description',
        ], [['method' => 'submit', 'params' => [], 'path' => '']]);

        try {
            Livewire::test(TeamSettings::class)
                ->set('team', $this->sharedTeam)
                ->set('name', 'Payload rename')
                ->set('description', 'Payload description')
                ->call('submit');
        } catch (Throwable) {
        }

        sharedTeamUnchanged();
    });

    test('member cannot rename a shared team by editing the team id inside a personal-team snapshot', function () {
        selectTeam($this->member, $this->personalTeam);
        $snapshot = snapshotFor(TeamSettings::class);
        $snapshot['data']['team'][1]['key'] = $this->sharedTeam->id;

        $response = postLivewireUpdate($snapshot, [
            'name' => 'Snapshot rename',
            'description' => 'Snapshot description',
        ], [['method' => 'submit', 'params' => [], 'path' => '']]);

        expect($response->status())->not->toBe(200);
        sharedTeamUnchanged();
        expect($this->personalTeam->fresh()->name)->not->toBe('Snapshot rename');
    });
});

describe('team shared variables authorization', function () {
    test('member cannot add a shared-team variable by replaying its snapshot after switching to their personal team', function () {
        selectTeam($this->member, $this->sharedTeam);
        $snapshot = snapshotFor(TeamSharedVariables::class);
        expect($snapshot['data']['team'][1]['key'])->toBe($this->sharedTeam->id);

        refreshSession($this->personalTeam);

        postLivewireUpdate($snapshot, [], [[
            'method' => 'saveKey',
            'params' => [[
                'key' => 'REPLAYED_KEY',
                'value' => 'replayed-value',
                'is_multiline' => false,
                'is_literal' => false,
            ]],
            'path' => '',
        ]]);

        sharedTeamUnchanged();
    });

    test('member cannot bulk-edit shared-team variables by replaying its snapshot after switching to their personal team', function () {
        selectTeam($this->member, $this->sharedTeam);
        $snapshot = snapshotFor(TeamSharedVariables::class);

        refreshSession($this->personalTeam);

        postLivewireUpdate($snapshot, [
            'variables' => 'BULK_KEY=bulk-value',
        ], [['method' => 'submit', 'params' => [], 'path' => '']]);

        sharedTeamUnchanged();
    });
});
