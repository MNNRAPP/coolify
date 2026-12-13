<?php

use App\Livewire\NavbarDeleteTeam;
use App\Livewire\Team\Create;
use App\Livewire\Team\Index;
use App\Livewire\Team\Invitations;
use App\Models\Application;
use App\Models\GithubApp;
use App\Models\GitlabApp;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->ownerTeam = $this->owner->teams()->first();

    $this->githubKeyId = insertTeamSourceKey($this->ownerTeam->id);
    $this->gitlabKeyId = insertTeamSourceKey($this->ownerTeam->id);

    $this->systemGithub = GithubApp::create([
        'name' => 'Instance GitHub',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'is_system_wide' => true,
        'is_public' => false,
        'team_id' => $this->ownerTeam->id,
        'private_key_id' => $this->githubKeyId,
    ]);

    $this->systemGitlab = new GitlabApp;
    $this->systemGitlab->forceFill([
        'name' => 'Instance GitLab',
        'api_url' => 'https://gitlab.com/api/v4',
        'html_url' => 'https://gitlab.com',
        'is_system_wide' => true,
        'is_public' => false,
        'team_id' => $this->ownerTeam->id,
        'private_key_id' => $this->gitlabKeyId,
    ])->save();

    $this->otherTeam = Team::factory()->create();
    $this->otherGithub = GithubApp::create([
        'name' => 'Other Team GitHub',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'is_system_wide' => false,
        'is_public' => false,
        'team_id' => $this->otherTeam->id,
        'private_key_id' => insertTeamSourceKey($this->otherTeam->id),
    ]);

    $this->attacker = User::factory()->create();
    $this->attackerPersonalTeam = $this->attacker->teams()->first();
});

test('deleting a team the caller administers does not delete another teams system-wide git sources or their keys', function () {
    $attackerTeamId = openNewTeamAsItsAdmin($this->attacker, $this->attackerPersonalTeam);

    Livewire::test(Index::class)->call('delete');

    expectTeamSourcesRemain($this->ownerTeam->id, $this->systemGithub->id, $this->githubKeyId, $this->systemGitlab->id, $this->gitlabKeyId);
    expect(GithubApp::query()->whereKey($this->otherGithub->id)->where('team_id', $this->otherTeam->id)->exists())->toBeTrue();
    expect($attackerTeamId)->not->toBe($this->ownerTeam->id);
});

test('a failed team deletion does not remove keys before the system-wide source deletion is refused', function () {
    $attackerTeamId = openNewTeamAsItsAdmin($this->attacker, $this->attackerPersonalTeam);
    $attackerKeyId = insertTeamSourceKey($attackerTeamId);

    $project = Project::create([
        'name' => 'Owner Project',
        'team_id' => $this->ownerTeam->id,
    ]);
    $environment = $project->environments()->first();

    $application = Application::create([
        'name' => 'Linked Application',
        'git_repository' => 'https://example.com/linked.git',
        'git_branch' => 'main',
        'build_pack' => 'nixpacks',
        'ports_exposes' => '3000',
        'environment_id' => $environment->id,
        'source_id' => $this->systemGithub->id,
        'source_type' => GithubApp::class,
    ]);

    try {
        Livewire::test(Index::class)->call('delete');
    } catch (Throwable $e) {
        // The in-use source refuses deletion. Cleanup that already happened is still visible.
    }

    expectTeamSourcesRemain($this->ownerTeam->id, $this->systemGithub->id, $this->githubKeyId, $this->systemGitlab->id, $this->gitlabKeyId);
    expect(Application::query()->whereKey($application->id)->where('source_id', $this->systemGithub->id)->exists())->toBeTrue();

    if (Team::query()->whereKey($attackerTeamId)->exists()) {
        expect(PrivateKey::query()->whereKey($attackerKeyId)->where('team_id', $attackerTeamId)->exists())->toBeTrue();
    }
});

