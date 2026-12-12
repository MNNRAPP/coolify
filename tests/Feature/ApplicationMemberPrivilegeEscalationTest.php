<?php

use App\Jobs\ApplicationDeploymentJob;
use App\Jobs\DeleteResourceJob;
use App\Livewire\Project\Application\General;
use App\Livewire\Project\Application\Heading;
use App\Livewire\Project\Shared\Danger;
use App\Livewire\Project\Shared\EnvironmentVariable\All as EnvironmentVariableAll;
use App\Livewire\Project\Shared\EnvironmentVariable\Show as EnvironmentVariableShow;
use App\Livewire\Project\Shared\ScheduledTask\Add as ScheduledTaskAdd;
use App\Models\Application;
use App\Models\ApplicationDeploymentQueue;
use App\Models\EnvironmentVariable;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\ScheduledTask;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::create([
        'id' => 0,
        'is_api_enabled' => true,
        'disable_two_step_confirmation' => false,
        'is_dns_validation_enabled' => false,
    ]);

    config(['app.maintenance.driver' => 'file']);
    app()->forgetInstance(\Illuminate\Contracts\Foundation\MaintenanceMode::class);
    test()->withoutVite();
});

function actAsOnTeam(User $user, Team $team): void
{
    test()->actingAs($user);
    Cache::forget('team:'.$user->id);
    session(['currentTeam' => $team]);
}

function makeUserOnTeam(Team $team, string $role): User
{
    $user = User::factory()->create([
        'password' => Hash::make('placeholder-password'),
    ]);
    $team->members()->attach($user->id, ['role' => $role]);

    return $user;
}

function makeApplication(Team $team): Application
{
    $project = Project::create([
        'name' => 'Project '.Str::lower(Str::random(8)),
        'team_id' => $team->id,
    ]);
    $environment = $project->environments()->firstOrFail();

    $key = new PrivateKey;
    $key->forceFill([
        'uuid' => (string) Str::uuid(),
        'name' => 'placeholder-key-'.Str::lower(Str::random(6)),
        'description' => 'placeholder',
        'private_key' => 'placeholder-private-key',
        'team_id' => $team->id,
    ]);
    $key->saveQuietly();

    $server = Server::create([
        'name' => 'server-'.Str::lower(Str::random(6)),
        'ip' => '203.0.113.'.random_int(1, 250),
        'port' => 22,
        'user' => 'root',
        'team_id' => $team->id,
        'private_key_id' => $key->id,
    ]);

    $destination = StandaloneDocker::where('server_id', $server->id)->firstOrFail();

    return Application::create([
        'name' => 'App '.Str::lower(Str::random(6)),
        'environment_id' => $environment->id,
        'destination_id' => $destination->id,
        'destination_type' => StandaloneDocker::class,
        'git_repository' => 'https://example.com/repo.git',
        'git_branch' => 'main',
        'build_pack' => 'nixpacks',
        'ports_exposes' => '3000',
        'static_image' => 'nginx:alpine',
        'base_directory' => '/',
        'fqdn' => 'https://app-'.Str::lower(Str::random(8)).'.example.test',
        'redirect' => 'both',
        'is_http_basic_auth_enabled' => false,
    ]);

    return $application->fresh(['settings', 'environment.project', 'destination.server']);
}

function saveScheduledTask(Application $application, string $command): void
{
    Livewire::test(ScheduledTaskAdd::class, [
        'id' => (string) $application->id,
        'type' => 'application',
        'containerNames' => collect(['web']),
    ])
        ->set('name', 'member-task')
        ->set('command', $command)
        ->set('frequency', '* * * * *')
        ->call('submit');
}

function apiTokenFor(User $user, Team $team): string
{
    actAsOnTeam($user, $team);
    $plainTextToken = $user->createToken('api-token', ['write'])->plainTextToken;
    auth()->logout();
    Cache::forget('team:'.$user->id);
    session()->flush();

    return $plainTextToken;
}

