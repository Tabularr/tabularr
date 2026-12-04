<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\SettingsRegistry;

/**
 * Reports every path answered without asking, so the caller's own calls ask from this
 * process and a path that does not answer holds the caller there.
 *
 * It is the probe for a machine with no child to start, as {@see PathAnswerProbeFactory}
 * decides. It never calls `$onSilence`.
 */
final class InProcessPathAnswerProbe implements PathAnswerProbe
{
    #[\Override]
    public function await(
        array    $paths,
        float    $patienceSeconds,
        \Closure $onSilence,
        float    $startSeconds = SettingsRegistry::CHILD_START_SECONDS,
    ): PathAnswers {
        return PathAnswers::answered();
    }
}
