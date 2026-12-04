<?php

declare(strict_types=1);

namespace Tests\Fixtures\SuiteWatchdog;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A slow test file that makes progress: each case finishes well inside the bound, and together
 * they run longer than it.
 */
final class ProgressCase extends TestCase
{
    /**
     * @return iterable<array{int}>
     */
    public static function steps(): iterable
    {
        $count = (int) (getenv('WATCHDOG_FIXTURE_STEPS') ?: 1);
        for ($step = 1; $step <= $count; $step++) {
            yield [$step];
        }
    }

    #[DataProvider('steps')]
    public function testStepFinishes(int $step): void
    {
        $ready = getenv('WATCHDOG_FIXTURE_READY_DIR');
        if ($step === 1 && is_string($ready) && $ready !== '') {
            touch($ready . '/worker_' . getenv('TEST_TOKEN') . '.testing');
        }
        usleep((int) (getenv('WATCHDOG_FIXTURE_STEP_MICROSECONDS') ?: 0));
        self::assertGreaterThan(0, $step);
    }
}
