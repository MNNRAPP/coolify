<?php

namespace Tests\Unit;

use App\Actions\Server\ValidateServer;
use App\Jobs\ValidateAndInstallServerJob;
use App\Livewire\Server\ValidateAndInstall;
use App\Models\PrivateKey;
use App\Models\Server;
use App\Models\ServerSetting;
use App\Models\User;
use DOMDocument;
use DOMElement;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * SSH disconnect text must be stored as plain text and escaped when a server
 * page is rendered. These tests fail while that text is concatenated into HTML
 * or echoed raw.
 */
class SshValidationErrorXssTest extends TestCase
{
    private const PAYLOAD = '<img src=x onerror="alert(1)">';

    private static $listenerProcess;

    private static array $listenerPipes = [];

    private static int $port;

    private static string $keyUuid = 'xss-validation-test-key';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $script = tempnam(sys_get_temp_dir(), 'ssh-disconnect-');
        file_put_contents($script, <<<'PHP'
<?php
$payload = $argv[1];
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, $errstr.PHP_EOL);
    exit(1);
}
fwrite(STDOUT, stream_socket_get_name($server, false).PHP_EOL);
fflush(STDOUT);
while ($conn = @stream_socket_accept($server, 60)) {
    stream_set_timeout($conn, 3);
    $banner = '';
    while (! str_contains($banner, "\n")) {
        $chunk = fread($conn, 256);
        if ($chunk === '' || $chunk === false) {
            break;
        }
        $banner .= $chunk;
    }
    fwrite($conn, "SSH-2.0-OpenSSH_9.6\r\n");
    fread($conn, 8192);
    $body = chr(1).pack('N', 11).pack('N', strlen($payload)).$payload.pack('N', 0);
    $block = 8;
    $padLength = $block - ((4 + 1 + strlen($body)) % $block);
    if ($padLength < 4) {
        $padLength += $block;
    }
    $packetLength = 1 + strlen($body) + $padLength;
    fwrite($conn, pack('N', $packetLength).chr($padLength).$body.random_bytes($padLength));
    fflush($conn);
    usleep(200000);
    fclose($conn);
}
PHP);

        $generatedKey = tempnam(sys_get_temp_dir(), 'ssh-key-');
        unlink($generatedKey);
        exec('ssh-keygen -t ed25519 -f '.escapeshellarg($generatedKey).' -N "" -q', $output, $exitCode);
        if ($exitCode !== 0) {
            throw new \RuntimeException('ssh-keygen failed');
        }

        $keyLocation = '/var/www/html/storage/app/ssh/keys/ssh_key@'.self::$keyUuid;
        if (! is_dir(dirname($keyLocation)) && ! mkdir(dirname($keyLocation), 0700, true) && ! is_dir(dirname($keyLocation))) {
            throw new \RuntimeException('Unable to create '.$keyLocation);
        }
        if (! copy($generatedKey, $keyLocation)) {
            throw new \RuntimeException('Unable to install the test SSH key');
        }
        chmod($keyLocation, 0600);
        @unlink($generatedKey);
        @unlink($generatedKey.'.pub');

        $descriptor = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        self::$listenerProcess = proc_open([PHP_BINARY, $script, self::PAYLOAD], $descriptor, self::$listenerPipes);
        if (! is_resource(self::$listenerProcess)) {
            throw new \RuntimeException('Unable to start the disconnect listener');
        }
        $address = trim((string) fgets(self::$listenerPipes[1]));
        if (! str_contains($address, ':')) {
            $error = stream_get_contents(self::$listenerPipes[2]);
            throw new \RuntimeException('Disconnect listener did not bind: '.$error);
        }
        self::$port = (int) substr($address, strrpos($address, ':') + 1);
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$listenerProcess)) {
            proc_terminate(self::$listenerProcess);
            proc_close(self::$listenerProcess);
        }
        @unlink('/var/www/html/storage/app/ssh/keys/ssh_key@'.self::$keyUuid);
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => false,
            ],
            'constants.ssh.mux_enabled' => false,
            'constants.ssh.max_retries' => 1,
            'constants.ssh.retry_base_delay' => 0,
            'constants.ssh.retry_max_delay' => 0,
            'constants.ssh.command_timeout' => 15,
            'constants.ssh.connection_timeout' => 5,
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        Schema::create('private_keys', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->string('name');
            $table->string('description')->nullable();
            $table->longText('private_key');
            $table->string('fingerprint')->nullable();
            $table->boolean('is_git_related')->default(false);
            $table->unsignedBigInteger('team_id');
            $table->timestamps();
        });

        $user = new User;
        $user->id = 1;
        $user->exists = true;
        $this->actingAs($user);
    }

    public function test_validate_and_install_renders_ssh_disconnect_reason_as_text(): void
    {
        $server = $this->serverPointingAtListener();
        $component = new ValidateAndInstall;
        $component->server = $server;

        $component->validateConnection();

        $liveHtml = $this->renderLiveValidation($component);
        $this->assertPayloadIsText($liveHtml);
        $this->assertStringContainsString('coolify.io/docs/knowledge-base/server/openssh', $liveHtml);

        $stored = (string) $server->validation_logs;
        $this->assertStringContainsString('Received disconnect from', $stored);
        $this->assertStringNotContainsString('<div', $stored);
        $this->assertPayloadIsText($this->renderStoredLogs($server));
    }

    public function test_validate_server_action_keeps_ssh_disconnect_reason_escaped_on_the_server_page(): void
    {
        $server = $this->serverPointingAtListener();

        try {
            (new ValidateServer)->handle($server);
            $this->fail('ValidateServer should reject an unreachable server.');
        } catch (\Exception $exception) {
            $display = clone $server;
            $display->validation_logs = $exception->getMessage();
            $this->assertPayloadIsText($this->renderStoredLogs($display));
        }

        $this->assertStringContainsString('Received disconnect from', (string) $server->validation_logs);
        $this->assertStringNotContainsString('<div', (string) $server->validation_logs);
        $this->assertPayloadIsText($this->renderStoredLogs($server));
    }

    public function test_validate_and_install_job_keeps_ssh_disconnect_reason_escaped_on_the_server_page(): void
    {
        $server = $this->serverPointingAtListener();

        (new ValidateAndInstallServerJob($server))->handle();

        $display = clone $server;
        $display->validation_logs = $server->attemptedValidationLogs;
        $this->assertPayloadIsText($this->renderStoredLogs($display));

        $this->assertStringContainsString('Received disconnect from', (string) $server->validation_logs);
        $this->assertStringNotContainsString('<a', (string) $server->validation_logs);
        $this->assertStringNotContainsString('<div', (string) $server->validation_logs);
        $this->assertPayloadIsText($this->renderStoredLogs($server));
    }

    private function serverPointingAtListener(): RecordingServer
    {
        $server = new RecordingServer;
        $server->id = 42;
        $server->exists = true;
        $server->team_id = 7;
        $server->name = 'Member added server';
        $server->uuid = 'server-xss-validation';
        $server->user = 'root';
        $server->ip = '127.0.0.1';
        $server->port = self::$port;

        $material = file_get_contents('/var/www/html/storage/app/ssh/keys/ssh_key@'.self::$keyUuid);
        $key = PrivateKey::withoutEvents(function () use ($material) {
            $key = new PrivateKey;
            $key->uuid = self::$keyUuid;
            $key->name = 'Validation test key';
            $key->private_key = $material;
            $key->team_id = 7;
            $key->is_git_related = false;
            $key->save();

            return $key;
        });
        $server->private_key_id = $key->id;
        $server->setRelation('privateKey', $key);

        $settings = new ServerSetting;
        $settings->force_disabled = false;
        $settings->is_reachable = false;
        $settings->is_usable = false;
        $settings->is_cloudflare_tunnel = false;
        $settings->is_swarm_manager = false;
        $settings->is_swarm_worker = false;
        $settings->is_build_server = false;
        $server->setRelation('settings', $settings);
        $server->syncOriginal();

        return $server;
    }

    private function renderStoredLogs(Server $server): string
    {
        $source = file_get_contents(resource_path('views/livewire/server/show.blade.php'));
        $this->assertIsString($source);
        if (! preg_match('/@if\s*\(\s*\$server->validation_logs\s*\)([\s\S]*?)@endif/', $source, $matches)) {
            $this->fail('The server page no longer renders validation_logs.');
        }

        return Blade::render($matches[0], ['server' => $server]);
    }

    private function renderLiveValidation(ValidateAndInstall $component): string
    {
        return view('livewire.server.validate-and-install', [
            'server' => $component->server,
            'ask' => false,
            'uptime' => $component->uptime,
            'error' => $component->error,
            'supported_os_type' => $component->supported_os_type,
            'prerequisites_installed' => $component->prerequisites_installed,
            'docker_installed' => $component->docker_installed,
            'docker_compose_installed' => $component->docker_compose_installed,
            'docker_version' => $component->docker_version,
            'installationStep' => $component->installationStep,
        ])->render();
    }

    private function assertPayloadIsText(string $html): void
    {
        $this->assertStringContainsString('Received disconnect from', $html);

        $dom = new DOMDocument;
        $loaded = @$dom->loadHTML($html);
        $this->assertTrue($loaded);

        $this->assertSame(0, $dom->getElementsByTagName('img')->length, $html);
        $this->assertSame(0, $dom->getElementsByTagName('script')->length, $html);
        foreach ($dom->getElementsByTagName('*') as $element) {
            $this->assertInstanceOf(DOMElement::class, $element);
            $this->assertFalse($element->hasAttribute('onerror'), $html);
        }
    }
}

class RecordingServer extends Server
{
    public ?string $attemptedValidationLogs = null;

    public function update(array $attributes = [], array $options = [])
    {
        if (array_key_exists('validation_logs', $attributes)) {
            $this->attemptedValidationLogs = $attributes['validation_logs'];
        }

        return parent::update($attributes, $options);
    }

    public function save(array $options = [])
    {
        if ($this->fireModelEvent('saving') === false) {
            return false;
        }

        $this->exists = true;
        $this->wasRecentlyCreated = false;
        $this->fireModelEvent('saved', false);

        return true;
    }
}
