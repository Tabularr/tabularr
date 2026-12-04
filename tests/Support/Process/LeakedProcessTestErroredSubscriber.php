<?php

declare(strict_types=1);

namespace Tests\Support\Process;

use PHPUnit\Event\Test\Errored;
use PHPUnit\Event\Test\ErroredSubscriber;

/** Ends what a test that errored or timed out left running before its `tearDown()` removes the folders it used. */
final class LeakedProcessTestErroredSubscriber implements ErroredSubscriber
{
    public function __construct(private readonly LeakedProcessSweep $sweep) {}

    public function notify(Errored $event): void
    {
        $this->sweep->testEnds($event->test()->id());
    }
}
