<?php

declare(strict_types=1);

namespace Tests\Support\Environment;

use PHPUnit\Event\TestSuite\Finished;
use PHPUnit\Event\TestSuite\FinishedSubscriber;

/** Puts the environment back once a class and its `tearDownAfterClass()` are done. */
final class EnvironmentSuiteFinishedSubscriber implements FinishedSubscriber
{
    public function __construct(private readonly EnvironmentGuard $guard) {}

    public function notify(Finished $event): void
    {
        $this->guard->ends();
    }
}
