<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\WindowsConsoleStop;
use App\Tasks\Batch\Progress\RunStopWrites;

/**
 * The signals that stop a task worker: SIGUSR1, which Cancel and a run's time limit send before
 * they end the worker ({@see TaskLifecycleService}), and SIGTERM, which a stop of Tabularr's service
 * sends. A run on the command line takes them in {@see \App\Tasks\Cli\BatchProgressBridge}, which
 * handles them as it handles Ctrl+C.
 *
 * The worker's handler writes the results its run holds and has not written yet, through
 * {@see RunStopWrites}, and then ends the worker as SIGTERM would, so a canceled run and a run that a
 * stop of the service ended keep every file they finished, and the run ends as it did before. The
 * bundled FrankenPHP's `php-cli` takes SIGTERM on threads of its own, where
 * PHP's handler runs only because the runtime's pcntl patch passes the signal to the PHP thread
 * (docs/PACKAGING.md "The Linux build").
 *
 * Windows has no signals, so there the worker takes a Ctrl+Break of its console with the same
 * handler, through {@see WindowsConsoleStop}, which Cancel, a run's time limit, and a stop of the
 * service send it before they end its process tree, and it ends with the code a Ctrl+C gives.
 */
final class RunStopSignal
{
    public function __construct(
        private readonly RunStopWrites $runStopWrites,
        private readonly LoggerInterface $logger,
    ) {}

    /** The signal number, or null where pcntl and posix are missing and no signal is sent. */
    public static function number(): ?int
    {
        return defined('SIGUSR1') && function_exists('posix_kill') ? SIGUSR1 : null;
    }

    /**
     * Installs the handler of the stop signal and of SIGTERM in this process, a task worker, or on
     * Windows the handler of a Ctrl+Break and a Ctrl+C of its console.
     */
    public function install(): void
    {
        if (WindowsConsoleStop::onStop(function (): void {
            $this->writeHeldResults();
            WindowsConsoleStop::endThisProcess();
        })) {
            return;
        }
        $signal = self::number();
        if ($signal === null || !defined('SIGTERM') || !function_exists('pcntl_signal') || !function_exists('pcntl_async_signals')) {
            return;
        }
        pcntl_async_signals(true);
        $handler = function (): void {
            $this->writeHeldResults();
            self::endAsTerminated();
        };
        // Without restarting the system call it interrupts, so a worker that waits on a tool's
        // output runs the handler at once rather than when the tool ends.
        pcntl_signal($signal, $handler, false);
        pcntl_signal(SIGTERM, $handler, false);
    }

    private function writeHeldResults(): void
    {
        $this->logger->info('The task worker was asked to stop, so it writes the results it holds and ends.', LogCategory::forClass(self::class));
        $this->runStopWrites->writeNow();
    }

    /** Ends this process as SIGTERM's default action does, which is how a stopped worker ends. */
    private static function endAsTerminated(): void
    {
        if (defined('SIGTERM') && function_exists('pcntl_signal') && function_exists('posix_kill') && function_exists('posix_getpid')) {
            pcntl_signal(SIGTERM, SIG_DFL);
            // PHP keeps every signal waiting while a handler runs, so SIGTERM is let through
            // first and ends the process the moment it is sent.
            if (function_exists('pcntl_sigprocmask')) {
                pcntl_sigprocmask(SIG_UNBLOCK, [SIGTERM]);
            }
            posix_kill(posix_getpid(), SIGTERM);
        }
        exit(143);
    }
}
