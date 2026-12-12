<?php

declare(strict_types=1);

namespace Tests\Support\Logging;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use Throwable;

/**
 * A {@see SpyLogger} that runs `$onFault` after each warning or error it records.
 *
 * A worker's Events channel lands a warning or error in `runtime.events` as soon as it is
 * logged, through the connection of tabularr.db that runtime.db is attached to, so a
 * statement runs on that connection between a failed query and the code that reads the
 * failure. A test that passes a closure running a statement on the same connection sees
 * what that write does to the connection's last error.
 */
final class FaultRunningLogger implements LoggerInterface
{
    public readonly SpyLogger $spy;

    /** @param \Closure(): void $onFault */
    public function __construct(private readonly \Closure $onFault)
    {
        $this->spy = new SpyLogger();
    }

    /** @param string|string[] $message */
    public function echo(string|array $message): void
    {
        $this->spy->echo($message);
    }

    /** @param string|string[] $message */
    public function debug(string|array $message, ?string $category = null, ?string $origin = null): void
    {
        $this->log(LogLevel::Debug, $message, $category, $origin);
    }

    /** @param string|string[] $message */
    public function verbose(string|array $message, ?string $category = null, ?string $origin = null): void
    {
        $this->log(LogLevel::Verbose, $message, $category, $origin);
    }

    /** @param string|string[] $message */
    public function info(string|array $message, ?string $category = null, ?string $origin = null): void
    {
        $this->log(LogLevel::Info, $message, $category, $origin);
    }

    /** @param string|string[] $message */
    public function notice(string|array $message, ?string $category = null, ?string $origin = null): void
    {
        $this->log(LogLevel::Notice, $message, $category, $origin);
    }

    /** @param string|string[] $message */
    public function warning(string|array $message, ?string $category = null, ?string $origin = null): void
    {
        $this->log(LogLevel::Warning, $message, $category, $origin);
    }

    /** @param string|string[] $message */
    public function error(string|array $message, ?string $category = null, ?string $origin = null): void
    {
        $this->log(LogLevel::Error, $message, $category, $origin);
    }

    /** @param string|string[] $message */
    public function log(LogLevel $level, string|array $message, ?string $category = null, ?string $origin = null, ?string $subtype = null, ?\App\Core\Logging\EventChain $chain = null): void
    {
        $this->spy->log($level, $message, $category, $origin, $subtype);
        if ($level === LogLevel::Warning || $level === LogLevel::Error) {
            ($this->onFault)();
        }
    }

    public function logThrowable(Throwable $e, bool $logToMain = true): void
    {
        $this->spy->logThrowable($e, $logToMain);
    }

    public function detail(string $message, ?string $category = null): void
    {
        $this->spy->detail($message, $category);
    }
}
