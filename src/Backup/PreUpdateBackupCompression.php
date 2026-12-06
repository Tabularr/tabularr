<?php

declare(strict_types=1);

namespace App\Backup;

use App\Backup\Recovery\PreUpdateBackupName;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\GzipFile;

/**
 * Compresses the backups that updates made before their first schema step, once the update has
 * finished and Tabularr serves its pages again.
 *
 * {@see PreUpdateBackup} copies the database and checks the copy before any schema step, and
 * leaves the copy uncompressed, because compressing a large database took 97 s of the time an
 * update keeps Tabularr on its update page, and compression is no part of a backup's success.
 * `bin/migrate.php` runs this after the update. It compresses each `pre_update_` copy in the
 * backup folder that has no archive yet, while `backups.compress` is on. A copy still waiting
 * beside the database is left alone until a list of the backups delivers it to the backup folder,
 * because that delivery holds no backup lock, so compressing the waiting copy while it moved could
 * leave the plain copy and the archive of one backup, listed twice. A delivered copy, a copy an
 * update made in another process, and one whose compression was stopped are compressed by the
 * next update's run. The backup list repoints the row of a copy to the archive it became, as it
 * does for every backup compressed after its row.
 */
final readonly class PreUpdateBackupCompression
{
    public function __construct(
        private Config          $config,
        private MainDatabase    $mainDatabase,
        private WaitingCopy     $copies,
        private BackupRunLock   $runLock,
        private LoggerInterface $logger,
    ) {}

    /** @return Result<int> the copies compressed */
    public function compressWaiting(): Result
    {
        $db = $this->mainDatabase->getDb();
        if (!$this->copies->isOn($db, 'backups.compress')) {
            return Result::successWithInt(0, 'Backups are kept uncompressed, so the backup before the update is too.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $folder = rtrim(BackupService::backupDirFor($this->config), '/\\');

        $compressed = $this->runLock->whileRunning(function () use ($folder): int {
            $compressed = 0;
            foreach (glob($folder . '/' . PreUpdateBackupName::PREFIX . '*.db') ?: [] as $path) {
                if (!is_file($path) || file_exists($path . GzipFile::SUFFIX) || PreUpdateBackupName::parse(basename($path)) === null) {
                    continue;
                }
                $startedAt = hrtime(true);
                if (BackupArchive::compress($path, $this->logger) !== $path) {
                    $compressed++;
                    $this->logger->info(sprintf('Compressed the backup from before the update in %.1f s: %s', (hrtime(true) - $startedAt) / 1e9, LogText::path($path) . GzipFile::SUFFIX), LogCategory::forClass(self::class));
                }
            }

            return $compressed;
        });

        return Result::successWithInt($compressed, 'Compressed ' . CountFormatter::withNoun($compressed, 'backup from before an update', 'backups from before an update') . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
