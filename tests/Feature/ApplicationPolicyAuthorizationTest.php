<?php

use App\Jobs\ApplicationDeploymentJob;
use App\Jobs\DeleteResourceJob;
use App\Livewire\Project\Application\General;
use App\Livewire\Project\Application\Heading;
use App\Livewire\Project\Shared\Danger;
use App\Livewire\Project\Shared\EnvironmentVariable\All as EnvironmentVariables;
use App\Models\Application;
use App\Models\ApplicationDeploymentQueue;
use App\Models\EnvironmentVariable;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\CacheBasedMaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['app.maintenance.store' => 'array', 'cache.default' => 'array']);
    $this->app->instance(
        \Illuminate\Contracts\Foundation\MaintenanceMode::class,
        new CacheBasedMaintenanceMode($this->app->make('cache'), 'array', 'illuminate:foundation:down')
    );

    InstanceSettings::query()->updateOrCreate(
        ['id' => 0],
        [
            'is_api_enabled' => true,
            'disable_two_step_confirmation' => true,
        ]
    );

    $this->team = Team::factory()->create();

    $this->owner = User::factory()->create();
    $this->admin = User::factory()->create();
    $this->member = User::factory()->create();
    $this->member->forceFill(['password' => null])->save();

    $this->team->members()->attach($this->owner->id, ['role' => 'owner']);
    $this->team->members()->attach($this->admin->id, ['role' => 'admin']);
    $this->team->members()->attach($this->member->id, ['role' => 'member']);

    $this->server = Server::factory()->create([
        'team_id' => $this->team->id,
        'ip' => '203.0.113.10',
    ]);
    $this->destination = $this->server->destinations()->first();

    $this->project = Project::create([
        'name' => 'Shared project',
        'team_id' => $this->team->id,
    ]);
    $this->environment = $this->project->environments()->first();

    $this->application = makeTeamApplication($this->environment, $this->destination, 'Kept application');
    $this->otherApplication = makeTeamApplication($this->environment, $this->destination, 'Other application');
});

function makeTeamApplication($environment, $destination, string $name): Application
{
    return Application::create([
        'name' => $name,
        'environment_id' => $environment->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'git_repository' => 'https://example.com/app.git',
        'git_branch' => 'main',
        'build_pack' => 'nixpacks',
        'ports_exposes' => '3000',
        'static_image' => 'nginx:alpine',
        'base_directory' => '/',
        'redirect' => 'both',
        'is_http_basic_auth_enabled' => false,
        'start_command' => 'original-start',
        'build_command' => 'original-build',
        'post_deployment_command' => 'original-post',
        'docker_compose_custom_start_command' => 'original-compose-start',
        'docker_compose_custom_build_command' => 'original-compose-build',
    ]);
}

function actAsTeamUser(User $user, Team $team): void
{
    test()->actingAs($user);
    session(['currentTeam' => $team]);
    cache()->forget('team:'.$user->id);
}

function memberCommandMarker(): string
{
    return 'member-supplied-command';
}

function assertApplicationCommandsUnchanged(Application $application): void
{
    $application->refresh();

    expect($application->start_command)->toBe('original-start')
        ->and($application->build_command)->toBe('original-build')
        ->and($application->post_deployment_command)->toBe('original-post')
        ->and($application->docker_compose_custom_start_command)->toBe('original-compose-start')
        ->and($application->docker_compose_custom_build_command)->toBe('original-compose-build');
}

