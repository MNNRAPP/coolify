<?php

use App\Enums\ProxyStatus;
use App\Enums\ProxyTypes;
use App\Livewire\Boarding\Index;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;

/**
 * These tests describe the authorization that onboarding must enforce.
 * They fail while a signed-in user can load or operate on a server that
 * is not owned by their current team, including server id 0.
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    auth()->logout();
    if (InstanceSettings::find(0) === null) {
        InstanceSettings::create(['id' => 0]);
    }
    Livewire::withQueryParams([]);
    $this->commands = [];
    $commands = &$this->commands;
    Process::fake(function ($process) use (&$commands) {
        $command = $process->command;
        $commands[] = is_array($command) ? implode(' ', $command) : (string) $command;

        return '';
    });
});

it('does not embed another teams server when onboarding is opened over http', function () {
    [$user, $team] = onboardingAttacker('owner');
    $victim = onboardingServer(onboardingVictimTeam(), '203.0.113.9');
    authenticateOnboardingUser($user, $team);
    config(['app.maintenance.driver' => 'file']);
    $this->withoutVite();

    $response = $this->get('/onboarding?'.http_build_query([
        'selectedServerType' => 'remote',
        'selectedExistingServer' => $victim->id,
    ]));

    $response->assertOk();
    $body = $response->getContent();
    $needle = '&quot;class&quot;:&quot;App\\\\Models\\\\Server&quot;,&quot;key&quot;:'.$victim->id;
    expect(str_contains($body, $needle))->toBeFalse();
});

it('does not load another teams server from the onboarding url', function () {
    [$user, $team] = onboardingAttacker('owner');
    authenticateOnboardingUser($user, $team);
    $victim = onboardingServer(onboardingVictimTeam(), '203.0.113.10');

    $component = onboardingComponent('remote', $victim->id);

    expect(onboardingLoadedServerIsAllowed($component, $team))->toBeTrue();
});

it('does not overwrite another teams ssh user or port from the onboarding url', function () {
    [$user, $team] = onboardingAttacker('owner');
    authenticateOnboardingUser($user, $team);
    $victim = onboardingServer(onboardingVictimTeam(), '203.0.113.11');

    $component = onboardingComponent('remote', $victim->id);
    invokeOnboarding(function () use ($component) {
        $component->set('remoteServerUser', 'intruder');
        $component->set('remoteServerPort', 2222);
        $component->call('saveAndValidateServer');
    });

    expectServerUntouched($victim);
    expectNoCommandAgainst($victim);
});

it('does not act on a server id swapped into the url property after mount', function () {
    [$user, $team] = onboardingAttacker('owner');
    $own = onboardingServer($team, '203.0.113.12', 'own');
    $victim = onboardingServer(onboardingVictimTeam(), '203.0.113.13');
    authenticateOnboardingUser($user, $team);

    $component = onboardingComponent('remote', $own->id);
    invokeOnboarding(function () use ($component, $victim) {
        $component->set('selectedExistingServer', $victim->id);
        $component->set('remoteServerUser', 'intruder');
        $component->set('remoteServerPort', 2222);
        $component->call('saveAndValidateServer');
        $component->call('validateServer');
        $component->call('selectProxy', ProxyTypes::CADDY->value);
        $component->call('getProxyType');
        $component->call('handlePrerequisitesInstalled');
    });

    expectServerUntouched($victim);
    expectNoCommandAgainst($victim);
});

it('does not rewrite another teams proxy from the onboarding url', function () {
    [$user, $team] = onboardingAttacker('admin');
    authenticateOnboardingUser($user, $team);
    $victim = onboardingServer(onboardingVictimTeam(), '203.0.113.14');

    $component = onboardingComponent('remote', $victim->id);
    invokeOnboarding(fn () => $component->call('selectProxy', ProxyTypes::CADDY->value));

    expectServerUntouched($victim);
    expectNoCommandAgainst($victim);
});

it('does not let getProxyType rewrite another teams proxy', function () {
    [$user, $team] = onboardingAttacker('owner');
    authenticateOnboardingUser($user, $team);
    $victim = onboardingServer(onboardingVictimTeam(), '203.0.113.17');

    $component = onboardingComponent('remote', $victim->id);
    invokeOnboarding(fn () => $component->call('getProxyType'));

    expectServerUntouched($victim);
});

it('does not run server checks against another teams server', function () {
    [$user, $team] = onboardingAttacker('owner');
    authenticateOnboardingUser($user, $team);
    $victim = onboardingServer(onboardingVictimTeam(), '203.0.113.18');

    $component = onboardingComponent('remote', $victim->id);
    invokeOnboarding(fn () => $component->call('validateServer'));

    expectServerUntouched($victim);
    expectNoCommandAgainst($victim);
});

it('does not install or recheck prerequisites on another teams server', function () {
    [$user, $team] = onboardingAttacker('owner');
    authenticateOnboardingUser($user, $team);
    $victim = onboardingServer(onboardingVictimTeam(), '203.0.113.21');

    $component = onboardingComponent('remote', $victim->id);
    invokeOnboarding(fn () => $component->call('handlePrerequisitesInstalled'));

    expectServerUntouched($victim);
    expectNoCommandAgainst($victim);
});

it('does not let a non root user select the coolify host', function () {
    [$user, $team] = onboardingAttacker('owner');
    authenticateOnboardingUser($user, $team);
    $host = onboardingCoolifyHost();

    $component = onboardingComponent();
    invokeOnboarding(fn () => $component->call('setServerType', 'localhost'));

    expect(onboardingLoadedServerIsAllowed($component, $team))->toBeTrue();
    expectServerUntouched($host);
    expectNoCommandAgainst($host);
});

it('does not validate the coolify host loaded from the onboarding url', function () {
    [$user, $team] = onboardingAttacker('admin');
    authenticateOnboardingUser($user, $team);
    $host = onboardingCoolifyHost();

    $component = onboardingComponent('localhost', 0);
    invokeOnboarding(function () use ($component) {
        $component->set('remoteServerUser', 'intruder');
        $component->set('remoteServerPort', 2222);
        $component->call('saveAndValidateServer');
        $component->call('validateServer');
        $component->call('selectProxy', ProxyTypes::CADDY->value);
    });

    expect(onboardingLoadedServerIsAllowed($component, $team))->toBeTrue();
    expectServerUntouched($host);
    expectNoCommandAgainst($host);
});

it('does not let a team member overwrite another teams server', function () {
    $victim = onboardingServer(onboardingVictimTeam(), '203.0.113.24');
    [$user, $team] = onboardingAttacker('member');
    authenticateOnboardingUser($user, $team);

    $component = onboardingComponent('remote', $victim->id);
    expect($component->effects['redirect'] ?? null)->toBeNull();
    invokeOnboarding(function () use ($component) {
        $component->set('remoteServerUser', 'intruder');
        $component->set('remoteServerPort', 2222);
        $component->call('saveAndValidateServer');
    });

    expectServerUntouched($victim);
    expectNoCommandAgainst($victim);
});

it('lets a root team admin load the coolify host during onboarding', function () {
    $host = onboardingCoolifyHost();
    $admin = User::factory()->create();
    $admin->teams()->attach($host->team_id, ['role' => 'admin']);
    $admin->unsetRelation('teams');
    authenticateOnboardingUser($admin->fresh(), Team::find(0));

    $component = onboardingComponent();
    invokeOnboarding(fn () => $component->call('setServerType', 'localhost'));

    expect($component->get('createdServer')?->id)->toBe(0);
});

it('still updates ssh user and port of a server owned by the current team', function () {
    [$user, $team] = onboardingAttacker('owner');
    authenticateOnboardingUser($user, $team);
    $own = onboardingServer($team, '203.0.113.25', 'own');

    $component = onboardingComponent('remote', $own->id);
    invokeOnboarding(function () use ($component) {
        $component->set('remoteServerUser', 'intruder');
        $component->set('remoteServerPort', 2222);
        $component->call('saveAndValidateServer');
    });

    $fresh = $own->fresh();
    expect($fresh->user)->toBe('intruder')
        ->and($fresh->port)->toBe(2222);
});

function onboardingAttacker(string $role): array
{
    $user = User::factory()->create();
    $team = $user->teams()->first();
    if ($role !== 'owner') {
        $user->teams()->updateExistingPivot($team->id, ['role' => $role]);
        $user->unsetRelation('teams');
    }
    if ($role === 'member') {
        $team->update(['show_boarding' => false]);
    }

    return [$user->fresh(), $team->fresh()];
}

function authenticateOnboardingUser(User $user, Team $team): void
{
    test()->actingAs($user);
    session(['currentTeam' => $team]);
    Cache::forget('team:'.$user->id);
}

function onboardingVictimTeam(): Team
{
    $owner = User::factory()->create();

    return $owner->teams()->first();
}

function onboardingCoolifyHost(): Server
{
    $rootTeam = Team::find(0);
    if ($rootTeam === null) {
        $rootTeam = Team::create([
            'id' => 0,
            'name' => 'Root Team',
            'personal_team' => true,
            'show_boarding' => false,
        ]);
    }

    return onboardingServer($rootTeam, 'host.docker.internal', 'root', 0);
}

function onboardingServer(Team $team, string $ip, string $user = 'deploy', ?int $id = null): Server
{
    $key = PrivateKey::create([
        'name' => 'onboarding-test-key-'.$ip,
        'description' => 'Generated at runtime for an authorization test',
        'private_key' => generateSSHKey('ed25519')['private'],
        'team_id' => $team->id,
        'is_git_related' => false,
    ]);

    $attributes = [
        'name' => 'server-'.$ip,
        'ip' => $ip,
        'port' => 22,
        'user' => $user,
        'team_id' => $team->id,
        'private_key_id' => $key->id,
    ];
    if ($id !== null) {
        $attributes['id'] = $id;
    }

    $server = Server::factory()->create($attributes);
    $server->proxy->type = ProxyTypes::TRAEFIK->value;
    $server->proxy->status = ProxyStatus::RUNNING->value;
    $server->save();

    return $server->fresh();
}

function onboardingComponent(?string $serverType = null, ?int $serverId = null)
{
    $params = [];
    if ($serverType !== null) {
        $params['selectedServerType'] = $serverType;
    }
    if ($serverId !== null) {
        $params['selectedExistingServer'] = $serverId;
    }

    return Livewire::withQueryParams($params)->test(Index::class);
}

function onboardingLoadedServerIsAllowed($component, Team $team): bool
{
    $loaded = $component->get('createdServer');
    if ($loaded === null) {
        return true;
    }

    return (int) $loaded->team_id === (int) $team->id && (int) $loaded->id !== 0;
}

function invokeOnboarding(callable $callback): void
{
    try {
        $callback();
    } catch (Throwable $e) {
        // A fix may refuse by throwing. Writes or commands that already ran still fail below.
    }
}

function expectServerUntouched(Server $server): void
{
    $fresh = $server->fresh();

    expect($fresh->user)->toBe($server->user)
        ->and((int) $fresh->port)->toBe((int) $server->port)
        ->and($fresh->proxy->type)->toBe(ProxyTypes::TRAEFIK->value)
        ->and($fresh->proxy->status)->toBe(ProxyStatus::RUNNING->value)
        ->and($fresh->settings->is_reachable)->toBeFalse()
        ->and($fresh->settings->is_usable)->toBeFalse();
}

function expectNoCommandAgainst(Server $server): void
{
    $hits = array_values(array_filter(test()->commands, function (string $command) use ($server) {
        return str_contains($command, (string) $server->ip)
            || str_contains($command, $server->user.'@');
    }));

    expect($hits)->toBe([]);
}
