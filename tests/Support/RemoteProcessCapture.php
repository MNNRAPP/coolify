<?php

namespace Tests\Support;

use App\Models\Server;
use Illuminate\Support\Collection;

/**
 * Records commands CleanupDocker passes to instant_remote_process, then runs
 * them the way that helper does for the server user: optional non-root sudo
 * rewriting, then bash -se reading the script from a quoted heredoc.
 */
class RemoteProcessCapture
{
    public static bool $enabled = false;

    /** @var array<int, array<int, string>|Collection<int, string>> */
    public static array $commands = [];

    public static function reset(): void
    {
        self::$enabled = true;
        self::$commands = [];
    }

    public static function record(array|Collection $command): void
    {
        self::$commands[] = $command;
    }

    /**
     * @param  array<int, string>|Collection<int, string>  $command
     */
    public static function commandString(array|Collection $command, Server $server): string
    {
        $lines = $command instanceof Collection ? $command->toArray() : $command;

        // instant_remote_process() in bootstrap/helpers/remoteProcess.php
        if ($server->isNonRoot()) {
            $lines = parseCommandsByLineForSudo(collect($lines), $server);
        }

        return implode("\n", $lines);
    }

    /**
     * Run a remote command with the same interpreter SshMultiplexingHelper::generateSshCommand()
     * uses: local sh, remote `bash -se`, script body on stdin via a quoted heredoc.
     * docker and sudo succeed so `bash -e` reaches commands after a successful docker invocation,
     * which is the server cleanup runs on.
     */
    public static function runOnRemoteShell(string $command): void
    {
        $bin = sys_get_temp_dir().'/coolify-cleanup-shell-'.getmypid();
        if (! is_dir($bin)) {
            mkdir($bin, 0700, true);
            file_put_contents($bin.'/docker', "#!/bin/sh\necho nginx:latest\nexit 0\n");
            file_put_contents($bin.'/sudo', "#!/bin/sh\nexec \"\$@\"\n");
            chmod($bin.'/docker', 0755);
            chmod($bin.'/sudo', 0755);
        }

        $delimiter = 'COOLIFYDELIM'.bin2hex(random_bytes(8));
        if (str_contains($command, $delimiter)) {
            throw new \RuntimeException('Heredoc delimiter collided with the command.');
        }

        $wrapper = $bin.'/run-'.bin2hex(random_bytes(4)).'.sh';
        file_put_contents($wrapper, "bash -se << \\{$delimiter}\n{$command}\n{$delimiter}\n");
        chmod($wrapper, 0700);

        $path = $bin.':'.getenv('PATH');
        $process = proc_open(
            ['sh', $wrapper],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['PATH' => $path]
        );

        if (! is_resource($process)) {
            throw new \RuntimeException('Could not start the remote shell.');
        }

        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        @unlink($wrapper);

        if ($exit !== 0 && $exit !== 2) {
            // grep exits 2 on a broken pattern; bash -e then stops. That is still a completed run.
        }
    }
}