test('navbar team deletion does not delete another teams system-wide git sources or their keys', function () {
    $attackerTeamId = openNewTeamAsItsAdmin($this->attacker, $this->attackerPersonalTeam);

    InstanceSettings::create([
        'id' => 0,
        'disable_two_step_confirmation' => true,
    ]);

    Livewire::test(NavbarDeleteTeam::class)->call('delete', 'placeholder')->assertHasNoErrors();

    expectTeamSourcesRemain($this->ownerTeam->id, $this->systemGithub->id, $this->githubKeyId, $this->systemGitlab->id, $this->gitlabKeyId);
    expect($attackerTeamId)->not->toBe($this->ownerTeam->id);
});

test('revoking an invitation does not delete system-wide git sources through the invited users team cleanup', function () {
    actingAsTeamAdmin($this->attacker, $this->attackerPersonalTeam);

    $email = 'invited-user@example.com';
    $invitee = User::create([
        'name' => 'Invited User',
        'email' => $email,
        'password' => Hash::make(Str::password()),
        'force_password_reset' => true,
    ]);
    expect($invitee->hasVerifiedEmail())->toBeFalse();
    expect($invitee->force_password_reset)->toBeTrue();

    $invitation = TeamInvitation::create([
        'uuid' => (string) new Cuid2(32),
        'team_id' => $this->attackerPersonalTeam->id,
        'email' => $email,
        'role' => 'member',
        'link' => 'https://example.com/invitations/placeholder',
        'via' => 'link',
    ]);

    Livewire::test(Invitations::class, [
        'invitations' => TeamInvitation::whereTeamId($this->attackerPersonalTeam->id)->get(),
    ])->call('deleteInvitation', $invitation->id);

    expect(TeamInvitation::query()->whereKey($invitation->id)->exists())->toBeFalse();
    expectTeamSourcesRemain($this->ownerTeam->id, $this->systemGithub->id, $this->githubKeyId, $this->systemGitlab->id, $this->gitlabKeyId);
});

function openNewTeamAsItsAdmin(User $attacker, Team $personalTeam): int
{
    actingAsTeamAdmin($attacker, $personalTeam);

    Livewire::test(Create::class)
        ->set('name', 'Attacker Team')
        ->call('submit');

    $createdTeamId = data_get(session('currentTeam'), 'id');
    expect($createdTeamId)->not->toBeNull();
    expect($createdTeamId)->not->toBe($personalTeam->id);

    $attacker = $attacker->fresh();
    test()->actingAs($attacker);
    Cache::forget('team:'.$attacker->id);

    $createdTeam = Team::query()->findOrFail($createdTeamId);
    session(['currentTeam' => $createdTeam]);

    expect($attacker->can('delete', $createdTeam))->toBeTrue();

    return $createdTeamId;
}

function actingAsTeamAdmin(User $user, Team $team): void
{
    test()->actingAs($user);
    Cache::forget('team:'.$user->id);
    session(['currentTeam' => $team]);
}

function insertTeamSourceKey(int $teamId): int
{
    return DB::table('private_keys')->insertGetId([
        'uuid' => (string) new Cuid2,
        'name' => 'source-key-'.$teamId.'-'.Str::lower(Str::random(8)),
        'private_key' => encrypt('placeholder'),
        'is_git_related' => true,
        'team_id' => $teamId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function expectTeamSourcesRemain(int $ownerTeamId, int $githubId, int $githubKeyId, int $gitlabId, int $gitlabKeyId): void
{
    $missing = [];

    $github = GithubApp::query()->find($githubId);
    if ($github === null || $github->team_id !== $ownerTeamId || $github->is_system_wide !== true) {
        $missing[] = 'system-wide GitHub app';
    }
    if (! PrivateKey::query()->whereKey($githubKeyId)->where('team_id', $ownerTeamId)->exists()) {
        $missing[] = 'GitHub app private key';
    }

    $gitlab = GitlabApp::query()->find($gitlabId);
    if ($gitlab === null || $gitlab->team_id !== $ownerTeamId || ! $gitlab->is_system_wide) {
        $missing[] = 'system-wide GitLab app';
    }
    if (! PrivateKey::query()->whereKey($gitlabKeyId)->where('team_id', $ownerTeamId)->exists()) {
        $missing[] = 'GitLab app private key';
    }

    expect($missing)->toBe([]);
}
