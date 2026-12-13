<?php

use App\Jobs\DatabaseBackupJob;
use App\Livewire\Project\Database\BackupEdit;
use App\Livewire\Project\Database\CreateScheduledBackup;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\S3Storage;
use App\Models\ScheduledDatabaseBackup;
use App\Models\ScheduledDatabaseBackupExecution;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceDatabase;
use App\Models\StandalonePostgresql;
use App\Models\Team;
use App\Models\User;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Obvious placeholders. These are not credentials.
 */
const OWN_S3_ENDPOINT = 'https://own-storage.example';
const OWN_S3_BUCKET = 'own-bucket-name';
const OWN_S3_KEY = 'own-access-key-placeholder';
const OWN_S3_SECRET = 'own-secret-placeholder';
const OWN_OTHER_S3_ENDPOINT = 'https://own-other-storage.example';
const OWN_OTHER_S3_BUCKET = 'own-other-bucket-name';
const OWN_OTHER_S3_KEY = 'own-other-access-key-placeholder';
const OWN_OTHER_S3_SECRET = 'own-other-secret-placeholder';
const VICTIM_S3_ENDPOINT = 'https://victim-storage.example';
const VICTIM_S3_BUCKET = 'victim-bucket-name';
const VICTIM_S3_KEY = 'victim-access-key-placeholder';
const VICTIM_S3_SECRET = 'victim-secret-placeholder';

/**
 * Returns the replacement id on every read after the first.
 * A single belongs-to load applies its query constraint on the first read,
 * so a later read of the same attribute must not select a different storage.
 */
class SecondReadStorageIdCast implements CastsAttributes
{
    public static int $reads = 0;

    public static int $replacementId = 0;

    public function get($model, string $key, $value, array $attributes): mixed
    {
        self::$reads++;

        if (self::$reads > 1) {
            return self::$replacementId;
        }

        return $value;
    }

    public function set($model, string $key, $value, array $attributes): mixed
    {
        return $value;
    }
}

beforeEach(function () {
    $this->attackerTeam = Team::factory()->create(['name' => 'Attacker Team']);
    $this->victimTeam = Team::factory()->create(['name' => 'Victim Team']);

    $this->member = User::factory()->create([
        'password' => Hash::make('placeholder-password'),
    ]);
    $this->attackerTeam->members()->attach($this->member->id, ['role' => 'member']);

    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]);
    openssl_pkey_export($key, $pem);
    $this->privateKey = PrivateKey::create([
        'name' => 'Attacker key',
        'private_key' => $pem,
        'team_id' => $this->attackerTeam->id,
    ]);

    $this->server = Server::factory()->create([
        'team_id' => $this->attackerTeam->id,
        'private_key_id' => $this->privateKey->id,
        'user' => 'root',
        'ip' => '10.1.0.10',
        'name' => 'Attacker server',
    ]);
    $this->destination = $this->server->standaloneDockers()->first();

    $project = Project::create([
        'name' => 'Attacker project',
        'team_id' => $this->attackerTeam->id,
    ]);
    $this->environment = $project->environments()->first();

    $this->database = StandalonePostgresql::create([
        'name' => 'app-db',
        'postgres_user' => 'app',
        'postgres_password' => 'placeholder-db-password',
        'postgres_db' => 'appdb',
        'status' => 'running',
        'destination_id' => $this->destination->id,
        'destination_type' => $this->destination->getMorphClass(),
        'environment_id' => $this->environment->id,
    ]);

    $this->ownStorage = makeStorage($this->attackerTeam, 'Own storage', OWN_S3_ENDPOINT, OWN_S3_BUCKET, OWN_S3_KEY, OWN_S3_SECRET);
    $this->ownOtherStorage = makeStorage($this->attackerTeam, 'Own other storage', OWN_OTHER_S3_ENDPOINT, OWN_OTHER_S3_BUCKET, OWN_OTHER_S3_KEY, OWN_OTHER_S3_SECRET);
    $this->victimStorage = makeStorage($this->victimTeam, 'Victim storage', VICTIM_S3_ENDPOINT, VICTIM_S3_BUCKET, VICTIM_S3_KEY, VICTIM_S3_SECRET);

    if (InstanceSettings::find(0) === null) {
        InstanceSettings::create(['id' => 0]);
    }

    $this->actingAs($this->member);
    session(['currentTeam' => $this->attackerTeam]);
    Cache::forget('team:'.$this->member->id);
});

