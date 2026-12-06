<?php

declare(strict_types=1);

namespace App\Backup;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\GzipFile;

/**
 * Gives a finished backup file its name, and gzips it.
 *
 * {@see BackupService} and {@see LandingBackup} both write backups through it, so each works
 * under a name that the sweep of abandoned working files collects.
 */
final class BackupArchive
{
    /**
     * The suffix every transient working file in the backup directory carries, up to the size of
     * the whole database. A sweep collects it when the process that owned it did not survive.
     *
     * A restore's working file is the same idea, and it lives beside the database rather than
     * here and spells its own suffix in {@see \App\Core\Database\SqliteFileSwap::STAGING_SUFFIX}.
     */
    public const string SCRATCH_SUFFIX = '.tmp';

    private function __construct() {}

    /** Moves a whole working file to its backup name, in the same folder. */
    public static function finish(string $working, string $path): bool
    {
        return @rename($working, $path);
    }

    /**
     * Gzips a freshly written backup and returns the path it now lives at. That is
     * `<name>.db.gz` on success and the untouched `<name>.db` on failure.
     *
     * Compression is not part of the backup's success condition. VACUUM INTO has already
     * captured the database, and a full disk or a missing ext-zlib is a reason to keep a
     * larger file rather than to report a failed backup and leave the user without one.
     * {@see GzipFile} removes its own partial output, so the plain `.db` is intact here.
     *
     * @param (\Closure(int): void)|null $onRead called with the bytes of the plain copy read so far
     */
    public static function compress(string $backupPath, LoggerInterface $logger, ?\Closure $onRead = null): string
    {
        // Deflate to a working name and rename into place rather than writing `.db.gz`
        // directly. A process killed mid-compression cannot clean up after itself, and this
        // decides whether it strands a `.tmp` the sweep collects or a half-written `.db.gz`
        // that looks like a real archive. It shrinks that window from the 80 s compression
        // down to the rename.
        $working = $backupPath . '.' . bin2hex(random_bytes(4)) . self::SCRATCH_SUFFIX;
        $target = $backupPath . GzipFile::SUFFIX;
        if (!GzipFile::compress($backupPath, $working, SettingsRegistry::ARCHIVE_COMPRESSION_LEVEL, onRead: $onRead)) {
            @unlink($working);
            $logger->warning('Could not compress backup, keeping it uncompressed: ' . LogText::path($backupPath), LogCategory::forClass(BackupService::class));

            return $backupPath;
        }
        if (!self::finish($working, $target)) {
            @unlink($working);
            $logger->warning('Could not move the compressed backup into place, keeping it uncompressed: ' . LogText::path($backupPath), LogCategory::forClass(BackupService::class));

            return $backupPath;
        }

        if (!@unlink($backupPath)) {
            if (!file_exists($backupPath)) {
                // Another compression of the same file ended first and removed the plain copy,
                // so this archive is the backup now, and removing it would leave none.
                return $target;
            }
            // Keeping both would double the space this backup costs while retention
            // counts it once, and the plain copy is the one nothing references. Drop the
            // archive instead and stay on the uncompressed file.
            @unlink($target);
            $logger->warning('Could not remove the uncompressed backup, keeping it: ' . LogText::path($backupPath), LogCategory::forClass(BackupService::class));

            return $backupPath;
        }

        return $target;
    }
}