function runUpdateResourceMiddleware(Application $application): int
{
    $request = \Illuminate\Http\Request::create('/_tests/application/'.$application->uuid.'/update', 'GET');
    $request->setRouteResolver(function () use ($request, $application) {
        $route = new \Illuminate\Routing\Route(['GET'], '/_tests/application/{application_uuid}/update', fn () => response('updated', 200));
        $route->bind($request);
        $route->setParameter('application_uuid', $application->uuid);

        return $route;
    });

    $middleware = new \App\Http\Middleware\CanUpdateResource;

    try {
        $response = $middleware->handle($request, fn () => response('updated', 200));

        return $response->getStatusCode();
    } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
        return $exception->getStatusCode();
    }
}

function saveDeploymentCommands(Application $application, string $preCommand, string $postCommand): void
{
    Livewire::test(General::class, [
        'application' => $application,
    ])
        ->set('preDeploymentCommand', $preCommand)
        ->set('postDeploymentCommand', $postCommand)
        ->call('submit');
}

describe('team member application commands', function () {
    test('a member who accepted the default invitation cannot store a scheduled task command', function () {
        $team = Team::factory()->create();
        makeUserOnTeam($team, 'owner');
        $invitee = User::factory()->create([
            'password' => Hash::make('placeholder-password'),
        ]);
        $invitation = TeamInvitation::create([
            'uuid' => (string) Str::uuid(),
            'team_id' => $team->id,
            'email' => $invitee->email,
            'link' => '/invitations/placeholder',
        ]);

        expect($invitation->fresh()->role)->toBe('member');

        $invitee->teams()->update(['show_boarding' => false]);
        $this->actingAs($invitee);
        $this->get(route('team.invitation.accept', ['uuid' => $invitation->uuid]))
            ->assertRedirect(route('team.index'));

        $membership = $invitee->teams()->where('teams.id', $team->id)->first();
        expect($membership)->not->toBeNull();
        expect($membership->pivot->role)->toBe('member');

        $application = makeApplication($team);
        actAsOnTeam($invitee->fresh(), $team);

        saveScheduledTask($application, 'printf task-marker');

        expect(ScheduledTask::where('application_id', $application->id)->count())->toBe(0);
    });

    test('a team member cannot save pre- or post-deployment commands', function () {
        $team = Team::factory()->create();
        $member = makeUserOnTeam($team, 'member');
        $application = makeApplication($team);
        actAsOnTeam($member, $team);

        saveDeploymentCommands($application, 'printf pre-marker', 'printf post-marker');

        $application->refresh();
        expect($application->pre_deployment_command)->toBeNull();
        expect($application->post_deployment_command)->toBeNull();
    });

    test('an admin of the application team can save pre- and post-deployment commands', function () {
        $team = Team::factory()->create();
        $admin = makeUserOnTeam($team, 'admin');
        $application = makeApplication($team);
        actAsOnTeam($admin, $team);

        saveDeploymentCommands($application, 'printf pre-marker', 'printf post-marker');

        $application->refresh();
        expect($application->pre_deployment_command)->toBe('printf pre-marker');
        expect($application->post_deployment_command)->toBe('printf post-marker');
    });

    test('an owner of the application team can save a scheduled task command', function () {
        $team = Team::factory()->create();
        $owner = makeUserOnTeam($team, 'owner');
        $application = makeApplication($team);
        actAsOnTeam($owner, $team);

        saveScheduledTask($application, 'printf task-marker');

        $task = ScheduledTask::where('application_id', $application->id)->first();
        expect($task)->not->toBeNull();
        expect($task->command)->toBe('printf task-marker');
    });

    test('an admin of a different team cannot save a scheduled task on this application', function () {
        $team = Team::factory()->create();
        $otherTeam = Team::factory()->create();
        $otherAdmin = makeUserOnTeam($otherTeam, 'admin');
        $application = makeApplication($team);
        actAsOnTeam($otherAdmin, $otherTeam);

        expect($otherAdmin->isAdmin())->toBeTrue();
        expect($otherAdmin->teams->contains('id', $application->team()->id))->toBeFalse();

        saveScheduledTask($application, 'printf task-marker');

        expect(ScheduledTask::where('application_id', $application->id)->count())->toBe(0);
    });

    test('a team member cannot add an environment variable', function () {
        $team = Team::factory()->create();
        $member = makeUserOnTeam($team, 'member');
        $application = makeApplication($team);
        actAsOnTeam($member, $team);

        Livewire::test(EnvironmentVariableAll::class, [
            'resource' => $application,
        ])->call('submit', [
            'key' => 'MEMBER_MARKER',
            'value' => 'marker-value',
            'is_multiline' => false,
            'is_literal' => false,
            'is_runtime' => true,
            'is_buildtime' => true,
            'is_preview' => false,
        ]);

        expect(
            EnvironmentVariable::where('resourceable_id', $application->id)
                ->where('key', 'MEMBER_MARKER')
                ->exists()
        )->toBeFalse();
    });

    test('an admin of the application team can add an environment variable', function () {
        $team = Team::factory()->create();
        $admin = makeUserOnTeam($team, 'admin');
        $application = makeApplication($team);
        actAsOnTeam($admin, $team);

        Livewire::test(EnvironmentVariableAll::class, [
            'resource' => $application,
        ])->call('submit', [
            'key' => 'ADMIN_MARKER',
            'value' => 'marker-value',
            'is_multiline' => false,
            'is_literal' => false,
            'is_runtime' => true,
            'is_buildtime' => true,
            'is_preview' => false,
        ]);

        expect(
            EnvironmentVariable::where('resourceable_id', $application->id)
                ->where('key', 'ADMIN_MARKER')
                ->value('value')
        )->toBe('marker-value');
    });

    test('a team member cannot change an existing environment variable', function () {
        $team = Team::factory()->create();
        $member = makeUserOnTeam($team, 'member');
        $application = makeApplication($team);
        $variable = EnvironmentVariable::create([
            'key' => 'EXISTING_MARKER',
            'value' => 'original-value',
            'is_multiline' => false,
            'is_literal' => false,
            'is_shown_once' => false,
            'is_runtime' => true,
            'is_buildtime' => true,
            'is_preview' => false,
            'is_required' => false,
            'resourceable_id' => $application->id,
            'resourceable_type' => Application::class,
        ]);
        actAsOnTeam($member, $team);

        Livewire::test(EnvironmentVariableShow::class, [
            'env' => $variable,
            'type' => 'application',
        ])
            ->set('value', 'changed-by-member')
            ->call('submit');

        expect($variable->fresh()->value)->toBe('original-value');
    });

    test('an admin of another team cannot change this application environment variable', function () {
        $team = Team::factory()->create();
        $otherTeam = Team::factory()->create();
        $otherAdmin = makeUserOnTeam($otherTeam, 'admin');
        $application = makeApplication($team);
        $variable = EnvironmentVariable::create([
            'key' => 'EXISTING_MARKER',
            'value' => 'original-value',
            'is_multiline' => false,
            'is_literal' => false,
            'is_shown_once' => false,
            'is_runtime' => true,
            'is_buildtime' => true,
            'is_preview' => false,
            'is_required' => false,
            'resourceable_id' => $application->id,
            'resourceable_type' => Application::class,
        ]);
        actAsOnTeam($otherAdmin, $otherTeam);

        Livewire::test(EnvironmentVariableShow::class, [
            'env' => $variable,
            'type' => 'application',
        ])
            ->set('value', 'changed-by-other-admin')
            ->call('submit');

        expect($variable->fresh()->value)->toBe('original-value');
    });
});

