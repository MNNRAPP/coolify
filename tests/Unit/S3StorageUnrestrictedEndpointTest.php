<?php

use App\Livewire\Storage\Create;
use App\Livewire\Storage\Form;
use App\Models\S3Storage;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportEvents\Event;

/**
 * Backup storage must not let a team member turn the Coolify server into a
 * client for an internal address, and must not surface that response.
 *
 * DatabaseBackupJob::upload_to_s3 and Project\Database\Import::checkS3File call
 * the same S3Storage::testConnection sink. Those jobs also need a remote Docker
 * host, so they are not invoked here; the sink tests cover the request they make.
 */
uses(Tests\TestCase::class);

const SSRF_LOOPBACK_NAME = 'coolify-ssrf-loopback.test';

beforeAll(function () {
    assignInternalAddress('169.254.169.254');
    assignInternalAddress('10.255.255.1');

    $line = '127.0.0.1 '.SSRF_LOOPBACK_NAME;
    exec(
        'grep -qxF '.escapeshellarg($line).' /etc/hosts || echo '.escapeshellarg($line).' | sudo -n tee -a /etc/hosts >/dev/null',
        $output,
        $code
    );
    if ($code !== 0) {
        throw new RuntimeException('Could not map '.SSRF_LOOPBACK_NAME.' to loopback.');
    }
});

afterAll(function () {
    exec('sudo -n sed -i '.escapeshellarg('/'.SSRF_LOOPBACK_NAME.'/d').' /etc/hosts');
    exec('sudo -n ip addr del 169.254.169.254/32 dev lo');
    exec('sudo -n ip addr del 10.255.255.1/32 dev lo');
});

