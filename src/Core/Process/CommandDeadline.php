<?php

declare(strict_types=1);

namespace App\Core\Process;

/** Supplies the active elapsed-time budget to external commands. */
interface CommandDeadline
{
    /** Seconds left before the active deadline, or null when none applies. */
    public function secondsLeft(): ?float;
}