describe('team member application deletion', function () {
    test('a team member who confirms their password cannot delete the application', function () {
        $team = Team::factory()->create();
        $member = makeUserOnTeam($team, 'member');
        $application = makeApplication($team);
        $project = $application->environment->project;
        actAsOnTeam($member, $team);
        Bus::fake([DeleteResourceJob::class]);

        Livewire::test(Danger::class, [
            'resource' => $application,
        ])
            ->set('projectUuid', $project->uuid)
            ->set('environmentUuid', $application->environment->uuid)
            ->call('delete', 'placeholder-password');

        expect(Application::withTrashed()->find($application->id)->trashed())->toBeFalse();
        Bus::assertNotDispatched(DeleteResourceJob::class);
    });

    test('an admin of the application team can delete the application after confirming their password', function () {
        $team = Team::factory()->create();
        $admin = makeUserOnTeam($team, 'admin');
        $application = makeApplication($team);
        $project = $application->environment->project;
        actAsOnTeam($admin, $team);
        Bus::fake([DeleteResourceJob::class]);

        Livewire::test(Danger::class, [
            'resource' => $application,
        ])
            ->set('projectUuid', $project->uuid)
            ->set('environmentUuid', $application->environment->uuid)
            ->call('delete', 'placeholder-password');

        expect(Application::withTrashed()->find($application->id)->trashed())->toBeTrue();
        Bus::assertDispatched(DeleteResourceJob::class, function (DeleteResourceJob $job) use ($application) {
            return $job->resource->is($application);
        });
    });

    test('an admin of a different team cannot delete this application', function () {
        $team = Team::factory()->create();
        $otherTeam = Team::factory()->create();
        $otherAdmin = makeUserOnTeam($otherTeam, 'admin');
        $application = makeApplication($team);
        $project = $application->environment->project;
        actAsOnTeam($otherAdmin, $otherTeam);
        Bus::fake([DeleteResourceJob::class]);

        Livewire::test(Danger::class, [
            'resource' => $application,
        ])
            ->set('projectUuid', $project->uuid)
            ->set('environmentUuid', $application->environment->uuid)
            ->call('delete', 'placeholder-password');

        expect(Application::withTrashed()->find($application->id)->trashed())->toBeFalse();
        Bus::assertNotDispatched(DeleteResourceJob::class);
    });
});

