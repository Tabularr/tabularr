<?php

declare(strict_types=1);

namespace App\Tasks\Scripts;

/**
 * Watches the child of one {@see ScriptTaskProbe}: whether it has printed
 * {@see ScriptTaskProbe::STARTED}, and whether the file has had its time since.
 *
 * The file's time starts at the mark, because a PHP start on a busy computer takes longer than a
 * file does and none of it is the file's. Up to 25 s was measured on Windows on 2026-11-12, with
 * three busy processes per core.
 */
final class ScriptTaskProbeWatch
{
    /** What the child printed before its mark was seen. */
    private string $seen = '';

    private ?float $startedAt = null;

    private bool $hung = false;

    /** @param int $timeoutSeconds How long the child may run once started. */
    public function __construct(private readonly int $timeoutSeconds) {}

    /** Takes what the child printed since the last call, seen at $now on a monotonic clock. */
    public function printed(string $stdout, float $now): void
    {
        if ($this->startedAt !== null) {
            return;
        }
        $this->seen .= $stdout;
        if (str_contains($this->seen, ScriptTaskProbe::STARTED)) {
            $this->startedAt = $now;
            $this->seen = '';
        }
    }

    /** Whether the child has printed its mark, so what it does next is about the file. */
    public function hasStarted(): bool
    {
        return $this->startedAt !== null;
    }

    /** Whether the file has run past its time at $now, which ends the child. */
    public function runsPastItsTime(float $now): bool
    {
        $this->hung = $this->startedAt !== null && $now - $this->startedAt >= $this->timeoutSeconds;

        return $this->hung;
    }

    /** Whether the last look ended the child for running past its time. */
    public function ranPastItsTime(): bool
    {
        return $this->hung;
    }
}
