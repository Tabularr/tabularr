<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Reports every path answered without asking, so the caller's own calls ask from this
 * process. It is the poller for a machine with no child to start, for the reason
 * {@see InProcessPathAnswerProbe} gives.
 */
final class InProcessPathAnswerPoller implements PathAnswerPoller
{
    #[\Override]
    public function silentPaths(array $paths, float $waitSeconds): PathSilences
    {
        return new PathSilences();
    }

    #[\Override]
    public function close(): void {}
}
