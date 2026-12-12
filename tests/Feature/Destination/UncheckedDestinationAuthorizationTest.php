<?php

use App\Livewire\Destination\Show;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\SwarmDocker;
use App\Models\Team;
use App\Models\User;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\FileBasedMaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

/**
 * Shell fragment a caller can place in the public network property.
 * It is not a credential. The delete path interpolates the stored network
 * into a remote bash script, so this marker must never be executed.
 */
const DESTINATION_NETWORK_PAYLOAD = 'injected-net; echo destination-injection';

beforeEach(function () {
    $this->app->instance(MaintenanceMode::class, new FileBasedMaintenanceMode);
    InstanceSettings::query()->delete();
    InstanceSettings::create([
        'id' => 0,
        'fqdn' => 'http://localhost',
    ]);

    $this->victimTeam = Team::factory()->create();
    $this->attackerTeam = Team::factory()->create();

    $this->victimOwner = User::factory()->create();
    $this->victimMember = User::factory()->create();
    $this->attacker = User::factory()->create();

    $this->victimTeam->members()->attach($this->victimOwner->id, ['role' => 'owner']);
    $this->victimTeam->members()->attach($this->victimMember->id, ['role' => 'member']);
    $this->attackerTeam->members()->attach($this->attacker->id, ['role' => 'owner']);

    $this->victimKey = placeholderPrivateKey($this->victimTeam);
    $this->attackerKey = placeholderPrivateKey($this->attackerTeam);

    $this->victimServer = Server::factory()->create([
        'team_id' => $this->victimTeam->id,
        'private_key_id' => $this->victimKey->id,
        'ip' => '203.0.113.10',
        'user' => 'root',
    ]);
    $this->attackerServer = Server::factory()->create([
        'team_id' => $this->attackerTeam->id,
        'private_key_id' => $this->attackerKey->id,
        'ip' => '203.0.113.20',
        'user' => 'root',
    ]);

    $this->victimDestination = standaloneDestination($this->victimServer, 'Victim destination', 'victim-net');
    $this->victimSwarm = swarmDestination($this->victimServer, 'Victim swarm', 'victim-swarm-net');
    $this->attackerDestination = $this->attackerServer->standaloneDockers()->first();
});

it('redirects a signed-in user away from another team destination page', function () {
    $this->withoutVite();
    actOnTeam($this->attacker, $this->attackerTeam);

    $this->get(route('destination.show', ['destination_uuid' => $this->victimDestination->uuid]))
        ->assertRedirect(route('destination.index'));

    $this->get(route('destination.show', ['destination_uuid' => $this->victimSwarm->uuid]))
        ->assertRedirect(route('destination.index'));

    Livewire::test(Show::class, ['destination_uuid' => $this->victimDestination->uuid])
        ->assertRedirect(route('destination.index'));
});

it('does not let another team rename a standalone destination or store a shell network name', function () {
    Process::fake();
    actOnTeam($this->attacker, $this->attackerTeam);

    Livewire::test(Show::class, ['destination_uuid' => $this->victimDestination->uuid])
        ->set('name', 'Renamed by outsider')
        ->set('network', DESTINATION_NETWORK_PAYLOAD)
        ->call('submit');

    $fresh = $this->victimDestination->fresh();
    expect($fresh)->not->toBeNull()
        ->and($fresh->name)->toBe('Victim destination')
        ->and($fresh->network)->toBe('victim-net')
        ->and($fresh->server->fresh()->ip)->toBe('203.0.113.10');

    assertNoDestinationCommand(DESTINATION_NETWORK_PAYLOAD, '203.0.113.10');
});

it('does not let another team delete a standalone destination or run its network command', function () {
    Process::fake();
    actOnTeam($this->attacker, $this->attackerTeam);

    Livewire::test(Show::class, ['destination_uuid' => $this->victimDestination->uuid])
        ->set('network', DESTINATION_NETWORK_PAYLOAD)
        ->call('submit')
        ->call('delete');

    assertNoDestinationCommand(DESTINATION_NETWORK_PAYLOAD, '203.0.113.10');
    assertNoDestinationCommand('victim-net', '203.0.113.10');

    expect(StandaloneDocker::query()->find($this->victimDestination->id))->not->toBeNull();
    expect($this->victimDestination->fresh()->network)->toBe('victim-net');
    expect($this->victimDestination->server->fresh()->ip)->toBe('203.0.113.10');
});

it('does not let another team rename or delete a swarm destination', function () {
    Process::fake();
    actOnTeam($this->attacker, $this->attackerTeam);

    Livewire::test(Show::class, ['destination_uuid' => $this->victimSwarm->uuid])
        ->set('name', 'Renamed swarm')
        ->set('network', DESTINATION_NETWORK_PAYLOAD)
        ->call('submit')
        ->call('delete');

    $fresh = SwarmDocker::query()->find($this->victimSwarm->id);
    expect($fresh)->not->toBeNull()
        ->and($fresh->name)->toBe('Victim swarm')
        ->and($fresh->network)->toBe('victim-swarm-net');

    assertNoDestinationCommand(DESTINATION_NETWORK_PAYLOAD, '203.0.113.10');
});

