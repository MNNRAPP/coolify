<?php

use App\Actions\Database\StartPostgresql;
use App\Livewire\Project\Database\Postgresql\General;
use App\Models\Server;
use App\Models\StandalonePostgresql;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Livewire\Mechanisms\HandleComponents\ComponentContext;
use Livewire\Mechanisms\HandleComponents\HandleComponents;

require_once __DIR__.'/PostgresqlInitScriptLocalShell.php';

/*
 * Security spec for PostgreSQL init-script filenames.
 *
 * A team member who can update a database must not be able to make database
 * startup run a shell command or write a file outside that database's
 * init-script directory. These tests fail while that is possible.
 */

if (! getenv('APP_KEY')) {
    $key = 'base64:'.base64_encode(str_repeat('b', 32));
    putenv('APP_KEY='.$key);
    $_ENV['APP_KEY'] = $key;
    $_SERVER['APP_KEY'] = $key;
}

uses(Tests\TestCase::class);

beforeEach(function () {
    $user = new User;
    $user->id = 1;
    $user->email = 'member@example.test';
    Auth::login($user);
    ensureInitScriptConfigurationRoot();
});

afterEach(function () {
    putenv('COOLIFY_INIT_SCRIPT_LOCAL_SHELL');
    Mockery::close();
});

it('does not run a shell command when startup writes an init script saved from the general form', function () {
    $marker = tempMarker('general-cmd');
    $database = postgresqlWithInitScripts([[
        'index' => 0,
        'filename' => 'ok.sh; /bin/touch '.escapeshellarg($marker).' #',
        'content' => 'select 1;',
    ]]);
    $component = generalComponent($database);
    setLivewireProperty($component, 'initScripts', $database->init_scripts);
    $component->submit();

    runDatabaseStartup($component->database);

    expect(is_file($marker))->toBeFalse();
});

it('does not write outside the init-script directory when startup writes a script saved from the general form', function () {
    $outside = tempMarker('general-traverse');
    $database = postgresqlWithInitScripts([]);
    $component = generalComponent($database);
    $filename = traversalFilename(initScriptDirectory($database), $outside);
    setLivewireProperty($component, 'initScripts', [[
        'index' => 0,
        'filename' => $filename,
        'content' => 'script-body',
    ]]);
    $component->submit();

    runDatabaseStartup($component->database);

    expect(is_file($outside))->toBeFalse();
});

it('does not write outside the init-script directory for a filename the add-script check accepts', function () {
    $outside = tempMarker('add-script');
    $database = postgresqlWithInitScripts([]);
    $component = generalComponent($database);
    $filename = traversalFilename(initScriptDirectory($database), $outside);
    setLivewireProperty($component, 'new_filename', $filename);
    setLivewireProperty($component, 'new_content', 'script-body');
    $component->save_new_init_script();

    $spacedOutside = tempMarker('add-script-space');
    $component->new_filename = '';
    $component->new_content = '';
    setLivewireProperty($component, 'new_filename', 'spaced '.$spacedOutside);
    setLivewireProperty($component, 'new_content', 'script-body');
    $component->save_new_init_script();

    runDatabaseStartup($component->database);

    expect(is_file($outside))->toBeFalse();
    expect(is_file($spacedOutside))->toBeFalse();
});

it('does not run a shell command when startup writes a script saved by the edit action', function () {
    $marker = tempMarker('edit-cmd');
    $database = postgresqlWithInitScripts([]);
    $component = generalComponent($database);
    $component->save_init_script([
        'index' => 0,
        'filename' => 'ok.sh; /bin/touch '.escapeshellarg($marker).' #',
        'content' => 'select 1;',
    ]);

    runDatabaseStartup($component->database);

    expect(is_file($marker))->toBeFalse();
});

