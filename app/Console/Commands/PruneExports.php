<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Drivers\Pdo\TlsFiles;
use App\Services\Database\Ssh\SshTunnelFactory;
use App\Services\Export\ExportStorage;
use App\Services\Import\ImportStorage;
use Illuminate\Console\Command;

class PruneExports extends Command
{
    protected $signature = 'exports:prune';

    protected $description = 'Delete expired export and import files, end those whose worker stopped, remove stale TLS files and stop orphaned SSH tunnels';

    public function handle(ExportStorage $storage, ImportStorage $imports, SshTunnelFactory $tunnels): int
    {
        $failed = $storage->failStalled() + $imports->failStalled();
        $expired = $storage->prune() + $imports->prune();
        // TLS files of a connection whose process died while connecting.
        TlsFiles::prune();
        // SSH tunnels whose request or job died without stopping them.
        $tunnels->prune((int) config('database-connections.imports.timeout_seconds', 3600) + 300);
        $this->components->info(sprintf('%d expired, %d stopped.', $expired, $failed));

        return self::SUCCESS;
    }
}
