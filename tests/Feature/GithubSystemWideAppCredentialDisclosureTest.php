<?php

use App\Livewire\Source\Github\Change;
use App\Livewire\Source\Github\Create;
use App\Models\Application;
use App\Models\GithubApp;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

const GITHUB_CLIENT_SECRET_PLACEHOLDER = 'placeholder-client-secret';
const GITHUB_WEBHOOK_SECRET_PLACEHOLDER = 'placeholder-webhook-secret';
const GITHUB_ORIGINAL_API_URL = 'https://api.github.com';
const GITHUB_ATTACKER_API_URL = 'https://attacker.example/github-api';

beforeEach(function () {
    Cache::flush();
    config(['app.maintenance.store' => 'array']);
    test()->withoutVite();

    InstanceSettings::updateOrCreate(
        ['id' => 0],
        ['fqdn' => null, 'is_registration_enabled' => true]
    );

    $this->ownerTeam = Team::factory()->create();
    $this->owner = User::factory()->create();
    $this->ownerTeam->members()->attach($this->owner->id, ['role' => 'owner']);

    $this->member = User::factory()->create();
    $this->ownerTeam->members()->attach($this->member->id, ['role' => 'member']);

    $this->otherTeam = Team::factory()->create();
    $this->otherOwner = User::factory()->create();
    $this->otherTeam->members()->attach($this->otherOwner->id, ['role' => 'owner']);

    $ownerKey = generateSSHKey('rsa');
    $this->ownerPrivateKey = PrivateKey::create([
        'name' => 'owner-github-app-key',
        'description' => 'Owner GitHub App key',
        'private_key' => $ownerKey['private'],
        'team_id' => $this->ownerTeam->id,
        'is_git_related' => true,
    ]);

    $otherKey = generateSSHKey('rsa');
    $this->otherPrivateKey = PrivateKey::create([
        'name' => 'other-team-key',
        'description' => 'Other team key',
        'private_key' => $otherKey['private'],
        'team_id' => $this->otherTeam->id,
        'is_git_related' => true,
    ]);

    $this->githubApp = githubAppWithSecrets($this->ownerTeam, $this->ownerPrivateKey, true);

    $project = Project::create([
        'name' => 'owner-project',
        'team_id' => $this->ownerTeam->id,
    ]);
    $environment = $project->environments()->where('name', 'production')->firstOrFail();
    $this->ownerApplicationName = 'owner-only-coolify-application';
    Application::create([
        'name' => $this->ownerApplicationName,
        'git_repository' => 'https://github.com/example/owner-repo',
        'git_branch' => 'main',
        'build_pack' => 'nixpacks',
        'ports_exposes' => '3000',
        'environment_id' => $environment->id,
        'source_id' => $this->githubApp->id,
        'source_type' => GithubApp::class,
    ]);
});

function actAsTeamMember(User $user, Team $team): void
{
    test()->actingAs($user);
    session(['currentTeam' => $team]);
    Cache::forget('team:'.$user->id);
}

function githubAppWithSecrets(Team $team, PrivateKey $privateKey, bool $systemWide): GithubApp
{
    return GithubApp::create([
        'name' => 'shared-system-github-app',
        'organization' => 'example-org',
        'api_url' => GITHUB_ORIGINAL_API_URL,
        'html_url' => 'https://github.com',
        'custom_user' => 'git',
        'custom_port' => 22,
        'app_id' => 424242,
        'installation_id' => 434343,
        'client_id' => 'placeholder-client-id',
        'client_secret' => GITHUB_CLIENT_SECRET_PLACEHOLDER,
        'webhook_secret' => GITHUB_WEBHOOK_SECRET_PLACEHOLDER,
        'private_key_id' => $privateKey->id,
        'team_id' => $team->id,
        'is_system_wide' => $systemWide,
        'is_public' => false,
    ]);
}

function openGithubSource(GithubApp $githubApp)
{
    return Livewire::withQueryParams(['github_app_uuid' => $githubApp->uuid])
        ->test(Change::class);
}

