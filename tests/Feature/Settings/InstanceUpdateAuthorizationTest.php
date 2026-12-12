<?php

use App\Jobs\UpdateCoolifyJob;
use App\Livewire\Settings\Updates;
use App\Models\InstanceSettings;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Visus\Cuid2\Cuid2;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->root = User::factory()->create([
        'id' => 0,
        'name' => 'Root',
    ]);
    $this->rootTeam = Team::findOrFail(0);
    $this->rootTeam->update(['show_boarding' => false]);

    $this->member = User::factory()->create([
        'name' => 'Member',
    ]);
    $this->memberTeam = Team::factory()->create([
        'name' => 'Application team',
        'show_boarding' => false,
    ]);
    $this->memberTeam->members()->attach($this->member->id, ['role' => 'member']);

    $this->owner = User::factory()->create([
        'name' => 'Owner',
    ]);
    $this->ownerTeam = $this->owner->teams()->first();
    $this->ownerTeam->update(['show_boarding' => false]);

    InstanceSettings::query()->delete();
    InstanceSettings::create([
        'id' => 0,
        'is_auto_update_enabled' => false,
        'auto_update_frequency' => '0 0 * * *',
        'update_check_frequency' => '0 * * * *',
        'instance_timezone' => 'UTC',
        'new_version_available' => false,
    ]);
    InstanceSettings::create([
        'id' => 1,
        'is_auto_update_enabled' => false,
        'auto_update_frequency' => '0 0 * * *',
        'update_check_frequency' => '0 * * * *',
        'instance_timezone' => 'UTC',
        'new_version_available' => false,
    ]);

    DB::table('private_keys')->insert([
        'id' => 1,
        'uuid' => (string) new Cuid2,
        'name' => 'placeholder',
        'description' => null,
        'private_key' => 'placeholder-not-a-key',
        'is_git_related' => false,
        'team_id' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $server = new Server;
    $server->forceFill([
        'id' => 0,
        'uuid' => (string) new Cuid2,
        'name' => 'localhost',
        'ip' => '127.0.0.1',
        'port' => 22,
        'user' => 'root',
        'team_id' => 0,
        'private_key_id' => 1,
        'proxy' => [
            'type' => 'NONE',
            'redirect_enabled' => true,
        ],
    ]);
    $server->saveQuietly();
});

function actAsNonAdmin(User $user, Team $team): void
{
    test()->actingAs($user);
    session(['currentTeam' => $team]);
    Cache::forget('team:'.$user->id);
    expect(isInstanceAdmin())->toBeFalse();
}

function updateCoolifyScheduleEvents(): array
{
    $schedule = new Schedule;
    $kernel = app(\App\Console\Kernel::class);
    $method = new ReflectionMethod($kernel, 'schedule');
    $method->setAccessible(true);
    $method->invoke($kernel, $schedule);

    return collect($schedule->events())
        ->filter(fn ($event) => $event->getSummaryForDisplay() === UpdateCoolifyJob::class)
        ->values()
        ->all();
}

function assertInstanceUpdateRowsUnchanged(): void
{
    foreach ([0, 1] as $id) {
        $settings = InstanceSettings::query()->findOrFail($id);
        expect($settings->is_auto_update_enabled)->toBeFalse()
            ->and($settings->auto_update_frequency)->toBe('0 0 * * *')
            ->and($settings->update_check_frequency)->toBe('0 * * * *')
            ->and($settings->new_version_available)->toBeFalse();
    }

    expect(updateCoolifyScheduleEvents())->toBe([]);
}

it('refuses a signed-in non-administrator the instance updates page', function (string $userKey, string $teamKey) {
    actAsNonAdmin($this->{$userKey}, $this->{$teamKey});

    $this->withSession(['currentTeam' => $this->{$teamKey}])
        ->get(route('settings.updates'))
        ->assertForbidden();
})->with([
    'team member' => ['member', 'memberTeam'],
    'personal team owner' => ['owner', 'ownerTeam'],
]);

it('refuses a non-administrator instant save of automatic upgrades', function (string $userKey, string $teamKey) {
    Livewire::actingAs($this->root);
    session(['currentTeam' => $this->rootTeam]);
    Cache::forget('team:'.$this->root->id);

    $component = Livewire::test(Updates::class);

    actAsNonAdmin($this->{$userKey}, $this->{$teamKey});

    $component
        ->set('is_auto_update_enabled', true)
        ->set('auto_update_frequency', '* * * * *')
        ->set('update_check_frequency', '* * * * *')
        ->call('instantSave');

    assertInstanceUpdateRowsUnchanged();
    $component->assertForbidden();
})->with([
    'team member' => ['member', 'memberTeam'],
    'personal team owner' => ['owner', 'ownerTeam'],
]);

it('refuses a non-administrator submit of automatic upgrades before any proxy change', function () {
    Livewire::actingAs($this->root);
    session(['currentTeam' => $this->rootTeam]);
    Cache::forget('team:'.$this->root->id);

    $component = Livewire::test(Updates::class);

    actAsNonAdmin($this->member, $this->memberTeam);

    $component
        ->set('is_auto_update_enabled', true)
        ->set('auto_update_frequency', '* * * * *')
        ->set('update_check_frequency', '* * * * *')
        ->call('submit');

    assertInstanceUpdateRowsUnchanged();
    $component->assertForbidden();
});

it('refuses a non-administrator manual update check before it writes version state', function () {
    $versionsPath = base_path('versions.json');
    $originalVersions = File::exists($versionsPath) ? File::get($versionsPath) : null;

    try {
        Http::fake([
            '*' => Http::response([
                'coolify' => ['v4' => ['version' => '9.9.9']],
            ], 200),
        ]);

        Livewire::actingAs($this->root);
        session(['currentTeam' => $this->rootTeam]);
        Cache::forget('team:'.$this->root->id);

        $component = Livewire::test(Updates::class);

        actAsNonAdmin($this->member, $this->memberTeam);
        $component->call('checkManually');

        assertInstanceUpdateRowsUnchanged();
        $component->assertForbidden();
        expect(File::exists($versionsPath) ? File::get($versionsPath) : null)->toBe($originalVersions);
    } finally {
        if ($originalVersions === null) {
            File::delete($versionsPath);
        } else {
            File::put($versionsPath, $originalVersions);
        }
    }
});

it('lets an instance administrator schedule an automatic upgrade of this instance', function () {
    Livewire::actingAs($this->root);
    session(['currentTeam' => $this->rootTeam]);
    Cache::forget('team:'.$this->root->id);
    expect(isInstanceAdmin())->toBeTrue();

    Livewire::test(Updates::class)
        ->set('is_auto_update_enabled', true)
        ->set('auto_update_frequency', '* * * * *')
        ->set('update_check_frequency', '0 * * * *')
        ->call('submit')
        ->assertHasNoErrors();

    $settings = InstanceSettings::query()->findOrFail(0);
    $decoy = InstanceSettings::query()->findOrFail(1);

    expect($settings->is_auto_update_enabled)->toBeTrue()
        ->and($settings->auto_update_frequency)->toBe('* * * * *')
        ->and($decoy->is_auto_update_enabled)->toBeFalse()
        ->and($decoy->auto_update_frequency)->toBe('0 0 * * *');

    $events = updateCoolifyScheduleEvents();
    expect($events)->toHaveCount(1)
        ->and($events[0]->getExpression())->toBe('* * * * *');
});
