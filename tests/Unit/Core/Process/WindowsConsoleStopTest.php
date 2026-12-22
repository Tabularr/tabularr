<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\WindowsConsoleStop;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;

/**
 * A Ctrl+Break reaches every process of a console, so {@see WindowsConsoleStop::ask()} sends one
 * only to a console that holds nothing but the process, what it started, and what started it.
 */
#[RequiresOperatingSystemFamily('Windows')]
final class WindowsConsoleStopTest extends TestCase
{
    /**
     * A process that shares this test's console is not asked, because the Ctrl+Break would end
     * the test run and every other program of the console with it.
     */
    public function testAProcessThatSharesAConsoleWithOtherProgramsIsNotAsked(): void
    {
        $child = proc_open([PHP_BINARY, '-r', 'sleep(30);'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        self::assertIsResource($child);
        try {
            $pid = proc_get_status($child)['pid'];

            self::assertFalse(WindowsConsoleStop::ask($pid));

            usleep(300_000);
            self::assertTrue(proc_get_status($child)['running'], 'The Ctrl+Break reached a console the process shares.');
        } finally {
            proc_terminate($child);
            array_map(fclose(...), $pipes);
            proc_close($child);
        }
    }

    /** A process id no process has is not asked. */
    public function testNoProcessIsNotAsked(): void
    {
        self::assertFalse(WindowsConsoleStop::ask(0));
        self::assertFalse(WindowsConsoleStop::ask(0x7FFFFFF0));
    }
}
