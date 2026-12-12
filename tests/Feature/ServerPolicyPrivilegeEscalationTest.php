<?php

use App\Actions\Server\DeleteServer;
use App\Jobs\RestartProxyJob;
use App\Livewire\Server\CaCertificate\Show as CaCertificateShow;
use App\Livewire\Server\Delete;
use App\Livewire\Server\Navbar;
use App\Livewire\Server\New\ByIp;
use App\Livewire\Server\Proxy;
use App\Livewire\Server\Sentinel;
use App\Livewire\Server\Show;
use App\Models\InstanceSettings;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();

    InstanceSettings::create([
        'id' => 0,
        'is_registration_enabled' => true,
    ]);

    $this->team = Team::factory()->create();
    $this->otherTeam = Team::factory()->create();

    $this->owner = User::factory()->create();
    $this->admin = User::factory()->create();
    $this->member = User::factory()->create();
    $this->crossTeamAdmin = User::factory()->create();

    foreach ([$this->owner, $this->admin, $this->member, $this->crossTeamAdmin] as $user) {
        $user->forceFill(['password' => Hash::make('placeholder')])->save();
    }

    $this->team->members()->attach($this->owner->id, ['role' => 'owner']);
    $this->team->members()->attach($this->admin->id, ['role' => 'admin']);
    $this->team->members()->attach($this->member->id, ['role' => 'member']);
    // Admin of another team, and only a member of the team that owns the victim server.
    $this->otherTeam->members()->attach($this->crossTeamAdmin->id, ['role' => 'admin']);
    $this->team->members()->attach($this->crossTeamAdmin->id, ['role' => 'member']);

    $this->server = Server::factory()->create([
        'team_id' => $this->team->id,
        'name' => 'Team Server',
        'ip' => '203.0.113.10',
        'user' => 'root',
        'port' => 22,
    ]);
    $this->otherServer = Server::factory()->create([
        'team_id' => $this->otherTeam->id,
        'name' => 'Other Server',
        'ip' => '203.0.113.20',
        'user' => 'root',
        'port' => 22,
    ]);
});

function signInOnTeam(User $user, Team $team): void
{
    test()->actingAs($user);
    Cache::forget('team:'.$user->id);
    session(['currentTeam' => $team]);
}

function serverRecord(int $serverId): ?Server
{
    return Server::withTrashed()->find($serverId);
}

describe('server delete', function () {
    test('owner of the server team can delete a server with no resources', function () {
        signInOnTeam($this->owner, $this->team);

        Livewire::test(Delete::class, ['server_uuid' => $this->server->uuid])
            ->call('delete', 'placeholder');

        expect(serverRecord($this->server->id)?->trashed())->toBeTrue();
        DeleteServer::assertPushed();
    });

    test('admin of the server team can delete a server with no resources', function () {
        signInOnTeam($this->admin, $this->team);

        Livewire::test(Delete::class, ['server_uuid' => $this->server->uuid])
            ->call('delete', 'placeholder');

        expect(serverRecord($this->server->id)?->trashed())->toBeTrue();
        DeleteServer::assertPushed();
    });

    test('member cannot delete a team server from the danger page', function () {
        signInOnTeam($this->member, $this->team);

        Livewire::test(Delete::class, ['server_uuid' => $this->server->uuid])
            ->call('delete', 'placeholder');

        expect(serverRecord($this->server->id))->not->toBeNull();
        expect(serverRecord($this->server->id)->trashed())->toBeFalse();
        DeleteServer::assertNotPushed();
    });

    test('delete authorizes the same server it removes', function () {
        signInOnTeam($this->crossTeamAdmin, $this->otherTeam);

        // The checksummed Livewire snapshot fixes the model id, so a browser
        // cannot swap it. Point the same component instance at another server
        // before delete() so a fix that authorizes one server and deletes
        // another still fails.
        $component = Livewire::test(Delete::class, ['server_uuid' => $this->otherServer->uuid]);
        $component->instance()->server = $this->server->fresh();
        $component->instance()->delete('placeholder');

        expect(serverRecord($this->server->id))->not->toBeNull();
        expect(serverRecord($this->server->id)->trashed())->toBeFalse();
        DeleteServer::assertNotPushed(function ($action, $parameters) {
            return ($parameters[0] ?? null) === $this->server->id;
        });
    });
});

describe('server update', function () {
    test('owner of the server team can change the server ip', function () {
        signInOnTeam($this->owner, $this->team);

        Livewire::test(Show::class, ['server_uuid' => $this->server->uuid])
            ->set('ip', '203.0.113.30')
            ->call('submit');

        expect(Server::find($this->server->id)->ip)->toBe('203.0.113.30');
    });

    test('member cannot change server settings', function () {
        signInOnTeam($this->member, $this->team);

        Livewire::test(Show::class, ['server_uuid' => $this->server->uuid])
            ->set('ip', '203.0.113.31')
            ->set('name', 'Taken Over')
            ->call('submit');

        $server = Server::find($this->server->id);
        expect($server->ip)->toBe('203.0.113.10');
        expect($server->name)->toBe('Team Server');
    });

    test('update authorizes the same server it saves', function () {
        signInOnTeam($this->crossTeamAdmin, $this->otherTeam);

        $component = Livewire::test(Show::class, ['server_uuid' => $this->otherServer->uuid]);
        $component->instance()->server = $this->server->fresh();
        $component->instance()->ip = '203.0.113.32';
        $component->instance()->submit();

        expect(Server::find($this->server->id)->ip)->toBe('203.0.113.10');
    });

    test('member cannot clear proxy configuration', function () {
        signInOnTeam($this->member, $this->team);
        $before = Server::find($this->server->id)->proxy->toArray();

        Livewire::test(Proxy::class, ['server' => $this->server])
            ->call('changeProxy')
            ->assertForbidden();

        expect(Server::find($this->server->id)->proxy->toArray())->toBe($before);
    });
});

