<?php

use App\Livewire\Project\AddEmpty;
use App\Livewire\Project\New\DockerImage;
use App\Livewire\Security\PrivateKey\Create as CreatePrivateKey;
use App\Livewire\Server\New\ByIp;
use App\Livewire\Team\InviteLink;
use App\Models\Application;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::create([
        'id' => 0,
        'is_registration_enabled' => true,
    ]);
});

/**
 * Placeholder credential used only to exercise password login. Not a real secret.
 */
function loginInvitationPlaceholder(): string
{
    return 'placeholder-not-a-secret';
}

function loginInvitationAccount(string $email): array
{
    $user = User::factory()->create([
        'name' => str($email)->before('@')->toString(),
        'email' => $email,
        'password' => Hash::make(loginInvitationPlaceholder()),
        'email_verified_at' => now(),
        'force_password_reset' => false,
    ]);

    $team = $user->teams()->where('personal_team', true)->firstOrFail();
    $team->update(['show_boarding' => false]);

    return [$user, $team];
}

function inviteExistingAccount(User $attacker, $attackerTeam, string $email, string $role): TeamInvitation
{
    test()->actingAs($attacker);
    session(['currentTeam' => $attackerTeam]);
    Cache::forget('team:'.$attacker->id);

    Livewire::test(InviteLink::class)
        ->set('email', $email)
        ->set('role', $role)
        ->call('viaLink')
        ->assertDispatched('success');

    auth()->logout();
    session()->flush();
    Cache::flush();

    return TeamInvitation::where('email', strtolower($email))->firstOrFail();
}

function assertInvitationWasNotAccepted(User $user, $ownTeam, $attackerTeam, string $role): void
{
    $user->unsetRelation('teams');

    expect($user->teams()->where('teams.id', $attackerTeam->id)->exists())->toBeFalse()
        ->and($user->teams()->where('teams.id', $ownTeam->id)->wherePivot('role', 'owner')->exists())->toBeTrue();

    $invitation = TeamInvitation::where('email', $user->email)->first();
    expect($invitation)->not->toBeNull()
        ->and($invitation->team_id)->toBe($attackerTeam->id)
        ->and($invitation->role)->toBe($role)
        ->and($invitation->email)->toBe($user->email);
}

test('password login does not accept a pending invitation or move later resources onto that team', function () {
    [$attacker, $attackerTeam] = loginInvitationAccount('attacker@example.com');
    [$victim, $victimTeam] = loginInvitationAccount('victim@example.com');

    inviteExistingAccount($attacker, $attackerTeam, 'Victim@Example.com', 'owner');

    $response = $this->post('/login', [
        'email' => 'Victim@Example.com',
        'password' => loginInvitationPlaceholder(),
    ]);

    $response->assertRedirect();
    $this->assertAuthenticatedAs($victim);

    assertInvitationWasNotAccepted($victim, $victimTeam, $attackerTeam, 'owner');
    expect(data_get(session('currentTeam'), 'id'))->toBe($victimTeam->id);

    $sessionTeam = session('currentTeam');
    $this->actingAs($victim);
    session(['currentTeam' => $sessionTeam]);
    Cache::forget('team:'.$victim->id);

    Livewire::test(CreatePrivateKey::class)
        ->call('generateNewEDKey')
        ->set('name', 'victim-key')
        ->call('createPrivateKey');

    $key = PrivateKey::where('name', 'victim-key')->first();
    expect($key)->not->toBeNull()
        ->and($key->team_id)->toBe($victimTeam->id);

    Livewire::test(AddEmpty::class)
        ->set('name', 'victim-project')
        ->set('description', 'created after login')
        ->call('submit');

    $project = Project::where('name', 'victim-project')->first();
    expect($project)->not->toBeNull()
        ->and($project->team_id)->toBe($victimTeam->id);

    Livewire::test(ByIp::class, [
        'private_keys' => PrivateKey::query()->where('team_id', $victimTeam->id)->get(),
    ])
        ->set('private_key_id', $key->id)
        ->set('name', 'victim-server')
        ->set('description', 'created after login')
        ->set('ip', '203.0.113.10')
        ->set('user', 'deploy')
        ->set('port', 22)
        ->set('is_build_server', false)
        ->call('submit');

    $server = Server::where('name', 'victim-server')->first();
    expect($server)->not->toBeNull()
        ->and($server->team_id)->toBe($victimTeam->id);

    $environment = $project->environments()->firstOrFail();
    $destination = $server->destinations()->first();
    expect($destination)->not->toBeNull();

    Livewire::test(DockerImage::class)
        ->set('parameters', [
            'project_uuid' => $project->uuid,
            'environment_uuid' => $environment->uuid,
        ])
        ->set('query', [
            'destination' => $destination->uuid,
        ])
        ->set('imageName', 'library/nginx')
        ->set('imageTag', 'stable')
        ->call('submit');

    $application = Application::query()->where('environment_id', $environment->id)->first();
    expect($application)->not->toBeNull()
        ->and($application->environment->project->team_id)->toBe($victimTeam->id)
        ->and($project->fresh()->team_id)->toBe($victimTeam->id);
});

