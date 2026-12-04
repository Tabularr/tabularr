<?php

declare(strict_types=1);

namespace Tests\Support\Process;

use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Ends every process a test leaves running, on Windows, where a timeout cannot reach them all.
 *
 * Symfony Process ends a timed-out child with `taskkill /T`, which walks parent pids. Git for
 * Windows' bash starts each script in a new Windows process whose parent exits, so a fake that
 * loops in the background outlives the test, and on 2026-11-12 seventeen of them polled for
 * hours and loaded the PC into more timeouts. The runner joins a {@see WindowsProcessJob},
 * every process it starts joins too, and {@see LeakedProcessSweep} ends what a test or a test
 * class left behind. Setting `TABULARR_LEAKED_PROCESS_LOG` to a file path names each one there.
 */
final class LeakedProcessGuardExtension implements Extension
{
    /** `armed`, or why this process has no guard. */
    private static string $state = 'not booted';

    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $job = WindowsProcessJob::forThisProcess();
        if (is_string($job)) {
            self::$state = $job;

            return;
        }

        $logPath = getenv('TABULARR_LEAKED_PROCESS_LOG');
        $sweep = new LeakedProcessSweep($job, is_string($logPath) && $logPath !== '' ? $logPath : null);
        $facade->registerSubscribers(
            new LeakedProcessSuiteStartedSubscriber($sweep),
            new LeakedProcessSuiteFinishedSubscriber($sweep),
            new LeakedProcessPreparationStartedSubscriber($sweep),
            new LeakedProcessClassFixturesSubscriber($sweep),
            new LeakedProcessTestFailedSubscriber($sweep),
            new LeakedProcessTestErroredSubscriber($sweep),
            new LeakedProcessTestFinishedSubscriber($sweep),
        );
        self::$state = 'armed';
    }

    /** `armed` once this runner has a guard, else why it has none. */
    public static function state(): string
    {
        return self::$state;
    }
}
