<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Config\SettingsRegistry;
use App\Core\Files\FolderListing;
use App\Core\Utils\GzipFile;

/**
 * The one authority on what a log archive is, covering the naming and compression of
 * rotated log files.
 *
 * A rotation renames `<dir>/<name>.log` to `<dir>/<name>.log.<YYYYmmdd-HHMMSS>`. The archive
 * is gzipped through {@see GzipFile}, which also compresses database backups and documents
 * why the app gzips rather than zips, once it has settled. An archive settles
 * {@see SettingsRegistry::LOG_ARCHIVE_SETTLE_SECONDS} after its rotation, when no other
 * process that appends to the log can still be writing into it.
 *
 * The class is injection-free statics, like {@see LogPaths}, and its one reference to
 * {@see SettingsRegistry} is to another zero-dependency static catalog. The rotating side
 * lives in {@see FileLogSink}, which {@see LoggerFactory} constructs before any container
 * exists, and the sweeping side lives in a DI-wired maintenance service. Both agree on the
 * naming convention here, or the sweeper misses archives or deletes something it did not
 * create.
 *
 * The pattern is the ownership test. The log directory is shared, holding the app's own logs
 * and whatever `probe.log` or `_repro.log` a person dropped there, so {@see isArchive()} is
 * narrow and matches only names this class produces. A file matching it exists because a
 * rotation created it, which is what makes deleting one safe. A live `.log` is never an archive, and the sweeper's
 * narrower rule for an idle one lives in {@see \App\Tasks\Housekeeping\LogFilePruner}.
 */
final class LogArchive
{
    /** The suffix a rotated log carries once compressed. */
    public const string COMPRESSED_SUFFIX = GzipFile::SUFFIX;

    /** The sortable filesystem-safe UTC stamp appended at rotation time. */
    private const string STAMP_FORMAT = 'Ymd-His';

    /** How many distinct suffixes are tried when several rotations land in the same second. */
    private const int MAX_SEQUENCE = 100;

    /**
     * Matches every archive name this class produces, compressed or not, such as
     * `app.log.20260724-041500`, `app.log.20260724-041500.gz` and
     * `app.log.20260724-041500-3.gz`.
     *
     * The `.log` before the stamp is required, so a neighboring
     * `backup.20260724-041500.gz` is not mistaken for an archive of this app's.
     */
    private const string ARCHIVE_PATTERN = '/\.log\.(\d{8}-\d{6})(?:-\d{1,3})?(?:\.gz)?$/';

    /**
     * A free rotation target for `$logPath`, or null when every same-second slot is taken. A
     * caller reads null as being unable to rotate now and tries again on the next write.
     *
     * @param int $now The Unix timestamp the stamp derives from, passed in rather than read
     *                 here so rotation is testable without touching the clock.
     */
    public static function rotationTarget(string $logPath, int $now): ?string
    {
        $stamp = gmdate(self::STAMP_FORMAT, $now);

        for ($sequence = 0; $sequence < self::MAX_SEQUENCE; $sequence++) {
            $candidate = $logPath . '.' . $stamp . ($sequence === 0 ? '' : '-' . $sequence);
            if (!file_exists($candidate) && !file_exists($candidate . self::COMPRESSED_SUFFIX)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * True when `$path` is a rotated archive this class created. It is the ownership test
     * the sweeper gates every compress and delete on, and a live `.log` returns false.
     */
    public static function isArchive(string $path): bool
    {
        $name = basename($path);

        return preg_match(self::ARCHIVE_PATTERN, $name) === 1;
    }

    /**
     * The Unix time of the rotation stamped into an archive's name, or null for a path that
     * is not an archive.
     */
    public static function rotatedAt(string $path): ?int
    {
        if (preg_match(self::ARCHIVE_PATTERN, basename($path), $match) !== 1) {
            return null;
        }
        $at = \DateTimeImmutable::createFromFormat('!' . self::STAMP_FORMAT, $match[1], new \DateTimeZone('UTC'));

        return $at === false ? null : $at->getTimestamp();
    }

    /**
     * True when no process can still be writing into the archive, so compressing it, which
     * deletes the plain file, loses no line. A path that is not an archive never settles.
     */
    public static function isSettled(string $path, int $now): bool
    {
        $rotatedAt = self::rotatedAt($path);

        return $rotatedAt !== null && $now - $rotatedAt >= SettingsRegistry::LOG_ARCHIVE_SETTLE_SECONDS;
    }

    /**
     * Compresses the plain archives of `$logPath` that have settled, and returns how many.
     * A rotation calls it in place of compressing the archive it just made.
     */
    public static function compressSettled(string $logPath, int $now): int
    {
        $directory = dirname($logPath);
        $prefix = basename($logPath) . '.';
        $entries = @FolderListing::scan($directory);
        $compressed = 0;
        foreach ($entries === false ? [] : $entries as $entry) {
            $path = $directory . '/' . $entry;
            if (str_starts_with($entry, $prefix)
                && self::isArchive($entry)
                && !self::isCompressed($entry)
                && self::isSettled($entry, $now)
                && self::compress($path)
            ) {
                $compressed++;
            }
        }

        return $compressed;
    }

    /** True when `$path` is an archive that has been compressed. */
    public static function isCompressed(string $path): bool
    {
        return self::isArchive($path) && str_ends_with($path, self::COMPRESSED_SUFFIX);
    }

    /**
     * Gzips `$path` in place, writing `<path>.gz`, carrying the original mtime across, and
     * removing the source.
     *
     * It is best-effort. Every failure returns false after cleaning up its partial output,
     * leaving the plain file for the next sweep to retry, and it never throws, because the
     * rotating caller runs inside the log write path.
     *
     * The bytes move through {@see GzipFile}, and the log-specific policy stays here: the
     * target name, the mtime carry-over and deleting the source. The mtime carry-over
     * matters because retention is decided on mtime, so a `.gz` stamped with the compression
     * time would restart the clock on every archive and nothing would age out.
     */
    public static function compress(string $path): bool
    {
        $target = $path . self::COMPRESSED_SUFFIX;
        $mtime = @filemtime($path);

        if (!GzipFile::compress($path, $target, SettingsRegistry::ARCHIVE_COMPRESSION_LEVEL)) {
            return false;
        }

        if ($mtime !== false) {
            @touch($target, $mtime);
        }

        if (!@unlink($path)) {
            // Both copies would survive and the next sweep would refuse the archive,
            // because the target exists. The compressed one is dropped and the plain file
            // stays.
            @unlink($target);
            return false;
        }

        return true;
    }
}
