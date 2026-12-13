<?php

use App\Http\Middleware\CanAccessTerminal;
use App\Http\Middleware\CanUpdateResource;
use App\Jobs\CoolifyTask;
use App\Livewire\Project\Database\Import;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\S3Storage;
use App\Models\Server;
use App\Models\StandalonePostgresql;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    Cache::flush();
    config(['constants.ssh.mux_enabled' => false]);

    if (! InstanceSettings::query()->whereKey(0)->exists()) {
        $settings = new InstanceSettings;
        $settings->id = 0;
        $settings->save();
    }

    $this->team = Team::factory()->create();
    $this->member = User::factory()->create();
    $this->team->members()->attach($this->member->id, ['role' => 'member']);

    $keyMaterial = shell_exec('openssl genpkey -algorithm ED25519 2>/dev/null');
    expect($keyMaterial)->toBeString()->not->toBeEmpty();

    $this->privateKey = PrivateKey::create([
        'name' => 'database-host-key',
        'private_key' => $keyMaterial,
        'team_id' => $this->team->id,
    ]);

    $this->server = Server::factory()->create([
        'team_id' => $this->team->id,
        'private_key_id' => $this->privateKey->id,
        'user' => 'root',
        'ip' => '127.0.0.1',
    ]);
    $this->destination = $this->server->standaloneDockers()->first();

    $this->project = Project::create([
        'name' => 'Import project',
        'team_id' => $this->team->id,
    ]);
    $this->environment = $this->project->environments()->first();
    $this->database = StandalonePostgresql::create([
        'name' => 'app-db',
        'postgres_password' => 'placeholder-db-password',
        'destination_id' => $this->destination->id,
        'destination_type' => $this->destination->getMorphClass(),
        'environment_id' => $this->environment->id,
        'status' => 'running:healthy',
    ]);

    $this->actingAs($this->member);
    session(['currentTeam' => $this->team]);
});

test('a team member reaches database import while the terminal stays limited to admins and owners', function () {
    expect($this->member->can('canAccessTerminal'))->toBeFalse()
        ->and($this->member->can('update', $this->database))->toBeTrue();

    $importRequest = Request::create(route('project.database.import-backups', importRouteParameters($this)), 'GET');
    $importRequest->setUserResolver(fn () => $this->member);
    $importResponse = app(CanUpdateResource::class)->handle($importRequest, fn () => response('import-open', 200));
    expect($importResponse->getStatusCode())->toBe(200);

    $terminalRequest = Request::create(route('project.database.command', importRouteParameters($this)), 'GET');
    $terminalRequest->setUserResolver(fn () => $this->member);
    $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    app(CanAccessTerminal::class)->handle($terminalRequest, fn () => response('terminal-open', 200));
});

test('a signed-in user from another team cannot open this database import', function () {
    auth()->logout();
    $outsider = User::factory()->create();
    $otherTeam = Team::factory()->create();
    $otherTeam->members()->attach($outsider->id, ['role' => 'member']);
    $this->actingAs($outsider);
    session(['currentTeam' => $otherTeam]);
    Cache::flush();

    bindDatabaseImportRoute($this->project, $this->environment, $this->database);

    expect(fn () => app('livewire')->mount(Import::class))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
});

test('an untampered import copies into the database that was loaded for the team', function () {
    [$log] = importAndRunHostCommands($this, [
        'customLocation' => '/etc/hostname',
    ]);

    $arguments = dockerArguments($log);
    expect($arguments)->not->toBeEmpty();
    expect(implode("\n", $arguments))->toContain($this->database->fresh()->uuid);
});

test('a team member cannot make database import run a shell command through the container name', function () {
    $marker = tempMarker();
    $clientContainer = 'client-container-name$(touch '.escapeshellarg($marker).')';

    [$log] = importAndRunHostCommands($this, [
        'container' => $clientContainer,
        'customLocation' => '/etc/hostname',
    ]);

    expect(is_file($marker))->toBeFalse();
    assertHostCommandsStayOnAuthorizedDatabase($log, $this->database->fresh()->uuid, 'client-container-name');
});

test('a team member cannot retarget import at another container on the database server', function () {
    [$log] = importAndRunHostCommands($this, [
        'container' => 'other-workload',
        'customLocation' => '/etc/hostname',
    ]);

    assertHostCommandsStayOnAuthorizedDatabase($log, $this->database->fresh()->uuid, 'other-workload');
});

test('uploading a backup does not run a shell command supplied as the container name', function () {
    $marker = tempMarker();
    $clientContainer = 'client-container-name$(touch '.escapeshellarg($marker).')';
    Storage::put('upload/'.$this->database->uuid.'/restore', 'placeholder-backup');
    Process::fake();

    [$log] = importAndRunHostCommands($this, [
        'container' => $clientContainer,
        'customLocation' => '',
    ]);

    expect(is_file($marker))->toBeFalse();
    assertHostCommandsStayOnAuthorizedDatabase($log, $this->database->fresh()->uuid, 'client-container-name');
});

test('restoring from s3 does not run a shell command supplied as the container name', function () {
    $storage = S3Storage::create([
        'name' => 'team-bucket',
        'key' => 'placeholder-s3-key',
        'secret' => 'placeholder-s3-secret',
        'bucket' => 'team-bucket',
        'endpoint' => 'http://127.0.0.1:9000',
        'team_id' => $this->team->id,
        'is_usable' => true,
    ]);
    $marker = tempMarker();
    $clientContainer = 'client-container-name$(touch '.escapeshellarg($marker).')';

    [$log] = importAndRunHostCommands($this, [
        'container' => $clientContainer,
    ], [[
        'method' => 'restoreFromS3',
        'params' => [],
        'path' => '',
    ]], [
        [
            's3StorageId' => $storage->id,
            's3Path' => 'backups/db.sql',
        ],
        [
            's3FileSize' => 128,
        ],
    ]);

    expect(is_file($marker))->toBeFalse();
    assertHostCommandsStayOnAuthorizedDatabase($log, $this->database->fresh()->uuid, 'client-container-name');
});