test('creating a scheduled backup does not store another teams s3 storage', function () {
    Livewire::test(CreateScheduledBackup::class, ['database' => $this->database])
        ->set('frequency', 'daily')
        ->set('saveToS3', true)
        ->set('s3StorageId', $this->victimStorage->id)
        ->call('submit');

    expect(ScheduledDatabaseBackup::where('s3_storage_id', $this->victimStorage->id)->exists())->toBeFalse();
    expect(victimStorageUntouched($this->victimStorage))->toBeTrue();
});

test('creating a scheduled backup does not store another teams s3 storage when this team has none', function () {
    $this->ownStorage->update(['is_usable' => false]);
    $this->ownOtherStorage->update(['is_usable' => false]);

    Livewire::test(CreateScheduledBackup::class, ['database' => $this->database])
        ->set('frequency', 'daily')
        ->set('saveToS3', true)
        ->set('s3StorageId', $this->victimStorage->id)
        ->call('submit');

    expect(ScheduledDatabaseBackup::where('s3_storage_id', $this->victimStorage->id)->exists())->toBeFalse();
    expect(victimStorageUntouched($this->victimStorage))->toBeTrue();
});

test('creating a scheduled backup stores an s3 storage the team owns', function () {
    Livewire::test(CreateScheduledBackup::class, ['database' => $this->database])
        ->set('frequency', 'daily')
        ->set('saveToS3', true)
        ->set('s3StorageId', $this->ownStorage->id)
        ->call('submit');

    $backup = ScheduledDatabaseBackup::where('database_id', $this->database->id)->first();

    expect($backup)->not->toBeNull()
        ->and($backup->team_id)->toBe($this->attackerTeam->id)
        ->and($backup->s3_storage_id)->toBe($this->ownStorage->id)
        ->and($backup->save_s3)->toBeTrue();
});

test('saving a scheduled backup does not switch it to another teams s3 storage', function (string $action) {
    $backup = scheduledBackup($this, $this->ownStorage);

    Livewire::test(BackupEdit::class, [
        'backup' => $backup->fresh(),
        's3s' => $this->attackerTeam->s3s,
    ])
        ->set('saveS3', true)
        ->set('s3StorageId', $this->victimStorage->id)
        ->call($action);

    expect($backup->fresh()->s3_storage_id)->not->toBe($this->victimStorage->id);
    expect(victimStorageUntouched($this->victimStorage))->toBeTrue();
})->with(['submit', 'instantSave']);

test('saving a scheduled backup keeps an s3 storage the team owns', function () {
    $backup = scheduledBackup($this, $this->ownStorage);

    Livewire::test(BackupEdit::class, [
        'backup' => $backup->fresh(),
        's3s' => $this->attackerTeam->s3s,
    ])
        ->set('saveS3', true)
        ->set('s3StorageId', $this->ownOtherStorage->id)
        ->call('submit');

    expect($backup->fresh()->s3_storage_id)->toBe($this->ownOtherStorage->id)
        ->and($backup->fresh()->save_s3)->toBeTrue();
});

