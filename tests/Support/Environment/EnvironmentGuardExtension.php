<?php

declare(strict_types=1);

namespace Tests\Support\Environment;

use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/** Puts the environment back after every test and every class, see {@see EnvironmentSnapshot}. */
final class EnvironmentGuardExtension implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $guard = new EnvironmentGuard();
        $facade->registerSubscribers(
            new EnvironmentSuiteStartedSubscriber($guard),
            new EnvironmentSuiteFinishedSubscriber($guard),
            new EnvironmentTestStartedSubscriber($guard),
            new EnvironmentTestFinishedSubscriber($guard),
        );
    }
}