function fakeGithubHttp(): void
{
    Http::fake(function ($request) {
        $path = parse_url($request->url(), PHP_URL_PATH) ?? '';
        $date = gmdate('D, d M Y H:i:s').' GMT';

        if (str_ends_with($path, '/zen')) {
            return Http::response('Keep it logically awesome', 200, ['Date' => $date]);
        }

        if (str_contains($path, '/access_tokens')) {
            return Http::response(['token' => 'placeholder-installation-token'], 200, ['Date' => $date]);
        }

        if (str_ends_with($path, '/app')) {
            return Http::response([
                'slug' => 'shared-system-github-app',
                'permissions' => [
                    'contents' => 'read',
                    'metadata' => 'read',
                    'pull_requests' => 'write',
                ],
            ], 200, ['Date' => $date]);
        }

        return Http::response(['message' => 'unexpected'], 500, ['Date' => $date]);
    });
}

function expectStoredGithubAppUnchanged(GithubApp $githubApp, int $privateKeyId): void
{
    $fresh = $githubApp->fresh();

    expect($fresh)->not->toBeNull()
        ->and($fresh->api_url)->toBe(GITHUB_ORIGINAL_API_URL)
        ->and((int) $fresh->private_key_id)->toBe($privateKeyId)
        ->and($fresh->client_secret)->toBe(GITHUB_CLIENT_SECRET_PLACEHOLDER)
        ->and($fresh->webhook_secret)->toBe(GITHUB_WEBHOOK_SECRET_PLACEHOLDER)
        ->and((int) $fresh->app_id)->toBe(424242)
        ->and((int) $fresh->installation_id)->toBe(434343)
        ->and($fresh->is_system_wide)->toBeTrue();
}

test('the create form can mark a github app system-wide on a self-hosted instance', function () {
    expect(isCloud())->toBeFalse();

    actAsTeamMember($this->owner, $this->ownerTeam);

    Livewire::test(Create::class)
        ->set('name', 'form-created-system-app')
        ->set('is_system_wide', true)
        ->call('createGitHubApp');

    $created = GithubApp::where('name', 'form-created-system-app')->first();

    expect($created)->not->toBeNull()
        ->and($created->is_system_wide)->toBeTrue()
        ->and($created->team_id)->toBe($this->ownerTeam->id);
});

test('another teams owner cannot read a system-wide github app client secret or webhook secret', function () {
    actAsTeamMember($this->otherOwner, $this->otherTeam);

    $component = openGithubSource($this->githubApp);

    expect($component->get('clientSecret'))->not->toBe(GITHUB_CLIENT_SECRET_PLACEHOLDER)
        ->and($component->get('webhookSecret'))->not->toBe(GITHUB_WEBHOOK_SECRET_PLACEHOLDER)
        ->and($component->html())->not->toContain(GITHUB_CLIENT_SECRET_PLACEHOLDER)
        ->and($component->html())->not->toContain(GITHUB_WEBHOOK_SECRET_PLACEHOLDER)
        ->and($component->html())->not->toContain($this->ownerApplicationName);

    $response = $this->get(route('source.github.show', [
        'github_app_uuid' => $this->githubApp->uuid,
    ]));

    expect($response->getContent())->not->toContain(GITHUB_CLIENT_SECRET_PLACEHOLDER)
        ->and($response->getContent())->not->toContain(GITHUB_WEBHOOK_SECRET_PLACEHOLDER)
        ->and($response->getContent())->not->toContain($this->ownerApplicationName);
});

test('another teams owner cannot change a system-wide github app api url or private key', function () {
    actAsTeamMember($this->otherOwner, $this->otherTeam);

    $component = openGithubSource($this->githubApp);
    $component->set('apiUrl', GITHUB_ATTACKER_API_URL)
        ->set('privateKeyId', $this->otherPrivateKey->id)
        ->call('submit');

    expectStoredGithubAppUnchanged($this->githubApp, $this->ownerPrivateKey->id);

    openGithubSource($this->githubApp)
        ->set('apiUrl', GITHUB_ATTACKER_API_URL)
        ->set('privateKeyId', $this->otherPrivateKey->id)
        ->call('instantSave');

    expectStoredGithubAppUnchanged($this->githubApp, $this->ownerPrivateKey->id);
});

