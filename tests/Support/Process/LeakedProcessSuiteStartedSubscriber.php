<?php

declare(strict_types=1);

namespace Tests\Support\Process;

use PHPUnit\Event\TestSuite\Started;
use PHPUnit\Event\TestSuite\StartedSubscriber;

/** Notes what runs as a suite starts, so its end can tell what the suite started. */
final class LeakedProcessSuiteStartedSubscriber implements StartedSubscriber
{
    public function __construct(private readonly LeakedProcessSweep $sweep) {}

    public function notify(Started $event): void
    {
        $this->sweep->suiteStarts();
    }
}