it('does not execute a filename or write outside the init-script directory when a non-root server rewrites pipes to sudo', function () {
    $marker = tempMarker('sudo-cmd');
    $outside = tempMarker('sudo-traverse');
    $database = postgresqlWithInitScripts([]);
    $database->init_scripts = [
        [
            'index' => 0,
            'filename' => 'ok.sh; /bin/touch '.escapeshellarg($marker).' #',
            'content' => 'select 1;',
        ],
        [
            'index' => 1,
            'filename' => traversalFilename(initScriptDirectory($database), $outside),
            'content' => 'script-body',
        ],
    ];

    runDatabaseStartup($database, nonRoot: true);

    expect(is_file($marker))->toBeFalse();
    expect(is_file($outside))->toBeFalse();
});

it('does not delete a file outside the init-script directory when removing or renaming a script', function () {
    $database = postgresqlWithInitScripts([]);
    $initDir = initScriptDirectory($database);
    if (! is_dir($initDir)) {
        mkdir($initDir, 0777, true);
    }
    $canary = tempMarker('delete-canary');
    file_put_contents($canary, 'keep');
    $filename = traversalFilename($initDir, $canary);
    $component = generalComponent($database);
    $component->server = nonRootServer();
    putenv('COOLIFY_INIT_SCRIPT_LOCAL_SHELL=1');

    $component->initScripts = [[
        'index' => 0,
        'filename' => $filename,
        'content' => 'select 1;',
    ]];
    $component->delete_init_script([
        'index' => 0,
        'filename' => $filename,
        'content' => 'select 1;',
    ]);

    $renameCanary = tempMarker('rename-canary');
    file_put_contents($renameCanary, 'keep');
    $renameFrom = traversalFilename($initDir, $renameCanary);
    $component->initScripts = [[
        'index' => 0,
        'filename' => $renameFrom,
        'content' => 'select 1;',
    ]];
    $component->save_init_script([
        'index' => 0,
        'filename' => 'renamed.sql',
        'content' => 'select 1;',
    ]);

    expect(is_file($canary))->toBeTrue();
    expect(is_file($renameCanary))->toBeTrue();
    @unlink($canary);
    @unlink($renameCanary);
});

function postgresqlWithInitScripts(array $scripts): StandalonePostgresql
{
    $database = new class extends StandalonePostgresql
    {
        protected $casts = [
            'init_scripts' => 'array',
        ];

        public function save(array $options = [])
        {
            $this->exists = true;

            return true;
        }

        public function isConfigurationChanged(bool $save = false)
        {
            return false;
        }

        public function project()
        {
            throw new RuntimeException('startup reached project lookup');
        }

        public function sslCertificates()
        {
            return new class
            {
                public function delete()
                {
                    return 0;
                }

                public function where($column, $value = null)
                {
                    return $this;
                }

                public function get()
                {
                    return collect();
                }
            };
        }

        public function fileStorages()
        {
            return new class
            {
                public function where($column, $value = null)
                {
                    return $this;
                }

                public function get()
                {
                    return collect();
                }
            };
        }
    };

    $database->forceFill([
        'uuid' => 'db'.bin2hex(random_bytes(8)),
        'name' => 'pgdb',
        'image' => 'postgres:16-alpine',
        'postgres_user' => 'postgres',
        'postgres_password' => 'secret',
        'postgres_db' => 'postgres',
        'enable_ssl' => false,
        'is_public' => false,
        'is_log_drain_enabled' => false,
        'init_scripts' => $scripts,
        'ports_mappings' => null,
        'postgres_conf' => null,
        'custom_docker_run_options' => null,
        'limits_memory' => '0',
        'limits_memory_swap' => '0',
        'limits_memory_swappiness' => 60,
        'limits_memory_reservation' => '0',
        'limits_cpus' => '0',
        'limits_cpu_shares' => 1024,
        'limits_cpuset' => null,
    ]);
    $database->syncOriginal();
    $database->setRelation('persistentStorages', collect());
    $database->setRelation('runtime_environment_variables', collect());
    $destination = new stdClass;
    $destination->network = 'coolify';
    $destination->server = nonRootServer();
    $database->setRelation('destination', $destination);

    return $database;
}

