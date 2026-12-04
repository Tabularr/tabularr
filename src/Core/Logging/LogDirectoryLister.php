<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Core\Files\FolderListing;
use App\Core\Utils\PathNormalizer;

/**
 * Enumerates the log directory for the Settings, Logs page.
 *
 * Inclusion is wider than {@see LogArchive::isArchive()}, which gates deletion and matches
 * only names a rotation created. This lister answers what the user can look at, which is
 * every `*.log`, including a `probe.log` somebody dropped there, plus every rotation
 * archive. Anything else in the shared directory, such as `notes.txt` or a subdirectory,
 * stays invisible.
 *
 * {@see resolve()} is the only path by which a request-supplied name becomes a file path. It
 * requires a bare basename, membership in the listing, and a realpath prefix check against
 * the directory, rather than a name pattern, because a per-task log name is open-ended as
 * `<handle>.log`.
 */
final class LogDirectoryLister
{
    /**
     * Every viewable log file in `$logDir`, with live `.log` files first, then archives, and
     * newest first within each group.
     *
     * It returns `[]` when the directory is not configured or not readable.
     * {@see \App\Config\Config::getLogDir()} returns `''` when no data dir is set, and the
     * page renders a notice for that.
     *
     * @return list<LogFileInfo>
     */
    public function listIn(string $logDir): array
    {
        if ($logDir === '' || !is_dir($logDir)) {
            return [];
        }

        $entries = @FolderListing::scan($logDir);
        if ($entries === false) {
            return [];
        }

        $files = [];
        foreach ($entries as $entry) {
            if (!str_ends_with($entry, '.log') && !LogArchive::isArchive($entry)) {
                continue;
            }
            $path = $logDir . '/' . $entry;
            if (!is_file($path)) {
                continue;
            }
            $sizeRaw = @filesize($path);
            $mtimeRaw = @filemtime($path);
            $files[] = new LogFileInfo(
                name: $entry,
                path: $path,
                sizeBytes: is_int($sizeRaw) ? $sizeRaw : 0,
                mtime: is_int($mtimeRaw) ? $mtimeRaw : 0,
                isArchive: LogArchive::isArchive($entry),
                isCompressed: LogArchive::isCompressed($entry),
            );
        }

        usort($files, static function (LogFileInfo $a, LogFileInfo $b): int {
            if ($a->isArchive !== $b->isArchive) {
                return $a->isArchive <=> $b->isArchive;
            }
            return $b->mtime <=> $a->mtime;
        });

        return $files;
    }

    /**
     * Resolves a request-supplied basename to its listing entry, or null when the name
     * carries a path separator or traversal, is not part of {@see listIn()}, or resolves
     * outside the log directory.
     *
     * A caller reads null as not found. The controller logs the difference between a
     * traversal attempt and a vanished file, and it is not encoded here.
     */
    public function resolve(string $logDir, string $basename): ?LogFileInfo
    {
        if ($basename === '' || basename($basename) !== $basename
            || str_contains($basename, '/') || str_contains($basename, '\\')) {
            return null;
        }

        $match = null;
        foreach ($this->listIn($logDir) as $info) {
            if ($info->name === $basename) {
                $match = $info;
                break;
            }
        }
        if ($match === null) {
            return null;
        }

        // The listing implies membership, and a linked entry can still point elsewhere, so both
        // sides go through PathNormalizer::landingPath().
        $realFile = PathNormalizer::landingPath($match->path);
        $realDir = PathNormalizer::landingPath($logDir);
        if ($realFile === false || $realDir === false) {
            return null;
        }
        // On disk, because a share answers its server name in either case.
        if (!PathNormalizer::isAncestorOrEqualOnDisk($realDir, $realFile) || PathNormalizer::equalsOnDisk($realDir, $realFile)) {
            return null;
        }

        return $match;
    }
}
