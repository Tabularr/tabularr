<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * One attributable slice of a process's resident memory.
 *
 * {@see $kind} survives to the UI. A configured ceiling and a measured reading look
 * identical once both are a number of bytes, and treating a 390 MB SQLite cache limit as
 * 390 MB of usage sends someone hunting a leak that is an unfilled cache.
 */
final readonly class MemoryComponent
{
    public function __construct(
        public string              $label,
        public int                 $bytes,
        public MemoryComponentKind $kind,
        /** Why this slice is the size it is, or what it does not cover. */
        public string              $note = '',
    ) {}

    /** The share of the process this slice accounts for, which sizes the bars. */
    public function percentOf(int $processBytes): float
    {
        if ($processBytes <= 0) {
            return 0.0;
        }

        return round($this->bytes / $processBytes * 100, 1);
    }
}