test('deleting a scheduled backup does not use another teams s3 storage', function () {
    $backup = scheduledBackup($this, $this->victimStorage);
    ScheduledDatabaseBackupExecution::create([
        'scheduled_database_backup_id' => $backup->id,
        'filename' => '/tmp/attacker-backup.dmp',
        'database_name' => 'appdb',
        'status' => 'success',
    ]);

    $built = collectS3Configs();

    Livewire::test(BackupEdit::class, [
        'backup' => $backup->fresh(),
        's3s' => $this->attackerTeam->s3s,
    ])
        ->set('delete_associated_backups_s3', true)
        ->call('delete', 'placeholder-password');

    expect(configsContain($built, VICTIM_S3_KEY, VICTIM_S3_SECRET, VICTIM_S3_ENDPOINT, VICTIM_S3_BUCKET))->toBeFalse();
    expect(victimStorageUntouched($this->victimStorage))->toBeTrue();
});

test('a database backup job uploads with the teams own s3 storage', function () {
    $backup = scheduledBackup($this, $this->ownStorage, ['save_s3' => true]);
    $built = runBackupJob($backup);

    expect(configsContain($built, OWN_S3_KEY, OWN_S3_SECRET, OWN_S3_ENDPOINT, OWN_S3_BUCKET))->toBeTrue();
    Process::assertRan(fn ($process) => commandContains($process, OWN_S3_SECRET) && commandContains($process, OWN_S3_BUCKET));
    Process::assertNotRan(fn ($process) => commandContains($process, VICTIM_S3_SECRET) || commandContains($process, VICTIM_S3_KEY));
});

test('a database backup job does not upload with another teams s3 storage', function () {
    $backup = scheduledBackup($this, $this->victimStorage, ['save_s3' => true]);
    $built = runBackupJob($backup);

    expect(configsContain($built, VICTIM_S3_KEY, VICTIM_S3_SECRET, VICTIM_S3_ENDPOINT, VICTIM_S3_BUCKET))->toBeFalse();
    Process::assertNotRan(fn ($process) => commandContainsAny($process, [VICTIM_S3_KEY, VICTIM_S3_SECRET, VICTIM_S3_ENDPOINT, VICTIM_S3_BUCKET]));
    expect(victimStorageUntouched($this->victimStorage))->toBeTrue();
});

test('a service database backup job does not upload with another teams s3 storage', function () {
    $service = Service::create([
        'name' => 'attacker-service',
        'environment_id' => $this->environment->id,
        'server_id' => $this->server->id,
        'destination_id' => $this->destination->id,
        'destination_type' => $this->destination->getMorphClass(),
        'docker_compose_raw' => "services: {}\n",
    ]);
    $serviceDatabase = ServiceDatabase::create([
        'name' => 'svc-postgres',
        'service_id' => $service->id,
        'status' => 'running',
        'image' => 'postgres:16-alpine',
    ]);
    $backup = ScheduledDatabaseBackup::create([
        'enabled' => true,
        'frequency' => '0 0 * * *',
        'save_s3' => true,
        's3_storage_id' => $this->victimStorage->id,
        'database_id' => $serviceDatabase->id,
        'database_type' => ServiceDatabase::class,
        'team_id' => $this->attackerTeam->id,
        'databases_to_backup' => 'appdb',
        'timeout' => 60,
    ]);

    $built = runBackupJob($backup);

    expect(configsContain($built, VICTIM_S3_KEY, VICTIM_S3_SECRET, VICTIM_S3_ENDPOINT, VICTIM_S3_BUCKET))->toBeFalse();
    Process::assertNotRan(fn ($process) => commandContainsAny($process, [VICTIM_S3_KEY, VICTIM_S3_SECRET, VICTIM_S3_ENDPOINT, VICTIM_S3_BUCKET]));
    expect(victimStorageUntouched($this->victimStorage))->toBeTrue();
});

