<?php

use App\Livewire\GlobalSearch;
use App\Livewire\Project\New\Select;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\SwarmDocker;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::create([
        'id' => 0,
        'fqdn' => 'http://localhost',
    ]);
    Cache::forget('instance_settings_fqdn_host');

    $this->attackerTeam = Team::factory()->create();
    $this->victimTeam = Team::factory()->create();

    $this->attacker = User::factory()->create();
    $this->attackerTeam->members()->attach($this->attacker->id, ['role' => 'member']);

    $this->attackerKey = PrivateKey::create([
        'name' => 'attacker-key',
        'team_id' => $this->attackerTeam->id,
        'private_key' => generateSSHKey('ed25519')['private'],
    ]);
    $this->victimKey = PrivateKey::create([
        'name' => 'victim-key',
        'team_id' => $this->victimTeam->id,
        'private_key' => generateSSHKey('ed25519')['private'],
    ]);

    $this->attackerServer = Server::factory()->create([
        'team_id' => $this->attackerTeam->id,
        'private_key_id' => $this->attackerKey->id,
        'name' => 'attacker-server',
    ]);
    $this->attackerDestination = $this->attackerServer->standaloneDockers()->first();

    $this->victimServer = Server::factory()->create([
        'team_id' => $this->victimTeam->id,
        'private_key_id' => $this->victimKey->id,
        'name' => 'victim-server',
    ]);
    $this->victimDestination = $this->victimServer->standaloneDockers()->first();
    $this->victimSwarm = SwarmDocker::make([
        'name' => 'victim-swarm',
        'uuid' => (string) new Cuid2,
        'network' => 'victim-swarm-network',
        'server_id' => $this->victimServer->id,
    ]);
    $this->victimSwarm->saveQuietly();

    $this->hostServer = Server::withoutEvents(function () {
        return Server::factory()->create([
            'id' => 0,
            'uuid' => (string) new Cuid2,
            'team_id' => $this->victimTeam->id,
            'private_key_id' => $this->victimKey->id,
            'name' => 'coolify-host',
            'ip' => '127.0.0.1',
        ]);
    });
    $this->hostDestination = StandaloneDocker::make([
        'name' => 'coolify-host-destination',
        'uuid' => (string) new Cuid2,
        'network' => 'coolify-host-network',
        'server_id' => $this->hostServer->id,
    ]);
    $this->hostDestination->saveQuietly();

    $this->actingAs($this->attacker);
    session(['currentTeam' => $this->attackerTeam]);
    refreshSession($this->attackerTeam);
});

function globalSearchReturnedDestinations($component): array
{
    return collect(data_get($component->getData(), 'availableDestinations', []))
        ->map(fn ($destination) => [
            'uuid' => data_get($destination, 'uuid'),
            'name' => data_get($destination, 'name'),
            'network' => data_get($destination, 'network'),
        ])
        ->all();
}

it('returns the current team destinations when that team selects its own server', function () {
    $component = Livewire::test(GlobalSearch::class)
        ->call('selectServer', $this->attackerServer->id);

    $returned = globalSearchReturnedDestinations($component);

    expect(collect($returned)->pluck('uuid'))->toContain($this->attackerDestination->uuid)
        ->and(collect($returned)->pluck('name'))->toContain($this->attackerDestination->name)
        ->and(collect($returned)->pluck('network'))->toContain($this->attackerDestination->network);
});

it('does not return another team server destinations from selectServer', function () {
    $component = Livewire::test(GlobalSearch::class)
        ->call('selectServer', $this->victimServer->id);

    $returned = globalSearchReturnedDestinations($component);

    expect(collect($returned)->pluck('uuid')->all())
        ->not->toContain($this->victimDestination->uuid)
        ->not->toContain($this->victimSwarm->uuid);
    expect(collect($returned)->pluck('network')->all())
        ->not->toContain($this->victimSwarm->network);
    expect(collect($returned)->pluck('name')->all())
        ->not->toContain($this->victimSwarm->name);
});

it('does not return another team destinations when the server id is set and destinations are loaded', function () {
    $component = Livewire::test(GlobalSearch::class)
        ->set('selectedServerId', $this->victimServer->id)
        ->call('loadDestinations');

    $returned = globalSearchReturnedDestinations($component);

    expect(collect($returned)->pluck('uuid')->all())
        ->not->toContain($this->victimDestination->uuid)
        ->not->toContain($this->victimSwarm->uuid);
    expect(collect($returned)->pluck('network')->all())
        ->not->toContain($this->victimSwarm->network);
});

it('does not return the coolify host destinations for server id 0 when that server is on another team', function () {
    $component = Livewire::test(GlobalSearch::class)
        ->call('selectServer', 0);

    $returned = globalSearchReturnedDestinations($component);

    expect(collect($returned)->pluck('uuid')->all())->not->toContain($this->hostDestination->uuid);
    expect(collect($returned)->pluck('network')->all())->not->toContain($this->hostDestination->network);
    expect(collect($returned)->pluck('name')->all())->not->toContain($this->hostDestination->name);
});

it('does not load another team destinations when resource creation selects that server', function () {
    $project = Project::create([
        'name' => 'attacker-project',
        'team_id' => $this->attackerTeam->id,
    ]);
    $environment = $project->environments()->first();

    Event::listen(RouteMatched::class, function (RouteMatched $event) use ($project, $environment) {
        $event->route->setParameter('project_uuid', $project->uuid);
        $event->route->setParameter('environment_uuid', $environment->uuid);
    });

    $component = Livewire::test(Select::class)
        ->call('setServer', $this->victimServer->id);

    $html = $component->html();
    $standaloneUuids = collect($component->get('standaloneDockers'))->pluck('uuid')->all();
    $swarmUuids = collect($component->get('swarmDockers'))->pluck('uuid')->all();

    expect($standaloneUuids)->not->toContain($this->victimDestination->uuid);
    expect($swarmUuids)->not->toContain($this->victimSwarm->uuid);
    expect($html)->not->toContain($this->victimDestination->uuid);
    expect($html)->not->toContain($this->victimSwarm->uuid);
    expect($html)->not->toContain($this->victimSwarm->network);
});
