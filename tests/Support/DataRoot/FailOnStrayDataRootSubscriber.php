<?php

declare(strict_types=1);

namespace Tests\Support\DataRoot;

use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;

/**
 * Prints the finding and exits non-zero once every test has finished.
 *
 * `exit()` from an ExecutionFinished subscriber is how this suite already fails a run-wide
 * gate, as {@see \Tests\Support\PlanGate\FailOnViolationsSubscriber} does. A PHPUnit extension
 * has no other way to move the exit code, and a guard that only printed would be ignored as
 * reliably as the bug it is fencing.
 *
 * The message goes to stdout rather than stderr, and the reason is a measurement. This
 * subscriber fires after the last test and before PHPUnit's summary printer, so the run ends
 * with no `OK (…)` and a non-zero exit. Infection calls a mutant escaped only when the exit code
 * is 0 and it can find a verdict line in the output it kept, and what it keeps is
 * `Process::getOutput()`, which is stdout alone. Writing the reason to stderr throws it away.
 * The mutant is scored a kill and the only trace of why is in a stream nobody stored. That is
 * trap 24, and on one Debian 13 `Subtitles/Fixing` run it was 39 kills whose stderr carried this
 * message.
 *
 * On stdout the same run still has no summary, so Infection still scores it a kill. What
 * changes is that `tools/mutate.php` can see the cause and void the kill by name
 * ({@see \MutateResolve::carriesStrayDataRootReport()}) instead of inferring it from a progress
 * region that happens to contain no letters. A human reading the captured output gets the
 * offending test's name rather than a stream that stops mid-line.
 *
 * ParaTest discards both worker streams when this exit prevents the result file from being
 * written. Its parent prints the worker's unexpected-output file before checking result files,
 * so the report also goes there when ParaTest supplies that path.
 */
final class FailOnStrayDataRootSubscriber implements ExecutionFinishedSubscriber
{
    public function __construct(private readonly StrayDataRootWatch $watch) {}

    public function notify(ExecutionFinished $event): void
    {
        $report = $this->watch->verdict();
        if ($report === null) {
            return;
        }

        $message = $report->message();
        fwrite(STDOUT, $message);
        $this->writeParaTestOutput($message);
        exit(1);
    }

    /** Appends the report to the worker output ParaTest prints before checking result files. */
    private function writeParaTestOutput(string $message): void
    {
        if (getenv('TEST_TOKEN') === false && getenv('PARATEST') === false) {
            return;
        }

        /** @var list<string> $arguments */
        $arguments = $_SERVER['argv'] ?? [];
        $index = array_search('--unexpected-output-file', $arguments, true);
        if ($index === false) {
            return;
        }

        $path = $arguments[$index + 1] ?? null;
        if (is_string($path) && $path !== '') {
            file_put_contents($path, $message, FILE_APPEND);
        }
    }
}
