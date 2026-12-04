<?php

declare(strict_types=1);

namespace Tests\Support\Process;

use PHPUnit\Event\Test\BeforeFirstTestMethodFinished;
use PHPUnit\Event\Test\BeforeFirstTestMethodFinishedSubscriber;

/** Keeps what `setUpBeforeClass()` started running until its class finishes. */
final class LeakedProcessClassFixturesSubscriber implements BeforeFirstTestMethodFinishedSubscriber
{
    public function __construct(private readonly LeakedProcessSweep $sweep) {}

    public function notify(BeforeFirstTestMethodFinished $event): void
    {
        $this->sweep->classFixturesStarted();
    }
}