describe('proxy and sentinel', function () {
    test('owner of the server team can restart the proxy', function () {
        signInOnTeam($this->owner, $this->team);

        Livewire::test(Navbar::class, ['server' => $this->server])
            ->call('restart');

        Queue::assertPushed(RestartProxyJob::class, function ($job) {
            return $job->server->id === $this->server->id;
        });
    });

    test('member cannot restart the proxy', function () {
        signInOnTeam($this->member, $this->team);

        Livewire::test(Navbar::class, ['server' => $this->server])
            ->call('restart');

        Queue::assertNotPushed(RestartProxyJob::class);
    });

    test('proxy restart authorizes the same server it restarts', function () {
        signInOnTeam($this->crossTeamAdmin, $this->otherTeam);

        $component = Livewire::test(Navbar::class, ['server' => $this->otherServer]);
        $component->instance()->server = $this->server->fresh();
        $component->instance()->restart();

        Queue::assertNotPushed(RestartProxyJob::class, function ($job) {
            return $job->server->id === $this->server->id;
        });
    });

    test('member cannot regenerate the sentinel token', function () {
        signInOnTeam($this->member, $this->team);
        $token = $this->server->settings->sentinel_token;

        Livewire::test(Sentinel::class, ['server_uuid' => $this->server->uuid])
            ->call('regenerateSentinelToken');

        expect($this->server->settings->fresh()->sentinel_token === $token)->toBeTrue();
    });

    test('sentinel token regeneration authorizes the same server it changes', function () {
        signInOnTeam($this->crossTeamAdmin, $this->otherTeam);
        $token = $this->server->settings->sentinel_token;

        $component = Livewire::test(Sentinel::class, ['server_uuid' => $this->otherServer->uuid]);
        $component->instance()->server = $this->server->fresh();
        $component->instance()->regenerateSentinelToken();

        expect($this->server->settings->fresh()->sentinel_token === $token)->toBeTrue();
    });

    test('admin of the server team can regenerate the sentinel token', function () {
        signInOnTeam($this->admin, $this->team);
        $token = $this->server->settings->sentinel_token;

        Livewire::test(Sentinel::class, ['server_uuid' => $this->server->uuid])
            ->call('regenerateSentinelToken');

        expect($this->server->settings->fresh()->sentinel_token === $token)->toBeFalse();
    });
});

describe('shared server policy actions', function () {
    test('member cannot open server security patches', function () {
        signInOnTeam($this->member, $this->team);

        $request = \Illuminate\Http\Request::create(
            route('server.security.patches', ['server_uuid' => $this->server->uuid]),
            'GET'
        );
        $route = app('router')->getRoutes()->match($request);
        $router = app('router');
        $current = new \ReflectionProperty($router, 'current');
        $current->setValue($router, $route);

        $component = new \App\Livewire\Server\Security\Patches;

        expect(fn () => $component->mount())
            ->toThrow(\Illuminate\Auth\Access\AuthorizationException::class);
    });

    test('member cannot save a ca certificate', function () {
        signInOnTeam($this->member, $this->team);

        Livewire::test(CaCertificateShow::class, ['server_uuid' => $this->server->uuid])
            ->set('certificateContent', 'invalid')
            ->call('saveCaCertificate')
            ->assertDispatched('error', 'This action is unauthorized.');
    });

    test('member cannot create a server', function () {
        signInOnTeam($this->member, $this->team);
        $before = Server::where('team_id', $this->team->id)->count();

        Livewire::test(ByIp::class, [
            'private_keys' => collect([(object) ['id' => 1, 'name' => 'placeholder']]),
            'limit_reached' => false,
        ])
            ->set('name', 'Member Server')
            ->set('ip', '203.0.113.40')
            ->set('private_key_id', 1)
            ->call('submit');

        expect(Server::where('team_id', $this->team->id)->count())->toBe($before);
    });

    test('owner of the current team can create a server', function () {
        signInOnTeam($this->owner, $this->team);
        $before = Server::where('team_id', $this->team->id)->count();

        Livewire::test(ByIp::class, [
            'private_keys' => collect([(object) ['id' => 1, 'name' => 'placeholder']]),
            'limit_reached' => false,
        ])
            ->set('name', 'Owner Server')
            ->set('ip', '203.0.113.41')
            ->set('private_key_id', 1)
            ->call('submit');

        expect(Server::where('team_id', $this->team->id)->count())->toBe($before + 1);
    });
});
