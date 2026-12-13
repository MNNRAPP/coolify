<?php

use App\Livewire\Project\Application\Source;
use App\Livewire\Project\New\GithubPrivateRepositoryDeployKey;
use App\Models\Application;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->attackerTeam = Team::factory()->create();
    $this->victimTeam = Team::factory()->create();

    $this->attacker = User::factory()->create();
    $this->attackerTeam->members()->attach($this->attacker->id, ['role' => 'member']);

    $this->victimOwner = User::factory()->create();
    $this->victimTeam->members()->attach($this->victimOwner->id, ['role' => 'owner']);

    $this->hostKey = makePrivateKey(teamId: 0, name: 'instance host key', id: 0);
    $this->ownKey = makePrivateKey(teamId: $this->attackerTeam->id, name: 'attacker team key');
    $this->victimKey = makePrivateKey(teamId: $this->victimTeam->id, name: 'victim team key');

    $this->project = Project::create([
        'name' => 'Attacker project',
        'team_id' => $this->attackerTeam->id,
    ]);
    $this->environment = $this->project->environments()->first();

    $this->application = Application::create([
        'name' => 'Attacker application',
        'environment_id' => $this->environment->id,
        'git_repository' => 'git@git.example.com:attacker/app.git',
        'git_branch' => 'main',
        'git_commit_sha' => 'HEAD',
        'build_pack' => 'nixpacks',
        'ports_exposes' => '3000',
    ]);

    $this->actingAs($this->attacker);
    session(['currentTeam' => $this->attackerTeam]);
    Cache::forget('team:'.$this->attacker->id);
});

test('a team member can attach and deploy with a private key their team owns', function () {
    Livewire::test(Source::class, ['application' => $this->application])
        ->call('setPrivateKey', $this->ownKey->id);

    $this->application->refresh();

    expect($this->application->private_key_id)->toBe($this->ownKey->id);
    expect(deploymentCommandsExposeKey($this->application, $this->ownKey))->toBeTrue();
    expect(deploymentCommandsExposeKey($this->application, $this->victimKey))->toBeFalse();
    expect(deploymentCommandsExposeKey($this->application, $this->hostKey))->toBeFalse();
});

test('setPrivateKey rejects another teams private key and does not place it in deployment commands', function () {
    Livewire::test(Source::class, ['application' => $this->application])
        ->set('privateKeyId', $this->ownKey->id)
        ->call('setPrivateKey', $this->victimKey->id);

    $this->application->refresh();

    expect(deploymentCommandsExposeKey($this->application, $this->victimKey))->toBeFalse();
    expect($this->application->private_key_id)->not->toBe($this->victimKey->id);
});

test('setPrivateKey does not keep a foreign key that was staged on the component when a different key is authorized', function () {
    Livewire::test(Source::class, ['application' => $this->application])
        ->set('privateKeyId', $this->victimKey->id)
        ->call('setPrivateKey', $this->ownKey->id);

    $this->application->refresh();

    expect($this->application->private_key_id)->not->toBe($this->victimKey->id);
    expect(deploymentCommandsExposeKey($this->application, $this->victimKey))->toBeFalse();
});

test('submitting the source form rejects another teams private key and does not place it in deployment commands', function () {
    Livewire::test(Source::class, ['application' => $this->application])
        ->set('gitRepository', 'git@git.example.com:victim/private.git')
        ->set('gitBranch', 'main')
        ->set('gitCommitSha', 'HEAD')
        ->set('privateKeyId', $this->victimKey->id)
        ->call('submit');

    $this->application->refresh();

    expect(deploymentCommandsExposeKey($this->application, $this->victimKey))->toBeFalse();
    expect($this->application->private_key_id)->not->toBe($this->victimKey->id);
});

test('the instance host key cannot be attached or written into deployment commands', function () {
    Livewire::test(Source::class, ['application' => $this->application])
        ->call('setPrivateKey', 0);

    $this->application->refresh();
    config(['app.env' => 'local']);

    expect(deploymentCommandsExposeKey($this->application, $this->hostKey))->toBeFalse();
    expect($this->application->private_key_id)->not->toBe(0);
});

