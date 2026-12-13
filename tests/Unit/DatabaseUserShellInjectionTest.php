<?php

/**
 * Database usernames are interpolated into the remote startup and backup scripts
 * that Coolify sends to the server over SSH. Those scripts run as `bash -se`
 * (see SshMultiplexingHelper::generateSshCommand). A username that closes the
 * surrounding quotes or inserts shell separators must not run an extra command
 * as that SSH account.
 *
 * These tests fail while that injection works and pass once a username can no
 * longer cause a second command to run.
 */

use App\Actions\Database\StartMysql;
use App\Actions\Database\StartPostgresql;
use App\Jobs\DatabaseBackupJob;
use App\Models\Environment;
use App\Models\Project;
use App\Models\ScheduledDatabaseBackup;
use App\Models\Server;
use App\Models\SslCertificate;
use App\Models\StandaloneMysql;
use App\Models\StandalonePostgresql;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    if (blank(config('app.key'))) {
        config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
    }
});

afterEach(function () {
    $markers = &injectionMarkerStore();
    foreach ($markers as $marker) {
        if (is_file($marker)) {
            unlink($marker);
        }
    }
    $markers = [];
});

test('postgresql ssl startup does not run a command embedded in the database user', function () {
    $marker = injectionMarker('pg-startup');
    $user = "pg' || true; touch {$marker} #";

    expect(startupDoesNotRunEmbeddedCommand(
        fn (string $candidate) => startupCommands(new StartPostgresql, postgresqlWithUser($candidate)),
        $user,
        $marker,
    ))->toBeFalse();
});

test('mysql ssl startup does not run a command embedded in the database user', function () {
    $marker = injectionMarker('mysql-startup');
    $user = "mysql' || true; touch {$marker} #";

    expect(startupDoesNotRunEmbeddedCommand(
        fn (string $candidate) => startupCommands(new StartMysql, mysqlWithUser($candidate)),
        $user,
        $marker,
    ))->toBeFalse();
});

test('postgresql backup does not run a command embedded in the database user when dumping every database', function () {
    $marker = injectionMarker('pg-backup-all');
    $user = "pg || true; touch {$marker} #";

    $script = postgresBackupScript($user, dumpAll: true, databaseName: 'appdb');

    expect(remoteScriptRunsPayload(explode("\n", $script), $marker))->toBeFalse();
});

test('postgresql backup does not run a command embedded in the database user when dumping one database', function () {
    $marker = injectionMarker('pg-backup-one');
    $user = "pg || true; touch {$marker} #";

    $script = postgresBackupScript($user, dumpAll: false, databaseName: 'appdb');

    expect(remoteScriptRunsPayload(explode("\n", $script), $marker))->toBeFalse();
});

test('a normal postgresql user still produces a startup script that does not run an extra command', function () {
    $marker = injectionMarker('pg-benign');
    $commands = startupCommands(new StartPostgresql, postgresqlWithUser('app_user'));

    expect(collect($commands)->contains(fn ($line) => is_string($line) && str_contains($line, 'app_user')))->toBeTrue();
    expect(remoteScriptRunsPayload($commands, $marker))->toBeFalse();
});

function &injectionMarkerStore(): array
{
    static $markers = [];

    return $markers;
}

function injectionMarker(string $name): string
{
    $marker = sys_get_temp_dir().'/coolify-'.$name.'-'.bin2hex(random_bytes(8));
    $markers = &injectionMarkerStore();
    $markers[] = $marker;

    return $marker;
}

/**
 * Run the same remote script bash would run, and report whether the payload created the marker.
 *
 * When the action refuses the username before building a script, nothing is executed.
 * When it builds a script, every line is executed by `bash -se`, including lines that
 * only carry the username inside data, so a quote that breaks out is actually run.
 */
function remoteScriptRunsPayload(array $commands, string $marker): bool
{
    if ($commands === []) {
        return is_file($marker);
    }

    prepareRemoteScriptEnvironment();

    $bin = sys_get_temp_dir().'/coolify-docker-stub-'.bin2hex(random_bytes(4));
    mkdir($bin);
    file_put_contents($bin.'/docker', "#!/bin/sh\nexit 0\n");
    chmod($bin.'/docker', 0755);

    $script = implode("\n", $commands)."\n";
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open(
        ['bash', '-se'],
        $descriptors,
        $pipes,
        null,
        ['PATH' => $bin.':/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin']
    );

    if (! is_resource($process)) {
        throw new RuntimeException('Could not start bash -se to run the remote script.');
    }

    fwrite($pipes[0], $script);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);

    // set -e stops the script on the first failing command. If it stops before the
    // username line, a missing marker would hide the injection, so that is a harness failure.
    if ($exit !== 0 && ! is_file($marker)) {
        throw new RuntimeException("Remote script stopped before it could run the database user (exit {$exit}): {$stderr}\n{$stdout}");
    }

    return is_file($marker);
}

