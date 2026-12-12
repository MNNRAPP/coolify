<?php

/**
 * A team member must not change a service's compose file, scheduled-task
 * command, environment variables, or delete the service. These tests fail
 * while those actions are allowed for every signed-in user.
 */

use App\Jobs\DeleteResourceJob;
use App\Livewire\Project\Service\Database as ServiceDatabaseComponent;
use App\Livewire\Project\Service\EditCompose;
use App\Livewire\Project\Service\ServiceApplicationView;
use App\Livewire\Project\Service\StackForm;
use App\Livewire\Project\Shared\Danger;
use App\Livewire\Project\Shared\EnvironmentVariable\All as EnvironmentVariableAll;
use App\Livewire\Project\Shared\ScheduledTask\Add as ScheduledTaskAdd;
use App\Livewire\Project\Shared\ScheduledTask\Show as ScheduledTaskShow;
use App\Models\EnvironmentVariable;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\ScheduledTask;
use App\Models\Server;
use App\Models\ServerSetting;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\ServiceDatabase;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

const ORIGINAL_COMPOSE = "services:\n  web:\n    image: nginx:1.27\n";
const MEMBER_COMPOSE = "services:\n  web:\n    image: nginx:member-marker\n";

function actAsTeamMember(User $user, Team $team): void
{
    test()->actingAs($user);
    session(['currentTeam' => $team]);
    Cache::forget('team:'.$user->id);
}

function bearerFor(User $user, Team $team): string
{
    actAsTeamMember($user, $team);
    $plain = $user->createToken('api-token', ['*'])->plainTextToken;
    auth()->logout();

    return $plain;
}

function makeDestination(Team $team, string $ip): array
{
    $key = new PrivateKey;
    $key->forceFill([
        'uuid' => (string) new Cuid2,
        'name' => 'placeholder key',
        'private_key' => 'placeholder',
        'team_id' => $team->id,
        'is_git_related' => false,
    ]);
    $key->saveQuietly();

    $server = new Server;
    $server->forceFill([
        'uuid' => (string) new Cuid2,
        'name' => 'server-'.$ip,
        'ip' => $ip,
        'user' => 'root',
        'port' => 22,
        'team_id' => $team->id,
        'private_key_id' => $key->id,
    ]);
    $server->saveQuietly();
    ServerSetting::create([
        'server_id' => $server->id,
    ]);

    $destination = new StandaloneDocker;
    $destination->forceFill([
        'uuid' => (string) new Cuid2,
        'name' => 'coolify',
        'network' => 'coolify',
        'server_id' => $server->id,
    ]);
    $destination->saveQuietly();

    return [$server, $destination];
}

function makeService(Team $team, string $ip, string $compose = ORIGINAL_COMPOSE): Service
{
    [$server, $destination] = makeDestination($team, $ip);

    $project = Project::create([
        'name' => 'Project '.$ip,
        'team_id' => $team->id,
    ]);
    $environment = $project->environments()->first();

    return Service::create([
        'name' => 'web-service',
        'environment_id' => $environment->id,
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'docker_compose_raw' => $compose,
        'docker_compose' => $compose,
        'connect_to_docker_network' => false,
    ]);
}

beforeEach(function () {
    config([
        'constants.ssh.command_timeout' => 1,
        'constants.ssh.max_retries' => 1,
    ]);

    InstanceSettings::updateOrCreate(['id' => 0], [
        'id' => 0,
        'is_registration_enabled' => true,
        'is_api_enabled' => true,
    ]);

    $this->team = Team::factory()->create(['name' => 'Service Team']);
    $this->otherTeam = Team::factory()->create(['name' => 'Other Team']);

    $this->owner = User::find(User::factory()->create()->id);
    $this->admin = User::find(User::factory()->create()->id);
    $this->member = User::find(User::factory()->create()->id);
    $this->outsider = User::find(User::factory()->create()->id);

    foreach ([$this->owner, $this->admin, $this->member, $this->outsider] as $user) {
        $user->forceFill(['password' => null])->save();
    }

    $this->team->members()->attach($this->owner->id, ['role' => 'owner']);
    $this->team->members()->attach($this->admin->id, ['role' => 'admin']);
    $this->team->members()->attach($this->member->id, ['role' => 'member']);
    $this->otherTeam->members()->attach($this->member->id, ['role' => 'owner']);

    $this->owner = User::find($this->owner->id);
    $this->admin = User::find($this->admin->id);
    $this->member = User::find($this->member->id);
    $this->outsider = User::find($this->outsider->id);

    $this->service = makeService($this->team, '10.1.0.1');
    $this->project = $this->service->environment->project;
    $this->environment = $this->service->environment;
    $this->server = $this->service->server;
});

