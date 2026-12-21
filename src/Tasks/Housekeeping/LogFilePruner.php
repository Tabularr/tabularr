<?php

declare(strict_types=1);

namespace App\Tasks\Housekeeping;

use App\Config\Config;
use App\Core\Files\FolderListing;
use App\Core\Logging\LogArchive;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogClock;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * Housekeeping for the log directory: compresses any rotated log left uncompressed, deletes
 * archives older than `logging.retention_days`, and deletes a live log nothing has written
 * to for that long.
 *
 * It cannot eat a foreign log. The log directory is shared with whatever a human dropped
 * there, such as `probe.log`, `_repro.log` or a hand-copied vendor log. Every archive this
 * class touches must satisfy {@see LogArchive::isArchive()}, which matches only the rotation
 * names {@see \App\Core\Logging\FileLogSink} produces: `<name>.log.<stamp>`, with or
 * without `.gz`. A file with that name can only exist because a rotation created it.
 *
 * A live `.log` is deleted only when its last write is older than the retention window and
 * its first line starts the way this app's log lines start, through
 * {@see LogClock::firstLineTime()}. Every line in such a file has expired. A live log still
 * in use never qualifies, because its writer rotates it once its first line is
 * {@see \App\Config\SettingsRegistry::LOG_ROTATION_AGE_DAYS} old. A writer that still
 * holds the handle re-stats before its next line, under
 * {@see \App\Config\SettingsRegistry::LOG_SINK_RECHECK_SECONDS}, and recreates the file.
 * A vendor log survives however old it is, because its first line is not ours.
 *
 * The scan is flat, with no recursion, and confined to the configured log directory.
 *
 * Compression normally happens inline at rotation time. This sweep is the self-healing
 * half. It picks up archives whose inline gzip failed, through a full disk or a kill
 * mid-rotation.
 *
 * It owns no cadence. The Prune History and Logs schedule triggers {@see run()}.
 */
class LogFilePruner
{
    public function __construct(
        private readonly Config          $config,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Compress pending archives, then delete the archives and idle logs past the retention
     * window.
     *
     * @return Result<int> number of files deleted
     */
    public function run(): Result
    {
        $logDir = $this->config->getLogDir();
        if ($logDir === '' || !is_dir($logDir)) {
            return Result::successWithInt(0, 'No log folder to sweep: ' . LogText::path($logDir), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $compressed = $this->compressPending($logDir);

        $retentionDays = $this->config->settingInt('logging.retention_days');
        if ($retentionDays <= 0) {
            return Result::successWithInt(0, sprintf(
                'Compressed %s; retention is disabled (0 days) so none were deleted.',
                CountFormatter::withNoun($compressed, 'log archive', 'log archives'),
            ), $compressed > 0 ? LogLevel::Info : LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $cutoff = time() - $retentionDays * 86400;
        $deleted = $this->deleteOlderThan($logDir, $cutoff);
        $idle = $this->deleteIdleLogs($logDir, $cutoff);

        return Result::successWithInt($deleted + $idle, sprintf(
            'Compressed %s; deleted %s and %s older than %s.',
            CountFormatter::withNoun($compressed, 'log archive', 'log archives'),
            CountFormatter::withNoun($deleted, 'archive', 'archives'),
            CountFormatter::withNoun($idle, 'idle log', 'idle logs'),
            CountFormatter::withNoun($retentionDays, 'day', 'days'),
        ), $compressed + $deleted + $idle > 0 ? LogLevel::Info : LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Gzip every archive still sitting there uncompressed, once it has settled. A younger
     * one may still be taking lines from a process that has not noticed the rotation.
     *
     * @return int how many
     */
    private function compressPending(string $logDir): int
    {
        $compressed = 0;
        $now = time();
        foreach ($this->archivesIn($logDir) as $path) {
            if (LogArchive::isCompressed($path) || !LogArchive::isSettled($path, $now)) {
                continue;
            }

            if (!LogArchive::compress($path)) {
                // This is left alone on purpose. The plain archive is still readable, still
                // ages out below, and the next sweep retries it.
                $this->logger->warning('Could not compress log archive: ' . LogText::path($path), LogCategory::forClass(self::class));
                continue;
            }

            $compressed++;
            $this->logger->debug('Compressed log archive: ' . LogText::path($path), LogCategory::forClass(self::class));
        }

        return $compressed;
    }

    /**
     * Delete archives last modified before `$cutoff`. Re-scans rather than reusing the
     * compression pass's list, because those paths gained a `.gz` and no longer exist.
     *
     * @return int how many were deleted
     */
    private function deleteOlderThan(string $logDir, int $cutoff): int
    {
        $deleted = 0;
        foreach ($this->archivesIn($logDir) as $path) {
            $mtime = @filemtime($path);
            if ($mtime === false || $mtime >= $cutoff) {
                continue;
            }

            if (!@unlink($path)) {
                $this->logger->warning('Could not delete expired log archive: ' . LogText::path($path), LogCategory::forClass(self::class));
                continue;
            }

            $deleted++;
            $this->logger->debug('Deleted expired log archive: ' . LogText::path($path), LogCategory::forClass(self::class));
        }

        return $deleted;
    }

    /**
     * Delete live logs last written before `$cutoff` whose first line is this app's. The
     * class docblock says why nothing else qualifies.
     *
     * @return int how many were deleted
     */
    private function deleteIdleLogs(string $logDir, int $cutoff): int
    {
        $entries = @FolderListing::scan($logDir);
        if ($entries === false) {
            $this->logger->warning('Could not read the log folder: ' . LogText::path($logDir), LogCategory::forClass(self::class));
            return 0;
        }

        $deleted = 0;
        foreach ($entries as $entry) {
            $path = $logDir . '/' . $entry;
            if (!str_ends_with($entry, '.log') || !is_file($path)) {
                continue;
            }

            $mtime = @filemtime($path);
            if ($mtime === false || $mtime >= $cutoff || LogClock::firstLineTime($path) === null) {
                continue;
            }

            if (!@unlink($path)) {
                $this->logger->warning('Could not delete idle log: ' . LogText::path($path), LogCategory::forClass(self::class));
                continue;
            }

            $deleted++;
            $this->logger->debug('Deleted idle log: ' . LogText::path($path), LogCategory::forClass(self::class));
        }

        return $deleted;
    }

    /**
     * Absolute paths of every rotated archive directly inside `$logDir`. The
     * {@see LogArchive::isArchive()} gate carries the safety property, as the class
     * docblock explains.
     *
     * @return list<string>
     */
    private function archivesIn(string $logDir): array
    {
        $entries = @FolderListing::scan($logDir);
        if ($entries === false) {
            $this->logger->warning('Could not read the log folder: ' . LogText::path($logDir), LogCategory::forClass(self::class));
            return [];
        }

        $archives = [];
        foreach ($entries as $entry) {
            if (!LogArchive::isArchive($entry)) {
                continue;
            }

            $path = $logDir . '/' . $entry;
            if (is_file($path)) {
                $archives[] = $path;
            }
        }

        return $archives;
    }
}
