<?php

declare(strict_types=1);

namespace Tests\Support\Process;

use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;

/** Notes what runs before a test and its `setUp()`, so its end can tell what the test started. */
final class LeakedProcessPreparationStartedSubscriber implements PreparationStartedSubscriber
{
    public function __construct(private readonly LeakedProcessSweep $sweep) {}

    public function notify(PreparationStarted $event): void
    {
        $this->sweep->testStarts();
    }
}