describe('deployment by role', function () {
    test('a team member can queue a deployment of the application', function () {
        $team = Team::factory()->create();
        $member = makeUserOnTeam($team, 'member');
        $application = makeApplication($team);
        actAsOnTeam($member, $team);
        Bus::fake([ApplicationDeploymentJob::class]);

        Livewire::test(Heading::class, [
            'application' => $application,
        ])->call('deploy');

        expect(ApplicationDeploymentQueue::where('application_id', $application->id)->count())->toBe(1);
    });

    test('a user who is not on the application team cannot queue a deployment', function () {
        $team = Team::factory()->create();
        $otherTeam = Team::factory()->create();
        $otherAdmin = makeUserOnTeam($otherTeam, 'admin');
        $application = makeApplication($team);
        actAsOnTeam($otherAdmin, $otherTeam);
        Bus::fake([ApplicationDeploymentJob::class]);

        Livewire::test(Heading::class, [
            'application' => $application,
        ])->call('deploy');

        expect(ApplicationDeploymentQueue::where('application_id', $application->id)->count())->toBe(0);
        Bus::assertNotDispatched(ApplicationDeploymentJob::class);
    });
});

describe('application api and update middleware', function () {
    test('a team member api token cannot patch deployment commands', function () {
        $team = Team::factory()->create();
        $member = makeUserOnTeam($team, 'member');
        $application = makeApplication($team);
        $token = apiTokenFor($member, $team);

        $this->withToken($token)
            ->patchJson('/api/v1/applications/'.$application->uuid, [
                'post_deployment_command' => 'printf post-marker',
                'pre_deployment_command' => 'printf pre-marker',
            ])
            ->assertForbidden();

        $application->refresh();
        expect($application->post_deployment_command)->toBeNull();
        expect($application->pre_deployment_command)->toBeNull();
    });

    test('an admin api token can patch deployment commands for that team', function () {
        $team = Team::factory()->create();
        $admin = makeUserOnTeam($team, 'admin');
        $application = makeApplication($team);
        $token = apiTokenFor($admin, $team);

        $this->withToken($token)
            ->patchJson('/api/v1/applications/'.$application->uuid, [
                'post_deployment_command' => 'printf post-marker',
                'pre_deployment_command' => 'printf pre-marker',
            ])
            ->assertSuccessful();

        $application->refresh();
        expect($application->post_deployment_command)->toBe('printf post-marker');
        expect($application->pre_deployment_command)->toBe('printf pre-marker');
    });

    test('a team member api token cannot queue application deletion', function () {
        $team = Team::factory()->create();
        $member = makeUserOnTeam($team, 'member');
        $application = makeApplication($team);
        $token = apiTokenFor($member, $team);
        Bus::fake([DeleteResourceJob::class]);

        $this->withToken($token)
            ->deleteJson('/api/v1/applications/'.$application->uuid)
            ->assertForbidden();

        Bus::assertNotDispatched(DeleteResourceJob::class);
        expect(Application::find($application->id))->not->toBeNull();
    });

    test('the update-resource middleware denies a member for the application in the route', function () {
        $team = Team::factory()->create();
        $member = makeUserOnTeam($team, 'member');
        $application = makeApplication($team);
        actAsOnTeam($member, $team);

        expect(runUpdateResourceMiddleware($application))->toBe(403);
    });

    test('the update-resource middleware allows an admin of that application team', function () {
        $team = Team::factory()->create();
        $admin = makeUserOnTeam($team, 'admin');
        $application = makeApplication($team);
        actAsOnTeam($admin, $team);

        expect(runUpdateResourceMiddleware($application))->toBe(200);
    });

    test('the update-resource middleware denies an admin of a different team for this application', function () {
        $team = Team::factory()->create();
        $otherTeam = Team::factory()->create();
        $otherAdmin = makeUserOnTeam($otherTeam, 'admin');
        $application = makeApplication($team);
        actAsOnTeam($otherAdmin, $otherTeam);

        expect(runUpdateResourceMiddleware($application))->toBe(403);
    });
});

