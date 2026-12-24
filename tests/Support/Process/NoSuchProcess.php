<?php

declare(strict_types=1);

namespace Tests\Support\Process;

/**
 * Process numbers no process has, for a test whose process is made up.
 *
 * Tabularr asks the computer whether a process it has on record still runs, and a number such as
 * 4321 or 999999 can be that of a real process there: on Linux any number up to 4,194,303 can, and on
 * 2026-12-23 the made-up 28148 of one test was a browser on the computer that ran it. Linux and macOS
 * never count this far, and Windows gives only multiples of four.
 */
final class NoSuchProcess
{
    public const int PID = 2_147_483_647;

    /** A second one, where a test has two. */
    public const int OTHER_PID = 2_147_483_645;
}
