<?php

declare(strict_types=1);

namespace Tests\Support\Process;

use PHPUnit\Event\TestSuite\Finished;
use PHPUnit\Event\TestSuite\FinishedSubscriber;

/** Ends what a suite started and left running, after its `tearDownAfterClass()`. */
final class LeakedProcessSuiteFinishedSubscriber implements FinishedSubscriber
{
    public function __construct(private readonly LeakedProcessSweep $sweep) {}

    public function notify(Finished $event): void
    {
        $this->sweep->suiteEnds($event->testSuite()->name(), $event->testSuite()->isForTestClass());
    }
}
