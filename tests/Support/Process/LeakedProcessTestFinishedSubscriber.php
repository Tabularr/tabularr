<?php

declare(strict_types=1);

namespace Tests\Support\Process;

use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;

/** Ends what a test left running once it and its `tearDown()` are done. */
final class LeakedProcessTestFinishedSubscriber implements FinishedSubscriber
{
    public function __construct(private readonly LeakedProcessSweep $sweep) {}

    public function notify(Finished $event): void
    {
        $this->sweep->testEnds($event->test()->id());
    }
}
