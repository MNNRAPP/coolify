<?php

use App\Livewire\Boarding\Index as BoardingIndex;
use App\Livewire\Settings\Advanced as SettingsAdvanced;
use App\Livewire\Settings\Index as SettingsIndex;
use App\Livewire\SettingsBackup;
use App\Livewire\SettingsEmail;
use App\Livewire\SettingsOauth;
use App\Livewire\SwitchTeam;
use App\Livewire\Team\AdminView;
use App\Livewire\Team\InviteLink;
use App\Models\InstanceSettings;
use App\Models\OauthSetting;
use App\Models\ScheduledDatabaseBackup;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\StandalonePostgresql;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

uses(RefreshDatabase::class);

const PLACEHOLDER_SMTP_PASSWORD = 'placeholder-smtp-password';
const PLACEHOLDER_DB_PASSWORD = 'placeholder-db-password';
const PLACEHOLDER_OAUTH_SECRET = 'placeholder-oauth-client-secret';
const REPLACEMENT_SMTP_PASSWORD = 'placeholder-replaced-smtp-password';
const REPLACEMENT_DB_PASSWORD = 'placeholder-replaced-db-password';
const REPLACEMENT_OAUTH_SECRET = 'placeholder-replaced-oauth-client-secret';

beforeEach(function () {
    InstanceSettings::create([
        'id' => 0,
        'is_registration_enabled' => false,
        'disable_two_step_confirmation' => true,
        'smtp_enabled' => false,
        'smtp_password' => PLACEHOLDER_SMTP_PASSWORD,
        'instance_name' => 'original-instance',
        'public_port_min' => 9000,
        'public_port_max' => 9100,
        'instance_timezone' => 'UTC',
    ]);

    $this->rootTeam = Team::create([
        'id' => 0,
        'name' => 'Root Team',
        'personal_team' => false,
        'show_boarding' => false,
    ]);
    expect($this->rootTeam->fresh()->id)->toBe(0);

    $this->rootAdmin = User::factory()->create([
        'name' => 'Root Admin',
        'email' => 'root-admin@example.test',
    ]);
    $this->rootAdmin->teams()->attach($this->rootTeam->id, ['role' => 'admin']);

    $this->attacker = User::factory()->create([
        'name' => 'Attacker',
        'email' => 'attacker@example.test',
    ]);

    $this->actingAs($this->rootAdmin);
    refreshSession($this->rootTeam);
    $this->rootAdmin->unsetRelation('teams');

    Livewire::test(InviteLink::class)
        ->set('email', $this->attacker->email)
        ->set('role', 'member')
        ->call('viaLink')
        ->assertDispatched('success');

    $invitation = TeamInvitation::where('email', $this->attacker->email)->firstOrFail();
    expect($invitation->role)->toBe('member');
    expect((int) $invitation->team_id)->toBe(0);

    $this->actingAs($this->attacker);
    $this->get(route('team.invitation.accept', ['uuid' => $invitation->uuid]))
        ->assertRedirect(route('team.index'));

    $this->attacker->unsetRelation('teams');
    auth()->user()->unsetRelation('teams');

    $rootMembership = $this->attacker->teams()->where('teams.id', 0)->first();
    expect($rootMembership)->not->toBeNull();
    expect($rootMembership->pivot->role)->toBe('member');

    $this->personalTeam = $this->attacker->teams()->where('teams.personal_team', true)->firstOrFail();
    expect($this->personalTeam->pivot->role)->toBe('owner');

    refreshSession($this->rootTeam);
    Livewire::test(SwitchTeam::class)->call('switch_to', $this->personalTeam->id);

    auth()->user()->unsetRelation('teams');
    expect((int) session('currentTeam')->id)->toBe((int) $this->personalTeam->id);
    expect(auth()->user()->role())->toBe('owner');

    Livewire::test(BoardingIndex::class)->call('skipBoarding');
    expect($this->personalTeam->fresh()->show_boarding)->toBeFalse();

    DB::table('private_keys')->insert([
        'id' => 1,
        'uuid' => 'placeholder-private-key',
        'name' => 'placeholder',
        'private_key' => Crypt::encryptString('placeholder-not-a-key'),
        'is_git_related' => false,
        'team_id' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->server = new Server([
        'name' => 'localhost',
        'ip' => 'host.docker.internal',
        'team_id' => 0,
        'private_key_id' => 1,
        'user' => 'root',
    ]);
    $this->server->id = 0;
    $this->server->save();
    expect(Server::query()->find(0))->not->toBeNull();
    $this->server->settings->force_disabled = true;
    $this->server->settings->is_reachable = false;
    $this->server->settings->is_usable = false;
    $this->server->settings->save();

    $this->database = StandalonePostgresql::create([
        'name' => 'coolify-db',
        'postgres_user' => 'placeholder-user',
        'postgres_password' => PLACEHOLDER_DB_PASSWORD,
        'postgres_db' => 'coolify',
        'status' => 'exited',
        'destination_type' => StandaloneDocker::class,
        'destination_id' => 0,
    ]);

    $this->backup = ScheduledDatabaseBackup::create([
        'enabled' => true,
        'save_s3' => false,
        'frequency' => '0 0 * * *',
        'database_id' => $this->database->id,
        'database_type' => StandalonePostgresql::class,
        'team_id' => 0,
    ]);

    OauthSetting::create([
        'provider' => 'github',
        'enabled' => false,
        'client_id' => 'placeholder-client-id',
        'client_secret' => PLACEHOLDER_OAUTH_SECRET,
    ]);

    auth()->user()->unsetRelation('teams');
});

test('a root team member who owns the current personal team is not an instance admin', function () {
    expect(auth()->user()->teams->contains('id', 0))->toBeTrue();
    expect(auth()->user()->role())->toBe('owner');
    expect(isInstanceAdmin())->toBeFalse();
    expect(auth()->user()->isInstanceAdmin())->toBeFalse();
    expect(Gate::forUser(auth()->user())->allows('view', InstanceSettings::findOrFail(0)))->toBeFalse();
    expect(Gate::forUser(auth()->user())->allows('update', InstanceSettings::findOrFail(0)))->toBeFalse();
});

test('a root team admin remains an instance admin when the current team role is member', function () {
    $otherTeam = Team::factory()->create([
        'show_boarding' => false,
    ]);
    $this->rootAdmin->teams()->attach($otherTeam->id, ['role' => 'member']);

    $this->actingAs($this->rootAdmin);
    refreshSession($otherTeam);
    auth()->user()->unsetRelation('teams');

    expect(auth()->user()->role())->toBe('member');
    expect(auth()->user()->isAdminOfTeam(0))->toBeTrue();
    expect(isInstanceAdmin())->toBeTrue();

    Livewire::test(SettingsAdvanced::class)
        ->set('is_registration_enabled', true)
        ->call('instantSave');

    expect(InstanceSettings::findOrFail(0)->is_registration_enabled)->toBeTrue();
});

test('an owner of only a personal team is not an instance admin', function () {
    $outsider = User::factory()->create([
        'name' => 'Outsider',
        'email' => 'outsider@example.test',
    ]);
    $personalTeam = $outsider->teams()->where('teams.personal_team', true)->firstOrFail();

    $this->actingAs($outsider);
    $personalTeam->update(['show_boarding' => false]);
    refreshSession($personalTeam);
    auth()->user()->unsetRelation('teams');

    expect(auth()->user()->role())->toBe('owner');
    expect(isInstanceAdmin())->toBeFalse();
    $this->get(route('settings.email'))->assertRedirect(route('dashboard'));
});

function runIfMounted(callable $action): void
{
    try {
        $action();
    } catch (\Throwable) {
        // A refused mount does not return a component snapshot, so the action cannot run.
    }
}

test('a root team member cannot read or replace the instance smtp password', function () {
    $component = Livewire::test(SettingsEmail::class);
    expect($component->get('smtpPassword'))->not->toBe(PLACEHOLDER_SMTP_PASSWORD);

    runIfMounted(function () use ($component) {
        $component
            ->set('smtpPassword', REPLACEMENT_SMTP_PASSWORD)
            ->call('submit');
    });

    expect(InstanceSettings::findOrFail(0)->smtp_password)->toBe(PLACEHOLDER_SMTP_PASSWORD);

    $response = $this->get(route('settings.email'));
    $response->assertRedirect(route('dashboard'));
    expect($response->getContent())->not->toContain(PLACEHOLDER_SMTP_PASSWORD);
});

test('a root team member cannot read or replace the coolify database password', function () {
    $statusBefore = $this->database->fresh()->getRawOriginal('status');
    $backupEnabledBefore = (bool) $this->backup->fresh()->enabled;

    $this->get(route('settings.backup'));

    expect($this->database->fresh()->getRawOriginal('status'))->toBe($statusBefore);
    expect($this->database->fresh()->postgres_password)->toBe(PLACEHOLDER_DB_PASSWORD);
    expect((bool) $this->backup->fresh()->enabled)->toBe($backupEnabledBefore);

    $component = Livewire::test(SettingsBackup::class);
    expect($component->get('postgres_password'))->not->toBe(PLACEHOLDER_DB_PASSWORD);
    expect($this->database->fresh()->getRawOriginal('status'))->toBe($statusBefore);
    expect((bool) $this->backup->fresh()->enabled)->toBe($backupEnabledBefore);

    runIfMounted(function () use ($component) {
        $component
            ->set('postgres_password', REPLACEMENT_DB_PASSWORD)
            ->call('submit');
    });

    expect($this->database->fresh()->postgres_password)->toBe(PLACEHOLDER_DB_PASSWORD);
});

test('a root team member cannot read or replace oauth client secrets', function () {
    $loadedSecret = null;

    runIfMounted(function () use (&$loadedSecret) {
        $component = Livewire::test(SettingsOauth::class);
        $loadedSecret = data_get($component->get('oauth_settings_map'), 'github.client_secret');
        $map = $component->get('oauth_settings_map');
        if (is_array($map) && isset($map['github'])) {
            $map['github']['client_secret'] = REPLACEMENT_OAUTH_SECRET;
            $component->set('oauth_settings_map', $map)->call('submit');
        }
    });

    expect($loadedSecret)->not->toBe(PLACEHOLDER_OAUTH_SECRET);
    expect(OauthSetting::where('provider', 'github')->firstOrFail()->client_secret)->toBe(PLACEHOLDER_OAUTH_SECRET);

    try {
        $response = $this->get(route('settings.oauth'));
    } catch (\Throwable $e) {
        expect($e->getMessage())->not->toContain(PLACEHOLDER_OAUTH_SECRET);

        return;
    }

    expect($response->getContent())->not->toContain(PLACEHOLDER_OAUTH_SECRET);
    expect($response->isSuccessful())->toBeFalse();
});

test('a root team member cannot enable public registration', function () {
    runIfMounted(function () {
        Livewire::test(SettingsAdvanced::class)
            ->set('is_registration_enabled', true)
            ->call('submit');
    });

    expect(InstanceSettings::findOrFail(0)->is_registration_enabled)->toBeFalse();

    $this->get(route('settings.advanced'))->assertRedirect(route('dashboard'));
});

test('a root team member cannot turn off two-step confirmation', function () {
    InstanceSettings::findOrFail(0)->update(['disable_two_step_confirmation' => false]);
    $this->attacker->forceFill([
        'password' => Hash::make('placeholder-password'),
    ])->save();

    runIfMounted(function () {
        Livewire::test(SettingsAdvanced::class)
            ->set('disable_two_step_confirmation', true)
            ->call('toggleTwoStepConfirmation', 'placeholder-password');
    });

    expect((bool) InstanceSettings::findOrFail(0)->disable_two_step_confirmation)->toBeFalse();
});

test('a root team member cannot change instance settings used to configure the host proxy', function () {
    runIfMounted(function () {
        Livewire::test(SettingsIndex::class)
            ->set('instance_name', 'hijacked-instance')
            ->call('instantSave');
    });

    expect(InstanceSettings::findOrFail(0)->instance_name)->toBe('original-instance');

    runIfMounted(function () {
        Livewire::test(SettingsIndex::class)
            ->set('instance_name', 'hijacked-instance')
            ->call('submit');
    });

    expect(InstanceSettings::findOrFail(0)->instance_name)->toBe('original-instance');

    $this->get(route('settings.index'))->assertRedirect(route('dashboard'));
});

test('a root team member cannot delete users from the instance admin view', function () {
    $victim = User::factory()->create([
        'name' => 'Victim',
        'email' => 'victim@example.test',
    ]);

    runIfMounted(function () use ($victim) {
        Livewire::test(AdminView::class)->call('delete', $victim->id, 'placeholder-password');
    });

    expect(User::where('email', 'victim@example.test')->exists())->toBeTrue();

    $this->get(route('team.admin-view'))->assertRedirect(route('dashboard'));
});
