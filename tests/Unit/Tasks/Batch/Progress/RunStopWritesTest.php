<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Progress;

use App\Core\Database\MainConnection;
use App\Core\Database\SqliteConnection;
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
        $writes = new RunStopWrites($logger, self::createStub(\App\Core\Database\MainConnection::class));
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

    /**
     * A stop that comes while the run writes in a transaction leaves that transaction, which the
     * process never commits because it ends, so the results the stop writes are written. A Ctrl+C
     * on a run of every file at once on lab guest 1634 came in a transaction, and the results it
     * held and the run's end went into it and were lost with it.
     */
    public function testAStopWritesOutsideTheTransactionItCameIn(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE written (what TEXT NOT NULL)');
        $main = self::createStub(MainConnection::class);
        $main->method('getDb')->willReturn($db);
        $writes = new RunStopWrites(self::createStub(LoggerInterface::class), $main);
        $writes->hold(static function () use ($db): void {
            $db->exec("INSERT INTO written (what) VALUES ('the results the run held')");
        });
        $db->exec('BEGIN');
        $db->exec("INSERT INTO written (what) VALUES ('the write the stop came in')");

        $writes->writeNow();

        self::assertFalse($db->inTransaction(), 'The results the stop wrote are in a transaction that is never committed.');
        $rows = $db->query('SELECT what FROM written');
        self::assertNotFalse($rows);
        self::assertSame(['what' => 'the results the run held'], $rows->fetchArray(SQLITE3_ASSOC));
        self::assertFalse($rows->fetchArray(SQLITE3_ASSOC));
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
        // SIG_BLOCK refuses an empty list, so one signal is blocked and the mask it gave back put back.
        pcntl_sigprocmask(SIG_BLOCK, [SIGUSR2], $now);
        pcntl_sigprocmask(SIG_SETMASK, is_array($now) ? $now : []);
        $signals = is_array($now) ? array_values(array_filter($now, is_int(...))) : [];
        sort($signals);

        return $signals;
    }

    /**
     * On Windows a Ctrl+Break that comes while a group is written waits until the write is done,
     * as the signal mask keeps a stop waiting on Linux. Run at once, the handler rolled back the
     * write the group had been taken out for and found nothing held, so the group was lost.
     */
    #[\PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily('Windows')]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testOnWindowsAStopDuringAGroupWriteWaitsForTheWrite(): void
    {
        require dirname(__DIR__, 4) . '/Support/Tasks/CliSignalFunctions.php';
        \Tests\Support\Tasks\CliSignalFunctions::$windowsConsole = true;
        $steps = [];
        self::assertTrue(\App\Core\Process\WindowsConsoleStop::onStop(static function (bool $ctrlC) use (&$steps): void {
            $steps[] = $ctrlC ? 'Ctrl+C' : 'Ctrl+Break';
        }));
        $console = \Tests\Support\Tasks\CliSignalFunctions::$consoleHandlers[0] ?? null;
        self::assertIsCallable($console);

        $value = RunStopWrites::quietly(static function () use ($console, &$steps): string {
            $console(\App\Core\Process\WindowsConsoleStop::CTRL_BREAK_EVENT);
            $steps[] = 'the group is written';

            return 'done';
        });

        self::assertSame('done', $value);
        self::assertSame(['the group is written', 'Ctrl+Break'], $steps, 'The stop ran in the middle of the write.');
        $console(0);
        self::assertSame(['the group is written', 'Ctrl+Break', 'Ctrl+C'], $steps, 'A stop outside a write runs at once.');
    }
}
