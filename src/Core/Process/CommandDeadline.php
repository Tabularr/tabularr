<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Models\WorkStop;

/** Supplies the active elapsed-time budget to external commands. */
interface CommandDeadline
{
    /** Seconds left before the active deadline, or null when none applies. */
    public function secondsLeft(): ?float;

    /** What stops the work when {@see secondsLeft()} runs out, or null when no deadline applies. */
    public function nextStop(): ?WorkStop;
}
