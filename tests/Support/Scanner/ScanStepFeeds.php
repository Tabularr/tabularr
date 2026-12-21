<?php

declare(strict_types=1);

namespace Tests\Support\Scanner;

use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanPhase;
use App\MediaManager\MediaManagerReadPace;

/**
 * Feeds a scan's steps what the database counts before the walk's first slice, as the reporter's
 * own {@see ScanProgressReporter::sizeWalk()} does from its workload counter, for a test that has
 * no counter.
 */
final class ScanStepFeeds
{
    /**
     * Owes each step keyed by its phase value the seconds an earlier scan left it, as the reads
     * of the libraries a media server left unsettled.
     *
     * @param array<string, float> $secondsByPhase
     */
    public static function owe(ScanProgressReporter $reporter, array $secondsByPhase): void
    {
        foreach ($secondsByPhase as $phase => $seconds) {
            $owing = ScanPhase::tryFrom($phase);
            \assert($owing !== null, 'No scan phase "' . $phase . '".');
            $reporter->step($owing)->owe($seconds);
        }
    }

    /**
     * Prices each media manager keyed by its phase value at the pace its last pass measured.
     *
     * @param array<string, MediaManagerReadPace> $paces
     */
    public static function readAt(ScanProgressReporter $reporter, array $paces): void
    {
        foreach ($paces as $phase => $pace) {
            $reading = ScanPhase::tryFrom($phase);
            \assert($reading !== null, 'No scan phase "' . $phase . '".');
            $reporter->step($reading)->readAt($pace);
        }
    }
}
