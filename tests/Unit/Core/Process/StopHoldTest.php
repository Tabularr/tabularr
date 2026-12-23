<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\StopHold;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/** A stop that comes while a file is edited waits until the file is put right, and then runs its handler. */
final class StopHoldTest extends TestCase
{
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testASignalWaitsForTheWorkAndThenRunsItsHandler(): void
    {
        $order = [];
        $before = pcntl_signal_get_handler(SIGUSR1);
        pcntl_signal(SIGUSR1, static function () use (&$order): void {
            $order[] = 'handler';
        });
        $async = pcntl_async_signals(false);
        try {
            StopHold::during(static function () use (&$order): void {
                self::assertFalse(StopHold::stopAsked());
                posix_kill(posix_getpid(), SIGUSR1);
                $order[] = StopHold::stopAsked() ? 'work was told' : 'work was not told';
                $order[] = 'work done';
            });

            self::assertSame(['work was told', 'work done', 'handler'], $order);
            self::assertFalse(StopHold::stopAsked());
            self::assertFalse(pcntl_async_signals());
        } finally {
            pcntl_async_signals($async);
            pcntl_signal(SIGUSR1, $before);
        }
    }

    public function testWorkInsideHeldWorkIsHeldOnceAndItsAnswerComesBack(): void
    {
        self::assertFalse(StopHold::isHolding());
        self::assertSame('answer', StopHold::during(static fn(): string => StopHold::during(static function (): string {
            self::assertTrue(StopHold::isHolding());

            return 'answer';
        })));
        self::assertFalse(StopHold::isHolding());
    }
}
