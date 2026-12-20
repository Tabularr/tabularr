<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Lifecycle\LaunchId;
use App\Core\Models\Result;
use App\Core\Utils\Json;

/**
 * Applies a thing a landed restore left, once, while every other start waits for it.
 *
 * The threads and processes of one start boot together, and each of them reads the settings and
 * the schedules of the restored database as soon as it is past this step. One that goes on while
 * they are still being applied works with the ones the restore replaces. So the thing stays until
 * it has been applied, and whoever finds it waits on {@see SqliteFileSwap::landedLockPath()}. The
 * system frees that lock when the process that holds it ends, so a killed start keeps nobody
 * waiting, and the next in line applies the thing from its beginning.
 *
 * A start that dies while applying leaves the thing, and the next start applies it again. A thing
 * that stops {@see MAX_ATTEMPTS} starts is removed instead, so it cannot stop every one. The
 * lock file counts the attempts, against the contents they were made with. Boots of one launch
 * that each end in an exception count once, because its threads follow one another here.
 */
final class LandedRestoreTurn
{
    /** How many starts may begin to apply one thing. */
    private const int MAX_ATTEMPTS = 2;

    private function __construct() {}

    /**
     * Hands what `$read` answers to `$apply` and has `$remove` take it away, when there is something.
     *
     * `applied` is null when the thing was given up, `stops` is then how many starts stopped while
     * applying it, and `removed` says whether the thing is gone, so that no later start finds it.
     *
     * @template T
     * @param string $name What the lock file counts the attempts under.
     * @param \Closure(): ?string $read Null when nothing waits, which is asked again once the turn came.
     * @param \Closure(): bool $remove
     * @param \Closure(string): Result<T> $apply
     * @return array{applied: Result<T>|null, stops: int, removed: bool}|null Null when there is nothing to apply, which is the normal boot.
     */
    public static function take(string $dbPath, string $name, \Closure $read, \Closure $remove, \Closure $apply): ?array
    {
        // The ordinary boot costs this one look and takes no lock.
        $contents = $read();
        if ($contents === null) {
            return null;
        }

        $lock = @fopen(SqliteFileSwap::landedLockPath($dbPath), 'c+e');
        if ($lock === false) {
            // With nowhere to record an attempt, it is consumed first, so it is applied once.
            return $remove() ? ['applied' => $apply($contents), 'stops' => 0, 'removed' => true] : ['applied' => null, 'stops' => 0, 'removed' => false];
        }

        try {
            // Windows counts the wait against the time a request may take.
            $limit = (int) ini_get('max_execution_time');
            set_time_limit(0);
            try {
                flock($lock, LOCK_EX);
            } finally {
                set_time_limit($limit);
            }
            $contents = $read();

            return $contents === null ? null : self::holdingTheLock($lock, $name, $contents, $remove, $apply);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @template T
     * @param resource $lock
     * @param \Closure(): bool $remove
     * @param \Closure(string): Result<T> $apply
     * @return array{applied: Result<T>|null, stops: int, removed: bool}
     */
    private static function holdingTheLock($lock, string $name, string $contents, \Closure $remove, \Closure $apply): array
    {
        $identity = sha1($contents);
        $attempts = Json::decodeArrayOrEmpty((string) stream_get_contents($lock, -1, 0));
        $earlier = is_array($attempts[$name] ?? null) ? $attempts[$name] : [];
        $count = ($earlier['sha1'] ?? null) === $identity && is_int($earlier['count'] ?? null) ? $earlier['count'] : 0;
        $launch = LaunchId::current() !== '' ? LaunchId::current() : (string) getmypid();
        $threwHere = $count > 0 && ($earlier['threw'] ?? null) === $launch;

        if ($count >= self::MAX_ATTEMPTS && !$threwHere) {
            $removed = $remove();
            if ($removed) {
                self::record($lock, $attempts, $name, null);
            }

            return ['applied' => null, 'stops' => $count, 'removed' => $removed];
        }

        // A process that dies here leaves no note of a throw, so its next start counts as another.
        $count = $threwHere ? $count : $count + 1;
        self::record($lock, $attempts, $name, ['sha1' => $identity, 'count' => $count]);
        $applied = null;
        try {
            $applied = $apply($contents);
        } finally {
            if ($applied === null) {
                self::record($lock, $attempts, $name, ['sha1' => $identity, 'count' => $count, 'threw' => $launch]);
            }
        }

        $removed = $remove();
        self::record($lock, $attempts, $name, $removed ? null : ['sha1' => $identity, 'count' => self::MAX_ATTEMPTS]);

        return ['applied' => $applied, 'stops' => 0, 'removed' => $removed];
    }

    /**
     * @param resource $lock
     * @param array<mixed> $attempts
     * @param array{sha1: string, count: int, threw?: string}|null $attempt Null once the thing is gone.
     */
    private static function record($lock, array $attempts, string $name, ?array $attempt): void
    {
        unset($attempts[$name]);
        if ($attempt !== null) {
            $attempts[$name] = $attempt;
        }
        ftruncate($lock, 0);
        rewind($lock);
        if ($attempts !== []) {
            fwrite($lock, (string) Json::encodeValue($attempts));
        }
        fflush($lock);
    }
}
