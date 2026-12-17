<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Export\ExportStorage;
use App\Services\Import\ImportStorage;
use Illuminate\Console\Command;

class PruneExports extends Command
{
    protected $signature = 'exports:prune';

    protected $description = 'Delete expired export and import files and end those whose worker stopped';

    public function handle(ExportStorage $storage, ImportStorage $imports): int
    {
        $failed = $storage->failStalled() + $imports->failStalled();
        $expired = $storage->prune() + $imports->prune();
        $this->components->info(sprintf('%d expired, %d stopped.', $expired, $failed));

        return self::SUCCESS;
    }
}