test('submitting the source form does not attach the instance host key', function () {
    Livewire::test(Source::class, ['application' => $this->application])
        ->set('privateKeyId', 0)
        ->call('submit');

    $this->application->refresh();
    config(['app.env' => 'local']);

    expect(deploymentCommandsExposeKey($this->application, $this->hostKey))->toBeFalse();
    expect($this->application->private_key_id)->not->toBe(0);
});

test('creating an application with a deploy key rejects another teams private key', function () {
    $server = Server::factory()->create([
        'team_id' => $this->attackerTeam->id,
        'private_key_id' => $this->ownKey->id,
        'ip' => '203.0.113.10',
        'user' => 'root',
    ]);
    $destination = $server->standaloneDockers()->first();

    Livewire::test(GithubPrivateRepositoryDeployKey::class, [
        'type' => 'private-deploy-key',
        'private_key_id' => $this->ownKey->id,
    ])
        ->set('parameters', [
            'project_uuid' => $this->project->uuid,
            'environment_uuid' => $this->environment->uuid,
        ])
        ->set('query', ['destination' => $destination->uuid])
        ->set('repository_url', 'https://gitlab.example.com/victim/private')
        ->set('branch', 'main')
        ->call('setPrivateKey', $this->victimKey->id)
        ->call('submit');

    $created = Application::query()->where('git_repository', 'like', '%victim/private%')->first();
    if ($created !== null) {
        expect(deploymentCommandsExposeKey($created, $this->victimKey))->toBeFalse();
        expect($created->private_key_id)->not->toBe($this->victimKey->id);
    }

    expect(Application::query()->where('private_key_id', $this->victimKey->id)->exists())->toBeFalse();
});

test('creating an application with a deploy key does not save a foreign key staged beside an allowed key', function () {
    $server = Server::factory()->create([
        'team_id' => $this->attackerTeam->id,
        'private_key_id' => $this->ownKey->id,
        'ip' => '203.0.113.11',
        'user' => 'root',
    ]);
    $destination = $server->standaloneDockers()->first();

    Livewire::test(GithubPrivateRepositoryDeployKey::class, [
        'type' => 'private-deploy-key',
        'private_key_id' => $this->victimKey->id,
    ])
        ->set('parameters', [
            'project_uuid' => $this->project->uuid,
            'environment_uuid' => $this->environment->uuid,
        ])
        ->set('query', ['destination' => $destination->uuid])
        ->set('repository_url', 'https://gitlab.example.com/attacker/app')
        ->set('branch', 'main')
        ->call('setPrivateKey', $this->ownKey->id)
        ->set('private_key_id', $this->victimKey->id)
        ->call('submit');

    $created = Application::query()->where('private_key_id', $this->victimKey->id)->first();
    if ($created !== null) {
        expect(deploymentCommandsExposeKey($created, $this->victimKey))->toBeFalse();
    }

    expect(Application::query()->where('private_key_id', $this->victimKey->id)->exists())->toBeFalse();
});

function makePrivateKey(int $teamId, string $name, ?int $id = null): PrivateKey
{
    $material = generateSSHKey('ed25519')['private'];
    $key = new PrivateKey([
        'name' => $name,
        'description' => $name,
        'private_key' => $material,
        'team_id' => $teamId,
        'is_git_related' => true,
    ]);

    if ($id !== null) {
        $key->id = $id;
    }

    $key->save();

    return $key->refresh();
}

function deploymentCommandsExposeKey(Application $application, PrivateKey $key): bool
{
    $application->refresh();
    $material = $key->refresh()->private_key;

    if (! is_string($material) || $material === '') {
        return false;
    }

    $encoded = base64_encode($material);
    $bundles = [
        $application->generateGitImportCommands(deployment_uuid: 'deployment-under-test', exec_in_docker: true),
        $application->generateGitImportCommands(deployment_uuid: 'deployment-under-test', exec_in_docker: false),
        $application->generateGitLsRemoteCommands(deployment_uuid: 'deployment-under-test', exec_in_docker: true),
        $application->generateGitLsRemoteCommands(deployment_uuid: 'deployment-under-test', exec_in_docker: false),
    ];

    foreach ($bundles as $bundle) {
        $commands = (string) ($bundle['commands'] ?? '');
        if (($encoded !== '' && str_contains($commands, $encoded)) || str_contains($commands, $material)) {
            return true;
        }
    }

    return false;
}
