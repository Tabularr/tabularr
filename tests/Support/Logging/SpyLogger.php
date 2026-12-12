<?php

declare(strict_types=1);

namespace Tests\Support\Logging;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use Throwable;

/**
 * A silent, in-memory {@see LoggerInterface} double for consumer tests.
 *
 * It records the level and message pairs it is asked to log, so a test can assert on logging
 * without constructing a real Logger just to satisfy a dependency.
 *
 * @phpstan-type SpyEntry array{level: LogLevel, message: string|string[], category: ?string, origin: ?string, subtype: ?string}
 */
final class SpyLogger implements LoggerInterface
{
    /** @var list<SpyEntry> */
    public array $entries = [];

    /** @var list<Throwable> */
    public array $throwables = [];

    /** @param string|string[] $message */
    public function echo(string|array $message): void
    {
        $this->entries[] = [
            'level' => LogLevel::Echo,
            'message' => $message,
            'category' => null,
            'origin' => null,
            'subtype' => null,
        ];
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
        $this->entries[] = [
            'level' => $level,
            'message' => $message,
            'category' => $category,
            'origin' => $origin,
            'subtype' => $subtype,
        ];
    }

    public function logThrowable(Throwable $e, bool $logToMain = true): void
    {
        $this->throwables[] = $e;
    }

    /** A detail line is recorded at debug, the level the live channel writes it at. */
    public function detail(string $message, ?string $category = null): void
    {
        $this->log(LogLevel::Debug, $message, $category);
    }

    /** @return list<string> just the string messages logged at $level, in order. */
    public function messagesAt(LogLevel $level): array
    {
        $out = [];
        foreach ($this->entries as $entry) {
            if ($entry['level'] === $level && is_string($entry['message'])) {
                $out[] = $entry['message'];
            }
        }
        return $out;
    }
}
