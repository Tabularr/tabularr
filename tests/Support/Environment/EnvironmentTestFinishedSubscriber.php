<?php

declare(strict_types=1);

namespace Tests\Support\Environment;

use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;

/** Puts the environment back once a test and its `tearDown()` are done. */
final class EnvironmentTestFinishedSubscriber implements FinishedSubscriber
{
    public function __construct(private readonly EnvironmentGuard $guard) {}

    public function notify(Finished $event): void
    {
        $this->guard->ends();
    }
}
