<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Core\Models\LogLevel;
use App\Core\ScriptTaskApi;
use Throwable;

/**
 * The message API of the logger, which is the surface about 450 consumers depend on.
 *
 * Holding this narrow interface rather than the concrete {@see \App\Core\Logging\Logger}
 * makes a decorator, such as a prefixing or per-channel logger, and a test spy possible. It
 * also keeps the control surface off the type most code sees: thresholds, the direct-output
 * toggle, the preamble and prefix, the progress primitives and the task-log capture facade
 * stay on the concrete Logger, injected at composition points.
 *
 * It is not PSR-3, under locked decision 4 as amended on 2026-08-26. There are no context
 * arrays and no placeholder interpolation, so a message string stays plain and matches a
 * Result message. The optional `$category`, `$origin` and `$subtype` carry identity as
 * structured fields rather than being glued into the message, and a metric stays inline as
 * `key=value` text.
 */
#[ScriptTaskApi('The base constructor takes it, and the task log is written through it.')]
interface LoggerInterface
{
    /** @param string|string[] $message */
    public function echo(string|array $message): void;

    /** @param string|string[] $message */
    public function debug(string|array $message, ?string $category = null, ?string $origin = null): void;

    /** @param string|string[] $message */
    public function verbose(string|array $message, ?string $category = null, ?string $origin = null): void;

    /** @param string|string[] $message */
    public function info(string|array $message, ?string $category = null, ?string $origin = null): void;

    /** @param string|string[] $message */
    public function notice(string|array $message, ?string $category = null, ?string $origin = null): void;

    /** @param string|string[] $message */
    public function warning(string|array $message, ?string $category = null, ?string $origin = null): void;

    /** @param string|string[] $message */
    public function error(string|array $message, ?string $category = null, ?string $origin = null): void;

    /**
     * The full-fidelity write, which every level helper delegates to. `$subtype` is a
     * ResultSubtype name or an exception class short name. `$chain` ties a warning's or an
     * error's Events row to the rows its causes made, so a cause chain is one row.
     *
     * @param string|string[] $message
     */
    public function log(LogLevel $level, string|array $message, ?string $category = null, ?string $origin = null, ?string $subtype = null, ?EventChain $chain = null): void;

    public function logThrowable(Throwable $e, bool $logToMain = true): void;

    /**
     * A debug line only a viewer following this run with detail on receives, such as a
     * tool's progress. The log files, the saved task log and the console never receive it.
     */
    public function detail(string $message, ?string $category = null): void;
}
