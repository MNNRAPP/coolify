<?php

namespace App\Livewire\Project\Database\Postgresql;

use App\Models\Server;
use Illuminate\Support\Collection;

/**
 * Test transport for this component's remote shell calls.
 *
 * PHP resolves an unqualified function call inside this namespace before the
 * global helper. When the test asks for a local shell, the command is rewritten
 * with the same sudo helper instant_remote_process uses, then executed by bash.
 * Otherwise the real global helper runs.
 */
function instant_remote_process(Collection|array $command, Server $server, bool $throwError = true, bool $no_sudo = false, ?int $timeout = null, bool $disableMultiplexing = false): ?string
{
    if (! getenv('COOLIFY_INIT_SCRIPT_LOCAL_SHELL')) {
        return \instant_remote_process($command, $server, $throwError, $no_sudo, $timeout, $disableMultiplexing);
    }

    $command = $command instanceof Collection ? $command->toArray() : $command;
    if ($server->isNonRoot() && ! $no_sudo) {
        $command = parseCommandsByLineForSudo(collect($command), $server);
    }

    \runCoolifyRemoteShell($command);

    return '';
}