function scheduledTaskComponent(User $user, Team $team, Service $service): \Livewire\Features\SupportTesting\Testable
{
    actAsTeamMember($user, $team);

    return Livewire::test(ScheduledTaskAdd::class, [
        'id' => (string) $service->id,
        'type' => 'service',
        'containerNames' => collect(['web']),
    ])->set('name', 'member task')
        ->set('command', 'printf member-task')
        ->set('frequency', '* * * * *')
        ->set('container', 'web')
        ->set('timeout', 300);
}

it('refuses a team member saving a scheduled task command on the team service', function () {
    scheduledTaskComponent($this->member, $this->team, $this->service)->call('submit');

    expect(ScheduledTask::where('service_id', $this->service->id)->where('command', 'printf member-task')->exists())->toBeFalse();
});

it('lets a team admin and owner save a scheduled task command', function () {
    scheduledTaskComponent($this->admin, $this->team, $this->service)->call('submit');
    expect(ScheduledTask::where('service_id', $this->service->id)->where('command', 'printf member-task')->exists())->toBeTrue();

    ScheduledTask::query()->delete();

    scheduledTaskComponent($this->owner, $this->team, $this->service)->call('submit');
    expect(ScheduledTask::where('service_id', $this->service->id)->where('command', 'printf member-task')->exists())->toBeTrue();
});

it('refuses a member whose current team is one they own when the service belongs to a team they only belong to as a member', function () {
    scheduledTaskComponent($this->member, $this->otherTeam, $this->service)->call('submit');

    expect(ScheduledTask::where('service_id', $this->service->id)->exists())->toBeFalse();
});

it('refuses an outsider saving a scheduled task on a service they do not administer', function () {
    $personal = $this->outsider->teams()->first();
    scheduledTaskComponent($this->outsider, $personal, $this->service)->call('submit');

    expect(ScheduledTask::where('service_id', $this->service->id)->exists())->toBeFalse();
});

it('does not attach a scheduled task to a service other than the one that was authorized', function () {
    $victim = makeService($this->otherTeam, '10.1.0.2');

    actAsTeamMember($this->admin, $this->team);

    $component = Livewire::test(ScheduledTaskAdd::class, [
        'id' => (string) $this->service->id,
        'type' => 'service',
        'containerNames' => collect(['web']),
    ])->instance();

    // Authorization uses the mounted service. The saved task uses this id.
    $component->id = (string) $victim->id;
    $component->name = 'swapped task';
    $component->command = 'printf swapped-task';
    $component->frequency = '* * * * *';
    $component->container = 'web';
    $component->timeout = 300;
    $component->submit();

    expect(
        ScheduledTask::where('service_id', $victim->id)->where('command', 'printf swapped-task')->exists()
    )->toBeFalse();
});

it('refuses a team member changing an existing scheduled task command', function () {
    $task = ScheduledTask::create([
        'name' => 'existing',
        'command' => 'true',
        'frequency' => '* * * * *',
        'container' => 'web',
        'team_id' => $this->team->id,
        'service_id' => $this->service->id,
        'enabled' => true,
    ]);

    actAsTeamMember($this->member, $this->team);

    Livewire::test(ScheduledTaskShow::class, [
        'task_uuid' => $task->uuid,
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
        'service_uuid' => $this->service->uuid,
    ])->set('command', 'printf changed-task')
        ->call('submit');

    expect($task->fresh()->command)->toBe('true');
});

