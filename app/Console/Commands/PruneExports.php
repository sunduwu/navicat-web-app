<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Export\ExportStorage;
use Illuminate\Console\Command;

class PruneExports extends Command
{
    protected $signature = 'exports:prune';

    protected $description = 'Delete expired export files and end exports whose worker stopped';

    public function handle(ExportStorage $storage): int
    {
        $failed = $storage->failStalled();
        $expired = $storage->prune();
        $this->components->info(sprintf('%d expired, %d stopped.', $expired, $failed));

        return self::SUCCESS;
    }
}
