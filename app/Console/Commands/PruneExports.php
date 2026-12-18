<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Drivers\Pdo\TlsFiles;
use App\Services\Export\ExportStorage;
use App\Services\Import\ImportStorage;
use Illuminate\Console\Command;

class PruneExports extends Command
{
    protected $signature = 'exports:prune';

    protected $description = 'Delete expired export and import files, end those whose worker stopped, and remove stale TLS files';

    public function handle(ExportStorage $storage, ImportStorage $imports): int
    {
        $failed = $storage->failStalled() + $imports->failStalled();
        $expired = $storage->prune() + $imports->prune();
        // TLS files of a connection whose process died while connecting.
        TlsFiles::prune();
        $this->components->info(sprintf('%d expired, %d stopped.', $expired, $failed));

        return self::SUCCESS;
    }
}
