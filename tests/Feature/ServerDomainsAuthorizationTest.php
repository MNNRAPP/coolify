<?php

use App\Models\Application;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::query()->delete();
    InstanceSettings::create([
        'id' => 0,
        'is_api_enabled' => true,
    ]);

    $this->victimTeam = Team::factory()->create();
    $this->callerTeam = Team::factory()->create();
    $this->caller = User::factory()->create();
    $this->callerTeam->members()->attach($this->caller->id, ['role' => 'owner']);

    session(['currentTeam' => $this->callerTeam]);
    $token = $this->caller->createToken('read-token', ['read']);
    $this->bearerToken = $token->plainTextToken;

    $victimProject = Project::create([
        'name' => 'Victim project',
        'team_id' => $this->victimTeam->id,
    ]);
    $victimEnvironment = $victimProject->environments()->where('name', 'production')->first();

    $this->victimDomain = 'victim-private.example.test';
    $this->victimApplication = Application::create([
        'name' => 'Victim application',
        'fqdn' => 'https://'.$this->victimDomain,
        'git_repository' => 'https://example.test/victim.git',
        'git_branch' => 'main',
        'build_pack' => 'dockerfile',
        'ports_exposes' => '3000',
        'environment_id' => $victimEnvironment->id,
    ]);

    expect($this->victimApplication->fresh()->fqdn)->toContain($this->victimDomain);
});

function serverDomainsRequest($test, string $pathUuid, array $query = [])
{
    $uri = '/api/v1/servers/'.$pathUuid.'/domains';
    if ($query !== []) {
        $uri .= '?'.http_build_query($query);
    }

    return $test->withHeaders([
        'Authorization' => 'Bearer '.$test->bearerToken,
        'Accept' => 'application/json',
    ])->getJson($uri);
}

function assertOtherTeamDomainIsHidden($response, string $victimDomain): void
{
    expect($response->status())->not->toBe(401);
    expect($response->status())->toBeLessThan(500);
    expect($response->getContent())->not->toContain($victimDomain);
}

test('a read token does not receive another teams domains when that applications uuid is the path segment', function () {
    $response = serverDomainsRequest($this, $this->victimApplication->uuid);

    assertOtherTeamDomainIsHidden($response, $this->victimDomain);
});

test('a read token does not receive another teams domains when that applications uuid is supplied as the uuid parameter', function () {
    $response = serverDomainsRequest($this, 'not-the-victim-application', [
        'uuid' => $this->victimApplication->uuid,
    ]);

    assertOtherTeamDomainIsHidden($response, $this->victimDomain);
});

test('a read token for one server does not receive another teams application domains from the uuid parameter', function () {
    $callerServer = Server::factory()->create([
        'team_id' => $this->callerTeam->id,
        'name' => 'Caller server',
        'ip' => '203.0.113.10',
    ]);

    $response = serverDomainsRequest($this, $callerServer->uuid, [
        'uuid' => $this->victimApplication->uuid,
    ]);

    assertOtherTeamDomainIsHidden($response, $this->victimDomain);
});
