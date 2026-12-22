<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Progress;

use App\Core\Database\MainConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\WindowsConsoleStop;
use Closure;

/**
 * The results a run holds and has not written yet, which a stop of the run writes before its
 * process ends.
 *
 * A run writes the results of its quick files in groups, through
 * {@see DeferredResolutionBuffer}, so a group waits in memory for up to a second, and longer
 * while the file after it is worked on. While a group waits, its writer is held here, and the
 * handler of the signal that stops a run, {@see \App\Tasks\Execution\RunStopSignal} in a task
 * worker and {@see \App\Tasks\Cli\BatchProgressBridge} on the command line, calls
 * {@see writeNow()} before the process ends, so a Cancel or a Ctrl+C keeps every file the run
 * finished.
 *
 * {@see quietly()} keeps the stop signals waiting while a group is written, so the handler never
 * runs in the middle of a write and never writes a group twice. A stop can still come while the
 * run writes something else in a transaction, which the process never commits because the handler
 * ends it, so {@see writeNow()} rolls that transaction back first, and what the handler writes is
 * committed on its own. Windows has no signals, so there the handler takes the Ctrl+Break and the
 * Ctrl+C of the console through {@see WindowsConsoleStop}, which keeps a stop waiting during
 * {@see quietly()} as the signal mask does on Linux.
 */
final class RunStopWrites
{
    /** @var array<int, Closure(): void> Each held writer by the number hold() gave it. */
    private array $writers = [];

    private int $nextHold = 1;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly MainConnection $mainConnection,
    ) {}

    /**
     * Holds `$write`, which writes what its run holds, until {@see release()} is called with the
     * number this returns.
     *
     * @param Closure(): void $write
     */
    public function hold(Closure $write): int
    {
        $hold = $this->nextHold++;
        $this->writers[$hold] = $write;

        return $hold;
    }

    /** Lets go of the writer that hold() numbered `$hold`, because what it held is written. */
    public function release(int $hold): void
    {
        unset($this->writers[$hold]);
    }

    /** Whether a writer holds results that are not written yet. */
    public function holdsAny(): bool
    {
        return $this->writers !== [];
    }

    /**
     * Writes everything every held writer holds, as a stop does before the process ends. A writer
     * that fails is logged and the others still write. It is called only by a handler that ends
     * the process after it, because it first rolls back the transaction the stop came in.
     */
    public function writeNow(): void
    {
        $db = $this->mainConnection->getDb();
        if ($db->inTransaction() && $db->exec('ROLLBACK') === false) {
            $this->logger->warning('The write a stop of the run came in could not be rolled back: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));
        }
        foreach ($this->writers as $hold => $write) {
            unset($this->writers[$hold]);
            try {
                $write();
            } catch (\Throwable $e) {
                $this->logger->warning('The results a run held could not be written when the run was stopped: ' . $e->getMessage(), LogCategory::forClass(self::class));
            }
        }
    }

    /**
     * Runs `$work` with the signals that stop a run waiting, so a stop that comes during the
     * work is handled once the work is done. Without pcntl, as on Windows, the stop of the console
     * waits in {@see WindowsConsoleStop::quietly()}.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public static function quietly(Closure $work): mixed
    {
        $signals = self::stopSignals();
        if ($signals === [] || !function_exists('pcntl_sigprocmask')) {
            return WindowsConsoleStop::quietly($work);
        }
        $before = [];
        pcntl_sigprocmask(SIG_BLOCK, $signals, $before);
        try {
            return $work();
        } finally {
            pcntl_sigprocmask(SIG_SETMASK, is_array($before) ? $before : []);
        }
    }

    /**
     * The signals that stop a run: SIGUSR1, which Cancel sends a task worker, and SIGINT and
     * SIGTERM, which Ctrl+C and a service stop send. Empty where pcntl is missing.
     *
     * @return list<int>
     */
    public static function stopSignals(): array
    {
        if (!defined('SIGUSR1') || !defined('SIGINT') || !defined('SIGTERM')) {
            return [];
        }

        return [SIGINT, SIGTERM, SIGUSR1];
    }
}
