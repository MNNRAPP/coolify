<?php

namespace App\Livewire\Project\Database\Postgresql {
    if (! function_exists(__NAMESPACE__.'\\instant_remote_process')) {
        function instant_remote_process(mixed $command, mixed $server, bool $throwError = true, bool $no_sudo = false, ?int $timeout = null, bool $disableMultiplexing = false): ?string
        {
            if (empty($GLOBALS['coolify_stub_remote_process'])) {
                return \instant_remote_process($command, $server, $throwError, $no_sudo, $timeout, $disableMultiplexing);
            }

            $commands = $command instanceof \Illuminate\Support\Collection ? $command->all() : (array) $command;
            $GLOBALS['coolify_recorded_remote_commands'][] = $commands;

            $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $process = proc_open(['bash', '-se'], $spec, $pipes);
            if (is_resource($process)) {
                fwrite($pipes[0], implode("\n", $commands)."\n");
                fclose($pipes[0]);
                stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                stream_get_contents($pipes[2]);
                fclose($pipes[2]);
                proc_close($process);
            }

            return '';
        }
    }
}

namespace App\Actions\Database {
    if (! function_exists(__NAMESPACE__.'\\instant_remote_process')) {
        function instant_remote_process(mixed $command, mixed $server, bool $throwError = true, bool $no_sudo = false, ?int $timeout = null, bool $disableMultiplexing = false): ?string
        {
            if (empty($GLOBALS['coolify_stub_remote_process'])) {
                return \instant_remote_process($command, $server, $throwError, $no_sudo, $timeout, $disableMultiplexing);
            }

            $commands = $command instanceof \Illuminate\Support\Collection ? $command->all() : (array) $command;
            $GLOBALS['coolify_recorded_remote_commands'][] = $commands;

            return '';
        }
    }
}

namespace {

    use App\Actions\Database\StartPostgresql;
    use App\Livewire\Project\Database\Postgresql\General;
    use App\Models\Server;
    use App\Models\StandalonePostgresql;
    use App\Models\User;
    use Illuminate\Support\Facades\Process;
    use Tests\TestCase;

    uses(TestCase::class);

    beforeEach(function () {
        $GLOBALS['coolify_stub_remote_process'] = true;
        $GLOBALS['coolify_recorded_remote_commands'] = [];

        $user = new class extends User
        {
            public function currentTeam()
            {
                return null;
            }
        };
        $user->forceFill([
            'id' => 1,
            'name' => 'Team Member',
            'email' => 'member@example.test',
        ]);
        $this->actingAs($user);
    });

    afterEach(function () {
        $GLOBALS['coolify_stub_remote_process'] = false;
        $GLOBALS['coolify_recorded_remote_commands'] = [];
    });

    /**
     * @param  array<int, array{index: int, filename: string, content: string}>  $initScripts
     * @return array<int, string>
     */
    function postgresqlStartupInitCommands(string $configurationDir, array $initScripts): array
    {
        $database = new StandalonePostgresql;
        $database->uuid = 'startup-database';
        $database->init_scripts = $initScripts;

        $action = new StartPostgresql;
        $action->database = $database;
        $action->configuration_dir = $configurationDir;
        $action->commands = [];

        $method = new ReflectionMethod(StartPostgresql::class, 'generate_init_scripts');
        $method->setAccessible(true);
        $method->invoke($action);

        return $action->commands;
    }

    /**
     * Run the command list the way the destination server runs it.
     *
     * remote_process() joins lines with newlines. RunRemoteProcess sends that
     * script to `bash -se` on the server. Non-root servers pass the lines through
     * parseCommandsByLineForSudo() first. The sudo shim only lets the test host
     * run the same transformed text; it does not rewrite the init-script line.
     *
     * @param  array<int, string>  $commands
     */
    function executeStartupScript(array $commands, bool $nonRoot): void
    {
        if ($nonRoot) {
            $server = new Server;
            $server->user = 'deploy';
            $commands = parseCommandsByLineForSudo(collect($commands), $server);
            array_unshift($commands, 'sudo() { "$@"; }');
        }

        $script = implode("\n", $commands)."\n";
        Process::input($script)->timeout(15)->run(['bash', '-se']);
    }

    function shellMarker(string $directory, string $label): string
    {
        return $directory.'/marker-'.$label;
    }

