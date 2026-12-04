<?php

declare(strict_types=1);

/**
 * Fixture for AppProducedTextIsUserFacingTest's two source walks.
 *
 * One health issue and one progress line per banned shape, plus the log line both walks
 * have to pass by. A walk that reads the logger fails on this file rather than on the next
 * producer somebody writes.
 *
 * It is typed like production code because PHPStan analyzes it like production code:
 * phpstan.neon excludes `tests/PHPStan/data/*` and nothing under `tests/Unit`. Only the
 * string literals matter to the walks, so the types cost the fixture nothing and keep the
 * gate honest. The calls carry their real signatures for the same reason, which is why the
 * lane note passes a phase first and its text second.
 */

use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Logging\LoggerInterface;
use App\Core\Progress\WorkProgressListener;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanPhase;

final class BannedProducerTextFixture
{
    /**
     * @return list<HealthIssue>
     */
    public function issues(): array
    {
        return [
            new HealthIssue(
                'fixture.emdash',
                HealthSeverity::Warning,
                'Scan stopped early',
                'The library path could not be opened — check that the share is mounted.',
            ),
            new HealthIssue(
                'fixture.exclamation',
                HealthSeverity::Warning,
                'Disk almost full',
                'Only 2 GB left!',
            ),
            new HealthIssue(
                'fixture.job',
                HealthSeverity::Warning,
                'A job is still running',
                'Wait for it to finish.',
            ),
        ];
    }

    public function report(
        WorkProgressListener $progress,
        ScanProgressReporter $reporter,
        LoggerInterface      $logger,
        ScanPhase            $phase,
    ): void {
        $logger->warning('fixture-log: nothing matched — falling back to the whole scope.');
        $progress->note('rebuilding the index — 40 of 900 titles');
        $progress->note('Are you sure the share is mounted?');
        $reporter->noteLane($phase, 'this simply re-reads what changed');
    }
}