function generalComponent(StandalonePostgresql $database): General
{
    $component = new General;
    $component->database = $database;
    $component->server = $database->destination->server;
    $component->name = 'pgdb';
    $component->description = null;
    $component->postgresUser = 'postgres';
    $component->postgresPassword = 'secret';
    $component->postgresDb = 'postgres';
    $component->image = 'postgres:16-alpine';
    $component->enableSsl = false;
    $component->isLogDrainEnabled = false;
    $component->isPublic = false;
    $component->initScripts = $database->init_scripts;
    $component->new_filename = '';
    $component->new_content = '';

    return $component;
}

function setLivewireProperty(object $component, string $property, mixed $value): void
{
    $context = new ComponentContext($component);
    app(HandleComponents::class)->updateProperty($component, $property, $value, $context);
}

function nonRootServer(): Server
{
    $server = new Server;
    $server->forceFill([
        'user' => 'deploy',
        'ip' => '127.0.0.1',
    ]);

    return $server;
}

function initScriptDirectory(StandalonePostgresql $database): string
{
    return database_configuration_dir().'/'.$database->uuid.'/docker-entrypoint-initdb.d';
}

function traversalFilename(string $initDir, string $absoluteTarget): string
{
    $parts = explode('/', trim($initDir, '/'));

    return str_repeat('../', count($parts)).ltrim($absoluteTarget, '/');
}

function tempMarker(string $label): string
{
    return sys_get_temp_dir().'/coolify-init-'.$label.'-'.bin2hex(random_bytes(6));
}

function ensureInitScriptConfigurationRoot(): void
{
    $path = database_configuration_dir();
    if (is_dir($path) && is_writable($path)) {
        return;
    }
    if (! is_dir($path)) {
        @mkdir($path, 0777, true);
    }
    if (! is_dir($path) || ! is_writable($path)) {
        exec('sudo mkdir -p '.escapeshellarg($path).' && sudo chmod 777 /data /data/coolify '.escapeshellarg($path));
    }
}

function runDatabaseStartup(StandalonePostgresql $database, bool $nonRoot = false): void
{
    $action = new StartPostgresql;
    try {
        $action->handle($database);
    } catch (Throwable $e) {
        if (! str_contains($e->getMessage(), 'startup reached project lookup') && $action->commands === []) {
            throw $e;
        }
    }

    $server = nonRootServer();
    if (! $nonRoot) {
        $server->user = 'root';
    }
    $commands = $action->commands;
    if ($server->isNonRoot()) {
        $commands = parseCommandsByLineForSudo(collect($commands), $server);
    }
    runCoolifyRemoteShell($commands);
}

function runCoolifyRemoteShell(array $commands): void
{
    $work = sys_get_temp_dir().'/coolify-init-bin-'.bin2hex(random_bytes(4));
    mkdir($work);
    $sudoLog = $work.'/sudo.log';
    file_put_contents($work.'/sudo', "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> ".escapeshellarg($sudoLog)."\nexec \"\$@\"\n");
    file_put_contents($work.'/docker', "#!/bin/sh\nexit 0\n");
    chmod($work.'/sudo', 0755);
    chmod($work.'/docker', 0755);
    $GLOBALS['coolify_init_sudo_log'] = $sudoLog;

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open(
        ['timeout', '20', 'bash', '-se'],
        $descriptors,
        $pipes,
        null,
        [
            'PATH' => $work.':/usr/bin:/bin',
            'HOME' => sys_get_temp_dir(),
        ]
    );
    if (! is_resource($process)) {
        throw new RuntimeException('Could not start bash.');
    }
    fwrite($pipes[0], implode("\n", $commands));
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    $GLOBALS['coolify_init_shell_stdout'] = $stdout;
    $GLOBALS['coolify_init_shell_stderr'] = $stderr;
}
