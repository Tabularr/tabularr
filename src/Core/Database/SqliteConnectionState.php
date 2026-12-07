<?php

declare(strict_types=1);

namespace App\Core\Database;

use SQLite3Exception;
use WeakMap;

/**
 * The state one open {@see SqliteConnection} shares with its statements and result sets.
 *
 * It holds the last error, which `Pdo\Sqlite` records on the statement that failed and
 * `SQLite3` records on the connection, so a failure anywhere is copied here. It holds the
 * exception mode, and every statement and result set still alive, which the connection
 * releases when it closes so that no `PDOStatement` keeps the database file open.
 *
 * @internal Only the three connection classes use it.
 */
final class SqliteConnectionState
{
    /** The message `SQLite3::lastErrorMsg()` returns when the last call succeeded. */
    public const string NO_ERROR = 'not an error';

    public int $errorCode = 0;

    public string $errorMessage = self::NO_ERROR;

    /** True when a failure throws `SQLite3Exception` instead of returning false. */
    public bool $exceptions = false;

    /** True while {@see SqliteConnection::stoppingAtFirstFailure()} runs. */
    public bool $stopsAtFailure = false;

    /** @var array{code: int, message: string}|null The failure that stopped the statements after it. */
    public ?array $stoppedBy = null;

    /** @var WeakMap<SqliteStatement|SqliteResultSet, true> */
    public WeakMap $dependents;

    /**
     * The files attached to the connection, by schema name. A failure on the connection may be
     * in any of them, because SQLite's message does not say which file it read.
     *
     * @var array<string, string>
     */
    public array $attached = [];

    /**
     * Why the ATTACH of a schema failed, by schema name, for a schema the connection lacks
     * because of it. SQLite words a read of that schema as "no such table: runtime.events" or
     * "unknown database runtime", which says nothing of the cause, so {@see failed()} adds it.
     *
     * @var array<string, string>
     */
    public array $refusedAttachments = [];

    /**
     * The text of each statement run on the connection while
     * {@see SqliteConnection::recordingStatements()} or {@see SqliteConnection::countingStatements()}
     * runs, as keys, with the number of times it ran, or null while nothing records.
     *
     * @var array<string, int>|null
     */
    public ?array $recorded = null;

    /**
     * How many statements that may write ran on the connection, and how many times it was opened
     * again, which {@see SqliteConnection::writesRun()} gives, so a caller that keeps what it read
     * learns without running a statement that the connection may have written since.
     */
    public int $writes = 0;

    /** @param string $filename The file the connection opened, which {@see DatabaseDamageWatch} matches with the attached ones. */
    public function __construct(public string $filename = '')
    {
        $this->dependents = new WeakMap();
    }

    public function succeeded(): void
    {
        $this->errorCode = 0;
        $this->errorMessage = self::NO_ERROR;
    }

    /**
     * Records the error a `PDO::errorInfo()` or `PDOStatement::errorInfo()` reports.
     *
     * In exception mode it throws what `SQLite3` throws: a `SQLite3Exception` whose code is
     * SQLite's result code and whose message is SQLite's, after $prefix.
     *
     * @param array<mixed> $errorInfo
     * @throws SQLite3Exception
     */
    public function failed(array $errorInfo, string $prefix): void
    {
        $code = $errorInfo[1] ?? null;
        $message = $errorInfo[2] ?? null;
        $this->errorCode = is_int($code) ? $code : 0;
        $this->errorMessage = is_string($message) && $message !== '' ? $message : self::NO_ERROR;
        $this->errorMessage .= $this->refusedAttachmentReason($this->errorMessage);
        if ($this->stopsAtFailure) {
            $this->stoppedBy ??= ['code' => $this->errorCode, 'message' => $this->errorMessage];
        }
        DatabaseDamageWatch::failed([$this->filename, ...array_values($this->attached)], $this->errorCode, $this->errorMessage);

        if ($this->exceptions) {
            throw new SQLite3Exception($prefix . $this->errorMessage, $this->errorCode);
        }
    }

    /**
     * The reason a schema named in `$message` is missing, after a semicolon, when the message says
     * the schema or one of its tables is not there and the ATTACH of that schema failed, or ''.
     */
    private function refusedAttachmentReason(string $message): string
    {
        if ($this->refusedAttachments === []
            || preg_match('/^(?:no such table: ([^.\s]+)\.|unknown database ([^\s]+))/', $message, $match) !== 1) {
            return '';
        }
        $schema = $match[1] !== '' ? $match[1] : ($match[2] ?? '');
        $reason = $this->refusedAttachments[$schema] ?? null;

        return $reason === null ? '' : '; ' . $reason;
    }

    /** Whether a call is refused because an earlier one failed, which stays the last error. */
    public function isStopped(): bool
    {
        if ($this->stoppedBy === null) {
            return false;
        }
        $this->errorCode = $this->stoppedBy['code'];
        $this->errorMessage = $this->stoppedBy['message'];

        return true;
    }

    /** Detaches every statement and result set from the engine, before the handle closes. */
    public function releaseDependents(): void
    {
        foreach ($this->dependents as $dependent => $_) {
            $dependent->release();
        }
        $this->dependents = new WeakMap();
    }
}
