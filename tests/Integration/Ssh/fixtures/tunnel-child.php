<?php

declare(strict_types=1);

/*
 * Opens a key-authenticated tunnel the way SshTunnelTest does, prints the tunnel's pid,
 * then ends badly: "fatal" with a time-limit fatal error (no destructors run), "wait" by sleeping
 * until the parent kills this process without letting it clean up.
 *
 * Usage: php tunnel-child.php <runtime directory> <fatal|wait>
 */

use App\Data\Database\Connection\SshTunnelConfig;
use App\Services\Database\Ssh\SshHostKeyScanner;
use App\Services\Database\Ssh\SshTunnelFactory;
use Illuminate\Contracts\Console\Kernel;

putenv('APP_ENV=testing');
$_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';

require __DIR__.'/../../../../vendor/autoload.php';
$app = require __DIR__.'/../../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $runtime, $mode] = $argv;
$env = static fn (string $key): string => (string) ($_ENV[$key] ?? $_SERVER[$key] ?? getenv($key));
$binary = (string) config('database-connections.ssh.binary');
$port = (int) ($env('DB_IT_SSH_PORT') !== '' ? $env('DB_IT_SSH_PORT') : 22);
$hostKey = (new SshHostKeyScanner($binary, $runtime))->scan($env('DB_IT_SSH_HOST'), $port, 5, 'test')->keyLine;
$ssh = new SshTunnelConfig($env('DB_IT_SSH_HOST'), $port, $env('DB_IT_SSH_USERNAME'), privateKey: (string) file_get_contents($env('DB_IT_SSH_KEY')), hostKey: $hostKey);
$tunnel = (new SshTunnelFactory($binary, $runtime, resource_path('ssh'), PHP_BINARY))->open($ssh, '127.0.0.1', 5432, 5);

// A file, not stdout: an ssh left behind would keep a pipe open and hang the parent.
file_put_contents($runtime.DIRECTORY_SEPARATOR.'child-out.txt', 'pid='.$tunnel->pid());

if ($mode === 'fatal') {
    // A real fatal error (E_ERROR), as a request timeout gives: no destructors run.
    set_time_limit(1);

    // @phpstan-ignore while.alwaysTrue (busy until the time limit's fatal error)
    while (true) {
        // Busy until "Maximum execution time of 1 second exceeded".
    }
}

sleep(120);