function prepareRemoteScriptEnvironment(): void
{
    if (is_dir('/data/coolify') && is_writable('/data/coolify')) {
        return;
    }

    if (! is_dir('/data/coolify')) {
        @mkdir('/data/coolify', 0777, true);
    }

    if (! is_dir('/data/coolify') || ! is_writable('/data/coolify')) {
        throw new RuntimeException('The remote script writes under /data/coolify, which is not writable here.');
    }
}

function startupCommands(StartPostgresql|StartMysql $action, StandalonePostgresql|StandaloneMysql $database): array
{
    try {
        $action->handle($database);
    } catch (Throwable) {
        // Remote SSH is not required. The script is already on the action when generation finishes,
        // and a rejection leaves that script without the injected command.
    }

    return $action->commands;
}

/**
 * A fix may refuse the username or keep it in the script as data.
 * Refusal is only accepted when a normal username still produces a finished startup script.
 */
function startupDoesNotRunEmbeddedCommand(callable $buildCommands, string $user, string $marker): bool
{
    $commands = $buildCommands($user);
    $carriesPayload = collect($commands)->contains(
        fn ($line) => is_string($line) && str_contains($line, $marker)
    );

    if (! $carriesPayload) {
        $benign = $buildCommands('app_user');
        expect(collect($benign)->contains(fn ($line) => is_string($line) && str_contains($line, 'app_user')))->toBeTrue();
        expect(remoteScriptRunsPayload($benign, $marker))->toBeFalse();

        return is_file($marker);
    }

    return remoteScriptRunsPayload($commands, $marker);
}

function postgresBackupScript(string $user, bool $dumpAll, string $databaseName): string
{
    useSqliteForPrivateKeyLookup();

    $captured = [];
    Process::fake(function ($process) use (&$captured) {
        $captured[] = $process->command;

        return Process::result(output: '', errorOutput: '', exitCode: 0);
    });

    $server = backupServer();
    $database = postgresqlWithUser($user);
    $database->uuid = 'backupdbuuid';
    $database->setRelation('destination', destinationFor($server));

    $backup = new ScheduledDatabaseBackup;
    $backup->dump_all = $dumpAll;
    $backup->timeout = 30;

    $job = new DatabaseBackupJob($backup);
    $job->database = $database;
    $job->server = $server;
    $job->container_name = $database->uuid;
    $job->backup_dir = '/data/coolify/backups/databases/team-1/app';
    $job->backup_location = $job->backup_dir.'/dump.dmp';
    $job->postgres_password = 'placeholder-password';
    $job->timeout = 30;

    $method = new ReflectionMethod(DatabaseBackupJob::class, 'backup_standalone_postgresql');
    $method->setAccessible(true);

    try {
        $method->invoke($job, $databaseName);
    } catch (Throwable $e) {
        $script = sshScriptFromCapturedCommands($captured);
        if ($script === null) {
            throw $e;
        }

        return $script;
    }

    $script = sshScriptFromCapturedCommands($captured);
    if ($script === null) {
        throw new RuntimeException('PostgreSQL backup did not build a remote script.');
    }

    return $script;
}

function sshScriptFromCapturedCommands(array $captured): ?string
{
    foreach ($captured as $command) {
        if (! is_string($command) || ! str_contains($command, 'bash -se')) {
            continue;
        }

        $lines = explode("\n", $command);
        array_shift($lines);
        array_pop($lines);

        return implode("\n", $lines);
    }

    return null;
}

