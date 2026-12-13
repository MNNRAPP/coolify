<?php

use App\Actions\Server\CleanupDocker;
use App\Models\Server;
use Illuminate\Support\Collection;
use Tests\Support\RemoteProcessCapture;

require_once __DIR__.'/../../../Support/server-instant-remote-process.php';

/**
 * Registry image names are stored without a shell-safety check and copied into
 * the remote cleanup script. These tests fail while that script executes
 * metacharacters from the name.
 */
function cleanupServer(string $user): Server
{
    $server = new class extends Server
    {
        public function __construct() {}

        public string $user = 'root';

        public object $settings;
    };
    $server->user = $user;
    $server->settings = (object) ['disable_application_image_retention' => false];

    return $server;
}

function cleanupApplication(string $imageName): object
{
    return (object) [
        'uuid' => 'appuuid123',
        'docker_registry_image_name' => $imageName,
        'settings' => (object) ['docker_images_to_keep' => 2],
    ];
}

/**
 * @return array{0: Collection<int, string>, 1: string}
 */
function cleanupCommandsForImage(string $imageName, Server $server): array
{
    RemoteProcessCapture::reset();

    $applications = collect([cleanupApplication($imageName)]);
    $action = new CleanupDocker;
    $recorded = collect();
    $pruneCommand = '';

    $cleanup = new ReflectionMethod(CleanupDocker::class, 'cleanupApplicationImages');
    $cleanup->setAccessible(true);
    try {
        $cleanup->invoke($action, $server, $applications);
    } catch (Throwable) {
    }
    $recorded = collect(RemoteProcessCapture::$commands)->flatten();

    $repos = $applications->map(function ($app) {
        return $app->docker_registry_image_name ?? $app->uuid;
    })->unique()->values();

    $prune = new ReflectionMethod(CleanupDocker::class, 'buildImagePruneCommand');
    $prune->setAccessible(true);
    try {
        $pruneCommand = $prune->invoke($action, $repos, '1.0.12', '1.0.10');
    } catch (Throwable) {
        $pruneCommand = '';
    }

    return [$recorded, $pruneCommand];
}

function assertImageNameDoesNotExecute(string $imageName, string $user): void
{
    $marker = sys_get_temp_dir().'/coolify-image-name-'.bin2hex(random_bytes(8));

    $payload = str_replace('MARKER', $marker, $imageName);
    $server = cleanupServer($user);
    [$commands, $pruneCommand] = cleanupCommandsForImage($payload, $server);

    try {
        foreach ($commands as $command) {
            if (! is_string($command) || $command === '') {
                continue;
            }
            RemoteProcessCapture::runOnRemoteShell(
                RemoteProcessCapture::commandString([$command], $server)
            );
        }
        if (is_string($pruneCommand) && $pruneCommand !== '') {
            RemoteProcessCapture::runOnRemoteShell(
                RemoteProcessCapture::commandString([$pruneCommand], $server)
            );
        }

        expect(is_file($marker))->toBeFalse();
    } finally {
        if (is_file($marker)) {
            unlink($marker);
        }
        RemoteProcessCapture::$enabled = false;
    }
}

it('does not execute a registry image name that closes the cleanup shell quotes on a root server', function () {
    assertImageNameDoesNotExecute("app'; touch MARKER; echo '", 'root');
});

it('does not execute a registry image name that backgrounds the cleanup grep on a root server', function () {
    assertImageNameDoesNotExecute("' & touch MARKER; echo '", 'root');
});

it('does not execute a registry image name when cleanup sudo-wraps commands for a non-root server', function () {
    assertImageNameDoesNotExecute("app'; touch MARKER; echo '", 'deploy');
});

it('does not execute a normal registry image name during cleanup', function () {
    $marker = sys_get_temp_dir().'/coolify-image-name-benign-'.bin2hex(random_bytes(8));

    $server = cleanupServer('root');
    [$commands, $pruneCommand] = cleanupCommandsForImage('ghcr.io/example/app', $server);

    try {
        foreach ($commands as $command) {
            RemoteProcessCapture::runOnRemoteShell(
                RemoteProcessCapture::commandString([$command], $server)
            );
        }
        RemoteProcessCapture::runOnRemoteShell(
            RemoteProcessCapture::commandString([$pruneCommand], $server)
        );

        expect(is_file($marker))->toBeFalse();
    } finally {
        if (is_file($marker)) {
            unlink($marker);
        }
        RemoteProcessCapture::$enabled = false;
    }
});
