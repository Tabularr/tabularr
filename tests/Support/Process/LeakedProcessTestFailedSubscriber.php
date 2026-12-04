<?php

declare(strict_types=1);

namespace Tests\Support\Process;

use PHPUnit\Event\Test\Failed;
use PHPUnit\Event\Test\FailedSubscriber;

/** Ends what a failed test left running before its `tearDown()` removes the folders it used. */
final class LeakedProcessTestFailedSubscriber implements FailedSubscriber
{
    public function __construct(private readonly LeakedProcessSweep $sweep) {}

    public function notify(Failed $event): void
    {
        $this->sweep->testEnds($event->test()->id());
    }
}
