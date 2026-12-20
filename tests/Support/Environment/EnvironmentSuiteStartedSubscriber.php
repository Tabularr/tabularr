<?php

declare(strict_types=1);

namespace Tests\Support\Environment;

use PHPUnit\Event\TestSuite\Started;
use PHPUnit\Event\TestSuite\StartedSubscriber;

/** Keeps the environment as a class starts, before its `setUpBeforeClass()`. */
final class EnvironmentSuiteStartedSubscriber implements StartedSubscriber
{
    public function __construct(private readonly EnvironmentGuard $guard) {}

    public function notify(Started $event): void
    {
        $this->guard->begins();
    }
}
