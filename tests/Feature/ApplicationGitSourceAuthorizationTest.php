<?php

use App\Livewire\Project\Application\Source;
use App\Livewire\Project\New\GithubPrivateRepository;
use App\Models\Application;
use App\Models\GithubApp;
use App\Models\GitlabApp;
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

const GIT_SOURCE_TOKEN_PLACEHOLDER = 'installation-token-placeholder';

beforeEach(function () {
    $this->victimTeam = Team::factory()->create();
    $this->attackerTeam = Team::factory()->create();
    $this->attacker = User::factory()->create();
    $this->attackerTeam->members()->attach($this->attacker->id, ['role' => 'owner']);

    $this->actingAs($this->attacker);
    session(['currentTeam' => $this->attackerTeam]);
    Cache::forget('team:'.$this->attacker->id);

    $settings = new InstanceSettings;
    $settings->forceFill(['id' => 0])->save();

    $project = Project::create([
        'name' => 'Attacker project',
        'team_id' => $this->attackerTeam->id,
    ]);
    $environment = $project->environments()->first();

    $this->application = Application::create([
        'name' => 'Attacker application',
        'git_repository' => 'attacker/public-app',
        'git_branch' => 'main',
        'git_commit_sha' => 'HEAD',
        'build_pack' => 'nixpacks',
        'ports_exposes' => '3000',
        'environment_id' => $environment->id,
    ]);

    fakeGithubInstallationHttp();
});

test('another teams github app cannot be selected and its installation token is not embedded in clone commands', function () {
    $victimApp = createPrivateGithubApp($this->victimTeam, 'Victim GitHub App', 71001);

    Livewire::test(Source::class, ['application' => $this->application])
        ->call('changeSource', $victimApp->id, GithubApp::class)
        ->set('gitRepository', 'victim-org/private-repo')
        ->set('gitBranch', 'main')
        ->call('submit');

    $stored = Application::findOrFail($this->application->id);
    $import = $stored->generateGitImportCommands(deployment_uuid: 'deployment-under-test', pull_request_id: 0);
    $remote = $stored->generateGitLsRemoteCommands(deployment_uuid: 'deployment-under-test');

    expect($import['commands'])->not->toContain('x-access-token')
        ->and($import['fullRepoUrl'])->not->toContain('x-access-token')
        ->and($import['commands'])->not->toContain(GIT_SOURCE_TOKEN_PLACEHOLDER)
        ->and($import['fullRepoUrl'])->not->toContain(GIT_SOURCE_TOKEN_PLACEHOLDER)
        ->and($remote['commands'])->not->toContain('x-access-token')
        ->and($remote['fullRepoUrl'])->not->toContain('x-access-token')
        ->and($remote['commands'])->not->toContain(GIT_SOURCE_TOKEN_PLACEHOLDER)
        ->and($remote['fullRepoUrl'])->not->toContain(GIT_SOURCE_TOKEN_PLACEHOLDER);

    expect($stored->source_id)->not->toBe($victimApp->id);
    expect($stored->source?->team_id)->not->toBe($this->victimTeam->id);

    Http::assertNotSent(function ($request) use ($victimApp) {
        return str_contains($request->url(), '/app/installations/'.$victimApp->installation_id.'/access_tokens');
    });
});

test('another teams gitlab app cannot be selected even when its id matches a github app on the current team', function () {
    $ownApp = createPrivateGithubApp($this->attackerTeam, 'Attacker GitHub App', 71011);
    $victimGitlab = createGitlabApp($this->victimTeam, 'Victim GitLab App', $ownApp->id);

    try {
        Livewire::test(Source::class, ['application' => $this->application])
            ->call('changeSource', $victimGitlab->id, GitlabApp::class);
    } catch (\Throwable $e) {
        // Rendering the stolen source can fail after it has already been saved.
        // The assertion below still requires that the other team's app was not kept.
    }

    $stored = Application::findOrFail($this->application->id);
    $pointsAtVictimGitlab = $stored->source instanceof GitlabApp
        && (int) $stored->source->id === (int) $victimGitlab->id
        && (int) $stored->source->team_id === (int) $this->victimTeam->id;

    expect($pointsAtVictimGitlab)->toBeFalse();
});

