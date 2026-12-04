<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Tasks\Execution\WorkerBootstrapLog;
use PHPUnit\Framework\TestCase;

/** A stack trace's frames are not what stopped a worker, so the log reader skips them. */
final class WorkerBootstrapLogTest extends TestCase
{
    public function testTraceRecognitionTrimsTheLine(): void
    {
        self::assertTrue(WorkerBootstrapLog::isStackTraceLine(" \t#42 {main}\r\n"));
    }

    public function testTraceLinesAreRecognized(): void
    {
        foreach (['#0 /app/x.php(12): f()', '#42 {main}', 'Stack trace:', 'thrown in /app/x.php on line 3'] as $line) {
            self::assertTrue(WorkerBootstrapLog::isStackTraceLine($line), $line);
        }
    }

    public function testErrorLinesAreNotTraceLines(): void
    {
        foreach ([
            'PHP Fatal error:  Uncaught RuntimeException: config.json is unreadable in /x.php:88',
            '[ERROR] 2026-09-22 04:39:27.123 -07:00 [task-worker]: [BOOT-ERROR] Argument #3 not passed',
            'sh: 1: php: not found',
        ] as $line) {
            self::assertFalse(WorkerBootstrapLog::isStackTraceLine($line), $line);
        }
    }
}
