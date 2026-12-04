<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\AppDataRoot;
use App\Tasks\Execution\WorkerBootstrapLog;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Reads worker bootstrap output from a disposable data root. */
final class WorkerBootstrapLogCoverageTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string|false $previousRoot;
    private string $path;

    protected function setUp(): void
    {
        $this->previousRoot = getenv(AppDataRoot::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->createTemporaryDirectory('worker-log'));
        AppDataRoot::resetForTests();
        $this->path = WorkerBootstrapLog::path(42);
        self::assertTrue(mkdir(dirname($this->path), 0777, true));
    }

    protected function tearDown(): void
    {
        putenv($this->previousRoot === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousRoot);
        AppDataRoot::resetForTests();
    }

    public function testMissingAndEmptyLogsHaveNoLines(): void
    {
        self::assertSame([], WorkerBootstrapLog::lastLines(42));
        self::assertSame(0, file_put_contents($this->path, ''));
        self::assertSame([], WorkerBootstrapLog::lastLines(42));
    }

    public function testTailDropsBlanksAndTraceFramesAndKeepsTheSixLatestErrors(): void
    {
        $lines = [];
        for ($line = 1; $line <= 9; $line++) {
            $lines[] = '  Error ' . $line . '  ';
        }
        $lines = [...$lines, '', 'Stack trace:', '#0 /app/x.php(12): f()', '#42 {main}', 'thrown in /app/x.php on line 3', ' '];
        self::assertIsInt(file_put_contents($this->path, implode("\r\n", $lines)));
        self::assertSame(['Error 4', 'Error 5', 'Error 6', 'Error 7', 'Error 8', 'Error 9'], WorkerBootstrapLog::lastLines(42));
    }

    public function testLargeLogReadsTheLastBoundedWindow(): void
    {
        self::assertIsInt(file_put_contents($this->path, str_repeat('x', 30000) . "\nCurrent refusal\n"));
        $lines = WorkerBootstrapLog::lastLines(42);
        self::assertCount(2, $lines);
        self::assertSame('Current refusal', $lines[1]);
        self::assertSame(16384 - strlen("\nCurrent refusal\n"), strlen($lines[0]));
    }
}
