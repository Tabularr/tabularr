<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory\PutBack;

/** What a {@see WatchPutBackLedger} says. */
final readonly class WatchPutBackContents
{
    /**
     * @param list<string> $titlePaths
     * @param list<WatchPutBackPart> $parts
     * @param int $tries How many tasks took it up.
     * @param int $lastJobId The last of them, or 0.
     * @param bool $parked Whether a task left it for servers that are not asked to read the change.
     */
    public function __construct(public array $titlePaths, public array $parts, public int $tries, public int $lastJobId = 0, private bool $parked = false) {}

    /** Whether a change was made that a saved history is put back after. */
    public function owes(): bool
    {
        return array_any($this->parts, static fn(WatchPutBackPart $part): bool => $part->owes());
    }

    /**
     * Whether all it owes waits for servers that Tabularr does not ask to read the change, so no
     * task has work with it until such a server lists the files, and no other run has to wait for it.
     */
    public function isParked(): bool
    {
        return $this->parked && $this->owes();
    }
}
