<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Lifecycle\LaunchId;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;

/**
 * Applies a file a landed restore left beside the database, once, while every other boot waits.
 *
 * The threads and processes of one start boot together, and each of them syncs the restored
 * tables to config.json and reads the schedules as soon as it is past this step. One that goes
 * on while the settings are still being applied syncs the config.json the restore replaces, and
 * soft-deletes the files of a library only the backup lists. So the file stays until it has been
 * applied, and whoever finds it waits on {@see SqliteFileSwap::landedLockPath()}.
 *
 * A start that dies while applying leaves the file, and the next start applies it again. A file
 * that stops {@see MAX_ATTEMPTS} starts is removed instead, so it cannot stop every one. The
 * lock file counts the attempts, against the contents they were made with. Boots of one launch
 * that each end in an exception count once, because its threads follow one another here.
 */
final class LandedRestoreFile
{
    /** How many starts may begin to apply one file. */
    private const int MAX_ATTEMPTS = 2;

    private function __construct() {}

    /**
     * Hands the contents of `$path` to `$apply` and removes the file, when it is there.
     *
     * @param \Closure(string): Result<bool> $apply Given '' for a file that cannot be read.
     * @return Result<bool>|null Null when there is nothing to apply, which is the normal boot.
     */
    public static function apply(string $dbPath, string $path, \Closure $apply): ?Result
    {
        // The ordinary boot costs this one look and takes no lock.
        if (!is_file($path)) {
            return null;
        }

        $lock = @fopen(SqliteFileSwap::landedLockPath($dbPath), 'c+e');
        if ($lock === false) {
            // With nowhere to record an attempt, it is consumed first, so it is applied once.
            $contents = (string) @file_get_contents($path);

            return @unlink($path) ? $apply($contents) : self::notRemoved($path);
        }

        try {
            flock($lock, LOCK_EX);
            clearstatcache(true, $path);
            if (!is_file($path)) {
                return null;
            }

            return self::applyHoldingTheLock($lock, $path, $apply);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @param resource $lock
     * @param \Closure(string): Result<bool> $apply
     * @return Result<bool>
     */
    private static function applyHoldingTheLock($lock, string $path, \Closure $apply): Result
    {
        $contents = (string) @file_get_contents($path);
        $identity = sha1($contents);
        $attempts = Json::decodeArrayOrEmpty((string) stream_get_contents($lock, -1, 0));
        $name = basename($path);
        $earlier = is_array($attempts[$name] ?? null) ? $attempts[$name] : [];
        $count = ($earlier['sha1'] ?? null) === $identity && is_int($earlier['count'] ?? null) ? $earlier['count'] : 0;
        $launch = LaunchId::current() !== '' ? LaunchId::current() : (string) getmypid();
        $threwHere = $count > 0 && ($earlier['threw'] ?? null) === $launch;

        if ($count >= self::MAX_ATTEMPTS && !$threwHere) {
            if (!@unlink($path)) {
                return self::notRemoved($path);
            }
            self::record($lock, $attempts, $name, null);

            return Result::successWithBool(
                false,
                'Removed ' . LogText::path($path) . ', because ' . $count . ' starts stopped while applying it.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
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

        if (@unlink($path)) {
            self::record($lock, $attempts, $name, null);

            return $applied;
        }
        self::record($lock, $attempts, $name, ['sha1' => $identity, 'count' => self::MAX_ATTEMPTS]);

        return self::notRemoved($path);
    }

    /**
     * @param resource $lock
     * @param array<mixed> $attempts
     * @param array{sha1: string, count: int, threw?: string}|null $attempt Null once the file is gone.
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

    /** @return Result<bool> */
    private static function notRemoved(string $path): Result
    {
        return Result::successWithBool(
            false,
            'Could not remove ' . LogText::path($path) . ', so it is not applied on every start.',
            LogLevel::Warning,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