it('does not let a team member update or delete that team destination', function () {
    Process::fake();
    actOnTeam($this->victimMember, $this->victimTeam);

    Livewire::test(Show::class, ['destination_uuid' => $this->victimDestination->uuid])
        ->set('name', 'Renamed by member')
        ->set('network', DESTINATION_NETWORK_PAYLOAD)
        ->call('submit')
        ->call('delete');

    assertNoDestinationCommand(DESTINATION_NETWORK_PAYLOAD, '203.0.113.10');
    assertNoDestinationCommand('victim-net', '203.0.113.10');

    $fresh = StandaloneDocker::query()->find($this->victimDestination->id);
    expect($fresh)->not->toBeNull()
        ->and($fresh->name)->toBe('Victim destination')
        ->and($fresh->network)->toBe('victim-net');
});

it('does not let a team member update or delete a swarm destination', function () {
    Process::fake();
    actOnTeam($this->victimMember, $this->victimTeam);

    Livewire::test(Show::class, ['destination_uuid' => $this->victimSwarm->uuid])
        ->set('name', 'Member renamed swarm')
        ->set('network', DESTINATION_NETWORK_PAYLOAD)
        ->call('submit')
        ->call('delete');

    $fresh = SwarmDocker::query()->find($this->victimSwarm->id);
    expect($fresh)->not->toBeNull()
        ->and($fresh->name)->toBe('Victim swarm')
        ->and($fresh->network)->toBe('victim-swarm-net');

    assertNoDestinationCommand(DESTINATION_NETWORK_PAYLOAD, '203.0.113.10');
});

it('keeps an authorized delete on the destination that was authorized', function () {
    Process::fake();
    actOnTeam($this->attacker, $this->attackerTeam);

    $component = Livewire::test(Show::class, ['destination_uuid' => $this->attackerDestination->uuid]);

    $replaced = false;
    try {
        $component->set('destination', $this->victimDestination->getKey());
        $replaced = true;
    } catch (CannotUpdateLockedPropertyException) {
        $replaced = false;
    }

    if ($replaced) {
        $component->call('delete');
    }

    expect(StandaloneDocker::query()->find($this->victimDestination->id))->not->toBeNull()
        ->and($this->victimDestination->fresh()->name)->toBe('Victim destination')
        ->and($this->victimDestination->fresh()->network)->toBe('victim-net');

    assertNoDestinationCommand('victim-net', '203.0.113.10');
    assertNoDestinationCommand(DESTINATION_NETWORK_PAYLOAD, '203.0.113.10');
});

it('still lets a team owner rename their own destination', function () {
    actOnTeam($this->victimOwner, $this->victimTeam);

    Livewire::test(Show::class, ['destination_uuid' => $this->victimDestination->uuid])
        ->set('name', 'Owner renamed')
        ->call('submit')
        ->assertDispatched('success');

    expect($this->victimDestination->fresh()->name)->toBe('Owner renamed')
        ->and($this->victimDestination->fresh()->network)->toBe('victim-net');
});

it('still lets a team owner delete their own standalone destination with its stored network', function () {
    Process::fake();
    actOnTeam($this->victimOwner, $this->victimTeam);

    Livewire::test(Show::class, ['destination_uuid' => $this->victimDestination->uuid])
        ->call('delete');

    expect(StandaloneDocker::query()->find($this->victimDestination->id))->toBeNull();

    $commands = recordedProcessCommands();
    $matched = collect($commands)->first(function (string $command) {
        return str_contains($command, 'docker network rm')
            && str_contains($command, 'victim-net')
            && str_contains($command, '203.0.113.10')
            && ! str_contains($command, DESTINATION_NETWORK_PAYLOAD);
    });

    expect($matched)->not->toBeNull();
});

function actOnTeam(User $user, Team $team): void
{
    test()->actingAs($user);
    session(['currentTeam' => $team]);
    Cache::forget('team:'.$user->id);
}

function placeholderPrivateKey(Team $team): PrivateKey
{
    $key = new PrivateKey([
        'name' => 'placeholder key',
        'description' => 'not a real key',
        'private_key' => 'placeholder-not-a-key',
        'is_git_related' => false,
        'team_id' => $team->id,
    ]);
    $key->uuid = (string) new Cuid2;
    $key->saveQuietly();

    return $key;
}

function standaloneDestination(Server $server, string $name, string $network): StandaloneDocker
{
    $destination = new StandaloneDocker([
        'name' => $name,
        'network' => $network,
        'server_id' => $server->id,
        'uuid' => (string) new Cuid2,
    ]);
    $destination->saveQuietly();

    return $destination;
}

function swarmDestination(Server $server, string $name, string $network): SwarmDocker
{
    $destination = new SwarmDocker([
        'name' => $name,
        'network' => $network,
        'server_id' => $server->id,
        'uuid' => (string) new Cuid2,
    ]);
    $destination->saveQuietly();

    return $destination;
}

function recordedProcessCommands(): array
{
    $factory = Process::getFacadeRoot();
    $recorded = (new ReflectionClass($factory))->getProperty('recorded');
    $recorded->setAccessible(true);

    return collect($recorded->getValue($factory))
        ->map(function (array $pair) {
            $command = $pair[0]->command;

            return is_array($command) ? implode("\n", $command) : (string) $command;
        })
        ->all();
}

function assertNoDestinationCommand(string $marker, string $serverIp): void
{
    $hit = collect(recordedProcessCommands())->first(function (string $command) use ($marker, $serverIp) {
        $mentionsMarker = str_contains($command, $marker);
        $runsNetworkCommandOnServer = str_contains($command, 'docker network') && str_contains($command, $serverIp) && str_contains($command, $marker);

        return $mentionsMarker || $runsNetworkCommandOnServer;
    });

    expect($hit)->toBeNull();
}
