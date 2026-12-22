<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Database\MainConnection;
use App\Core\Logging\LoggerInterface;
use App\Tasks\Batch\Progress\RunStopWrites;
use App\Tasks\Execution\RunStopSignal;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\CliSignalFunctions;

/** The signals a task worker writes the results it holds on before it ends. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RunStopSignalTest extends TestCase
{
    /**
     * A stop of Tabularr's service sends a task worker SIGTERM, and Cancel sends it the stop
     * signal, so the worker takes both with the one handler that writes the group of results its
     * run holds, and a service stop keeps every file the run finished, as a Cancel does.
     */
    public function testAServiceStopWritesTheHeldResultsAsACancelDoes(): void
    {
        require dirname(__DIR__, 3) . '/Support/Tasks/CliSignalFunctions.php';
        $signal = new RunStopSignal(new RunStopWrites(self::createStub(LoggerInterface::class), self::createStub(MainConnection::class)), self::createStub(LoggerInterface::class));

        $signal->install();

        $handlers = CliSignalFunctions::$executionHandlers;
        self::assertTrue(CliSignalFunctions::$executionAsync, 'The handler would wait for the tool a worker waits on to end.');
        self::assertSame([SIGUSR1, SIGTERM], array_column($handlers, 0), 'A service stop would end the worker without writing the results it holds.');
        self::assertIsCallable($handlers[0][1]);
        self::assertSame($handlers[0][1], $handlers[1][1], 'A service stop would be handled other than a Cancel.');
    }

    /**
     * Windows has no signals, so a task worker there takes the Ctrl+Break of its console, which
     * Cancel, a run's time limit, and a stop of the service send it, with a handler that writes the
     * results its run holds first, and without it the worker ended at once and lost them.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testAWorkerOnWindowsTakesTheCtrlBreakOfItsConsole(): void
    {
        require dirname(__DIR__, 3) . '/Support/Tasks/CliSignalFunctions.php';
        CliSignalFunctions::$windowsConsole = true;
        $signal = new RunStopSignal(new RunStopWrites(self::createStub(LoggerInterface::class), self::createStub(MainConnection::class)), self::createStub(LoggerInterface::class));

        $signal->install();

        self::assertCount(1, CliSignalFunctions::$consoleHandlers, 'A Cancel or a stop of the service would end the worker before it wrote the results it holds.');
        self::assertIsCallable(CliSignalFunctions::$consoleHandlers[0]);
        self::assertSame([], CliSignalFunctions::$executionHandlers, 'The console handler takes the place of the signal handlers.');
    }
}
