<?php

declare(strict_types=1);

namespace App\Backup;

use App\Backup\Recovery\PreUpdateBackupName;
use App\Config\Config;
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
 * The Compress Update Backups task runs this, which `bin/migrate.php` queues once an update has
 * finished, so the work shows on the Tasks page like any other. It compresses each `pre_update_`
 * copy in the backup folder that has no archive yet. A copy still waiting beside the database is
 * left alone until a list of the backups delivers it to the backup folder, because that delivery
 * holds no backup lock, so compressing the waiting copy while it moved could leave the plain copy
 * and the archive of one backup, listed twice. A delivered copy, a copy an update made in another
 * process, and one whose compression was stopped are compressed by the task's next run. The backup
 * list repoints the row of a copy to the archive it became, as it does for every backup compressed
 * after its row.
 *
 * Whether `backups.compress` is on is the caller's question, because the task says in its closing
 * line that the setting kept the copies as they are, and the launch after an update queues nothing.
 */
final readonly class PreUpdateBackupCompression
{
    public function __construct(
        private Config          $config,
        private BackupRunLock   $runLock,
        private LoggerInterface $logger,
    ) {}

    /**
     * The copies in the backup folder that wait to be compressed, oldest name first.
     *
     * @return list<string>
     */
    public function waiting(): array
    {
        $folder = rtrim(BackupService::backupDirFor($this->config), '/\\');
        $paths = [];
        foreach (glob($folder . '/' . PreUpdateBackupName::PREFIX . '*.db') ?: [] as $path) {
            if (is_file($path) && !file_exists($path . GzipFile::SUFFIX) && PreUpdateBackupName::parse(basename($path)) !== null) {
                $paths[] = $path;
            }
        }
        sort($paths);

        return $paths;
    }

    /**
     * Compresses every copy {@see waiting()} lists, one after another, while it holds the backup
     * lock shared, so a settle of stopped backups never takes a copy in work for a stopped one.
     *
     * @param (\Closure(string, int, int, int, int): void)|null $onProgress called with the copy in
     *        work, its place among the copies counted from 1, the number of copies, the bytes of all
     *        the copies read so far, and the bytes of all the copies
     * @param (\Closure(): bool)|null $stopAsked asked before each copy, and true leaves the rest
     * @return Result<PreUpdateCompressionOutcome>
     */
    public function compressWaiting(?\Closure $onProgress = null, ?\Closure $stopAsked = null): Result
    {
        $outcome = $this->runLock->whileRunning(function () use ($onProgress, $stopAsked): PreUpdateCompressionOutcome {
            $this->removeStoppedRuns();
            $paths = $this->waiting();
            $sizes = array_map(static fn(string $path): int => (int) @filesize($path), $paths);
            $total = array_sum($sizes);
            $count = count($paths);
            $readBefore = 0;
            $compressed = 0;
            $failed = 0;
            $sizeBefore = 0;
            $sizeAfter = 0;
            foreach ($paths as $index => $path) {
                if ($stopAsked !== null && $stopAsked()) {
                    break;
                }
                $place = $index + 1;
                $onRead = $onProgress === null
                    ? null
                    : static fn(int $read) => $onProgress($path, $place, $count, $readBefore + $read, $total);
                if ($onProgress !== null) {
                    $onProgress($path, $place, $count, $readBefore, $total);
                }
                $startedAt = hrtime(true);
                if (BackupArchive::compress($path, $this->logger, $onRead) === $path) {
                    $failed++;
                } else {
                    $compressed++;
                    $sizeBefore += $sizes[$index];
                    $sizeAfter += (int) @filesize($path . GzipFile::SUFFIX);
                    $this->logger->info(sprintf('Compressed the backup from before the update in %.1f s: %s', (hrtime(true) - $startedAt) / 1e9, LogText::path($path) . GzipFile::SUFFIX), LogCategory::forClass(self::class));
                }
                $readBefore += $sizes[$index];
            }

            return new PreUpdateCompressionOutcome($compressed, $failed, $count - $compressed - $failed, $sizeBefore, $sizeAfter);
        });

        return Result::successWithObject($outcome, 'Compressed ' . CountFormatter::withNoun($outcome->compressed, 'backup from before an update', 'backups from before an update') . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the part of an archive that a stopped compression left beside its copy, under the
     * working name {@see BackupArchive::compress()} gives it.
     *
     * Only a run of Compress Update Backups compresses a copy an update made, and one run at a time,
     * so a working file of such a copy that a run finds belongs to a run that is gone. Removing it
     * here frees its room at once, where the sweep of a later backup removes it only once it is an
     * hour old.
     */
    private function removeStoppedRuns(): void
    {
        $folder = rtrim(BackupService::backupDirFor($this->config), '/\\');
        foreach (glob($folder . '/' . PreUpdateBackupName::PREFIX . '*.db.*' . BackupArchive::SCRATCH_SUFFIX) ?: [] as $path) {
            if (!self::isPartOfACopy(basename($path)) || !is_file($path)) {
                continue;
            }
            if (@unlink($path)) {
                $this->logger->info('Removed the part of a compressed backup that a stopped run left: ' . LogText::path($path), LogCategory::forClass(self::class));
            }
        }
    }

    /**
     * Whether a file name is the one {@see BackupArchive::compress()} gives the archive of a plain
     * copy an update made while it writes it: the copy's file name, a dot, eight lowercase hex
     * digits, and the working suffix. A name that holds `.db.gz` before the digits is no such part,
     * because nothing compresses an archive.
     */
    public static function isPartOfACopy(string $name): bool
    {
        if (preg_match('/^(.+\\.db)\\.[0-9a-f]{8}' . preg_quote(BackupArchive::SCRATCH_SUFFIX, '/') . '$/D', $name, $match) !== 1) {
            return false;
        }
        return PreUpdateBackupName::parse($match[1]) !== null;
    }
}