beforeEach(function () {
    $rawKey = random_bytes(32);
    config(['app.key' => 'base64:'.base64_encode($rawKey), 'app.cipher' => 'AES-256-CBC']);
    app()->forgetInstance('encrypter');
    app()->singleton('encrypter', fn () => new Illuminate\Encryption\Encrypter($rawKey, 'AES-256-CBC'));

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

    Schema::create('s3_storages', function (Blueprint $table) {
        $table->id();
        $table->string('uuid')->unique();
        $table->string('name');
        $table->longText('description')->nullable();
        $table->string('region')->default('us-east-1');
        $table->longText('key');
        $table->longText('secret');
        $table->longText('bucket');
        $table->longText('endpoint')->nullable();
        $table->unsignedBigInteger('team_id');
        $table->boolean('is_usable')->default(false);
        $table->boolean('unusable_email_sent')->default(false);
        $table->timestamps();
    });

    Schema::create('instance_settings', function (Blueprint $table) {
        $table->integer('id')->primary();
        $table->boolean('smtp_enabled')->default(false);
        $table->boolean('resend_enabled')->default(false);
        $table->timestamps();
    });
    DB::table('instance_settings')->insert([
        'id' => 0,
        'smtp_enabled' => 0,
        'resend_enabled' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
});

test('saving or validating backup storage does not request an internal endpoint or return its response', function (string $host) {
    $listener = openInternalListener($host);

    try {
        $storage = storagePointingAt($listener['endpoint'], teamId: 7);
        $storage->unusable_email_sent = false;

        $succeeded = false;
        $message = '';
        try {
            $storage->testConnection(shouldSave: false);
            $succeeded = true;
        } catch (Throwable $e) {
            $message = $e->getMessage();
        }

        expect(listenerHits($listener))->toBe('')
            ->and($succeeded)->toBeFalse()
            ->and($message)->not->toContain($listener['marker']);
    } finally {
        closeInternalListener($listener);
    }
})->with([
    'loopback' => '127.0.0.1',
    'localhost name' => 'localhost',
    'ipv6 loopback' => '::1',
    'link local metadata' => '169.254.169.254',
    'private network' => '10.255.255.1',
    'hostname that resolves to loopback' => SSRF_LOOPBACK_NAME,
]);

test('a team admin creating backup storage cannot make the server request an internal endpoint', function () {
    $listener = openInternalListener('127.0.0.1');

    try {
        [, $team] = actAsTeamRole('admin');
        $component = new Create;
        $component->name = 'Backup store';
        $component->description = 'Backups';
        $component->region = 'us-east-1';
        $component->key = 'placeholder-access-key';
        $component->secret = 'placeholder-secret-key';
        $component->bucket = 'bucket';
        $component->endpoint = $listener['endpoint'];

        $thrown = invokeStorageAction($component, 'submit');

        expect(listenerHits($listener))->toBe('')
            ->and(surfacedText($component, $thrown))->not->toContain($listener['marker']);
    } finally {
        closeInternalListener($listener);
    }
});

test('a team member saving backup storage cannot make the server request an internal endpoint', function () {
    $listener = openInternalListener(SSRF_LOOPBACK_NAME);

    try {
        [, $team] = actAsTeamRole('member');
        $storage = storagePointingAt('http://127.0.0.1:9', $team->id);
        $storage->is_usable = false;
        $storage->unusable_email_sent = false;
        $storage->save();

        $component = new Form;
        $component->storage = $storage;
        $component->mount();
        $component->endpoint = $listener['endpoint'];
        $component->name = 'Backup store';
        $component->description = 'Backups';
        $component->region = 'us-east-1';
        $component->key = 'placeholder-access-key';
        $component->secret = 'placeholder-secret-key';
        $component->bucket = 'bucket';

        $thrown = invokeStorageAction($component, 'submit');

        expect(listenerHits($listener))->toBe('')
            ->and(surfacedText($component, $thrown))->not->toContain($listener['marker']);
    } finally {
        closeInternalListener($listener);
    }
});

test('a team member validating backup storage cannot make the server request an internal endpoint', function () {
    $listener = openInternalListener('169.254.169.254');

    try {
        [, $team] = actAsTeamRole('member');
        $storage = storagePointingAt($listener['endpoint'], $team->id);
        $storage->is_usable = false;
        $storage->unusable_email_sent = false;
        $storage->save();

        $component = new Form;
        $component->storage = $storage->fresh();
        $component->mount();

        $thrown = invokeStorageAction($component, 'testConnection');

        expect(listenerHits($listener))->toBe('')
            ->and(surfacedText($component, $thrown))->not->toContain($listener['marker']);
    } finally {
        closeInternalListener($listener);
    }
});

function assignInternalAddress(string $ip): void
{
    $probe = @stream_socket_server('tcp://'.$ip.':0', $errno, $error);
    if (is_resource($probe)) {
        fclose($probe);

        return;
    }

    exec('sudo -n ip addr replace '.escapeshellarg($ip).'/32 dev lo', $output, $code);
    if ($code !== 0) {
        throw new RuntimeException('Could not assign '.$ip.' on the loopback interface.');
    }
}

function openInternalListener(string $host): array
{
    $marker = 'internal-response-marker-'.bin2hex(random_bytes(6));
    $log = tempnam(sys_get_temp_dir(), 'ssrf-hit');
    $router = tempnam(sys_get_temp_dir(), 'ssrf-router').'.php';
    $stderr = tempnam(sys_get_temp_dir(), 'ssrf-err');
    file_put_contents($log, '');
    file_put_contents($router, "<?php\nfile_put_contents(".var_export($log, true).", (\$_SERVER['REQUEST_METHOD'] ?? '').' '.(\$_SERVER['REQUEST_URI'] ?? '').\"\\n\", FILE_APPEND);\nhttp_response_code(403);\nheader('Content-Type: text/plain; charset=utf-8');\necho ".var_export($marker, true).";\n");

    $port = random_int(20000, 45000);
    $bind = str_contains($host, ':') ? '['.$host.']' : $host;
    $process = proc_open(
        [PHP_BINARY, '-S', $bind.':'.$port, $router],
        [1 => ['file', $stderr, 'a'], 2 => ['file', $stderr, 'a']],
        $pipes
    );

    $ready = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $socket = @fsockopen($bind, $port, $errno, $error, 0.1);
        if (is_resource($socket)) {
            fclose($socket);
            $ready = true;
            break;
        }
        usleep(20000);
    }

    if (! is_resource($process) || ! $ready) {
        if (is_resource($process)) {
            proc_terminate($process);
        }
        throw new RuntimeException('Internal listener failed to start: '.file_get_contents($stderr));
    }

    file_put_contents($log, '');

    return [
        'process' => $process,
        'log' => $log,
        'marker' => $marker,
        'router' => $router,
        'stderr' => $stderr,
        'endpoint' => 'http://'.$bind.':'.$port,
    ];
}

function closeInternalListener(array $listener): void
{
    if (is_resource($listener['process'])) {
        proc_terminate($listener['process']);
        proc_close($listener['process']);
    }
    @unlink($listener['log']);
    @unlink($listener['router']);
    @unlink($listener['stderr']);
}

function listenerHits(array $listener): string
{
    return trim((string) file_get_contents($listener['log']));
}

function storagePointingAt(string $endpoint, int $teamId): S3Storage
{
    $storage = new S3Storage;
    $storage->name = 'Backup store';
    $storage->description = 'Backups';
    $storage->region = 'us-east-1';
    $storage->key = 'placeholder-access-key';
    $storage->secret = 'placeholder-secret-key';
    $storage->bucket = 'bucket';
    $storage->endpoint = $endpoint;
    $storage->team_id = $teamId;

    return $storage;
}

/**
 * @return array{0: User, 1: Team}
 */
function actAsTeamRole(string $role): array
{
    $user = new User;
    $user->id = 1;
    $user->name = 'Storage user';
    $user->email = 'storage-user@example.test';

    $team = new Team;
    $team->id = 7;
    $team->name = 'Example Team';
    $team->personal_team = false;
    $pivot = new Pivot;
    $pivot->forceFill(['role' => $role]);
    $team->pivot = $pivot;
    $user->setRelation('teams', collect([$team]));

    Auth::login($user);
    Cache::put('team:'.$user->id, $team, 3600);
    session(['currentTeam' => $team]);

    return [$user, $team];
}

function invokeStorageAction(object $component, string $method): ?Throwable
{
    try {
        $component->{$method}();
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

function surfacedText(object $component, ?Throwable $thrown): string
{
    $chunks = [];
    $events = \Livewire\store($component)->get('dispatched', []);
    foreach ($events as $event) {
        if (! $event instanceof Event) {
            continue;
        }
        $serialized = $event->serialize();
        $chunks[] = (string) ($serialized['name'] ?? '');
        foreach ($serialized['params'] ?? [] as $param) {
            if (is_string($param)) {
                $chunks[] = $param;
            }
        }
    }

    if ($thrown !== null) {
        $chunks[] = $thrown->getMessage();
    }

    return implode("\n", $chunks);
}