it('lets a team admin change an existing scheduled task command', function () {
    $task = ScheduledTask::create([
        'name' => 'existing',
        'command' => 'true',
        'frequency' => '* * * * *',
        'container' => 'web',
        'team_id' => $this->team->id,
        'service_id' => $this->service->id,
        'enabled' => true,
    ]);

    actAsTeamMember($this->admin, $this->team);

    Livewire::test(ScheduledTaskShow::class, [
        'task_uuid' => $task->uuid,
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
        'service_uuid' => $this->service->uuid,
    ])->set('command', 'printf changed-task')
        ->call('submit');

    expect($task->fresh()->command)->toBe('printf changed-task');
});

function saveComposeAs(User $user, Team $team, Service $service, string $compose): void
{
    actAsTeamMember($user, $team);

    Livewire::test(StackForm::class, [
        'service' => $service,
    ])->set('dockerComposeRaw', $compose)
        ->set('name', 'web-service')
        ->call('submit');
}

it('refuses a team member saving a new service compose file', function () {
    saveComposeAs($this->member, $this->team, $this->service, MEMBER_COMPOSE);

    expect($this->service->fresh()->docker_compose_raw)->not->toContain('member-marker');
});

it('lets a team admin save a new service compose file', function () {
    saveComposeAs($this->admin, $this->team, $this->service, MEMBER_COMPOSE);

    expect($this->service->fresh()->docker_compose_raw)->toContain('member-marker');
});

it('refuses a compose save when the user is an admin only of a different team', function () {
    actAsTeamMember($this->member, $this->otherTeam);

    $component = new StackForm;
    $component->service = $this->service;
    $component->mount();
    $component->dockerComposeRaw = MEMBER_COMPOSE;
    $component->name = 'web-service';
    $component->submit();

    expect($this->service->fresh()->docker_compose_raw)->not->toContain('member-marker');
});

it('refuses a team member toggling service compose settings', function () {
    actAsTeamMember($this->member, $this->team);

    Livewire::test(EditCompose::class, [
        'serviceId' => $this->service->id,
    ])->set('isContainerLabelEscapeEnabled', true)
        ->call('instantSave');

    expect((bool) $this->service->fresh()->is_container_label_escape_enabled)->toBeFalse();
});

it('lets a team admin toggle service compose settings', function () {
    actAsTeamMember($this->admin, $this->team);

    Livewire::test(EditCompose::class, [
        'serviceId' => $this->service->id,
    ])->set('isContainerLabelEscapeEnabled', true)
        ->call('instantSave');

    expect((bool) $this->service->fresh()->is_container_label_escape_enabled)->toBeTrue();
});

it('refuses a team member adding a service environment variable', function () {
    actAsTeamMember($this->member, $this->team);

    Livewire::test(EnvironmentVariableAll::class, [
        'resource' => $this->service,
    ])->call('submit', [
        'key' => 'MEMBER_MARKER',
        'value' => '1',
        'is_multiline' => false,
        'is_literal' => false,
    ]);

    expect(EnvironmentVariable::where('key', 'MEMBER_MARKER')->exists())->toBeFalse();
});

it('lets a team admin add a service environment variable', function () {
    actAsTeamMember($this->admin, $this->team);

    Livewire::test(EnvironmentVariableAll::class, [
        'resource' => $this->service,
    ])->call('submit', [
        'key' => 'ADMIN_MARKER',
        'value' => '1',
        'is_multiline' => false,
        'is_literal' => false,
    ]);

    $variable = EnvironmentVariable::where('key', 'ADMIN_MARKER')->first();
    expect($variable)->not->toBeNull();
    expect($variable->resourceable_id)->toBe($this->service->id);
    expect($variable->resourceable_type)->toBe($this->service->getMorphClass());
});

