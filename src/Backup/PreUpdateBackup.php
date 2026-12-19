<?php

declare(strict_types=1);

namespace App\Backup;

use App\Backup\Recovery\PreUpdateBackupName;
use App\Config\Config;
use App\Core\AppVersion;
use App\Core\Database\Migration\UpdateBackup;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use Override;

/**
 * Backs up the database before an update's first schema step changes it.
 *
 * The copy is made as {@see LandingBackup} makes one, through {@see WaitingCopy}, because the
 * update runs at a start, where the database is at its older schema and nothing that moves files
 * may run yet. Its name starts with `pre_update_` and says which version of Tabularr updated the
 * database from which schema, as in `pre_update_v0.1.0.16300-beta_from_v246_20261128_101500.db.gz`.
 * It goes straight into the backup folder when that folder is on the disk of the database, and
 * otherwise once the update finishes. The newest of them is kept outside Retention Count until the
 * next update makes another, because it is the one an older version offers to restore, and every
 * older one counts toward the backups kept like any other backup.
 */
final readonly class PreUpdateBackup implements UpdateBackup
{
    public function __construct(
        private WaitingCopy     $copies,
        private BackupRunLock   $runLock,
        private Config          $config,
        private LoggerInterface $logger,
    ) {}

    /**
     * A data root of throwaway data skips the backup: `skip_update_backup` and `development_mode`
     * both on in its config.json, which the development tools and the lab set and no file
     * Tabularr ships does. Either one alone backs up as always, so a person's install never loses
     * its backup by the first.
     */
    #[Override]
    public function skippedBecause(): string
    {
        return $this->config->fileSettingBool('skip_update_backup') && $this->config->fileSettingBool('development_mode')
            ? 'skip_update_backup and development_mode are both on in config.json'
            : '';
    }

    /** @return Result<string> */
    #[Override]
    public function take(SqliteConnection $db, string $dbPath, int $fromVersion): Result
    {
        $this->logger->notice('Backing up the database before the update changes it.', LogCategory::forClass(self::class));
        // A try that was stopped while it copied left its half copy, which goes before this copy
        // needs its room.
        $this->copies->removeStoppedRuns($dbPath, $this->runLock);
        $stem = PreUpdateBackupName::stem(AppVersion::display(), $fromVersion, time());
        // The copy is made and checked before any schema step, and compressed once the update has
        // finished, by PreUpdateBackupCompression, so Tabularr is not held back while it is.
        $made = $this->runLock->whileRunning(fn(): WaitingCopyOutcome => $this->copies->make($db, $dbPath, $stem, intoTheFolder: true, compressLater: true));
        if ($made->path !== '') {
            $this->keepTheSettingsFile($made->backupFolder . '/' . $stem . PreUpdateBackupName::SETTINGS_SUFFIX);
            $this->logger->info('Backed up the database before the update to ' . LogText::path($made->path)
                . (PathNormalizer::equalsOnDisk(PathNormalizer::normalize(dirname($made->path)), PathNormalizer::normalize($made->backupFolder)) ? '.' : '. Tabularr moves it to ' . LogText::path($made->backupFolder) . ' once the update finishes.'), LogCategory::forClass(self::class));

            return Result::successWithString($made->path, 'Backed up the database before the update.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $because = match (true) {
            $made->refusedBySqlite => 'SQLite refused the copy: ' . rtrim($db->lastErrorMsg(), '.'),
            $made->damage !== ''   => 'the copy failed its integrity check, so the database may be damaged. SQLite said: '
                . rtrim(substr($made->damage, (int) strpos($made->damage, ': ') + 2), '.'),
            default                => $made->notTakenBecause,
        };

        // The reason alone, because the Updating the Database page shows it under a heading that
        // already says the backup before the update was not made, and the migrator adds that to its log line.
        return Result::fileSystemFailure(
            ucfirst($because) . '. The copy is made in ' . BackupWorkingFolder::besideDatabase($dbPath) . ' before it moves to the backup folder.',
            LogLevel::Warning,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Keeps config.json as it is before the update, in the backup folder under the name of the
     * database backup, because an older version refuses to install over a config.json that a
     * newer version wrote at a newer settings schema, and the start after the update may write it
     * so. A person who goes back puts this copy in its place first, as the manual's "Go back to an
     * older version" says. The copy holds what config.json holds, keys included, so it keeps the
     * file's own permissions. A copy that cannot be made is a warning and no reason to stop the
     * update, because the database backup is made, and config.json is still there to copy by hand.
     */
    private function keepTheSettingsFile(string $copyPath): void
    {
        $settingsPath = $this->config->getConfigJsonPath();
        $contents = @file_get_contents($settingsPath);
        if ($contents === false) {
            $this->logger->warning('config.json could not be read, so no copy of it was kept beside the backup before the update: ' . LogText::path($settingsPath), LogCategory::forClass(self::class));

            return;
        }
        if (@file_put_contents($copyPath, $contents) !== strlen($contents)) {
            @unlink($copyPath);
            $this->logger->warning('The copy of config.json from before the update could not be written to ' . LogText::path($copyPath) . '.', LogCategory::forClass(self::class));

            return;
        }
        $mode = @fileperms($settingsPath);
        if ($mode !== false) {
            @chmod($copyPath, $mode & 0777);
        }
        $this->logger->info('Kept config.json as it was before the update at ' . LogText::path($copyPath) . '.', LogCategory::forClass(self::class));
    }
}
