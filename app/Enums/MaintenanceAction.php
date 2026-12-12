<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Table maintenance: statistics (Analyze) and reclaiming space (Optimize on MySQL,
 * Vacuum on PostgreSQL and SQLite).
 */
enum MaintenanceAction: string
{
    case Analyze = 'analyze';
    case Optimize = 'optimize';
    case Vacuum = 'vacuum';
}