describe('application policy abilities', function () {
    test('a team member cannot force-delete, manage deployments, create applications, or clean the deployment queue', function () {
        $team = Team::factory()->create();
        $member = makeUserOnTeam($team, 'member');
        $application = makeApplication($team);
        actAsOnTeam($member, $team);

        expect($member->can('forceDelete', $application))->toBeFalse();
        expect($member->can('manageDeployments', $application))->toBeFalse();
        expect($member->can('create', Application::class))->toBeFalse();
        expect($member->can('cleanupDeploymentQueue', Application::class))->toBeFalse();
        expect($member->can('update', $application))->toBeFalse();
        expect($member->can('delete', $application))->toBeFalse();
        expect($member->can('manageEnvironment', $application))->toBeFalse();
    });

    test('an admin of the application team can force-delete, manage deployments, create, and clean the queue', function () {
        $team = Team::factory()->create();
        $admin = makeUserOnTeam($team, 'admin');
        $application = makeApplication($team);
        actAsOnTeam($admin, $team);

        expect($admin->can('forceDelete', $application))->toBeTrue();
        expect($admin->can('manageDeployments', $application))->toBeTrue();
        expect($admin->can('create', Application::class))->toBeTrue();
        expect($admin->can('cleanupDeploymentQueue', Application::class))->toBeTrue();
        expect($admin->can('update', $application))->toBeTrue();
        expect($admin->can('delete', $application))->toBeTrue();
        expect($admin->can('manageEnvironment', $application))->toBeTrue();
    });

    test('an admin of a different team cannot force-delete or manage deployments of this application', function () {
        $team = Team::factory()->create();
        $otherTeam = Team::factory()->create();
        $otherAdmin = makeUserOnTeam($otherTeam, 'admin');
        $application = makeApplication($team);
        actAsOnTeam($otherAdmin, $otherTeam);

        expect($otherAdmin->can('forceDelete', $application))->toBeFalse();
        expect($otherAdmin->can('manageDeployments', $application))->toBeFalse();
        expect($otherAdmin->can('update', $application))->toBeFalse();
        expect($otherAdmin->can('delete', $application))->toBeFalse();
        expect($otherAdmin->can('manageEnvironment', $application))->toBeFalse();
    });
});

describe('application page reachability', function () {
    test('a team member can open the application configuration page', function () {
        $team = Team::factory()->create();
        $member = makeUserOnTeam($team, 'member');
        $application = makeApplication($team);
        actAsOnTeam($member, $team);

        $this->get(route('project.application.configuration', [
            'project_uuid' => $application->environment->project->uuid,
            'environment_uuid' => $application->environment->uuid,
            'application_uuid' => $application->uuid,
        ]))->assertOk();
    });

    test('a user on another team cannot open this application configuration page', function () {
        $team = Team::factory()->create();
        $otherTeam = Team::factory()->create();
        $otherAdmin = makeUserOnTeam($otherTeam, 'admin');
        $application = makeApplication($team);
        actAsOnTeam($otherAdmin, $otherTeam);

        $this->get(route('project.application.configuration', [
            'project_uuid' => $application->environment->project->uuid,
            'environment_uuid' => $application->environment->uuid,
            'application_uuid' => $application->uuid,
        ]))->assertNotFound();
    });
});
