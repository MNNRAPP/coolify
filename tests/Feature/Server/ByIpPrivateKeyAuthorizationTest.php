<?php

use App\Livewire\Server\New\ByIp;
use App\Livewire\Server\ValidateAndInstall;
use App\Models\PrivateKey;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Auth::logout();
    Cache::flush();
    config(['constants.coolify.self_hosted' => true]);

    $this->root = User::factory()->create([
        'id' => 0,
        'name' => 'Root',
        'email' => 'root@example.test',
    ]);
    $this->rootTeam = Team::query()->findOrFail(0);

    $this->hostKey = PrivateKey::create([
        'id' => 0,
        'team_id' => 0,
        'name' => "localhost's key",
        'description' => 'The private key for the Coolify host machine (localhost).',
        'private_key' => generateSSHKey('ed25519')['private'],
    ]);

    $this->attacker = User::factory()->create([
        'name' => 'Member',
        'email' => 'member@example.test',
    ]);
    $this->attackerTeam = $this->attacker->teams()->first();

    $this->ownKey = PrivateKey::create([
        'name' => 'member key',
        'description' => 'Key owned by the current team',
        'private_key' => generateSSHKey('ed25519')['private'],
        'team_id' => $this->attackerTeam->id,
    ]);

    $this->other = User::factory()->create([
        'name' => 'Other',
        'email' => 'other@example.test',
    ]);
    $this->otherTeam = $this->other->teams()->first();
    $this->otherKey = PrivateKey::create([
        'name' => 'other team key',
        'description' => 'Key owned by a different team',
        'private_key' => generateSSHKey('ed25519')['private'],
        'team_id' => $this->otherTeam->id,
    ]);
});

it('does not attach the coolify host private key or open an ssh session with it', function () {
    expect($this->attacker->can('view', $this->hostKey))->toBeFalse();
    expect($this->attacker->teams->contains('id', 0))->toBeFalse();

    $result = submitByIpServer($this->attacker, $this->attackerTeam, $this->hostKey->id, 'host.docker.internal', 'root');

    expect([
        'created' => $result['created'],
        'stored_private_key_id' => $result['private_key_id'],
        'validation_error' => $result['validation_error'],
        'ssh_used_host_key' => serverUsedUnownedKey($result, $this->hostKey, 'host.docker.internal', 'root'),
        'commands' => $result['commands'],
    ])->toBe([
        'created' => false,
        'stored_private_key_id' => null,
        'validation_error' => null,
        'ssh_used_host_key' => false,
        'commands' => [],
    ]);
});

it('does not attach private key id 0 when that id is not owned by the current team', function () {
    $result = submitByIpServer($this->attacker, $this->attackerTeam, 0, 'host.docker.internal', 'root');

    expect($result['created'])->toBeFalse();
    expect($result['private_key_id'])->toBeNull();
    expect(serverUsedUnownedKey($result, $this->hostKey, 'host.docker.internal', 'root'))->toBeFalse();
});

it('does not attach the host private key when setPrivateKey receives that id', function () {
    Cache::forget('team:'.$this->attacker->id);
    session(['currentTeam' => $this->attackerTeam]);

    $before = Server::query()->where('team_id', $this->attackerTeam->id)->count();

    Livewire::actingAs($this->attacker)
        ->test(ByIp::class, [
            'private_keys' => collect([$this->ownKey]),
            'limit_reached' => false,
        ])
        ->set('name', 'added-server')
        ->set('ip', 'host.docker.internal')
        ->set('user', 'root')
        ->set('port', 22)
        ->call('setPrivateKey', (string) $this->hostKey->id)
        ->call('submit');

    $server = Server::query()
        ->where('team_id', $this->attackerTeam->id)
        ->where('ip', 'host.docker.internal')
        ->first();

    expect(Server::query()->where('team_id', $this->attackerTeam->id)->count())->toBe($before);
    expect($server)->toBeNull();
});

it('does not attach another teams private key or open an ssh session with it', function () {
    expect($this->attacker->can('view', $this->otherKey))->toBeFalse();

    $result = submitByIpServer($this->attacker, $this->attackerTeam, $this->otherKey->id, '203.0.113.50', 'ubuntu');

    expect($result['created'])->toBeFalse();
    expect($result['private_key_id'])->toBeNull();
    expect(serverUsedUnownedKey($result, $this->otherKey, '203.0.113.50', 'ubuntu'))->toBeFalse();
});

it('stores a private key the current team owns when adding a server by ip', function () {
    $result = submitByIpServer($this->attacker, $this->attackerTeam, $this->ownKey->id, '203.0.113.10', 'root', validate: false);

    expect($result['created'])->toBeTrue();
    expect($result['private_key_id'])->toBe($this->ownKey->id);
    expect($result['team_id'])->toBe($this->attackerTeam->id);
});

function submitByIpServer(User $user, Team $team, int $privateKeyId, string $ip, string $sshUser, bool $validate = true): array
{
    Cache::forget('team:'.$user->id);
    session(['currentTeam' => $team]);

    $ownedKeys = PrivateKey::query()->where('team_id', $team->id)->get();

    Livewire::actingAs($user)
        ->test(ByIp::class, [
            'private_keys' => $ownedKeys,
            'limit_reached' => false,
        ])
        ->set('name', 'added-server')
        ->set('ip', $ip)
        ->set('user', $sshUser)
        ->set('port', 22)
        ->set('private_key_id', $privateKeyId)
        ->call('submit');

    $server = Server::query()->where('team_id', $team->id)->where('ip', $ip)->first();

    $commands = [];
    $validationError = null;
    if ($validate && $server) {
        Process::fake(function ($process) use (&$commands) {
            $command = $process->command;
            $commands[] = is_array($command) ? implode(' ', $command) : (string) $command;

            return new FakeProcessResult(output: "ok\n");
        });

        try {
            Livewire::actingAs($user)
                ->test(ValidateAndInstall::class, ['server' => $server->fresh(['settings', 'privateKey'])])
                ->call('validateConnection');
        } catch (Throwable $e) {
            $validationError = $e::class.': '.$e->getMessage();
        }
    }

    return [
        'created' => $server !== null,
        'private_key_id' => $server?->private_key_id,
        'team_id' => $server?->team_id,
        'commands' => $commands,
        'validation_error' => $validationError,
    ];
}

function serverUsedUnownedKey(array $result, PrivateKey $key, string $ip, string $sshUser): bool
{
    if (($result['private_key_id'] ?? null) === $key->id) {
        return true;
    }

    $keyPath = 'ssh_key@'.$key->uuid;

    return collect($result['commands'])->contains(function (string $command) use ($keyPath, $ip, $sshUser) {
        return str_contains($command, $keyPath)
            && str_contains($command, $sshUser.'@'.$ip)
            && str_contains($command, 'ls /');
    });
}
