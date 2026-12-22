<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Cli;

use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Progress\DiscoveredFilesRecorder;
use App\Tasks\Cli\BatchProgressBridge;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Tests\Support\Tasks\CliSignalFunctions;

/** Signal hooks install together and return to their default handlers during teardown. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BatchProgressBridgeSignalTest extends TestCase
{
    use \Tests\Support\Logging\AssertsNormalLogs;

    /**
     * Registration installs one handler for Ctrl+C, SIGTERM, and the stop signal that the page's
     * Cancel sends, and teardown restores their defaults.
     */
    public function testSignalHandlersInstallAndResetTogether(): void
    {
        require dirname(__DIR__, 3) . '/Support/Tasks/CliSignalFunctions.php';
        $logger = new \Tests\Support\Logging\SpyLogger();
        $bridge = new BatchProgressBridge(new \App\Core\Utils\SystemMonotonicClock(), self::createStub(TaskJobLifecycleRepository::class), self::createStub(MercurePublisher::class), $logger, new ResultHandler($logger), self::createStub(DiscoveredFilesRecorder::class), new \App\Tasks\Batch\Progress\RunStopWrites(self::createStub(\App\Core\Logging\LoggerInterface::class), self::createStub(\App\Core\Database\MainConnection::class)));
        $level = ob_get_level();
        $bridge->register(42, 'test-task', ['/m']);
        try {
            $handler = (new ReflectionProperty($bridge, 'signalHandler'))->getValue($bridge);
            $installed = CliSignalFunctions::$handlers;

        } finally {
            $bridge->teardown();
        }
        self::assertSame([
            true, true, [[SIGINT, $handler], [SIGTERM, $handler], [SIGUSR1, $handler]],
            [[SIGINT, $handler], [SIGTERM, $handler], [SIGUSR1, $handler], [SIGINT, SIG_DFL], [SIGTERM, SIG_DFL], [SIGUSR1, SIG_DFL]], null, $level,
        ], [CliSignalFunctions::$async, is_callable($handler), $installed, CliSignalFunctions::$handlers, (new ReflectionProperty($bridge, 'signalHandler'))->getValue($bridge), ob_get_level()], 'signal-hooks');
    }
    /**
     * On Windows a Ctrl+C of the console a run on the command line runs in takes the handler of
     * SIGINT, so the run writes the results it holds and ends canceled, and teardown gives the
     * Ctrl+C back to Windows. Without it a Ctrl+C ended the process at once, the results it held
     * were lost, and the run read as failed with its unreached files given no reason.
     */
    #[\PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily('Windows')]
    public function testACtrlCOnWindowsCancelsTheRunAsSigintDoes(): void
    {
        $root = dirname(__DIR__, 4);
        $code = 'require ' . var_export($root . '/vendor/autoload.php', true) . ';'
            . 'require ' . var_export($root . '/tests/Support/Tasks/CliSignalFunctions.php', true) . ';'
            . <<<'PHP'
            $probe = new class('runProbe') extends \PHPUnit\Framework\TestCase {
                public function runProbe(): void
                {
                    \Tests\Support\Tasks\CliSignalFunctions::$windowsConsole = true;
                    $logger = new \Tests\Support\Logging\SpyLogger();
                    $jobs = self::createStub(\App\Tasks\Jobs\TaskJobLifecycleRepository::class);
                    $jobs->method('markFinished')->willReturnCallback(static function (int $job, string $status, string $message) use ($logger): \App\Core\Models\Result {
                        $logger->info('The run ends ' . $status . ': ' . $message);

                        return \App\Core\Models\Result::success();
                    });
                    $jobs->method('finalizeUnresolvedJobFiles')->willReturnCallback(static function () use ($logger): \App\Core\Models\Result {
                        $logger->info('The files not reached are marked.');

                        return \App\Core\Models\Result::successWithInt(0);
                    });
                    $jobs->method('updateProgress')->willReturn(\App\Core\Models\Result::success());
                    $mercure = self::createStub(\App\Realtime\Mercure\MercurePublisher::class);
                    $mercure->method('publishTaskEvent')->willReturn(\App\Core\Models\Result::success());
                    $bridge = new \App\Tasks\Cli\BatchProgressBridge(
                        new \App\Core\Utils\SystemMonotonicClock(), $jobs, $mercure, $logger,
                        new \App\Core\Utils\ResultHandler($logger),
                        self::createStub(\App\Tasks\Batch\Progress\DiscoveredFilesRecorder::class),
                        $writes = new \App\Tasks\Batch\Progress\RunStopWrites($logger, self::createStub(\App\Core\Database\MainConnection::class)),
                    );
                    $writes->hold(static function () use ($logger): void {
                        $logger->info('The results the run held are written.');
                    });
                    $bridge->register(42, 'test-task', ['/m']);
                    register_shutdown_function(static function () use ($logger): void {
                        fwrite(STDOUT, json_encode([\Tests\Support\Tasks\CliSignalFunctions::$handlers, $logger->messagesAt(\App\Core\Models\LogLevel::Info)], JSON_THROW_ON_ERROR));
                    });
                    $console = \Tests\Support\Tasks\CliSignalFunctions::$consoleHandlers;
                    if (count($console) !== 1 || !is_callable($console[0])) {
                        exit(3);
                    }
                    // PHP_WINDOWS_EVENT_CTRL_C, which a person's Ctrl+C sends.
                    $console[0](0);
                }
            };
            $probe->runProbe();
            PHP;
        $process = new \Symfony\Component\Process\Process([PHP_BINARY, '-r', $code]);
        self::assertSame(130, $process->run(), 'A Ctrl+C would end the run with no handler. ' . $process->getErrorOutput());
        $answer = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        [$signals, $info] = $answer;
        self::assertSame([], $signals, 'The console handler takes the place of the signal handlers.');
        self::assertIsArray($info);
        self::assertSame([
            'The task is being canceled after a stop signal.',
            'The results the run held are written.',
            'The files not reached are marked.',
            'The run ends canceled: Canceled by user (Ctrl+C).',
            'Job #42 was canceled. Exiting.',
        ], $info);
    }

    /** Teardown gives a Ctrl+C back to Windows, which ends a process that runs no task. */
    #[\PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily('Windows')]
    public function testTeardownGivesTheCtrlCBackOnWindows(): void
    {
        require dirname(__DIR__, 3) . '/Support/Tasks/CliSignalFunctions.php';
        CliSignalFunctions::$windowsConsole = true;
        $logger = new \Tests\Support\Logging\SpyLogger();
        $bridge = new BatchProgressBridge(new \App\Core\Utils\SystemMonotonicClock(), self::createStub(TaskJobLifecycleRepository::class), self::createStub(MercurePublisher::class), $logger, new ResultHandler($logger), self::createStub(DiscoveredFilesRecorder::class), new \App\Tasks\Batch\Progress\RunStopWrites(self::createStub(\App\Core\Logging\LoggerInterface::class), self::createStub(\App\Core\Database\MainConnection::class)));

        $bridge->register(42, 'test-task', ['/m']);
        $bridge->teardown();

        self::assertCount(2, CliSignalFunctions::$consoleHandlers);
        self::assertIsCallable(CliSignalFunctions::$consoleHandlers[0]);
        self::assertNull(CliSignalFunctions::$consoleHandlers[1], 'A Ctrl+C after the run would still run its handler.');
        self::assertNull((new ReflectionProperty($bridge, 'signalHandler'))->getValue($bridge));
    }

    /**
     * The signal handler writes the results the run holds, then marks the files it did not reach,
     * and exits its child process after recording an informational cancellation.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['SIGINT', 'SIGINT (Ctrl+C)'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['SIGUSR1', 'SIGUSR1 (Cancel)'])]
    public function testSignalCancellationProducesNoHealthEvent(string $signal, string $named): void
    {
        $root = dirname(__DIR__, 4);
        $code = 'require ' . var_export($root . '/vendor/autoload.php', true) . ';'
            . 'require ' . var_export($root . '/tests/Support/Tasks/CliSignalFunctions.php', true) . ';'
            . <<<'PHP'
            $probe = new class('runProbe') extends \PHPUnit\Framework\TestCase {
                public function runProbe(): void
                {
                    $logger = new \Tests\Support\Logging\SpyLogger();
                    $jobs = self::createStub(\App\Tasks\Jobs\TaskJobLifecycleRepository::class);
                    $jobs->method('markFinished')->willReturn(\App\Core\Models\Result::success());
                    $jobs->method('finalizeUnresolvedJobFiles')->willReturnCallback(static function () use ($logger): \App\Core\Models\Result {
                        $logger->info('The files not reached are marked.');

                        return \App\Core\Models\Result::successWithInt(0);
                    });
                    $jobs->method('updateProgress')->willReturn(\App\Core\Models\Result::success());
                    $mercure = self::createStub(\App\Realtime\Mercure\MercurePublisher::class);
                    $mercure->method('publishTaskEvent')->willReturn(\App\Core\Models\Result::success());
                    $bridge = new \App\Tasks\Cli\BatchProgressBridge(
                        new \App\Core\Utils\SystemMonotonicClock(), $jobs, $mercure, $logger,
                        new \App\Core\Utils\ResultHandler($logger),
                        self::createStub(\App\Tasks\Batch\Progress\DiscoveredFilesRecorder::class),
                        $writes = new \App\Tasks\Batch\Progress\RunStopWrites($logger, self::createStub(\App\Core\Database\MainConnection::class)),
                    );
                    $writes->hold(static function () use ($logger): void {
                        $logger->info('The results the run held are written.');
                    });
                    $bridge->register(42, 'test-task', ['/m']);
                    register_shutdown_function(static function () use ($logger): void {
                        fwrite(STDOUT, json_encode($logger->entries, JSON_THROW_ON_ERROR));
                    });
                    $handler = (new \ReflectionProperty($bridge, 'signalHandler'))->getValue($bridge);
                    $handler(constant(getenv('PROBE_SIGNAL')));
                }
            };
            $probe->runProbe();
            PHP;
        $process = new \Symfony\Component\Process\Process([PHP_BINARY, '-r', $code], env: ['PROBE_SIGNAL' => $signal]);
        self::assertSame(130, $process->run(), $process->getErrorOutput());
        $entries = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $logger = new \Tests\Support\Logging\SpyLogger();
        self::assertIsArray($entries);
        foreach ($entries as $entry) {
            self::assertIsArray($entry);
            self::assertArrayHasKey('level', $entry);
            self::assertArrayHasKey('message', $entry);
            self::assertIsString($entry['level']);
            self::assertIsString($entry['message']);
            $logger->log(\App\Core\Models\LogLevel::from($entry['level']), $entry['message']);
        }
        $this->assertNormalLog($logger, 'The task is being canceled after a stop signal.');
        $info = $logger->messagesAt(\App\Core\Models\LogLevel::Info);
        self::assertSame(['The results the run held are written.', 'The files not reached are marked.'], array_values(array_filter($info, static fn(string $line): bool => str_starts_with($line, 'The results') || str_starts_with($line, 'The files'))), 'the results the run held are written before its unreached files are marked');
        self::assertContains('Stop signal: ' . $named . '. Task run: 42.', $logger->messagesAt(\App\Core\Models\LogLevel::Debug));
    }

}
