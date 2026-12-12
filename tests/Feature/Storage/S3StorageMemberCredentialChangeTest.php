<?php

use App\Livewire\Storage\Form;
use App\Models\InstanceSettings;
use App\Models\S3Storage;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Obvious placeholders. These are not real storage credentials.
 */
const ORIGINAL_ACCESS_KEY = 'placeholder-original-access-key';
const ORIGINAL_SECRET_KEY = 'placeholder-original-secret-key';
const REPLACEMENT_ACCESS_KEY = 'placeholder-replacement-access-key';
const REPLACEMENT_SECRET_KEY = 'placeholder-replacement-secret-key';

beforeEach(function () {
    InstanceSettings::create([
        'id' => 0,
        'is_registration_enabled' => true,
    ]);

    $this->team = Team::factory()->create(['name' => 'Storage Team', 'personal_team' => false]);

    $this->member = User::factory()->create();
    $this->admin = User::factory()->create();
    $this->owner = User::factory()->create();
    $this->outsider = User::factory()->create();

    $this->team->members()->attach($this->member->id, ['role' => 'member']);
    $this->team->members()->attach($this->admin->id, ['role' => 'admin']);
    $this->team->members()->attach($this->owner->id, ['role' => 'owner']);

    $this->storage = S3Storage::create([
        'name' => 'Backup Storage',
        'description' => 'Team backup destination',
        'region' => 'us-east-1',
        'endpoint' => 'https://original.example.test',
        'bucket' => 'original-bucket',
        'key' => ORIGINAL_ACCESS_KEY,
        'secret' => ORIGINAL_SECRET_KEY,
        'team_id' => $this->team->id,
        'is_usable' => true,
    ]);
});

function actOnTeam(User $user, Team $team): void
{
    $user->wasRecentlyCreated = false;
    test()->actingAs($user);
    session(['currentTeam' => $team]);
    Cache::forget('team:'.$user->id);
}

function personalTeam(User $user): Team
{
    $team = $user->teams()->where('personal_team', true)->first();
    expect($team)->not->toBeNull();

    return $team;
}

/**
 * A successful ListObjects check lets Form::submit commit. The disk stands in
 * for the remote bucket so the test can observe whether the write is saved.
 */
function allowConnectionCheck(): void
{
    $disk = Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class);
    $disk->shouldReceive('files')->andReturn([]);

    Storage::partialMock()
        ->shouldReceive('build')
        ->andReturn($disk);
}

function replacementAttributes(): array
{
    return [
        'name' => 'Backup Storage',
        'description' => 'Team backup destination',
        'region' => 'eu-central-1',
        'endpoint' => 'https://replacement.example.test',
        'bucket' => 'replacement-bucket',
        'key' => REPLACEMENT_ACCESS_KEY,
        'secret' => REPLACEMENT_SECRET_KEY,
    ];
}

function storedCredentials(S3Storage $storage): array
{
    $fresh = $storage->fresh();

    return [
        'endpoint' => $fresh?->endpoint,
        'bucket' => $fresh?->bucket,
        'region' => $fresh?->region,
        'key' => $fresh?->key,
        'secret' => $fresh?->secret,
    ];
}

test('a team member cannot replace the storage credentials used for backups', function () {
    actOnTeam($this->member, $this->team);
    expect($this->member->role())->toBe('member')
        ->and($this->member->isAdmin())->toBeFalse()
        ->and($this->member->isAdminOfTeam($this->team->id))->toBeFalse();

    allowConnectionCheck();

    Livewire::test(Form::class, ['storage' => $this->storage])
        ->set(replacementAttributes())
        ->call('submit');

    expect(storedCredentials($this->storage))->toBe([
        'endpoint' => 'https://original.example.test',
        'bucket' => 'original-bucket',
        'region' => 'us-east-1',
        'key' => ORIGINAL_ACCESS_KEY,
        'secret' => ORIGINAL_SECRET_KEY,
    ]);
});

test('a member who owns another team cannot replace credentials for this storage', function () {
    $personal = personalTeam($this->member);
    actOnTeam($this->member, $personal);

    expect($this->member->isAdmin())->toBeTrue()
        ->and($this->member->teams->contains('id', $this->storage->team_id))->toBeTrue()
        ->and($this->member->isAdminOfTeam($this->storage->team_id))->toBeFalse();

    allowConnectionCheck();

    Livewire::test(Form::class, ['storage' => $this->storage])
        ->set(replacementAttributes())
        ->call('submit');

    expect(storedCredentials($this->storage)['bucket'])->toBe('original-bucket')
        ->and(storedCredentials($this->storage)['key'])->toBe(ORIGINAL_ACCESS_KEY)
        ->and(storedCredentials($this->storage)['secret'])->toBe(ORIGINAL_SECRET_KEY)
        ->and(storedCredentials($this->storage)['endpoint'])->toBe('https://original.example.test');
});

