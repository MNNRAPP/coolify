<?php

use App\Livewire\NavbarDeleteTeam;
use App\Models\GithubApp;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\S3Storage;
use App\Models\SharedEnvironmentVariable;
use App\Models\Tag;
use App\Models\Team;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['constants.coolify.self_hosted' => false]);

    InstanceSettings::query()->delete();
    InstanceSettings::create([
        'id' => 0,
        'disable_two_step_confirmation' => false,
        'is_registration_enabled' => true,
    ]);
});

/**
 * A member of an unsubscribed cloud team, who also belongs to another team,
 * opens the subscription page the cloud middleware still allows and invokes
 * the sidebar team-delete action.
 *
 * @return array{member: User, owner: User, victim: Team, owned: Team, privateKey: PrivateKey, storage: S3Storage, variable: SharedEnvironmentVariable, source: GithubApp, tag: Tag, sessionId: string}
 */
function sidebarTeamDeleteTarget(bool $memberHasPassword = true): array
{
    $victim = Team::factory()->create(['name' => 'Victim Team', 'personal_team' => false]);
    $owner = User::factory()->create(['name' => 'Team Owner']);
    $member = User::factory()->create(['name' => 'Team Member']);

    $member->forceFill([
        'password' => $memberHasPassword ? Hash::make('placeholder-password') : '',
    ])->save();

    $victim->members()->attach($owner->id, ['role' => 'owner']);
    $victim->members()->attach($member->id, ['role' => 'member']);

    $owned = $member->teams()->where('personal_team', true)->first();
    expect($owned)->not->toBeNull()
        ->and($member->teams()->count())->toBeGreaterThan(1);

    $keyMaterial = generateSSHKey('ed25519');
    $privateKey = PrivateKey::create([
        'name' => 'server-access-key',
        'description' => 'Key the instance uses to reach team servers',
        'private_key' => $keyMaterial['private'],
        'team_id' => $victim->id,
    ]);
    Storage::disk('ssh-keys')->put('ssh_key@'.$privateKey->uuid, 'placeholder-key-file');

    $storage = S3Storage::create([
        'name' => 'team-backups',
        'description' => 'Team backup storage',
        'region' => 'us-east-1',
        'key' => 'placeholder-access-key',
        'secret' => 'placeholder-secret',
        'bucket' => 'placeholder-bucket',
        'endpoint' => 'https://placeholder.example',
        'team_id' => $victim->id,
        'is_usable' => true,
    ]);

    $variable = SharedEnvironmentVariable::create([
        'key' => 'PLACEHOLDER_SHARED',
        'value' => 'placeholder-value',
        'type' => 'team',
        'team_id' => $victim->id,
    ]);

    $source = GithubApp::create([
        'name' => 'team-source',
        'api_url' => 'https://example.com/api',
        'html_url' => 'https://example.com',
        'team_id' => $victim->id,
        'is_system_wide' => false,
        'is_public' => false,
    ]);

    $tag = Tag::create([
        'name' => 'victim-team-tag-'.$victim->id,
        'team_id' => $victim->id,
    ]);

    $sessionId = 'placeholder-session-'.$owner->id;
    DB::table('sessions')->insert([
        'id' => $sessionId,
        'user_id' => $owner->id,
        'payload' => 'placeholder-payload',
        'last_activity' => time(),
    ]);

    test()->actingAs($member);
    refreshSession($victim);

    return compact(
        'member',
        'owner',
        'victim',
        'owned',
        'privateKey',
        'storage',
        'variable',
        'source',
        'tag',
        'sessionId',
    );
}

function invokeSidebarTeamDelete(string $confirmation): void
{
    $thrown = null;

    try {
        Livewire::test(NavbarDeleteTeam::class)->call('delete', $confirmation);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    if ($thrown instanceof AuthorizationException) {
        return;
    }

    if ($thrown instanceof HttpException && $thrown->getStatusCode() === 403) {
        return;
    }

    if ($thrown !== null) {
        throw $thrown;
    }
}

function assertTeamDeleteDidNotHappen(array $target): void
{
    $victimId = $target['victim']->id;

    expect(Team::query()->whereKey($victimId)->exists())->toBeTrue()
        ->and(Team::query()->whereKey($target['owned']->id)->exists())->toBeTrue()
        ->and(PrivateKey::query()->whereKey($target['privateKey']->id)->exists())->toBeTrue()
        ->and(Storage::disk('ssh-keys')->exists('ssh_key@'.$target['privateKey']->uuid))->toBeTrue()
        ->and(S3Storage::query()->whereKey($target['storage']->id)->exists())->toBeTrue()
        ->and(SharedEnvironmentVariable::query()->whereKey($target['variable']->id)->exists())->toBeTrue()
        ->and(GithubApp::query()->whereKey($target['source']->id)->exists())->toBeTrue()
        ->and(Tag::query()->whereKey($target['tag']->id)->exists())->toBeTrue()
        ->and(DB::table('sessions')->where('id', $target['sessionId'])->exists())->toBeTrue()
        ->and(DB::table('team_user')->where('team_id', $victimId)->where('user_id', $target['owner']->id)->exists())->toBeTrue();

    $member = $target['member']->fresh();
    expect($member->can('delete', Team::query()->findOrFail($victimId)))->toBeFalse();
}

test('a cloud member cannot delete the current team from the sidebar with their own password', function () {
    $target = sidebarTeamDeleteTarget();

    config(['app.maintenance.driver' => 'file']);

    $this->withoutVite()
        ->get(route('subscription.index'))
        ->assertOk();

    expect($target['member']->fresh()->can('delete', $target['victim']))->toBeFalse();

    invokeSidebarTeamDelete('placeholder-password');

    assertTeamDeleteDidNotHappen($target);
});

test('a cloud member cannot delete the current team from the sidebar when password confirmation is skipped', function () {
    $target = sidebarTeamDeleteTarget(memberHasPassword: false);

    InstanceSettings::query()->whereKey(0)->update([
        'disable_two_step_confirmation' => true,
    ]);

    invokeSidebarTeamDelete('');

    assertTeamDeleteDidNotHappen($target);
});

test('a cloud member cannot delete the current team from the sidebar when they have no password', function () {
    $target = sidebarTeamDeleteTarget(memberHasPassword: false);

    expect($target['member']->fresh()->hasPassword())->toBeFalse();

    invokeSidebarTeamDelete('');

    assertTeamDeleteDidNotHappen($target);
});
