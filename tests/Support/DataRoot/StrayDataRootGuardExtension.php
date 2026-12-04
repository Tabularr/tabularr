<?php

declare(strict_types=1);

namespace Tests\Support\DataRoot;

use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Fails the build if a test run scaffolds `<checkout>/data`.
 *
 * A stray data root is the quietest bug this repository has. Nothing throws, the suite stays
 * green, and the damage shows up later when someone starts a preview server in the same
 * checkout and reads an empty database as an empty library. The guard therefore runs on every
 * `composer test` rather than behind an opt-in config like the query-plan gate.
 *
 * The watch is armed here rather than from an ExecutionStarted subscriber. `bootstrap()` runs
 * before any test, which is the snapshot the verdict depends on: whether the checkout already
 * had a data root.
 */
final class StrayDataRootGuardExtension implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $watch = new StrayDataRootWatch(
            StrayDataRootReport::guardedPath(dirname(__DIR__, 3)),
        );

        $facade->registerSubscribers(
            new ObserveAfterEachTestSubscriber($watch),
            new FailOnStrayDataRootSubscriber($watch),
        );
    }
}
