<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/**
 * Persistence for the brute-force backstop on both doors (the login_attempts table).

 * The table holds the browser sign-in and the external API's bearer check, told apart by
 * `kind`. Every method names the door it means, because a count that mixed them would let
 * one surface's failures throttle the other and let one surface's success clear the
 * other's history.
 *
 * It is database-backed rather than an in-process counter, because FrankenPHP serves from
 * several worker processes and an in-memory tally would be a per-worker tally. That
 * multiplies every threshold and resets on every deploy.
 *
 * Rows are pruned by {@see \App\Auth\LoginAttemptPruner}, run as a step of the
 * one recurring maintenance task.
 */
class LoginAttemptRepository
{
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase                   $mainDatabase,
        private readonly LoggerInterface  $logger,
        SqliteRunnerFactory               $sqliteRunnerFactory,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $this->logger);
    }

    /**
     * Records one login attempt. The username is stored for the audit trail alone,
     * because the rate limit is keyed on IP, so spraying many usernames from one host
     * cannot buy extra attempts.
     *
     * An API-token attempt carries no username, because the token is the whole
     * credential and the presented value is never written anywhere.
     *
     * @return Result<int> Rows affected.
     */
    public function record(string $ip, string $username, bool $succeeded, AuthAttemptKind $kind): Result
    {
        return $this->sqliteStatementRunner->execute(
            'INSERT INTO login_attempts (ip, username, succeeded, kind, attempted_at)
                  VALUES (:ip, :username, :succeeded, :kind, CURRENT_TIMESTAMP)',
            [
                ':ip'        => [$ip, SQLITE3_TEXT],
                ':username'  => [$username, SQLITE3_TEXT],
                ':succeeded' => [$succeeded ? 1 : 0, SQLITE3_INTEGER],
                ':kind'      => [$kind->value, SQLITE3_TEXT],
            ],
            'record',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Count failures from one IP inside the trailing window.
     *
     * Counting only the failures since the last success would be friendlier, and it is
     * also a way to clear the counter by guessing one valid credential. Every failure in
     * the window therefore counts, and a successful login clears the slate through
     * {@see clearFor()}.
     *
     * @return Result<int>
     */
    public function countRecentFailures(string $ip, int $windowMinutes, AuthAttemptKind $kind): Result
    {
        $result = $this->sqliteStatementRunner->fetchOne(
            "SELECT COUNT(*) AS c
               FROM login_attempts
              WHERE kind = :kind
                AND ip = :ip
                AND succeeded = 0
                AND attempted_at >= datetime('now', :window)",
            [
                ':kind'   => [$kind->value, SQLITE3_TEXT],
                ':ip'     => [$ip, SQLITE3_TEXT],
                ':window' => ['-' . $windowMinutes . ' minutes', SQLITE3_TEXT],
            ],
            'countRecentFailures',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $row = $result->getValue();
        return Result::successWithInt(Cast::toInt($row['c'] ?? 0), 'Failures counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether `$ip`, which for an API token is its fingerprint, has a success inside the trailing window.
     *
     * @return Result<bool>
     */
    public function hasRecentSuccess(string $ip, int $windowMinutes, AuthAttemptKind $kind): Result
    {
        $result = $this->sqliteStatementRunner->fetchOne(
            "SELECT 1 AS found
               FROM login_attempts
              WHERE kind = :kind
                AND ip = :ip
                AND succeeded = 1
                AND attempted_at >= datetime('now', :window)",
            [
                ':kind'   => [$kind->value, SQLITE3_TEXT],
                ':ip'     => [$ip, SQLITE3_TEXT],
                ':window' => ['-' . $windowMinutes . ' minutes', SQLITE3_TEXT],
            ],
            'hasRecentSuccess',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        return Result::successWithBool($result->getValue() !== null, 'Success looked up.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Count one address's failures inside the trailing window by what they asked for, which an
     * API token failure keeps in `username` and a sign-in failure keeps the name it tried.
     *
     * @return Result<array<string, int>> The count of each value, the largest first.
     */
    public function countRecentFailuresBySubject(string $ip, int $windowMinutes, AuthAttemptKind $kind): Result
    {
        $result = $this->sqliteStatementRunner->fetchAll(
            "SELECT username, COUNT(*) AS c
               FROM login_attempts
              WHERE kind = :kind
                AND ip = :ip
                AND succeeded = 0
                AND attempted_at >= datetime('now', :window)
              GROUP BY username
              ORDER BY c DESC, username",
            [
                ':kind'   => [$kind->value, SQLITE3_TEXT],
                ':ip'     => [$ip, SQLITE3_TEXT],
                ':window' => ['-' . $windowMinutes . ' minutes', SQLITE3_TEXT],
            ],
            'countRecentFailuresBySubject',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $counts = [];
        foreach ($result->getValue() as $row) {
            $counts[Cast::toString($row['username'] ?? '')] = Cast::toInt($row['c'] ?? 0);
        }

        return Result::successWithArray($counts, 'Failures counted by subject.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Drop an IP's failure history after it authenticates successfully, so a user who
     * fatfingers their password four times is not still throttled afterwards.
     *
     * @return Result<int> Rows affected.
     */
    public function clearFor(string $ip, AuthAttemptKind $kind): Result
    {
        return $this->sqliteStatementRunner->execute(
            'DELETE FROM login_attempts WHERE kind = :kind AND ip = :ip AND succeeded = 0',
            [
                ':kind' => [$kind->value, SQLITE3_TEXT],
                ':ip'   => [$ip, SQLITE3_TEXT],
            ],
            'clearFor',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Drop the successes `$ip` has, which for an API token is its fingerprint, before a newer one
     * is recorded, so a token that calls every minute keeps one mark that it verified rather than
     * one for each minute of the retention.
     *
     * @return Result<int> Rows affected.
     */
    public function clearSuccessesFor(string $ip, AuthAttemptKind $kind): Result
    {
        return $this->sqliteStatementRunner->execute(
            'DELETE FROM login_attempts WHERE kind = :kind AND ip = :ip AND succeeded = 1',
            [
                ':kind' => [$kind->value, SQLITE3_TEXT],
                ':ip'   => [$ip, SQLITE3_TEXT],
            ],
            'clearSuccessesFor',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Count failures inside the trailing window across every address, leaving out the buckets
     * whose key starts with `$excludedPrefix`.
     *
     * @return Result<int>
     */
    public function countRecentFailuresOutside(string $excludedPrefix, int $windowMinutes, AuthAttemptKind $kind): Result
    {
        $result = $this->sqliteStatementRunner->fetchOne(
            "SELECT COUNT(*) AS c
               FROM login_attempts
              WHERE kind = :kind
                AND succeeded = 0
                AND attempted_at >= datetime('now', :window)
                AND substr(ip, 1, :length) <> :prefix",
            [
                ':kind'   => [$kind->value, SQLITE3_TEXT],
                ':window' => ['-' . $windowMinutes . ' minutes', SQLITE3_TEXT],
                ':length' => [strlen($excludedPrefix), SQLITE3_INTEGER],
                ':prefix' => [$excludedPrefix, SQLITE3_TEXT],
            ],
            'countRecentFailuresOutside',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        return Result::successWithInt(Cast::toInt($result->getValue()['c'] ?? 0), 'Failures counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Delete attempts older than the retention window.
     *
     * @return Result<int> Rows affected.
     */
    public function pruneOlderThan(int $retentionDays): Result
    {
        return $this->sqliteStatementRunner->execute(
            "DELETE FROM login_attempts WHERE attempted_at < datetime('now', :cutoff)",
            [':cutoff' => ['-' . $retentionDays . ' days', SQLITE3_TEXT]],
            'pruneOlderThan',
            LogCategory::forClass(self::class),
        );
    }
}
