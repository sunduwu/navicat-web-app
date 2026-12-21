<?php

declare(strict_types=1);

return [
    // Days the database audit log keeps entries; audit:prune runs daily (Phase 9A).
    'retention_days' => max(1, (int) env('AUDIT_RETENTION_DAYS', 365)),
];