test('a non-root database server still does not execute the container name as a shell command', function () {
    $this->server->update(['user' => 'deploy']);
    $marker = tempMarker();
    $clientContainer = 'client-container-name$(touch '.escapeshellarg($marker).')';

    [$log] = importAndRunHostCommands($this, [
        'container' => $clientContainer,
        'customLocation' => '/etc/hostname',
    ]);

    expect(is_file($marker))->toBeFalse();
    assertHostCommandsStayOnAuthorizedDatabase($log, $this->database->fresh()->uuid, 'client-container-name');
});

function importRouteParameters(object $test): array
{
    return [
        'project_uuid' => $test->project->uuid,
        'environment_uuid' => $test->environment->uuid,
        'database_uuid' => $test->database->uuid,
    ];
}

function bindDatabaseImportRoute(Project $project, Environment $environment, StandalonePostgresql $database): void
{
    $url = route('project.database.import-backups', [
        'project_uuid' => $project->uuid,
        'environment_uuid' => $environment->uuid,
        'database_uuid' => $database->uuid,
    ]);
    $request = Request::create($url, 'GET');
    $router = app('router');
    $route = $router->getRoutes()->match($request);
    $current = new ReflectionProperty($router, 'current');
    $current->setValue($router, $route);
    $request->setRouteResolver(fn () => $route);
    app()->instance('request', $request);
}

function tempMarker(): string
{
    $marker = sys_get_temp_dir().'/coolify-import-marker-'.bin2hex(random_bytes(8));
    @unlink($marker);

    return $marker;
}

/**
 * Open import as the signed-in member, apply the client container name the way a
 * Livewire update does, then run every queued host script with bash -se.
 * That is the interpreter SshMultiplexingHelper::generateSshCommand starts on the server.
 *
 * @return array{0: string, 1: array<int, string>}
 */
function importAndRunHostCommands(object $test, array $updates, ?array $calls = null, array $prelude = []): array
{
    bindDatabaseImportRoute($test->project, $test->environment, $test->database);
    Bus::fake([CoolifyTask::class]);
    $before = (int) (Activity::query()->max('id') ?? 0);

    $html = app('livewire')->mount(Import::class);
    $snapshot = \Livewire\Drawer\Utils::extractAttributeDataFromHtml($html, 'wire:snapshot');
    $calls ??= [[
        'method' => 'runImport',
        'params' => [],
        'path' => '',
    ]];

    try {
        foreach ($prelude as $step) {
            [$snapshot] = app('livewire')->update($snapshot, $step, []);
        }
        app('livewire')->update($snapshot, $updates, $calls);
    } catch (CannotUpdateLockedPropertyException) {
        // The client is not allowed to replace the container name.
    } catch (\Illuminate\Auth\Access\AuthorizationException) {
        // The member was refused before a host command was queued.
    }

    $commands = Activity::query()
        ->where('id', '>', $before)
        ->get()
        ->map(fn (Activity $activity) => $activity->getExtraProperty('command'))
        ->filter(fn ($command) => is_string($command) && $command !== '')
        ->values()
        ->all();

    $log = tempnam(sys_get_temp_dir(), 'docker-args-');
    file_put_contents($log, '');
    foreach ($commands as $command) {
        runHostScript($command, $log);
    }

    return [$log, $commands];
}

function runHostScript(string $command, string $dockerLog): void
{
    $bin = sys_get_temp_dir().'/coolify-import-bin-'.bin2hex(random_bytes(4));
    mkdir($bin);
    file_put_contents($bin.'/docker', <<<'SH'
#!/bin/sh
printf '%s\0' "$@" >> "$DOCKER_ARG_LOG"
printf '\n' >> "$DOCKER_ARG_LOG"
exit 0
SH);
    file_put_contents($bin.'/sudo', <<<'SH'
#!/bin/sh
exec "$@"
SH);
    chmod($bin.'/docker', 0755);
    chmod($bin.'/sudo', 0755);

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open(['/bin/bash', '-se'], $descriptors, $pipes, null, [
        'PATH' => $bin.':/usr/bin:/bin',
        'DOCKER_ARG_LOG' => $dockerLog,
        'HOME' => sys_get_temp_dir(),
    ]);
    expect($process)->not->toBeFalse();
    fwrite($pipes[0], $command);
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
}

function dockerArguments(string $log): array
{
    if (! is_file($log)) {
        return [];
    }
    $lines = array_filter(explode("\n", (string) file_get_contents($log)), fn ($line) => $line !== '');
    $arguments = [];
    foreach ($lines as $line) {
        foreach (explode("\0", $line) as $argument) {
            if ($argument !== '') {
                $arguments[] = $argument;
            }
        }
    }

    return $arguments;
}

function assertHostCommandsStayOnAuthorizedDatabase(string $log, string $authorizedUuid, string $clientContainer): void
{
    $rendered = implode("\0", dockerArguments($log));
    expect($rendered)->not->toContain($clientContainer);
    if ($rendered !== '') {
        expect($rendered)->toContain($authorizedUuid);
    }
}
