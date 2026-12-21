<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Tasks\Batch\Progress\RunStopWrites;

/**
 * The signal that asks a task worker to stop, SIGUSR1, which Cancel and a run's time limit send
 * before they end the worker ({@see TaskLifecycleService}). A run on the command line takes it in
 * {@see \App\Tasks\Cli\BatchProgressBridge}, which handles it as it handles Ctrl+C.
 *
 * The worker's handler writes the results its run holds and has not written yet, through
 * {@see RunStopWrites}, and then ends the worker as SIGTERM would, so a canceled run keeps every
 * file it finished and the run ends as it did before. SIGUSR1 rather than SIGTERM, because the
 * bundled FrankenPHP's `php-cli` blocks SIGUSR1 on its own threads, so only the PHP thread takes
 * it, while a PHP handler of SIGTERM or SIGINT there crashes the process when another thread takes
 * the signal. A platform without pcntl, which Windows is, has no handler, and Cancel ends its
 * worker at once.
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

    /** Installs the handler in this process, a task worker. */
    public function install(): void
    {
        $signal = self::number();
        if ($signal === null || !function_exists('pcntl_signal') || !function_exists('pcntl_async_signals')) {
            return;
        }
        pcntl_async_signals(true);
        // Without restarting the system call it interrupts, so a worker that waits on a tool's
        // output runs the handler at once rather than when the tool ends.
        pcntl_signal($signal, function (): void {
            $this->logger->info('The task worker was asked to stop, so it writes the results it holds and ends.', LogCategory::forClass(self::class));
            $this->runStopWrites->writeNow();
            self::endAsTerminated();
        }, false);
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