test('a database backup job uses the storage it authorized when the storage id changes before upload', function () {
    $backup = scheduledBackup($this, $this->ownStorage, ['save_s3' => true]);
    $backup = $backup->fresh();

    SecondReadStorageIdCast::$reads = 0;
    SecondReadStorageIdCast::$replacementId = $this->victimStorage->id;
    $backup->mergeCasts([
        's3_storage_id' => SecondReadStorageIdCast::class,
    ]);

    $built = runBackupJob($backup);

    expect(SecondReadStorageIdCast::$reads)->toBeGreaterThan(0);
    expect(configsContain($built, VICTIM_S3_KEY, VICTIM_S3_SECRET, VICTIM_S3_ENDPOINT, VICTIM_S3_BUCKET))->toBeFalse();
    Process::assertNotRan(fn ($process) => commandContainsAny($process, [VICTIM_S3_KEY, VICTIM_S3_SECRET, VICTIM_S3_ENDPOINT, VICTIM_S3_BUCKET]));
    expect(victimStorageUntouched($this->victimStorage))->toBeTrue();
});

function makeStorage(Team $team, string $name, string $endpoint, string $bucket, string $key, string $secret): S3Storage
{
    return S3Storage::create([
        'name' => $name,
        'region' => 'us-east-1',
        'key' => $key,
        'secret' => $secret,
        'bucket' => $bucket,
        'endpoint' => $endpoint,
        'team_id' => $team->id,
        'is_usable' => true,
        'unusable_email_sent' => true,
    ]);
}

function scheduledBackup(object $test, S3Storage $storage, array $overrides = []): ScheduledDatabaseBackup
{
    return ScheduledDatabaseBackup::create(array_merge([
        'enabled' => true,
        'frequency' => '0 0 * * *',
        'save_s3' => true,
        's3_storage_id' => $storage->id,
        'database_id' => $test->database->id,
        'database_type' => StandalonePostgresql::class,
        'team_id' => $test->attackerTeam->id,
        'databases_to_backup' => 'appdb',
        'dump_all' => false,
        'timeout' => 60,
        'database_backup_retention_amount_locally' => 0,
        'database_backup_retention_days_locally' => 0,
        'database_backup_retention_max_storage_locally' => 0,
        'database_backup_retention_amount_s3' => 0,
        'database_backup_retention_days_s3' => 0,
        'database_backup_retention_max_storage_s3' => 0,
        'disable_local_backup' => false,
    ], $overrides));
}

function victimStorageUntouched(S3Storage $storage): bool
{
    $fresh = $storage->fresh();

    return $fresh->team_id === $storage->team_id
        && $fresh->endpoint === $storage->endpoint
        && $fresh->bucket === $storage->bucket
        && $fresh->key === $storage->key
        && $fresh->secret === $storage->secret
        && $fresh->is_usable === true
        && $fresh->unusable_email_sent === true;
}

function collectS3Configs(): ArrayObject
{
    $built = new ArrayObject;

    Storage::partialMock()
        ->shouldReceive('build')
        ->zeroOrMoreTimes()
        ->andReturnUsing(function (array $config) use ($built) {
            $built->append($config);
            $disk = Mockery::mock();
            $disk->shouldReceive('files')->andReturn([]);
            $disk->shouldReceive('delete')->andReturnTrue();

            return $disk;
        });

    return $built;
}

function runBackupJob(ScheduledDatabaseBackup $backup): ArrayObject
{
    Notification::fake();
    Event::fake([\App\Events\BackupCreated::class]);
    Process::fake([
        '*' => Process::result(output: "4096\n"),
    ]);

    $built = collectS3Configs();

    try {
        (new DatabaseBackupJob($backup))->handle();
    } catch (Throwable $e) {
        // The upload is recorded before a later failure. Assertions inspect that record.
    }

    return $built;
}

function configsContain(ArrayObject|array $configs, string ...$markers): bool
{
    foreach ($configs as $config) {
        $encoded = json_encode($config);
        foreach ($markers as $marker) {
            if ($encoded !== false && str_contains($encoded, $marker)) {
                return true;
            }
        }
    }

    return false;
}

function commandContains(object $process, string $marker): bool
{
    $command = $process->command;
    $command = is_array($command) ? implode("\n", $command) : (string) $command;

    return str_contains($command, $marker);
}

function commandContainsAny(object $process, array $markers): bool
{
    foreach ($markers as $marker) {
        if (commandContains($process, $marker)) {
            return true;
        }
    }

    return false;
}
