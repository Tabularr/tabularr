<?php

declare(strict_types=1);

namespace Tests\Support\Process;

use App\Core\Models\WorkStop;
use App\Core\Process\CommandDeadline;
use Override;

/** Leaves external commands unrestricted outside a task run. */
final class NoCommandDeadline implements CommandDeadline
{
    #[Override]
    public function secondsLeft(): ?float
    {
        return null;
    }

    #[Override]
    public function nextStop(): ?WorkStop
    {
        return null;
    }
}
