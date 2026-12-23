<?php

declare(strict_types=1);

namespace App\Core\Process;

use Closure;

/**
 * Holds a stop of this process back while it does work that has to be put right before it ends, such
 * as an edit that writes into a person's own file.
 *
 * Cancel, a time limit per run, and a stop of Tabularr's service send a task worker a signal, whose
 * handler ends the worker at once. During {@see during()} the signal is only noted.
 * {@see CommandRunner} reads the note through {@see stopAsked()} and ends the program it waits for,
 * the work puts right what that program left, and then the handler runs. It is quick on purpose,
 * because the one who sent the signal ends the worker two seconds later. Windows has no signals, so
 * there the Ctrl+Break of the console waits in {@see WindowsConsoleStop::quietly()}.
 *
 * It holds nothing in a web request, whose process no stop of a task reaches.
 */
final class StopHold
{
    private static int $depth = 0;

    /** The signal that came while the work ran, or null. */
    private static ?int $signal = null;

    private function __construct() {}

    /**
     * Runs `$work` with a stop held back until it is done. The stop that came meanwhile runs its
     * handler then, which ends the process.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public static function during(Closure $work): mixed
    {
        if (PHP_SAPI !== 'cli' || self::$depth > 0) {
            return $work();
        }
        self::$depth++;
        $held = self::holdSignals();
        try {
            return WindowsConsoleStop::quietly($work);
        } finally {
            self::$depth--;
            self::releaseSignals($held);
        }
    }

    /** Whether a stop is held back now, so a command that runs is watched for one. */
    public static function isHolding(): bool
    {
        return self::$depth > 0;
    }

    /**
     * Whether a stop came during the work that runs now.
     *
     * @phpstan-impure
     */
    public static function stopAsked(): bool
    {
        return self::$depth > 0 && (self::$signal !== null || WindowsConsoleStop::isWaiting());
    }

    /** @return array{handlers: array<int, callable|int>, async: bool}|null Null where there are no signals. */
    private static function holdSignals(): ?array
    {
        self::$signal = null;
        if (!defined('SIGUSR1') || !function_exists('pcntl_signal') || !function_exists('posix_kill')) {
            return null;
        }
        $handlers = [];
        foreach ([SIGINT, SIGTERM, SIGUSR1] as $signal) {
            $handler = pcntl_signal_get_handler($signal);
            if ($handler === SIG_IGN) {
                continue;
            }
            $handlers[$signal] = is_callable($handler) ? $handler : SIG_DFL;
            // Without restarting the system call it interrupts, as the handler it stands in for.
            pcntl_signal($signal, static function (int $signal): void {
                self::$signal ??= $signal;
            }, false);
        }

        return ['handlers' => $handlers, 'async' => pcntl_async_signals(true)];
    }

    /** @param array{handlers: array<int, callable|int>, async: bool}|null $held */
    private static function releaseSignals(?array $held): void
    {
        if ($held === null) {
            return;
        }
        foreach ($held['handlers'] as $signal => $handler) {
            pcntl_signal($signal, $handler, false);
        }
        pcntl_async_signals($held['async']);
        $came = self::$signal;
        self::$signal = null;
        if ($came === null) {
            return;
        }
        $handler = $held['handlers'][$came] ?? SIG_DFL;
        is_callable($handler) ? $handler($came, null) : posix_kill(posix_getpid(), $came);
    }
}
