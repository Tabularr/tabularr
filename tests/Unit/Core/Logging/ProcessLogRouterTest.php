<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\FileLogSink;
use App\Core\Logging\LoggerFactory;
use App\Core\Logging\LogRecord;
use App\Core\Logging\ProcessLogRouter;
use App\Core\Logging\ProcessLogScope;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\CollectingLogSink;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The per-job redirection of the process log.
 *
 * The bug this covers is not "a line went to the wrong file" but "a whole job's output
 * was missing from the file named after it": the task worker is spawned before it knows
 * which task it will run, so its boot-resolved log name is the worker's forever, and a
 * 27 h scan left a `library-scan.log` holding only the lines of the lane children
 * it spawned. So the assertions here are about *destination over time*. Where lines land
 * before, during and after a job. And about the redirection never surviving its job.
 */
final class ProcessLogRouterTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('plr');
    }

    //  The router itself

    public function testWritesToTheBaseSinkWhenNotRedirected(): void
    {
        $router = new ProcessLogRouter();
        $router->useBaseSink(new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), RunOptionsFactory::with([]), $this->tempDir . '/worker.log'));

        $router->write($this->record('before the job'));

        $this->assertWritesToBase($router);
        $this->assertStringContainsString('before the job', $this->read('worker.log'));
    }

    public function testRedirectionSendsLinesToTheJobFileAndNotTheBaseFile(): void
    {
        $router = new ProcessLogRouter();
        $router->useBaseSink(new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), RunOptionsFactory::with([]), $this->tempDir . '/worker.log'));

        $router->write($this->record('worker starting'));
        $scope = $router->redirectTo(new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), RunOptionsFactory::with([]), $this->tempDir . '/library-scan.log'));
        $router->write($this->record('scanning /media'));
        $scope->close();
        $router->write($this->record('worker idle'));

        // A redirect, not a second destination: the job's line is in the task file only.
        $worker = $this->read('worker.log');
        $task = $this->read('library-scan.log');

        $this->assertStringContainsString('worker starting', $worker);
        $this->assertStringNotContainsString('scanning /media', $worker);
        $this->assertStringContainsString('scanning /media', $task);
        $this->assertStringNotContainsString('worker starting', $task);
        // ...and the base file is live again afterwards.
        $this->assertStringContainsString('worker idle', $worker);
        $this->assertStringNotContainsString('worker idle', $task);
    }

    public function testClosingIsIdempotentAndKeepsWritingToTheBase(): void
    {
        $router = new ProcessLogRouter();
        $router->useBaseSink(new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), RunOptionsFactory::with([]), $this->tempDir . '/worker.log'));

        $scope = $router->redirectTo(new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), RunOptionsFactory::with([]), $this->tempDir . '/job.log'));
        $scope->close();
        $scope->close();

        $router->write($this->record('after two closes'));

        $this->assertWritesToBase($router);
        $this->assertStringContainsString('after two closes', $this->read('worker.log'));
    }

    /**
     * The generation guard. A worker drains job after job on one process, so the
     * dangerous shape is not a missing close but a LATE one: job A's token closing
     * while job B is redirected would silently file the rest of B under the worker.
     */
    public function testAStaleTokenCannotCloseALaterRedirection(): void
    {
        $router = new ProcessLogRouter();
        $router->useBaseSink(new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), RunOptionsFactory::with([]), $this->tempDir . '/worker.log'));

        $first = $router->redirectTo(new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), RunOptionsFactory::with([]), $this->tempDir . '/job-a.log'));
        $second = $router->redirectTo(new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), RunOptionsFactory::with([]), $this->tempDir . '/job-b.log'));

        $first->close();
        $router->write($this->record('still job b'));

        $this->assertStringContainsString('still job b', $this->read('job-b.log'));
        $this->assertStringNotContainsString('still job b', $this->read('worker.log'));

        $second->close();
        $this->assertWritesToBase($router);
    }

    public function testARouterWithNoBaseSinkDropsRecordsInsteadOfFailing(): void
    {
        // Reachable only before LoggerFactory::create() has run; logging never throws.
        $router = new ProcessLogRouter();
        $router->write($this->record('nowhere to go'));

        $this->assertWritesToBase($router);
    }

    //  The scope token

    public function testInactiveScopeNeverRunsACloser(): void
    {
        $scope = ProcessLogScope::inactive();

        $this->assertFalse($scope->isActive());
        $scope->close(); // must not fatal
    }

    public function testScopeReportsActiveUntilClosed(): void
    {
        $ran = 0;
        $scope = new ProcessLogScope(function () use (&$ran): void {
            $ran++;
        });

        $this->assertTrue($scope->isActive());
        $scope->close();
        $scope->close();

        $this->assertFalse($scope->isActive());
        $this->assertSame(1, $ran, 'The closer must run exactly once.');
    }

    //  LoggerFactory wiring: the end-to-end destination

    /**
     * The real shape in production: a Logger built by the factory, a job scope opened
     * by task handle, and the line landing in `<handle>.log`. Mutation check. Point the
     * factory's fileSinks back at a bare FileLogSink and this fails.
     */
    public function testFactoryRoutesLoggerOutputIntoTheTaskNamedFile(): void
    {
        $factory = new LoggerFactory(new \App\Core\Utils\SystemMonotonicClock(), $this->makeFactoryConfig(), RunOptionsFactory::with([]), new TaskLogCapture(), new ProcessLogRouter(), new \App\Core\Events\EventBuffer(), new \App\Core\Logging\LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), new \App\Core\Net\AddressRedactor(), new \App\Core\Logging\RequestLogContext());
        $logger = $factory->create();
        $logger->setDirectOutputEnabled(false); // files are what this asserts; keep stdout clean

        $logger->info('worker line');
        $scope = $factory->beginTaskLogScope('library-scan');
        $logger->info('Populating MediaInfo for 42 files', 'LibraryScanner');
        $logger->warning('A share stopped answering', 'LibraryScanner');
        $scope->close();
        $logger->info('worker idle again');

        $this->assertTrue($scope->isActive() === false);
        $task = $this->read('library-scan.log');
        $worker = $this->read('index.log');

        $this->assertStringContainsString('Populating MediaInfo for 42 files', $task);
        $this->assertStringNotContainsString('Populating MediaInfo for 42 files', $worker);
        $this->assertStringContainsString('worker line', $worker);
        $this->assertStringContainsString('worker idle again', $worker);

        // app.log keeps the worker's own lines and a job's warnings. A job's line below
        // warning is in the task file alone, so no line is lost and none is written twice.
        $app = $this->read('app.log');
        $this->assertStringContainsString('worker line', $app);
        $this->assertStringContainsString('worker idle again', $app);
        $this->assertStringContainsString('A share stopped answering', $app);
        $this->assertStringNotContainsString('Populating MediaInfo for 42 files', $app);
    }

    /**
     * A run with Write to Log File off leaves nothing in any log file, a warning and an error with
     * their detail files included, while the saved log and the Events page take them. The process's
     * own lines before and after it are written, and so is the next run, although the options of the
     * run that ended still stand.
     */
    public function testARunWithItsLogFileOffWritesNoLogFile(): void
    {
        $options = new RunOptions([], ['formatting' => false]);
        $capture = new TaskLogCapture();
        $events = new \App\Core\Events\EventBuffer();
        $factory = new LoggerFactory(new \App\Core\Utils\SystemMonotonicClock(), $this->makeFactoryConfig(), $options, $capture, new ProcessLogRouter(), $events, new \App\Core\Logging\LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), $this->tempDir . '/live'), new \App\Core\Net\AddressRedactor(), new \App\Core\Logging\RequestLogContext());
        $logger = $factory->create();
        $logger->setDirectOutputEnabled(false);

        $logger->info('worker line before');
        $scope = $factory->beginTaskLogScope('find-mixed-resolution', false);
        $options->setScriptDefaults(['write_log_file' => false]);
        $logger->info('quiet info');
        $logger->warning('quiet warning');
        $logger->logThrowable(new \App\Core\Exceptions\DatabaseException('quiet database fault'));
        $scope->close();
        $logger->info('worker line after');
        $next = $factory->beginTaskLogScope('find-mixed-resolution', true);
        $logger->info('loud info');
        $next->close();

        $files = '';
        foreach (glob($this->tempDir . '/*.log') ?: [] as $file) {
            $files .= basename($file) . "\n" . file_get_contents($file);
        }
        self::assertStringNotContainsString('quiet', $files);
        self::assertStringContainsString('worker line before', $this->read('index.log'));
        self::assertStringContainsString('worker line after', $this->read('index.log'));
        self::assertStringContainsString('loud info', $this->read('find-mixed-resolution.log'));
        self::assertStringContainsString('quiet warning', (string) $capture->flushJobLogBuffer());
        self::assertStringContainsString('quiet warning', implode("\n", array_map(static fn(\App\Core\Events\EventEntry $entry): string => $entry->message, $events->drain())));
    }

    /** A scope closed late, after another run took over, ends neither that run's file nor its choice. */
    public function testALateCloseEndsNoLaterChoice(): void
    {
        $options = new RunOptions([]);
        $first = $options->decideRunLogFile(false);
        $second = $options->decideRunLogFile(false);

        $first();
        self::assertFalse($options->logsToFile());
        $second();
        self::assertTrue($options->logsToFile());
    }

    /** A fatal error leaves a run's scope open, and the choice ends with the run all the same. */
    public function testTheChoiceOfARunAFatalErrorStoppedCanBeEnded(): void
    {
        $options = new RunOptions([]);
        $close = $options->decideRunLogFile(false);

        $options->endRunLogFile();
        self::assertTrue($options->logsToFile());
        $close();
        self::assertTrue($options->logsToFile());
    }

    /**
     * `bin/run.php --run <task>` and the scan's lane children already resolve
     * `<task>.log` at boot. Redirecting there would open the same path twice in one
     * process. Every line duplicated, two handles racing rotation. So the factory
     * hands back an inactive scope instead.
     */
    public function testNoRedirectionWhenTheTaskFileIsAlreadyTheProcessLog(): void
    {
        $config = $this->makeFactoryConfig('library-scan.log');
        $router = new ProcessLogRouter();
        $factory = new LoggerFactory(new \App\Core\Utils\SystemMonotonicClock(), $config, RunOptionsFactory::with([]), new TaskLogCapture(), $router, new \App\Core\Events\EventBuffer(), new \App\Core\Logging\LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), new \App\Core\Net\AddressRedactor(), new \App\Core\Logging\RequestLogContext());
        $logger = $factory->create();
        $logger->setDirectOutputEnabled(false); // files are what this asserts; keep stdout clean

        $scope = $factory->beginTaskLogScope('library-scan');
        $logger->info('one line only');
        $scope->close();

        $this->assertFalse($scope->isActive());
        $this->assertWritesToBase($router);
        $this->assertSame(1, substr_count($this->read('library-scan.log'), 'one line only'));
    }

    public function testABlankTaskHandleProducesNoRedirection(): void
    {
        $router = new ProcessLogRouter();
        $factory = new LoggerFactory(new \App\Core\Utils\SystemMonotonicClock(), $this->makeFactoryConfig(), RunOptionsFactory::with([]), new TaskLogCapture(), $router, new \App\Core\Events\EventBuffer(), new \App\Core\Logging\LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), new \App\Core\Net\AddressRedactor(), new \App\Core\Logging\RequestLogContext());
        $factory->create();

        $scope = $factory->beginTaskLogScope('   ');

        $this->assertFalse($scope->isActive());
        $this->assertWritesToBase($router);
    }

    /**
     * A task handle is a filename stem here, so it goes through the same sanitization
     * `Config` applies to a boot-time `TASK_HANDLE`. A path separator must not escape the
     * log directory.
     */
    public function testTaskHandleIsSanitizedIntoTheLogDirectory(): void
    {
        $factory = new LoggerFactory(new \App\Core\Utils\SystemMonotonicClock(), $this->makeFactoryConfig(), RunOptionsFactory::with([]), new TaskLogCapture(), new ProcessLogRouter(), new \App\Core\Events\EventBuffer(), new \App\Core\Logging\LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), new \App\Core\Net\AddressRedactor(), new \App\Core\Logging\RequestLogContext());
        $logger = $factory->create();
        $logger->setDirectOutputEnabled(false); // files are what this asserts; keep stdout clean

        $scope = $factory->beginTaskLogScope('../evil/system scan');
        $logger->info('sanitized line');
        $scope->close();

        $this->assertFileDoesNotExist($this->tempDir . '/../evil');
        $this->assertStringContainsString('sanitized line', $this->read('evil-system-scan.log'));
    }

    //  Helpers

    private function read(string $name): string
    {
        $path = $this->tempDir . '/' . $name;

        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    private function record(string $message): LogRecord
    {
        return new LogRecord(LogLevel::Info, $message, '2026-08-14 10:00:00.000 +02:00', 'worker', 4242);
    }

    private function makeConfig(): Config
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $config->method('settingInt')->willReturn(500);

        return $config;
    }

    /** A Config shaped like the task worker's: log dir + a process log of its own. */
    private function makeFactoryConfig(string $processLogName = 'index.log'): Config
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('logsToFile')->willReturn(true);
        $config->method('settingInt')->willReturn(500);
        $config->method('getLogDir')->willReturn($this->tempDir);
        $config->method('getLogFile')->willReturn($this->tempDir . '/' . $processLogName);
        $config->method('getMainLogFile')->willReturn($this->tempDir . '/app.log');
        $config->method('getScriptName')->willReturn('index');
        $config->method('getMinimumLogLevel')->willReturn('debug');
        $config->method('getTaskLogLevel')->willReturn('info');

        return $config;
    }
    /** A record after the scope closes reaches the base destination. */
    private function assertWritesToBase(ProcessLogRouter $router): void
    {
        $base = new CollectingLogSink();
        $router->useBaseSink($base);
        $router->write($this->record('base destination'));
        self::assertSame(['base destination'], $base->messages());
    }
}
