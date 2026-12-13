<?php

use App\Livewire\Team\InviteLink;
use App\Models\InstanceSettings;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::query()->delete();
    InstanceSettings::create([
        'id' => 0,
        'is_registration_enabled' => true,
    ]);
});

/**
 * An ordinary personal-team owner invites an existing account. The invitation
 * id is the value the product stores in the link shown to that owner.
 *
 * @return array{0: User, 1: TeamInvitation}
 */
function invitationCreatedByOrdinaryOwner(User $invitee): array
{
    $inviter = User::factory()->create([
        'name' => 'Inviter',
    ]);
    $inviter->teams()->update(['show_boarding' => false]);

    $team = $inviter->teams()->where('personal_team', true)->firstOrFail();
    $membership = $inviter->teams()->where('teams.id', $team->id)->first();
    expect($membership->pivot->role)->toBe('owner');

    test()->actingAs($inviter);
    session(['currentTeam' => $team]);
    Cache::forget('team:'.$inviter->id);

    Livewire::test(InviteLink::class)
        ->set('email', $invitee->email)
        ->set('role', 'member')
        ->call('viaLink')
        ->assertDispatched('success');

    $invitation = TeamInvitation::query()->where('email', $invitee->email)->where('team_id', $team->id)->first();
    expect($invitation)->not->toBeNull()
        ->and($invitation->link)->toContain($invitation->uuid);

    return [$inviter, $invitation];
}

function establishedUser(string $name, string $credential, array $attributes = []): User
{
    $user = User::factory()->create(array_merge([
        'name' => $name,
        'password' => Hash::make($credential),
        'email_verified_at' => now(),
    ], $attributes));
    $user->teams()->update(['show_boarding' => false]);

    return $user;
}

function followInvitationWhileSignedIn(User $invitee, TeamInvitation $invitation, ?string $resetQuery): void
{
    test()->actingAs($invitee);
    session(['currentTeam' => $invitee->teams()->where('personal_team', true)->first()]);
    Cache::forget('team:'.$invitee->id);

    $url = '/invitations/'.$invitation->uuid;
    if ($resetQuery !== null) {
        $url .= '?reset-password='.$resetQuery;
    }
    test()->get($url);
}

it('does not let an inviter replace an existing account password by adding a query to the invitation link', function (string $resetQuery) {
    $inviteeCredential = 'placeholder-invitee-credential';
    $invitee = establishedUser('Invitee', $inviteeCredential);
    [$inviter, $invitation] = invitationCreatedByOrdinaryOwner($invitee);

    test()->actingAs($inviter);
    session(['currentTeam' => $invitation->team]);
    Cache::forget('team:'.$inviter->id);
    test()->get('/invitations/'.$invitation->uuid.'?reset-password='.$resetQuery);

    $invitee->refresh();
    expect(Hash::check($inviteeCredential, $invitee->password))->toBeTrue();

    followInvitationWhileSignedIn($invitee, $invitation->fresh(), $resetQuery);

    auth()->logout();
    test()->flushSession();

    test()->post('/login', [
        'email' => $invitee->email,
        'password' => $invitation->uuid,
    ]);
    test()->assertGuest();
    expect(session('login.id'))->toBeNull();

    expect(Hash::check($inviteeCredential, $invitee->fresh()->password))->toBeTrue();
    expect(Hash::check($invitation->uuid, $invitee->fresh()->password))->toBeFalse();

    test()->post('/login', [
        'email' => $invitee->email,
        'password' => $inviteeCredential,
    ]);
    test()->assertAuthenticatedAs($invitee);
})->with(['1', 'yes']);

it('does not let an invitation link disable an existing password when two-factor authentication is on', function () {
    $inviteeCredential = 'placeholder-invitee-credential';
    $invitee = establishedUser('Invitee', $inviteeCredential, [
        'two_factor_secret' => 'placeholder-two-factor-material',
        'two_factor_confirmed_at' => now(),
    ]);
    [, $invitation] = invitationCreatedByOrdinaryOwner($invitee);

    followInvitationWhileSignedIn($invitee, $invitation, '1');

    auth()->logout();
    test()->flushSession();

    test()->post('/login', [
        'email' => $invitee->email,
        'password' => $invitation->uuid,
    ]);
    test()->assertGuest();
    expect(session('login.id'))->toBeNull();

    expect(Hash::check($inviteeCredential, $invitee->fresh()->password))->toBeTrue();

    test()->post('/login', [
        'email' => $invitee->email,
        'password' => $inviteeCredential,
    ]);
    test()->assertGuest();
    expect(session('login.id'))->toBe($invitee->id);
});

it('does not replace an existing password when the invitation is accepted without a reset query', function () {
    $inviteeCredential = 'placeholder-invitee-credential';
    $invitee = establishedUser('Invitee', $inviteeCredential);
    [, $invitation] = invitationCreatedByOrdinaryOwner($invitee);

    followInvitationWhileSignedIn($invitee, $invitation, null);

    auth()->logout();
    test()->flushSession();

    expect(Hash::check($inviteeCredential, $invitee->fresh()->password))->toBeTrue();
    expect(Hash::check($invitation->uuid, $invitee->fresh()->password))->toBeFalse();

    test()->post('/login', [
        'email' => $invitee->email,
        'password' => $inviteeCredential,
    ]);
    test()->assertAuthenticatedAs($invitee);
});
