<?php

namespace App\Actions\Server;

use App\Models\Server;
use Illuminate\Support\Collection;
use Tests\Support\RemoteProcessCapture;

if (! function_exists(__NAMESPACE__.'\\instant_remote_process')) {
    function instant_remote_process(Collection|array $command, Server $server, bool $throwError = true, bool $no_sudo = false, ?int $timeout = null, bool $disableMultiplexing = false): ?string
    {
        if (RemoteProcessCapture::$enabled) {
            RemoteProcessCapture::record($command);

            return '';
        }

        return \instant_remote_process($command, $server, $throwError, $no_sudo, $timeout, $disableMultiplexing);
    }
}
