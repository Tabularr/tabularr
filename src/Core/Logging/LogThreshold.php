<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Core\Models\LogLevel;

/**
 * The verbosity threshold a Logger is gated on, which is a separate vocabulary from the
 * message-level {@see LogLevel} enum.
 *
 * "Silent" exists only here, as a threshold that admits nothing rather than a message level,
 * which is why the two are distinct enums.
 *
 * A threshold {@see allows()} a message level when the level's severity is at or above the
 * threshold's. `LogLevel::Echo` is not gated here, because echo is the raw CLI channel and
 * bypasses every threshold, Silent included.
 */
enum LogThreshold: string
{
    case Debug = 'debug';
    case Verbose = 'verbose';
    case Info = 'info';
    case Notice = 'notice';
    case Warning = 'warning';
    case Error = 'error';
    case Silent = 'silent';

    /**
     * Whether a message at $level is emitted under this threshold.
     *
     * Silent admits nothing. Echo is not consulted here, because it always emits, so it
     * never clears a threshold.
     */
    public function allows(LogLevel $level): bool
    {
        return self::levelRank($level) >= $this->rank();
    }

    /**
     * Resolves a threshold from a stored or CLI name, trimmed and lowercased, and returns
     * null for an unknown name.
     */
    public static function tryFromName(string $name): ?self
    {
        return self::tryFrom(strtolower(trim($name)));
    }

    /**
     * Public so {@see \App\Core\Logging\Logger} can precompute its cross-channel fast gate,
     * the minimum rank any channel admits, instead of running every channel's
     * {@see allows()} for a line no channel accepts.
     */
    public function rank(): int
    {
        return match ($this) {
            self::Debug => 1,
            self::Verbose => 2,
            self::Info => 3,
            self::Notice => 4,
            self::Warning => 5,
            self::Error => 6,
            self::Silent => 7,
        };
    }

    /** Public for the Logger fast gate that {@see rank()} serves. */
    public static function levelRank(LogLevel $level): int
    {
        return match ($level) {
            LogLevel::Echo => 0,
            LogLevel::Debug => 1,
            LogLevel::Verbose => 2,
            LogLevel::Info => 3,
            LogLevel::Notice => 4,
            LogLevel::Warning => 5,
            LogLevel::Error => 6,
        };
    }
}