it('does not write an environment variable onto a service other than the one authorized', function () {
    $victim = makeService($this->otherTeam, '10.1.0.3');

    actAsTeamMember($this->admin, $this->team);

    $component = Livewire::test(EnvironmentVariableAll::class, [
        'resource' => $this->service,
    ])->instance();
    $component->resource = $victim;
    $component->submit([
        'key' => 'SWAPPED_ENV',
        'value' => '1',
        'is_multiline' => false,
        'is_literal' => false,
    ]);

    expect(
        EnvironmentVariable::where('key', 'SWAPPED_ENV')->where('resourceable_id', $victim->id)->exists()
    )->toBeFalse();
});

it('refuses a team member deleting the service', function () {
    Queue::fake();
    actAsTeamMember($this->member, $this->team);

    Livewire::test(Danger::class, [
        'resource' => $this->service,
    ])->call('delete', null);

    expect($this->service->fresh()->deleted_at)->toBeNull();
    Queue::assertNotPushed(DeleteResourceJob::class);
});

it('lets a team admin delete the service', function () {
    Queue::fake();
    actAsTeamMember($this->admin, $this->team);

    Livewire::test(Danger::class, [
        'resource' => $this->service,
    ])->call('delete', null);

    expect($this->service->fresh()->deleted_at)->not->toBeNull();
    Queue::assertPushed(DeleteResourceJob::class, function (DeleteResourceJob $job) {
        return $job->resource->is($this->service);
    });
});

it('refuses a team member updating a service application', function () {
    $application = ServiceApplication::create([
        'name' => 'web',
        'service_id' => $this->service->id,
        'image' => 'nginx:1.27',
        'exclude_from_status' => false,
    ]);

    actAsTeamMember($this->member, $this->team);

    Livewire::test(ServiceApplicationView::class, [
        'application' => $application,
    ])->set('excludeFromStatus', true)
        ->set('isGzipEnabled', true)
        ->set('isStripprefixEnabled', false)
        ->call('instantSaveSettings');

    expect($application->fresh()->exclude_from_status)->toBeFalse();
});

it('lets a team admin update a service application', function () {
    $application = ServiceApplication::create([
        'name' => 'web',
        'service_id' => $this->service->id,
        'image' => 'nginx:1.27',
        'exclude_from_status' => false,
    ]);

    actAsTeamMember($this->admin, $this->team);

    Livewire::test(ServiceApplicationView::class, [
        'application' => $application,
    ])->set('excludeFromStatus', true)
        ->set('isGzipEnabled', true)
        ->set('isStripprefixEnabled', false)
        ->call('instantSaveSettings');

    expect($application->fresh()->exclude_from_status)->toBeTrue();
});

it('refuses a team member changing a service database image that is written back into the compose file', function () {
    $database = ServiceDatabase::create([
        'name' => 'web',
        'service_id' => $this->service->id,
        'image' => 'nginx:1.27',
    ]);

    actAsTeamMember($this->member, $this->team);

    Livewire::test(ServiceDatabaseComponent::class, [
        'database' => $database,
    ])->set('image', 'nginx:member-db')
        ->set('humanName', 'web')
        ->set('excludeFromStatus', false)
        ->set('isPublic', false)
        ->set('isLogDrainEnabled', false)
        ->call('instantSaveExclude');

    expect($database->fresh()->image)->toBe('nginx:1.27');
    expect($this->service->fresh()->docker_compose_raw)->not->toContain('member-db');
});

it('lets a team admin change a service database image', function () {
    $database = ServiceDatabase::create([
        'name' => 'web',
        'service_id' => $this->service->id,
        'image' => 'nginx:1.27',
    ]);

    actAsTeamMember($this->admin, $this->team);

    Livewire::test(ServiceDatabaseComponent::class, [
        'database' => $database,
    ])->set('image', 'nginx:admin-db')
        ->set('humanName', 'web')
        ->set('excludeFromStatus', false)
        ->set('isPublic', false)
        ->set('isLogDrainEnabled', false)
        ->call('instantSaveExclude');

    expect($database->fresh()->image)->toBe('nginx:admin-db');
});

it('refuses a team member api token updating the service compose file', function () {
    $token = bearerFor($this->member, $this->team);

    $this->withHeaders(['Authorization' => 'Bearer '.$token])
        ->patchJson('/api/v1/services/'.$this->service->uuid, [
            'docker_compose_raw' => base64_encode(MEMBER_COMPOSE),
            'instant_deploy' => false,
        ]);

    expect($this->service->fresh()->docker_compose_raw)->not->toContain('member-marker');
});