function useSqliteForPrivateKeyLookup(): void
{
    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ],
    ]);

    DB::purge('sqlite');
    DB::reconnect('sqlite');

    Schema::connection('sqlite')->dropAllTables();
    Schema::connection('sqlite')->create('private_keys', function ($table) {
        $table->id();
        $table->string('uuid')->nullable();
        $table->text('private_key')->nullable();
        $table->string('name')->nullable();
        $table->text('description')->nullable();
        $table->string('fingerprint')->nullable();
        $table->boolean('is_git_related')->default(false);
        $table->unsignedBigInteger('team_id')->nullable();
        $table->timestamps();
    });

    DB::table('private_keys')->insert([
        'id' => 1,
        'uuid' => 'test-key',
        'name' => 'test',
        'private_key' => encrypt('placeholder-not-a-real-private-key'),
        'is_git_related' => false,
        'team_id' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function backupServer(): Server
{
    $server = new Server;
    $server->forceFill([
        'id' => 1,
        'uuid' => 'serveruuid',
        'ip' => '127.0.0.1',
        'port' => 22,
        'user' => 'root',
        'private_key_id' => 1,
    ]);
    $settings = new stdClass;
    $settings->force_disabled = false;
    $settings->is_cloudflare_tunnel = false;
    $server->setRelation('settings', $settings);

    return $server;
}

function postgresqlWithUser(string $user): StandalonePostgresql
{
    $database = new class extends StandalonePostgresql
    {
        public function fileStorages()
        {
            return new class
            {
                public function get()
                {
                    return collect();
                }

                public function where(...$arguments)
                {
                    return $this;
                }
            };
        }

        public function sslCertificates()
        {
            return new class
            {
                public function first()
                {
                    return new SslCertificate;
                }

                public function delete() {}

                public function where(...$arguments)
                {
                    return $this;
                }
            };
        }
    };

    $database->forceFill([
        'id' => 7,
        'uuid' => 'pgdbuuid',
        'name' => 'appdb',
        'postgres_user' => $user,
        'postgres_password' => 'placeholder-password',
        'postgres_db' => 'appdb',
        'postgres_conf' => "listen_addresses = '*'",
        'image' => 'postgres:16',
        'enable_ssl' => true,
        'custom_docker_run_options' => '',
        'ports_mappings' => null,
        'init_scripts' => null,
        'is_log_drain_enabled' => false,
        'limits_memory' => '0',
        'limits_memory_swap' => '0',
        'limits_memory_swappiness' => 0,
        'limits_memory_reservation' => '0',
        'limits_cpus' => '0',
        'limits_cpuset' => null,
        'limits_cpu_shares' => 1024,
    ]);

    $server = new class extends Server
    {
        public function sslCertificates()
        {
            return new class
            {
                public function where(...$arguments)
                {
                    return $this;
                }

                public function first()
                {
                    return new SslCertificate;
                }
            };
        }

        public function isLogDrainEnabled()
        {
            return false;
        }
    };
    $server->forceFill([
        'id' => 1,
        'uuid' => 'serveruuid',
        'ip' => '127.0.0.1',
        'user' => 'root',
        'port' => 22,
    ]);

    $project = new Project;
    $project->forceFill(['name' => 'project', 'uuid' => 'projectuuid']);
    $environment = new Environment;
    $environment->forceFill(['name' => 'production', 'uuid' => 'envuuid']);
    $environment->setRelation('project', $project);

    $database->setRelation('environment', $environment);
    $database->setRelation('destination', destinationFor($server));
    $database->setRelation('persistentStorages', collect());
    $database->setRelation('runtime_environment_variables', collect());

    return $database;
}

function mysqlWithUser(string $user): StandaloneMysql
{
    $database = new class extends StandaloneMysql
    {
        public function fileStorages()
        {
            return new class
            {
                public function get()
                {
                    return collect();
                }

                public function where(...$arguments)
                {
                    return $this;
                }
            };
        }

        public function sslCertificates()
        {
            return new class
            {
                public function first()
                {
                    return new SslCertificate;
                }

                public function delete() {}

                public function where(...$arguments)
                {
                    return $this;
                }
            };
        }
    };

    $database->forceFill([
        'id' => 8,
        'uuid' => 'mysqldbuuid',
        'name' => 'appdb',
        'mysql_user' => $user,
        'mysql_password' => 'placeholder-password',
        'mysql_root_password' => 'placeholder-password',
        'mysql_database' => 'appdb',
        'mysql_conf' => null,
        'image' => 'mysql:8',
        'enable_ssl' => true,
        'custom_docker_run_options' => '',
        'ports_mappings' => null,
        'is_log_drain_enabled' => false,
        'limits_memory' => '0',
        'limits_memory_swap' => '0',
        'limits_memory_swappiness' => 0,
        'limits_memory_reservation' => '0',
        'limits_cpus' => '0',
        'limits_cpuset' => null,
        'limits_cpu_shares' => 1024,
    ]);

    $server = new class extends Server
    {
        public function sslCertificates()
        {
            return new class
            {
                public function where(...$arguments)
                {
                    return $this;
                }

                public function first()
                {
                    return new SslCertificate;
                }
            };
        }

        public function isLogDrainEnabled()
        {
            return false;
        }
    };
    $server->forceFill([
        'id' => 1,
        'uuid' => 'serveruuid',
        'ip' => '127.0.0.1',
        'user' => 'root',
        'port' => 22,
    ]);

    $project = new Project;
    $project->forceFill(['name' => 'project', 'uuid' => 'projectuuid']);
    $environment = new Environment;
    $environment->forceFill(['name' => 'production', 'uuid' => 'envuuid']);
    $environment->setRelation('project', $project);

    $database->setRelation('environment', $environment);
    $database->setRelation('destination', destinationFor($server));
    $database->setRelation('persistentStorages', collect());
    $database->setRelation('runtime_environment_variables', collect());

    return $database;
}

function destinationFor(Server $server): stdClass
{
    $destination = new stdClass;
    $destination->server = $server;
    $destination->network = 'coolify';

    return $destination;
}