describe('team member application updates', function () {
    test('a team member cannot save build, start, or post-deploy commands', function () {
        actAsTeamUser($this->member, $this->team);

        $marker = memberCommandMarker();

        Livewire::test(General::class, ['application' => $this->application])
            ->set('startCommand', $marker)
            ->set('buildCommand', $marker)
            ->set('postDeploymentCommand', $marker)
            ->set('dockerComposeCustomStartCommand', $marker)
            ->set('dockerComposeCustomBuildCommand', $marker)
            ->call('submit')
            ->assertDispatched('error', function (string $name, array $params) {
                $message = (string) ($params[0] ?? '');

                return str_contains($message, 'As a member, you cannot update this application.')
                    && str_contains($message, 'You need at least admin or owner permissions.');
            });

        assertApplicationCommandsUnchanged($this->application);
        assertApplicationCommandsUnchanged($this->otherApplication);
    });

    test('a team member deploy runs the stored commands, not a command the member tried to save', function () {
        Queue::fake();
        actAsTeamUser($this->member, $this->team);

        $marker = memberCommandMarker();

        Livewire::test(General::class, ['application' => $this->application])
            ->set('startCommand', $marker)
            ->set('buildCommand', $marker)
            ->set('postDeploymentCommand', $marker)
            ->call('submit');

        assertApplicationCommandsUnchanged($this->application);

        Livewire::test(Heading::class, ['application' => $this->application->fresh()])
            ->call('deploy');

        assertApplicationCommandsUnchanged($this->application);

        $queued = ApplicationDeploymentQueue::query()->get();
        expect($queued)->not->toBeEmpty();

        foreach ($queued as $deployment) {
            expect((int) $deployment->application_id)->toBe($this->application->id);
            expect($deployment->application->start_command)->toBe('original-start')
                ->and($deployment->application->build_command)->toBe('original-build')
                ->and($deployment->application->post_deployment_command)->toBe('original-post')
                ->and($deployment->application->start_command)->not->toBe($marker);
        }

        Queue::assertPushed(ApplicationDeploymentJob::class, function (ApplicationDeploymentJob $job) use ($queued) {
            return $queued->pluck('id')->contains($job->application_deployment_queue_id);
        });
        Queue::assertNotPushed(ApplicationDeploymentJob::class, function (ApplicationDeploymentJob $job) {
            $deployment = ApplicationDeploymentQueue::find($job->application_deployment_queue_id);

            return $deployment !== null && (int) $deployment->application_id !== $this->application->id;
        });
    });

    test('an admin can save a start command and a member still cannot overwrite it', function () {
        actAsTeamUser($this->admin, $this->team);

        Livewire::test(General::class, ['application' => $this->application])
            ->set('startCommand', 'admin-start')
            ->call('submit');

        expect($this->application->fresh()->start_command)->toBe('admin-start');
        assertApplicationCommandsUnchanged($this->otherApplication);

        actAsTeamUser($this->member, $this->team);

        Livewire::test(General::class, ['application' => $this->application->fresh()])
            ->set('startCommand', memberCommandMarker())
            ->call('submit');

        expect($this->application->fresh()->start_command)->toBe('admin-start');
        assertApplicationCommandsUnchanged($this->otherApplication);
    });

    test('an owner can save a build command on the application they own', function () {
        actAsTeamUser($this->owner, $this->team);

        Livewire::test(General::class, ['application' => $this->application])
            ->set('buildCommand', 'owner-build')
            ->call('submit');

        expect($this->application->fresh()->build_command)->toBe('owner-build');
        expect($this->otherApplication->fresh()->build_command)->toBe('original-build');
    });
});

describe('team member application deletion', function () {
    test('a team member cannot delete an application', function () {
        Queue::fake();
        actAsTeamUser($this->member, $this->team);

        Livewire::test(Danger::class, ['resource' => $this->application])
            ->call('delete', null);

        $kept = Application::withTrashed()->find($this->application->id);
        $other = Application::withTrashed()->find($this->otherApplication->id);

        expect($kept)->not->toBeNull()
            ->and($kept->trashed())->toBeFalse()
            ->and($other)->not->toBeNull()
            ->and($other->trashed())->toBeFalse();

        Queue::assertNotPushed(DeleteResourceJob::class);
    });

    test('an admin can delete the application that was authorized', function () {
        Queue::fake();
        actAsTeamUser($this->admin, $this->team);

        Livewire::test(Danger::class, ['resource' => $this->application])
            ->call('delete', null);

        expect(Application::withTrashed()->find($this->application->id)?->trashed())->toBeTrue();
        expect(Application::withTrashed()->find($this->otherApplication->id)?->trashed())->toBeFalse();

        Queue::assertPushed(DeleteResourceJob::class, function (DeleteResourceJob $job) {
            return $job->resource->is($this->application);
        });
    });
});

