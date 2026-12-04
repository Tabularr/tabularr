<?php

declare(strict_types=1);

namespace App\Backup;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteFileSwap;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * The restore that waits for the next start, which Settings → Status shows and cancels.
 *
 * It is the database {@see SqliteFileSwap::park()} left beside the live one, so it is read from
 * those files on every call and costs one `is_file()` when there is none.
 */
readonly class WaitingRestore
{
    public function __construct(
        private Config      $config,
        private RestoreLock $lock,
    ) {}

    /**
     * Says which restore waits, for {@see cancel()}. Empty when none does, and while a start is
     * putting one in place.
     */
    public function id(): string
    {
        $dbPath = MainDatabase::pathFor($this->config);

        return is_file(SqliteFileSwap::pendingPath($dbPath)) && !is_file(SqliteFileSwap::journalPath($dbPath))
            ? SqliteFileSwap::pendingId($dbPath)
            : '';
    }

    /** The backup it restores, as Settings → Backups names it, or '' when nothing says. */
    public function backupName(): string
    {
        $path = SqliteFileSwap::pendingReportPath(MainDatabase::pathFor($this->config));
        $report = is_file($path) ? Json::decodeArrayOrEmpty((string) @file_get_contents($path)) : [];

        return Cast::toString($report['backup_name'] ?? '');
    }

    /** Whether the database it replaces is backed up just before. */
    public function backsUpFirst(): bool
    {
        return $this->config->settingBool('backups.auto_backup_before_restore');
    }

    /**
     * Removes the restore `$parkedId` names, and leaves the current database as it is.
     *
     * @return Result<bool> Whether a restore was removed. False when none waits any more.
     */
    public function cancel(string $parkedId): Result
    {
        $dbPath = MainDatabase::pathFor($this->config);

        return $this->lock->run(
            static fn(): Result => SqliteFileSwap::cancelPending($dbPath, $parkedId),
            static fn(): Result => Result::runtimeFailure('A restore is running, so the waiting one was not canceled.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class)),
        );
    }
}
