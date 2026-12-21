<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Progress;

use App\Core\Logging\LoggerInterface;
use App\Tasks\Batch\Progress\RunStopWrites;
use PHPUnit\Framework\TestCase;

/** The writers a stop calls before the process ends. */
final class RunStopWritesTest extends TestCase
{
    /**
     * A stop calls every writer held, once, in the order they were held, and a writer that fails
     * leaves the others to write; a writer let go is not called.
     */
    public function testAStopCallsEveryHeldWriterOnceAndOutlivesOneThatFails(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::stringContains('could not be written'));
        $writes = new RunStopWrites($logger);
        $called = [];
        $writes->hold(static function () use (&$called): void {
            $called[] = 'first';
        });
        $gone = $writes->hold(static function () use (&$called): void {
            $called[] = 'let go';
        });
        $writes->hold(static function (): void {
            intdiv(1, 0);
        });
        $writes->hold(static function () use (&$called): void {
            $called[] = 'last';
        });
        $writes->release($gone);

        $writes->writeNow();
        $writes->writeNow();

        self::assertSame(['first', 'last'], $called);
        self::assertFalse($writes->holdsAny());
    }

    /** The work runs with the stop signals waiting, and they are let through again after it. */
    public function testQuietlyRunsTheWorkAndHandsBackItsValue(): void
    {
        $before = function_exists('pcntl_sigprocmask') ? self::mask() : [];

        self::assertSame(42, RunStopWrites::quietly(static function (): int {
            if (function_exists('pcntl_sigprocmask')) {
                $during = self::mask();
                foreach (RunStopWrites::stopSignals() as $signal) {
                    self::assertContains($signal, $during);
                }
            }

            return 42;
        }));
        self::assertSame($before, function_exists('pcntl_sigprocmask') ? self::mask() : []);
    }

    /** @return list<int> */
    private static function mask(): array
    {
        $now = [];
        pcntl_sigprocmask(SIG_BLOCK, [], $now);
        $signals = is_array($now) ? array_values(array_filter($now, is_int(...))) : [];
        sort($signals);

        return $signals;
    }
}