test('another teams owner cannot delete a system-wide github app', function () {
    $unused = githubAppWithSecrets($this->ownerTeam, $this->ownerPrivateKey, true);
    $unused->name = 'unused-system-github-app';
    $unused->save();

    actAsTeamMember($this->otherOwner, $this->otherTeam);

    openGithubSource($unused)->call('delete');

    expect($unused->fresh())->not->toBeNull();
    expect($this->ownerPrivateKey->fresh())->not->toBeNull();
});

test('another teams owner cannot replace a system-wide github app installation ids', function () {
    actAsTeamMember($this->otherOwner, $this->otherTeam);

    openGithubSource($this->githubApp)->call('createGithubAppManually');

    expectStoredGithubAppUnchanged($this->githubApp, $this->ownerPrivateKey->id);
});

test('another team cannot retarget later github app bearer token requests', function () {
    actAsTeamMember($this->otherOwner, $this->otherTeam);
    fakeGithubHttp();

    openGithubSource($this->githubApp)
        ->set('apiUrl', GITHUB_ATTACKER_API_URL)
        ->call('submit')
        ->call('instantSave')
        ->call('checkPermissions')
        ->call('updateGithubAppName');

    $this->githubApp->refresh();

    try {
        generateGithubInstallationToken($this->githubApp);
    } catch (Throwable $e) {
        // The token helper records the outbound request before it fails.
    }

    Http::assertNotSent(function ($request) {
        return str_contains($request->url(), 'attacker.example');
    });

    expectStoredGithubAppUnchanged($this->githubApp, $this->ownerPrivateKey->id);
});

test('an owning team member cannot read or change a system-wide github app', function () {
    actAsTeamMember($this->member, $this->ownerTeam);

    $component = openGithubSource($this->githubApp);

    expect($component->get('clientSecret'))->not->toBe(GITHUB_CLIENT_SECRET_PLACEHOLDER)
        ->and($component->get('webhookSecret'))->not->toBe(GITHUB_WEBHOOK_SECRET_PLACEHOLDER)
        ->and($component->html())->not->toContain(GITHUB_CLIENT_SECRET_PLACEHOLDER)
        ->and($component->html())->not->toContain(GITHUB_WEBHOOK_SECRET_PLACEHOLDER);
});

test('an owning team member cannot change a system-wide github app api url or private key', function () {
    actAsTeamMember($this->member, $this->ownerTeam);

    openGithubSource($this->githubApp)
        ->set('apiUrl', GITHUB_ATTACKER_API_URL)
        ->set('privateKeyId', $this->otherPrivateKey->id)
        ->call('submit')
        ->call('instantSave');

    expectStoredGithubAppUnchanged($this->githubApp, $this->ownerPrivateKey->id);
});

test('an owning team admin can view github app secrets and update the api url', function () {
    actAsTeamMember($this->owner, $this->ownerTeam);

    $component = openGithubSource($this->githubApp);

    expect($component->get('clientSecret'))->toBe(GITHUB_CLIENT_SECRET_PLACEHOLDER)
        ->and($component->get('webhookSecret'))->toBe(GITHUB_WEBHOOK_SECRET_PLACEHOLDER);

    $response = $this->get(route('source.github.show', [
        'github_app_uuid' => $this->githubApp->uuid,
    ]));

    $response->assertOk();
    expect($response->getContent())->toContain(GITHUB_CLIENT_SECRET_PLACEHOLDER)
        ->and($response->getContent())->toContain(GITHUB_WEBHOOK_SECRET_PLACEHOLDER);

    $component->set('apiUrl', 'https://ghe.example/api/v3')
        ->call('submit');

    expect($this->githubApp->fresh()->api_url)->toBe('https://ghe.example/api/v3');
});

test('installation token requests send a bearer token to the stored api url', function () {
    fakeGithubHttp();

    $token = generateGithubInstallationToken($this->githubApp->fresh());

    expect($token)->toBe('placeholder-installation-token');

    Http::assertSent(function ($request) {
        $authorization = $request->header('Authorization')[0] ?? '';

        return $request->url() === GITHUB_ORIGINAL_API_URL.'/app/installations/434343/access_tokens'
            && str_starts_with($authorization, 'Bearer ');
    });
});
