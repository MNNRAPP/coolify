<?php

use App\Livewire\Project\Shared\GetLogs;
use App\Models\Server;
use App\Models\ServerSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The log viewer copies a client-writable container name into a remote shell
 * script. These tests fail while that name can run a command on the host.
 */
uses(Tests\TestCase::class);

beforeEach(function () {
    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ],
        'constants.ssh.mux_enabled' => false,
    ]);

    DB::purge('sqlite');
    DB::reconnect('sqlite');
    DB::setDefaultConnection('sqlite');

    Schema::create('private_keys', function ($table) {
        $table->id();
        $table->string('uuid')->unique();
        $table->string('name');
        $table->string('description')->nullable();
        $table->longText('private_key');
        $table->boolean('is_git_related')->default(false);
        $table->unsignedBigInteger('team_id');
        $table->string('fingerprint')->nullable();
        $table->timestamps();
    });

    Schema::create('servers', function ($table) {
        $table->id();
        $table->string('uuid')->nullable();
        $table->string('name')->nullable();
        $table->string('ip')->nullable();
        $table->integer('port')->nullable();
        $table->string('user')->nullable();
        $table->unsignedBigInteger('private_key_id')->nullable();
        $table->unsignedBigInteger('team_id')->nullable();
        $table->text('proxy')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });

    DB::table('private_keys')->insert([
        'id' => 3,
        'uuid' => 'logskeyuuid',
        'name' => 'logs-key',
        'private_key' => 'placeholder-not-a-real-key',
        'is_git_related' => false,
        'team_id' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('servers')->insert([
        'id' => 5,
        'uuid' => 'server-uuid-logs',
        'name' => 'logs-host',
        'ip' => '127.0.0.1',
        'port' => 22,
        'user' => 'root',
        'private_key_id' => 3,
        'team_id' => 1,
        'proxy' => '{"redirect_enabled":true}',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $keyPath = '/var/www/html/storage/app/ssh/keys/ssh_key@logskeyuuid';
    if (! is_dir(dirname($keyPath))) {
        mkdir(dirname($keyPath), 0777, true);
    }
    if (! is_file($keyPath)) {
        touch($keyPath);
    }

    $this->binDir = sys_get_temp_dir().'/coolify-log-injection-bin-'.getmypid();
    if (! is_dir($this->binDir)) {
        mkdir($this->binDir, 0777, true);
    }

    $this->dockerArgsFile = $this->binDir.'/docker-args';
    $this->sshArgsFile = $this->binDir.'/ssh-args';
    file_put_contents($this->binDir.'/ssh', <<<'BASH'
#!/bin/bash
printf '%s\n' "$@" > "$SSH_ARGS_FILE"
exec bash -se
BASH);
    file_put_contents($this->binDir.'/docker', <<<'BASH'
#!/bin/bash
printf '%s\n' "$@" >> "$DOCKER_ARGS_FILE"
exit "${DOCKER_EXIT:-1}"
BASH);
    file_put_contents($this->binDir.'/sudo', <<<'BASH'
#!/bin/bash
exec "$@"
BASH);
    chmod($this->binDir.'/ssh', 0755);
    chmod($this->binDir.'/docker', 0755);
    chmod($this->binDir.'/sudo', 0755);

    $path = $this->binDir.':'.getenv('PATH');
    putenv('PATH='.$path);
    $_ENV['PATH'] = $path;
    $_SERVER['PATH'] = $path;
    putenv('SSH_ARGS_FILE='.$this->sshArgsFile);
    putenv('DOCKER_ARGS_FILE='.$this->dockerArgsFile);
    $_ENV['SSH_ARGS_FILE'] = $this->sshArgsFile;
    $_ENV['DOCKER_ARGS_FILE'] = $this->dockerArgsFile;
    $_SERVER['SSH_ARGS_FILE'] = $this->sshArgsFile;
    $_SERVER['DOCKER_ARGS_FILE'] = $this->dockerArgsFile;

    static $hooked = false;
    if (! $hooked) {
        Server::retrieved(function (Server $server) {
            $state = test()->settingsState ?? null;
            if ($state instanceof ServerSetting) {
                $server->setRelation('settings', $state);
            }
        });
        $hooked = true;
    }
});

afterEach(function () {
    if (isset($this->marker) && is_file($this->marker)) {
        unlink($this->marker);
    }
    foreach ([$this->dockerArgsFile ?? null, $this->sshArgsFile ?? null] as $file) {
        if (is_string($file) && is_file($file)) {
            unlink($file);
        }
    }
});

it('still fetches logs for the container name the page rendered', function () {
    $this->marker = tempnam(sys_get_temp_dir(), 'coolify-log-safe-');
    unlink($this->marker);

    fetchLogs(
        container: 'app-container',
        replacement: null,
        user: 'root',
        swarm: false,
        timestamps: true,
        dockerExit: 1,
    );

    expect(dockerArguments())->toBe(['logs', '-n', '100', '-t', 'app-container'])
        ->and(file_get_contents(test()->sshArgsFile))->toContain('root@127.0.0.1');
});

it('does not run a client supplied container name as a shell command', function (string $payload, int $dockerExit, string $user, bool $swarm, bool $timestamps) {
    $this->marker = tempnam(sys_get_temp_dir(), 'coolify-log-inj-');
    unlink($this->marker);
    $payload = str_replace('__MARKER__', $this->marker, $payload);

    $thrown = null;
    try {
        fetchLogs(
            container: 'app-container',
            replacement: $payload,
            user: $user,
            swarm: $swarm,
            timestamps: $timestamps,
            dockerExit: $dockerExit,
        );
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect(is_file($this->marker))->toBeFalse();

    $rejected = $thrown instanceof CannotUpdateLockedPropertyException
        || $thrown instanceof ValidationException
        || $thrown instanceof HttpException
        || $thrown instanceof InvalidArgumentException;

    if ($thrown && ! $rejected) {
        throw $thrown;
    }

    expect($rejected || sshWasInvoked())->toBeTrue();
})->with([
    'command substitution when docker fails' => ['$(touch __MARKER__)', 1, 'root', false, true],
    'command substitution without timestamps' => ['$(touch __MARKER__)', 1, 'root', false, false],
    'command substitution on swarm' => ['$(touch __MARKER__)', 1, 'root', true, true],
    'command substitution as non-root' => ['$(touch __MARKER__)', 1, 'deploy', false, true],
    'or-list when docker fails' => ['app-container || touch __MARKER__', 1, 'root', false, true],
    'semicolon when docker exits successfully' => ['app-container; touch __MARKER__', 0, 'root', false, true],
    'newline when docker exits successfully' => ["app-container\ntouch __MARKER__", 0, 'root', false, true],
    'backtick substitution when docker fails' => ['`touch __MARKER__`', 1, 'root', false, true],
]);

it('does not run shell syntax supplied as the log line count', function () {
    $this->marker = tempnam(sys_get_temp_dir(), 'coolify-log-lines-');
    unlink($this->marker);

    $thrown = null;
    try {
        fetchLogs(
            container: 'app-container',
            replacement: null,
            user: 'root',
            swarm: false,
            timestamps: true,
            dockerExit: 0,
            lineCount: '100; touch '.$this->marker,
        );
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect(is_file($this->marker))->toBeFalse();

    if ($thrown && ! isClientRejection($thrown) && ! $thrown instanceof TypeError) {
        throw $thrown;
    }
});

function fetchLogs(string $container, ?string $replacement, string $user, bool $swarm, bool $timestamps, int $dockerExit, mixed $lineCount = null): void
{
    DB::table('servers')->where('id', 5)->update(['user' => $user]);

    $settings = new ServerSetting;
    $settings->forceFill([
        'is_reachable' => true,
        'is_usable' => true,
        'force_disabled' => false,
        'is_swarm_manager' => $swarm,
        'is_swarm_worker' => false,
        'is_cloudflare_tunnel' => false,
        'is_terminal_enabled' => false,
        'is_build_server' => false,
    ]);
    test()->settingsState = $settings;

    putenv('DOCKER_EXIT='.$dockerExit);
    $_ENV['DOCKER_EXIT'] = (string) $dockerExit;
    $_SERVER['DOCKER_EXIT'] = (string) $dockerExit;

    $server = Server::query()->findOrFail(5);
    expect($server->isTerminalEnabled())->toBeFalse();
    expect($server->isFunctional())->toBeTrue();

    $component = Livewire::test(GetLogs::class, [
        'server' => $server,
        'container' => $container,
        'showTimeStamps' => $timestamps,
        'numberOfLines' => 100,
    ]);

    if ($lineCount !== null) {
        $component->set('numberOfLines', $lineCount);
    }

    if ($replacement !== null) {
        $component->set('container', $replacement);
    }

    $component->call('getLogs', true);
}

function dockerArguments(): array
{
    $file = test()->dockerArgsFile;
    if (! is_file($file)) {
        return [];
    }

    $contents = file_get_contents($file);
    if ($contents === false || $contents === '') {
        return [];
    }

    return explode("\n", rtrim($contents, "\n"));
}

function sshWasInvoked(): bool
{
    $file = test()->sshArgsFile;

    return is_file($file) && trim((string) file_get_contents($file)) !== '';
}

function isClientRejection(Throwable $thrown): bool
{
    return $thrown instanceof CannotUpdateLockedPropertyException
        || $thrown instanceof ValidationException
        || $thrown instanceof HttpException
        || $thrown instanceof InvalidArgumentException;
}