test('a team member cannot delete the storage', function () {
    actOnTeam($this->member, $this->team);

    Livewire::test(Form::class, ['storage' => $this->storage])
        ->call('delete');

    expect(S3Storage::query()->find($this->storage->id))->not->toBeNull();
    expect(storedCredentials($this->storage)['secret'])->toBe(ORIGINAL_SECRET_KEY);
});

test('the storage deletion dialog cannot delete the storage for a member', function () {
    actOnTeam($this->member, $this->team);

    // The confirmation dialog calls delete with the storage id and an empty
    // confirmation value. Livewire discards arguments the method does not
    // declare, so this is the call the button makes.
    Livewire::test(Form::class, ['storage' => $this->storage])
        ->call('delete', (string) $this->storage->id, '');

    expect(S3Storage::query()->find($this->storage->id))->not->toBeNull();
});

test('a member who owns another team cannot delete this storage', function () {
    actOnTeam($this->member, personalTeam($this->member));

    Livewire::test(Form::class, ['storage' => $this->storage])
        ->call('delete');

    expect(S3Storage::query()->find($this->storage->id))->not->toBeNull();
});

test('replacing one storage does not change another storage on the team', function () {
    $other = S3Storage::create([
        'name' => 'Other Storage',
        'description' => 'Second destination',
        'region' => 'us-east-1',
        'endpoint' => 'https://other.example.test',
        'bucket' => 'other-bucket',
        'key' => 'placeholder-other-access-key',
        'secret' => 'placeholder-other-secret-key',
        'team_id' => $this->team->id,
        'is_usable' => true,
    ]);

    actOnTeam($this->member, $this->team);
    allowConnectionCheck();

    Livewire::test(Form::class, ['storage' => $this->storage])
        ->set(replacementAttributes())
        ->call('submit');

    expect(storedCredentials($this->storage)['bucket'])->toBe('original-bucket')
        ->and(storedCredentials($other)['bucket'])->toBe('other-bucket')
        ->and(storedCredentials($other)['secret'])->toBe('placeholder-other-secret-key');
});

test('a team member does not receive the storage secret on the storage page', function () {
    actOnTeam($this->member, $this->team);

    $loaded = S3Storage::ownedByCurrentTeam()->whereUuid($this->storage->uuid)->first();
    expect($loaded)->not->toBeNull()
        ->and($this->member->can('view', $loaded))->toBeTrue();

    Livewire::test(Form::class, ['storage' => $loaded])
        ->assertDontSee(ORIGINAL_SECRET_KEY, false, false)
        ->assertDontSee(ORIGINAL_ACCESS_KEY, false, false)
        ->assertSet('secret', fn ($secret) => $secret !== ORIGINAL_SECRET_KEY)
        ->assertSet('key', fn ($key) => $key !== ORIGINAL_ACCESS_KEY);
});

test('an admin of the storage team can replace its credentials', function () {
    actOnTeam($this->admin, $this->team);
    expect($this->admin->isAdminOfTeam($this->team->id))->toBeTrue();

    allowConnectionCheck();

    Livewire::test(Form::class, ['storage' => $this->storage])
        ->set(replacementAttributes())
        ->call('submit')
        ->assertHasNoErrors();

    expect(storedCredentials($this->storage))->toBe([
        'endpoint' => 'https://replacement.example.test',
        'bucket' => 'replacement-bucket',
        'region' => 'eu-central-1',
        'key' => REPLACEMENT_ACCESS_KEY,
        'secret' => REPLACEMENT_SECRET_KEY,
    ]);
});

test('an admin of the storage team can delete it', function () {
    actOnTeam($this->admin, $this->team);

    Livewire::test(Form::class, ['storage' => $this->storage])
        ->call('delete');

    expect(S3Storage::query()->find($this->storage->id))->toBeNull();
});

test('the owner of the storage team can delete it', function () {
    actOnTeam($this->owner, $this->team);
    expect($this->owner->isAdminOfTeam($this->team->id))->toBeTrue();

    Livewire::test(Form::class, ['storage' => $this->storage])
        ->call('delete');

    expect(S3Storage::query()->find($this->storage->id))->toBeNull();
});

test('an admin of the storage team still receives the secret on the form', function () {
    actOnTeam($this->admin, $this->team);

    Livewire::test(Form::class, ['storage' => $this->storage])
        ->assertSet('secret', ORIGINAL_SECRET_KEY)
        ->assertSet('key', ORIGINAL_ACCESS_KEY);
});

test('a user from another team cannot replace or delete the storage', function () {
    actOnTeam($this->outsider, personalTeam($this->outsider));
    expect($this->outsider->teams->contains('id', $this->storage->team_id))->toBeFalse();

    allowConnectionCheck();

    Livewire::test(Form::class, ['storage' => $this->storage])
        ->set(replacementAttributes())
        ->call('submit');

    Livewire::test(Form::class, ['storage' => $this->storage])
        ->call('delete');

    expect(S3Storage::query()->find($this->storage->id))->not->toBeNull();
    expect(storedCredentials($this->storage)['bucket'])->toBe('original-bucket')
        ->and(storedCredentials($this->storage)['secret'])->toBe(ORIGINAL_SECRET_KEY);
});