    /**
     * @param  array<int, array{index: int, filename: string, content: string}>  $initScripts
     */
    function assertStartupDoesNotExecuteFilename(array $initScripts, string $marker, string $contentMarker): void
    {
        $configurationDir = sys_get_temp_dir().'/pg-init-'.bin2hex(random_bytes(4));
        mkdir($configurationDir.'/docker-entrypoint-initdb.d', 0777, true);

        try {
            $commands = null;
            $rejected = false;

            try {
                $commands = postgresqlStartupInitCommands($configurationDir, $initScripts);
            } catch (Throwable $exception) {
                $rejected = true;
            }

            if (! $rejected && is_array($commands)) {
                executeStartupScript($commands, nonRoot: false);
                executeStartupScript(postgresqlStartupInitCommands($configurationDir, $initScripts), nonRoot: true);
            }

            expect(is_file($marker))->toBeFalse();
            expect(is_file($contentMarker))->toBeFalse();
        } finally {
            if (is_dir($configurationDir)) {
                $files = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($configurationDir, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($files as $file) {
                    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
                }
                rmdir($configurationDir);
            }
        }
    }

    function memoryPostgresql(): StandalonePostgresql
    {
        return new class extends StandalonePostgresql
        {
            protected $appends = [];

            public function save(array $options = []): bool
            {
                return true;
            }

            public function isConfigurationChanged(bool $save = false): bool
            {
                return false;
            }
        };
    }

    function postgresqlGeneral(StandalonePostgresql $database): General
    {
        $component = new General;
        $component->database = $database;
        $component->server = new Server;
        $component->name = 'App Database';
        $component->description = null;
        $component->postgresUser = 'app';
        $component->postgresPassword = 'placeholder';
        $component->postgresDb = 'app';
        $component->postgresInitdbArgs = null;
        $component->postgresHostAuthMethod = null;
        $component->postgresConf = null;
        $component->initScripts = $database->init_scripts ?? [];
        $component->image = 'postgres:16-alpine';
        $component->portsMappings = null;
        $component->isPublic = false;
        $component->publicPort = null;
        $component->isLogDrainEnabled = false;
        $component->customDockerRunOptions = null;
        $component->enableSsl = false;
        $component->sslMode = null;
        $component->new_filename = '';
        $component->new_content = '';

        return $component;
    }

    function logDrainServer(): Server
    {
        $settings = new stdClass;
        $settings->is_logdrain_newrelic_enabled = false;
        $settings->is_logdrain_highlight_enabled = false;
        $settings->is_logdrain_axiom_enabled = false;
        $settings->is_logdrain_custom_enabled = true;

        $server = new Server;
        $server->setRelation('settings', $settings);

        return $server;
    }

    /**
     * @param  array<int, array{index: int, filename: string, content: string}>|null  $stored
     */
    function storedFilenameExecutes(?array $stored, string $marker, string $contentMarker): void
    {
        $scripts = $stored ?? [];
        if ($scripts === []) {
            expect(is_file($marker))->toBeFalse();
            expect(is_file($contentMarker))->toBeFalse();

            return;
        }

        assertStartupDoesNotExecuteFilename($scripts, $marker, $contentMarker);
    }

    test('postgresql startup does not execute shell metacharacters in a stored init script filename', function (string $label, string $filename) {
        $work = sys_get_temp_dir().'/pg-marker-'.bin2hex(random_bytes(4));
        mkdir($work, 0777, true);
        $marker = shellMarker($work, $label);
        $contentMarker = shellMarker($work, $label.'-content');
        $filename = str_replace('__MARKER__', $marker, $filename);
        $content = 'SELECT 1; touch '.$contentMarker;

        try {
            assertStartupDoesNotExecuteFilename([
                ['index' => 0, 'filename' => $filename, 'content' => $content],
            ], $marker, $contentMarker);
        } finally {
            if (is_file($marker)) {
                unlink($marker);
            }
            if (is_file($contentMarker)) {
                unlink($contentMarker);
            }
            rmdir($work);
        }
    })->with([
        'semicolon' => ['semicolon', 'init.sql; touch __MARKER__ #'],
        'command substitution' => ['command-substitution', '$(touch __MARKER__)'],
        'backticks' => ['backticks', '`touch __MARKER__`'],
        'newline' => ['newline', "init.sql\ntouch __MARKER__\n"],
        'pipe' => ['pipe', 'init.sql | touch __MARKER__'],
        'and' => ['and', 'init.sql && touch __MARKER__'],
        'redirect' => ['redirect', 'init.sql > __MARKER__'],
    ]);

    test('postgresql startup still writes a shell-safe init script', function () {
        $configurationDir = sys_get_temp_dir().'/pg-init-safe-'.bin2hex(random_bytes(4));
        $content = "SELECT 'ok';";
        mkdir($configurationDir.'/docker-entrypoint-initdb.d', 0777, true);

        try {
            $commands = postgresqlStartupInitCommands($configurationDir, [
                ['index' => 0, 'filename' => '01-init.sql', 'content' => $content],
            ]);
            executeStartupScript($commands, nonRoot: false);

            $path = $configurationDir.'/docker-entrypoint-initdb.d/01-init.sql';
            expect(is_file($path))->toBeTrue();
            expect(file_get_contents($path))->toBe($content);
        } finally {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($configurationDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($configurationDir);
        }
    });

    test('saving an init script through the edit action does not leave a filename the startup shell executes', function (string $label, string $filename) {
        $work = sys_get_temp_dir().'/pg-save-'.bin2hex(random_bytes(4));
        mkdir($work, 0777, true);
        $marker = shellMarker($work, $label);
        $contentMarker = shellMarker($work, $label.'-content');
        $filename = str_replace('__MARKER__', $marker, $filename);
        $content = 'SELECT 1; touch '.$contentMarker;

        $database = memoryPostgresql();
        $database->uuid = 'edited-database';
        $database->init_scripts = [];
        $component = postgresqlGeneral($database);

        try {
            $component->save_init_script([
                'index' => 0,
                'filename' => $filename,
                'content' => $content,
            ]);

            storedFilenameExecutes($database->init_scripts, $marker, $contentMarker);
        } finally {
            foreach ([$marker, $contentMarker] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($work);
        }
    })->with([
        'semicolon' => ['semicolon', 'init.sql; touch __MARKER__ #'],
        'command substitution' => ['command-substitution', '$(touch __MARKER__)'],
        'backticks' => ['backticks', '`touch __MARKER__`'],
        'newline' => ['newline', "init.sql\ntouch __MARKER__\n"],
    ]);

    test('renaming an init script rejects a shell filename before deleting the previous file', function () {
        $uuid = 'rename-'.bin2hex(random_bytes(4));
        $work = sys_get_temp_dir().'/pg-rename-'.bin2hex(random_bytes(4));
        mkdir($work, 0777, true);

        $marker = shellMarker($work, 'rename');
        $contentMarker = shellMarker($work, 'rename-content');
        $filename = 'init.sql; touch '.$marker.' #';
        $content = 'SELECT 1; touch '.$contentMarker;

        $database = memoryPostgresql();
        $database->uuid = $uuid;
        $database->init_scripts = [
            ['index' => 0, 'filename' => 'init.sql', 'content' => 'SELECT 1;'],
        ];
        $component = postgresqlGeneral($database);
        $component->initScripts = $database->init_scripts;

        try {
            $component->save_init_script([
                'index' => 0,
                'filename' => $filename,
                'content' => $content,
            ]);

            $kept = collect($database->init_scripts ?? [])->contains(function ($script) use ($filename) {
                return data_get($script, 'filename') === $filename;
            });

            if (! $kept) {
                expect($GLOBALS['coolify_recorded_remote_commands'] ?? [])->toBeEmpty();
            }

            storedFilenameExecutes($database->init_scripts, $marker, $contentMarker);
        } finally {
            foreach ([$marker, $contentMarker] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($work);
        }
    });

    test('submitting the database form does not leave a filename the startup shell executes', function () {
        $work = sys_get_temp_dir().'/pg-submit-'.bin2hex(random_bytes(4));
        mkdir($work, 0777, true);
        $marker = shellMarker($work, 'submit');
        $contentMarker = shellMarker($work, 'submit-content');
        $filename = 'init.sql; touch '.$marker.' #';
        $content = 'SELECT 1; touch '.$contentMarker;

        $database = memoryPostgresql();
        $database->uuid = 'submit-database';
        $database->init_scripts = [];
        $component = postgresqlGeneral($database);
        $component->initScripts = [
            ['index' => 0, 'filename' => $filename, 'content' => $content],
        ];

        try {
            $component->submit();
            storedFilenameExecutes($database->init_scripts, $marker, $contentMarker);
        } finally {
            foreach ([$marker, $contentMarker] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($work);
        }
    });

    test('saving ssl settings does not leave a filename the startup shell executes', function () {
        $work = sys_get_temp_dir().'/pg-ssl-'.bin2hex(random_bytes(4));
        mkdir($work, 0777, true);
        $marker = shellMarker($work, 'ssl');
        $contentMarker = shellMarker($work, 'ssl-content');

        $database = memoryPostgresql();
        $database->uuid = 'ssl-database';
        $database->init_scripts = [];
        $component = postgresqlGeneral($database);
        $component->initScripts = [
            ['index' => 0, 'filename' => '$(touch '.$marker.')', 'content' => 'SELECT 1; touch '.$contentMarker],
        ];

        try {
            $component->instantSaveSSL();
            storedFilenameExecutes($database->init_scripts, $marker, $contentMarker);
        } finally {
            foreach ([$marker, $contentMarker] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($work);
        }
    });

    test('saving advanced settings does not leave a filename the startup shell executes', function () {
        $work = sys_get_temp_dir().'/pg-advanced-'.bin2hex(random_bytes(4));
        mkdir($work, 0777, true);
        $marker = shellMarker($work, 'advanced');
        $contentMarker = shellMarker($work, 'advanced-content');

        $database = memoryPostgresql();
        $database->uuid = 'advanced-database';
        $database->init_scripts = [];
        $component = postgresqlGeneral($database);
        $component->server = logDrainServer();
        $component->isLogDrainEnabled = true;
        $component->initScripts = [
            ['index' => 0, 'filename' => 'init.sql; touch '.$marker.' #', 'content' => 'SELECT 1; touch '.$contentMarker],
        ];

        try {
            $component->instantSaveAdvanced();
            storedFilenameExecutes($database->init_scripts, $marker, $contentMarker);
        } finally {
            foreach ([$marker, $contentMarker] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($work);
        }
    });

    test('making the database private does not leave a filename the startup shell executes', function () {
        $work = sys_get_temp_dir().'/pg-public-'.bin2hex(random_bytes(4));
        mkdir($work, 0777, true);
        $marker = shellMarker($work, 'public');
        $contentMarker = shellMarker($work, 'public-content');

        $database = memoryPostgresql();
        $database->uuid = 'public-database';
        $database->init_scripts = [];
        $component = postgresqlGeneral($database);
        $component->isPublic = false;
        $component->initScripts = [
            ['index' => 0, 'filename' => '`touch '.$marker.'`', 'content' => 'SELECT 1; touch '.$contentMarker],
        ];

        try {
            $component->instantSave();
            storedFilenameExecutes($database->init_scripts, $marker, $contentMarker);
        } finally {
            foreach ([$marker, $contentMarker] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($work);
        }
    });

    test('the new init script form does not leave a filename the startup shell executes', function () {
        $work = sys_get_temp_dir().'/pg-new-'.bin2hex(random_bytes(4));
        mkdir($work, 0777, true);
        $marker = shellMarker($work, 'new');
        $contentMarker = shellMarker($work, 'new-content');

        $database = memoryPostgresql();
        $database->uuid = 'new-database';
        $database->init_scripts = [];
        $component = postgresqlGeneral($database);
        $component->new_filename = 'init.sql; touch '.$marker.' #';
        $component->new_content = 'SELECT 1; touch '.$contentMarker;

        try {
            $component->save_new_init_script();
            storedFilenameExecutes($database->init_scripts, $marker, $contentMarker);
        } finally {
            foreach ([$marker, $contentMarker] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($work);
        }
    });

    test('deleting an init script does not execute shell metacharacters in the filename', function () {
        $work = sys_get_temp_dir().'/pg-delete-'.bin2hex(random_bytes(4));
        mkdir($work, 0777, true);
        $marker = shellMarker($work, 'delete');

        $database = memoryPostgresql();
        $database->uuid = 'delete-database';
        $filename = 'init.sql; touch '.$marker.' #';
        $database->init_scripts = [
            ['index' => 0, 'filename' => $filename, 'content' => 'SELECT 1;'],
        ];
        $component = postgresqlGeneral($database);
        $component->initScripts = $database->init_scripts;

        try {
            $component->delete_init_script([
                'index' => 0,
                'filename' => $filename,
                'content' => 'SELECT 1;',
            ]);

            $script = implode("\n", array_merge(...($GLOBALS['coolify_recorded_remote_commands'] ?: [[]])));
            if ($script !== '') {
                Process::input($script."\n")->timeout(15)->run(['bash', '-se']);
            }

            expect(is_file($marker))->toBeFalse();
        } finally {
            if (is_file($marker)) {
                unlink($marker);
            }
            rmdir($work);
        }
    });

}
