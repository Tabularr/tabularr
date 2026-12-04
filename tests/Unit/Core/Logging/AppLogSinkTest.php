<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\AppLogSink;
use App\Core\Logging\FileLogSink;
use App\Core\Logging\LogRecord;
use App\Core\Logging\ProcessLogRouter;
use App\Core\Models\LogLevel;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\CollectingLogSink;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Covers {@see AppLogSink}: a line filed under a task log reaches `app.log` only at warning
 * and above, and every other process's line reaches it whole.
 */
final class AppLogSinkTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('app-log-sink');
    }

    public function testAProcessWithoutATaskLogWritesEveryLevel(): void
    {
        $router = new ProcessLogRouter();
        $router->useBaseSink(new CollectingLogSink());

        $this->writeEveryLevel(new AppLogSink($this->appLog(), $router));

        self::assertSame(['debug', 'info', 'warning', 'error'], $this->appLogMessages());
    }

    public function testAChildWhoseBootLogIsATaskLogKeepsOnlyWarningsAndErrors(): void
    {
        $router = new ProcessLogRouter();
        $router->useBaseSink(new CollectingLogSink(), true);

        $this->writeEveryLevel(new AppLogSink($this->appLog(), $router));

        self::assertSame(['warning', 'error'], $this->appLogMessages());
    }

    public function testAWorkerLeavesOutBelowWarningOnlyWhileItRunsAJob(): void
    {
        $router = new ProcessLogRouter();
        $router->useBaseSink(new CollectingLogSink());
        $sink = new AppLogSink($this->appLog(), $router);

        $sink->write($this->record(LogLevel::Info, 'before the job'));
        $scope = $router->redirectTo(new FileLogSink(new SystemMonotonicClock(), $this->config(), RunOptionsFactory::with([]), $this->tempDir . '/library-scan.log'));
        $sink->write($this->record(LogLevel::Info, 'during the job'));
        $sink->write($this->record(LogLevel::Error, 'a fault during the job'));
        $scope->close();
        $sink->write($this->record(LogLevel::Info, 'after the job'));

        self::assertSame(['before the job', 'a fault during the job', 'after the job'], $this->appLogMessages());
    }

    private function writeEveryLevel(AppLogSink $sink): void
    {
        foreach ([LogLevel::Debug, LogLevel::Info, LogLevel::Warning, LogLevel::Error] as $level) {
            $sink->write($this->record($level, $level->value));
        }
    }

    private function appLog(): FileLogSink
    {
        return new FileLogSink(new SystemMonotonicClock(), $this->config(), RunOptionsFactory::with([]), $this->tempDir . '/app.log', true);
    }

    /** @return list<string> */
    private function appLogMessages(): array
    {
        $path = $this->tempDir . '/app.log';
        $lines = is_file($path) ? (array) file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];

        return array_values(array_map(static fn(mixed $line): string => (string) preg_replace('/^.*\]: /', '', (string) $line), $lines));
    }

    private function record(LogLevel $level, string $message): LogRecord
    {
        return new LogRecord($level, $message, '2026-11-14 10:00:00.000 -08:00', 'library-scan', 4242);
    }

    private function config(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $config->method('settingInt')->willReturn(500);

        return $config;
    }
}