describe('application api authorization', function () {
    test('a team member write token cannot update commands or delete the application', function () {
        Queue::fake();
        session(['currentTeam' => $this->team]);
        $token = $this->member->createToken('member-write', ['write']);

        $update = $this->withToken($token->plainTextToken)->patchJson(
            '/api/v1/applications/'.$this->application->uuid,
            [
                'start_command' => memberCommandMarker(),
                'build_command' => memberCommandMarker(),
                'post_deployment_command' => memberCommandMarker(),
                'docker_compose_custom_start_command' => memberCommandMarker(),
                'docker_compose_custom_build_command' => memberCommandMarker(),
            ]
        );

        $update->assertForbidden();
        expect($update->json('message'))->not->toBe('API is disabled.');
        assertApplicationCommandsUnchanged($this->application);
        assertApplicationCommandsUnchanged($this->otherApplication);

        $delete = $this->withToken($token->plainTextToken)->deleteJson(
            '/api/v1/applications/'.$this->application->uuid
        );

        $delete->assertForbidden();
        expect(Application::withTrashed()->find($this->application->id)?->trashed())->toBeFalse();
        expect(Application::withTrashed()->find($this->otherApplication->id)?->trashed())->toBeFalse();
        Queue::assertNotPushed(DeleteResourceJob::class);
    });

    test('an admin write token can update the start command of the team application', function () {
        session(['currentTeam' => $this->team]);
        $token = $this->admin->createToken('admin-write', ['write']);

        $update = $this->withToken($token->plainTextToken)->patchJson(
            '/api/v1/applications/'.$this->application->uuid,
            ['start_command' => 'admin-api-start']
        );

        $update->assertSuccessful();
        expect($this->application->fresh()->start_command)->toBe('admin-api-start');
        expect($this->otherApplication->fresh()->start_command)->toBe('original-start');
    });

    test('a team member cannot create an application', function () {
        session(['currentTeam' => $this->team]);
        $token = $this->member->createToken('member-write', ['write']);
        $before = Application::count();

        $response = $this->withToken($token->plainTextToken)->postJson(
            '/api/v1/applications/public',
            [
                'name' => 'Member created',
                'project_uuid' => $this->project->uuid,
                'server_uuid' => $this->server->uuid,
                'git_repository' => 'https://example.com/new.git',
                'git_branch' => 'main',
                'build_pack' => 'nixpacks',
                'ports_exposes' => '3000',
            ]
        );

        $response->assertForbidden();
        expect(Application::count())->toBe($before);
    });
});

describe('application environment management', function () {
    test('a team member cannot add an environment variable to an application', function () {
        actAsTeamUser($this->member, $this->team);

        Livewire::test(EnvironmentVariables::class, ['resource' => $this->application])
            ->call('submit', [
                'key' => 'MEMBER_SUPPLIED',
                'value' => 'marker',
            ]);

        expect(
            EnvironmentVariable::query()->where('key', 'MEMBER_SUPPLIED')->exists()
        )->toBeFalse();
    });

    test('an admin can add an environment variable to the application on their team', function () {
        actAsTeamUser($this->admin, $this->team);

        Livewire::test(EnvironmentVariables::class, ['resource' => $this->application])
            ->call('submit', [
                'key' => 'ADMIN_SUPPLIED',
                'value' => 'marker',
            ]);

        expect(
            EnvironmentVariable::query()
                ->where('key', 'ADMIN_SUPPLIED')
                ->where('resourceable_id', $this->application->id)
                ->where('resourceable_type', Application::class)
                ->exists()
        )->toBeTrue();

        expect(
            EnvironmentVariable::query()
                ->where('key', 'ADMIN_SUPPLIED')
                ->where('resourceable_id', $this->otherApplication->id)
                ->exists()
        )->toBeFalse();
    });
});