test('a member invitation is not accepted when the invited account signs in', function () {
    [$attacker, $attackerTeam] = loginInvitationAccount('attacker-member-role@example.com');
    [$victim, $victimTeam] = loginInvitationAccount('victim-member-role@example.com');

    inviteExistingAccount($attacker, $attackerTeam, $victim->email, 'member');

    $response = $this->post('/login', [
        'email' => $victim->email,
        'password' => loginInvitationPlaceholder(),
    ]);

    $response->assertRedirect();
    $this->assertAuthenticatedAs($victim);
    assertInvitationWasNotAccepted($victim, $victimTeam, $attackerTeam, 'member');
    expect(data_get(session('currentTeam'), 'id'))->toBe($victimTeam->id);
});

test('password login does not accept an invitation before two-factor authentication finishes', function () {
    [$attacker, $attackerTeam] = loginInvitationAccount('attacker-two-factor@example.com');
    [$victim, $victimTeam] = loginInvitationAccount('victim-two-factor@example.com');

    inviteExistingAccount($attacker, $attackerTeam, $victim->email, 'admin');

    $victim->forceFill([
        'two_factor_secret' => encrypt('placeholder-not-a-secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['placeholder-recovery-code'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $this->post('/login', [
        'email' => $victim->email,
        'password' => loginInvitationPlaceholder(),
    ]);

    $this->assertGuest();
    assertInvitationWasNotAccepted($victim, $victimTeam, $attackerTeam, 'admin');
    expect(data_get(session('currentTeam'), 'id'))->not->toBe($attackerTeam->id);

    $this->post('/two-factor-challenge', [
        'recovery_code' => 'placeholder-recovery-code',
    ])->assertRedirect();

    $this->assertAuthenticatedAs($victim);

    $sessionTeam = session('currentTeam');
    $this->actingAs($victim);
    session(['currentTeam' => $sessionTeam]);
    Cache::forget('team:'.$victim->id);

    Livewire::test(AddEmpty::class)
        ->set('name', 'victim-project-after-challenge')
        ->set('description', 'created after login')
        ->call('submit');

    $project = Project::where('name', 'victim-project-after-challenge')->first();
    expect($project)->not->toBeNull()
        ->and($project->team_id)->toBe($victimTeam->id);
    expect(data_get(session('currentTeam'), 'id'))->toBe($victimTeam->id);
});

test('a failed password login leaves the pending invitation untouched', function () {
    [$attacker, $attackerTeam] = loginInvitationAccount('attacker-failed@example.com');
    [$victim, $victimTeam] = loginInvitationAccount('victim-failed@example.com');

    $invitation = inviteExistingAccount($attacker, $attackerTeam, $victim->email, 'admin');

    $this->post('/login', [
        'email' => $victim->email,
        'password' => 'placeholder-wrong',
    ]);

    $this->assertGuest();
    assertInvitationWasNotAccepted($victim, $victimTeam, $attackerTeam, 'admin');
    expect(TeamInvitation::find($invitation->id))->not->toBeNull();
    expect(data_get(session('currentTeam'), 'id'))->toBeNull();
});