it('lets a team admin api token update the service compose file', function () {
    $token = bearerFor($this->admin, $this->team);

    $this->withHeaders(['Authorization' => 'Bearer '.$token])
        ->patchJson('/api/v1/services/'.$this->service->uuid, [
            'docker_compose_raw' => base64_encode(MEMBER_COMPOSE),
            'instant_deploy' => false,
        ]);

    expect($this->service->fresh()->docker_compose_raw)->toContain('member-marker');
});

it('refuses a team member api token creating a service environment variable', function () {
    $token = bearerFor($this->member, $this->team);

    $this->withHeaders(['Authorization' => 'Bearer '.$token])
        ->postJson('/api/v1/services/'.$this->service->uuid.'/envs', [
            'key' => 'API_MEMBER_MARKER',
            'value' => '1',
        ]);

    expect(EnvironmentVariable::where('key', 'API_MEMBER_MARKER')->exists())->toBeFalse();
});

it('lets a team admin api token create a service environment variable', function () {
    $token = bearerFor($this->admin, $this->team);

    $response = $this->withHeaders(['Authorization' => 'Bearer '.$token])
        ->postJson('/api/v1/services/'.$this->service->uuid.'/envs', [
            'key' => 'API_ADMIN_MARKER',
            'value' => '1',
        ]);

    $response->assertCreated();
    $variable = EnvironmentVariable::where('key', 'API_ADMIN_MARKER')->first();
    expect($variable)->not->toBeNull();
    expect($variable->resourceable_id)->toBe($this->service->id);
});

it('refuses a team member api token deleting the service', function () {
    Queue::fake();
    $token = bearerFor($this->member, $this->team);

    $this->withHeaders(['Authorization' => 'Bearer '.$token])
        ->deleteJson('/api/v1/services/'.$this->service->uuid);

    expect($this->service->fresh())->not->toBeNull();
    Queue::assertNotPushed(DeleteResourceJob::class);
});

it('lets a team admin api token queue service deletion', function () {
    Queue::fake();
    $token = bearerFor($this->admin, $this->team);

    $this->withHeaders(['Authorization' => 'Bearer '.$token])
        ->deleteJson('/api/v1/services/'.$this->service->uuid)
        ->assertOk();

    Queue::assertPushed(DeleteResourceJob::class, function (DeleteResourceJob $job) {
        return $job->resource->is($this->service);
    });
});

it('refuses a team member api token creating a service from compose', function () {
    $before = Service::count();
    $token = bearerFor($this->member, $this->team);

    $this->withHeaders(['Authorization' => 'Bearer '.$token])
        ->postJson('/api/v1/services', [
            'name' => 'member-created-service',
            'project_uuid' => $this->project->uuid,
            'environment_uuid' => $this->environment->uuid,
            'server_uuid' => $this->server->uuid,
            'instant_deploy' => false,
            'docker_compose_raw' => base64_encode(MEMBER_COMPOSE),
        ]);

    expect(Service::where('name', 'member-created-service')->exists())->toBeFalse();
    expect(Service::count())->toBe($before);
});

it('lets a team admin api token create a service from compose', function () {
    $token = bearerFor($this->admin, $this->team);

    $this->withHeaders(['Authorization' => 'Bearer '.$token])
        ->postJson('/api/v1/services', [
            'name' => 'admin-created-service',
            'project_uuid' => $this->project->uuid,
            'environment_uuid' => $this->environment->uuid,
            'server_uuid' => $this->server->uuid,
            'instant_deploy' => false,
            'docker_compose_raw' => base64_encode(ORIGINAL_COMPOSE),
        ]);

    $created = Service::where('name', 'admin-created-service')->first();
    expect($created)->not->toBeNull();
    expect($created->environment->project->team_id)->toBe($this->team->id);
    expect($created->docker_compose_raw)->toContain('nginx:1.27');
});
