<?php

declare(strict_types=1);

namespace Tests\Support\DataRoot;

use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;

/**
 * Polls the guarded path after every test, so the failure names a culprit rather than just a
 * directory. Checking from the runner process works even for tests that run
 * `#[RunTestsInSeparateProcesses]`, because the child creates the directory and the parent sees
 * it.
 */
final class ObserveAfterEachTestSubscriber implements FinishedSubscriber
{
    public function __construct(private readonly StrayDataRootWatch $watch) {}

    public function notify(Finished $event): void
    {
        $this->watch->observe($event->test()->id());
    }
}
