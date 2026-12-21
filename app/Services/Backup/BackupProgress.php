<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Exceptions\Backup\BackupFailedException;
use Closure;

/**
 * Progress of one backup or restore, saved as it goes (phase, current object, bytes,
 * heartbeat), and the point where it stops: check() throws when the user cancelled, the
 * time is up or the disk is too full. Saving and the checks are throttled, so callers
 * may call check() as often as they like.
 */
class BackupProgress
{
    private ?string $phase = null;

    private ?string $object = null;

    private int $bytes = 0;

    private float $savedAt = 0.0;

    private float $roomCheckedAt = 0.0;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /**
     * @param  Closure(array<string, mixed>): void  $persist  Saves phase, current_object, bytes, heartbeat_at.
     * @param  Closure(): bool  $cancelRequested
     * @param  float|null  $deadline  Unix time after which check() stops the run.
     * @param  (Closure(): float)|null  $clock
     */
    public function __construct(
        private readonly Closure $persist,
        private readonly Closure $cancelRequested,
        private readonly ?BackupStorage $storage = null,
        private readonly ?float $deadline = null,
        ?Closure $clock = null,
        private readonly float $saveEvery = 2.0,
        private readonly float $roomEvery = 0.25,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    public function phase(string $phase): void
    {
        $this->phase = $phase;
        $this->object = null;
        $this->save();
    }

    public function object(?string $object): void
    {
        $this->object = $object === null ? null : mb_substr($object, 0, 250);
    }

    public function bytes(int $bytes): void
    {
        $this->bytes = $bytes;
    }

    public function currentBytes(): int
    {
        return $this->bytes;
    }

    /**
     * @throws BackupStopped|BackupFailedException
     */
    public function check(): void
    {
        $now = ($this->clock)();
        if ($this->deadline !== null && $now > $this->deadline) {
            throw new BackupStopped('timeout');
        }

        if ($this->storage !== null && $now - $this->roomCheckedAt >= $this->roomEvery) {
            $this->roomCheckedAt = $now;
            $this->storage->assertRoom($this->bytes);
        }

        if ($now - $this->savedAt >= $this->saveEvery) {
            $this->save();
            if (($this->cancelRequested)()) {
                throw new BackupStopped('cancelled');
            }
        }
    }

    private function save(): void
    {
        $this->savedAt = ($this->clock)();
        ($this->persist)([
            'phase' => $this->phase,
            'current_object' => $this->object,
            'bytes' => $this->bytes,
            'heartbeat_at' => now(),
        ]);
    }
}
