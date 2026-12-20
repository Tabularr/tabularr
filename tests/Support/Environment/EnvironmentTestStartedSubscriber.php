<?php

declare(strict_types=1);

namespace Tests\Support\Environment;

use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;

/** Keeps the environment as a test starts, before its `setUp()`. */
final class EnvironmentTestStartedSubscriber implements PreparationStartedSubscriber
{
    public function __construct(private readonly EnvironmentGuard $guard) {}

    public function notify(PreparationStarted $event): void
    {
        $this->guard->begins();
    }
}
