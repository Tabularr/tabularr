<?php

declare(strict_types=1);

namespace Tests\Support\PlanGate;

use App\Core\Database\QueryPlanAuditor;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;

/**
 * After the last test, partitions every plan violation the run gathered, through
 * {@see QueryPlanGateReport}, and if any is blocking prints the report and exits non-zero,
 * failing the build. Scan advisories print a one-line count but never fail.
 *
 * `exit()` is the deterministic way to fail from a runner extension. It fires after all tests
 * have finished, so the report reflects the whole suite. The pass and fail decision itself lives
 * in the pure {@see QueryPlanGateReport}, so it is unit-tested without terminating the process.
 */
final class FailOnViolationsSubscriber implements ExecutionFinishedSubscriber
{
    public function notify(ExecutionFinished $event): void
    {
        $report = QueryPlanGateReport::build(QueryPlanAuditor::stopCollecting());

        $notice = $report->advisoryNotice();
        if ($notice !== '') {
            fwrite(STDERR, $notice);
        }

        if ($report->hasBlocking()) {
            fwrite(STDERR, $report->blockingReport());
            exit(1);
        }
    }
}