test('loading repositories does not mint an installation token for another teams github app', function () {
    $victimApp = createPrivateGithubApp($this->victimTeam, 'Victim GitHub App', 71021);

    $component = Livewire::test(GithubPrivateRepository::class);
    try {
        $component->call('loadRepositories', $victimApp->id);
    } catch (\Throwable $e) {
        // A refusal may surface as an exception. The assertions below still
        // require that no installation token was minted for the other team.
    }

    Http::assertNotSent(function ($request) use ($victimApp) {
        return str_contains($request->url(), '/app/installations/'.$victimApp->installation_id.'/access_tokens');
    });

    $selected = null;
    try {
        $selected = $component->get('github_app');
    } catch (\Throwable $e) {
        $selected = null;
    }
    if ($selected instanceof GithubApp) {
        expect((int) $selected->team_id)->toBe((int) $this->attackerTeam->id);
        expect((int) $selected->id)->not->toBe((int) $victimApp->id);
    }
});

test('a github app owned by the current team can be selected and used for clone commands', function () {
    $ownApp = createPrivateGithubApp($this->attackerTeam, 'Attacker GitHub App', 71031);

    Livewire::test(Source::class, ['application' => $this->application])
        ->call('changeSource', $ownApp->id, GithubApp::class)
        ->set('gitRepository', 'attacker-org/own-repo')
        ->set('gitBranch', 'main')
        ->call('submit');

    $stored = Application::findOrFail($this->application->id);

    expect($stored->source_id)->toBe($ownApp->id);
    expect($stored->source)->toBeInstanceOf(GithubApp::class);
    expect((int) $stored->source->team_id)->toBe((int) $this->attackerTeam->id);

    $import = $stored->generateGitImportCommands(deployment_uuid: 'deployment-under-test', pull_request_id: 0);

    expect($import['commands'])->toContain('x-access-token')
        ->and($import['fullRepoUrl'])->toContain(GIT_SOURCE_TOKEN_PLACEHOLDER);

    Http::assertSent(function ($request) use ($ownApp) {
        return str_contains($request->url(), '/app/installations/'.$ownApp->installation_id.'/access_tokens');
    });
});

function fakeGithubInstallationHttp(): void
{
    Http::fake(function ($request) {
        $url = $request->url();
        $date = now()->utc()->format('D, d M Y H:i:s').' GMT';

        if (str_ends_with(rtrim($url, '/'), '/zen')) {
            return Http::response('Keep it logically awesome.', 200, ['Date' => $date]);
        }

        if (str_contains($url, '/access_tokens')) {
            return Http::response(['token' => GIT_SOURCE_TOKEN_PLACEHOLDER], 201, ['Date' => $date]);
        }

        if (str_contains($url, '/repos/')) {
            return Http::response([
                'id' => 515151,
                'full_name' => 'victim-org/private-repo',
            ], 200, [
                'Date' => $date,
                'X-RateLimit-Remaining' => '4000',
                'X-RateLimit-Reset' => (string) now()->addHour()->timestamp,
            ]);
        }

        return Http::response(['message' => 'unhandled test request'], 404, ['Date' => $date]);
    });
}

function createPrivateGithubApp(Team $team, string $name, int $installationId): GithubApp
{
    $key = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    openssl_pkey_export($key, $pem);

    $privateKey = PrivateKey::create([
        'name' => $name.' key',
        'description' => 'test key',
        'private_key' => $pem,
        'is_git_related' => true,
        'team_id' => $team->id,
    ]);

    return GithubApp::create([
        'name' => $name,
        'api_url' => 'https://git-source.test/api',
        'html_url' => 'https://git-source.test',
        'custom_user' => 'git',
        'custom_port' => 22,
        'app_id' => 80000 + $installationId,
        'installation_id' => $installationId,
        'is_public' => false,
        'is_system_wide' => false,
        'private_key_id' => $privateKey->id,
        'team_id' => $team->id,
    ]);
}

function createGitlabApp(Team $team, string $name, ?int $id = null): GitlabApp
{
    $app = new GitlabApp;
    $attributes = [
        'name' => $name,
        'api_url' => 'https://gitlab-source.test/api/v4',
        'html_url' => 'https://gitlab-source.test',
        'custom_user' => 'git',
        'custom_port' => 22,
        'is_public' => false,
        'is_system_wide' => false,
        'team_id' => $team->id,
    ];
    if ($id !== null) {
        $attributes['id'] = $id;
    }
    $app->forceFill($attributes)->save();

    return $app;
}
