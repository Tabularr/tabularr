<?php

declare(strict_types=1);

namespace App\Library\Restore;

use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Library\Cleanup\TrashLocations;
use App\Library\Models\MediaFile;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Answers where a soft-deleted `media_files` row's bytes are now.
 *
 * The authoritative answer is the row's own `trashed_path`, the absolute destination the app
 * recorded when it moved the file. See
 * {@see \App\Library\Files\MediaFileLifecycleRepository::softDeleteFile()}. It is absolute
 * and stored per row, so re-pointing the `trash_dir` setting afterwards cannot invalidate it:
 * the bytes did not move when the setting changed and the recorded path still names them.
 *
 * A row soft-deleted before that column existed carries nothing and falls back to a recursive
 * basename search of the currently configured trash directory. That fallback is the mechanism
 * the recorded path replaces, and it fails in the two ways the recorded path does not, a
 * re-pointed `trash_dir` and two same-named files from different titles. Its answers carry
 * {@see RestoreSource::$recorded} as false so the UI can present them honestly.
 *
 * This class is read-only and moves, deletes and writes nothing. A request passes its
 * {@see UnreachableRootGuard}, so a share is asked from a child and one that gives no answer
 * ends the lookup with null at once, leaving the guard's mark for the caller to read.
 */
class TrashSourceResolver
{
    /**
     * The directory entries walked before a basename search gives up. A trash tree is normally
     * small, and it is user-controlled and lives on the same possibly networked storage as the
     * library, where an unbounded walk would hang a page render.
     */
    private const int MAX_SCANNED_ENTRIES = 50000;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly TrashLocations  $locations,
    ) {}

    /**
     * Resolves the on-disk source for a single version, or null when nothing is recoverable. A
     * live row returns null, because its bytes are already in place.
     *
     * @param string|null $trashedEntry What the run recorded in `task_trash_copies` for the original.
     *     It has two shapes, told apart by whether it contains a separator. A path, absolute
     *     for a library `.trash` or relative to the configured trash directory, is resolved
     *     exactly, because a backup lives in a per-title subfolder where a basename is
     *     ambiguous. A bare basename is searched for and returns whichever match the walk
     *     reaches first, which is what made the exact form necessary.
     * @param UnreachableRootGuard|null $rootGuard Given by a request, which must not wait on a
     *     silent share. A task asks the disk itself.
     */
    public function resolve(MediaFile $file, ?string $trashedEntry = null, ?UnreachableRootGuard $rootGuard = null): ?RestoreSource
    {
        if ($file->deletedAt === null) {
            return null;
        }

        // Both recorded values are used as stored, because a name may end in a space.
        $recorded = (string) $file->trashedPath;
        if (!PathNormalizer::isBlank($recorded)) {
            $onDisk = $rootGuard === null ? is_file(WindowsLongPath::forPhp($recorded)) : $rootGuard->fileExists($recorded);
            if ($onDisk === null) {
                return null;
            }
            if ($onDisk) {
                return new RestoreSource($recorded, true);
            }
            // A recorded path that no longer resolves means something outside the app moved
            // or emptied the file out of the trash. It is said once at debug level, because
            // this runs per row on a monitor page.
            $this->logger->debug(
                'Recorded trash path is gone for media_file_id='
                . $file->id . ': ' . $recorded,
                LogCategory::forClass(self::class),
            );
        }

        if ($rootGuard !== null && !PathNormalizer::isBlank((string) $trashedEntry)) {
            // An entry is resolved against a trash root, which is asked first.
            $entryPath = $this->locations->recordedPath((string) $trashedEntry);
            if ($entryPath !== null && $rootGuard->answer(DiskOps::STAT, $entryPath) === null) {
                return null;
            }
        }
        $exact = $this->resolveRecordedRelativePath($trashedEntry);
        if ($exact !== null) {
            return new RestoreSource($exact, true);
        }

        $needle = (string) $trashedEntry;
        // A relative entry that did not resolve above does not fall through to a basename
        // search, because the search would find a same-named backup belonging to a different
        // title and restore it over this one.
        if (str_contains($needle, '/') || str_contains($needle, DIRECTORY_SEPARATOR)) {
            return null;
        }
        if (PathNormalizer::isBlank($needle)) {
            $needle = $file->filename !== '' ? $file->filename : basename($file->filePath);
        }
        if ($needle === '') {
            return null;
        }

        $found = $this->searchTrashDirByBasename($needle, $rootGuard);
        if ($found === null) {
            return null;
        }

        return new RestoreSource($found, false);
    }

    /**
     * Resolves a recorded trash copy path to an existing file inside its trash root.
     *
     * It returns null when the entry is a bare basename with no separator, when it names no
     * recognized root, and when the file is no longer there. The caller distinguishes those
     * cases for itself.
     */
    private function resolveRecordedRelativePath(?string $trashedEntry): ?string
    {
        return $this->locations->resolveEntry((string) $trashedEntry);
    }

    /**
     * Looks recursively for $basename under the configured trash directory, returning the
     * first readable match or null. {@see MAX_SCANNED_ENTRIES} bounds the walk.
     *
     * A library `.trash` is never searched. Every copy that lands there has a recorded path,
     * so no legacy row can be looking for one.
     */
    private function searchTrashDirByBasename(string $basename, ?UnreachableRootGuard $rootGuard): ?string
    {
        $trashDir = $this->locations->configuredRoot();
        $isDir = $trashDir === '' ? false : ($rootGuard === null ? is_dir(WindowsLongPath::forPhp($trashDir)) : $rootGuard->directoryExists($trashDir));
        if ($isDir !== true) {
            return null;
        }

        $scanned = 0;
        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($trashDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY,
            );
            foreach ($iterator as $entry) {
                /** @var \SplFileInfo $entry */
                if (++$scanned > self::MAX_SCANNED_ENTRIES) {
                    $this->logger->warning(sprintf(
                        'Gave up searching %s for "%s" after %s entries.',
                        LogText::path($trashDir),
                        LogText::name($basename),
                        CountFormatter::format(self::MAX_SCANNED_ENTRIES),
                    ), LogCategory::forClass(self::class));
                    return null;
                }
                if ($entry->getFilename() === $basename && $entry->isFile() && $entry->isReadable()) {
                    return $entry->getPathname();
                }
            }
        } catch (\UnexpectedValueException $e) {
            // An unreadable subdirectory mid-walk is not fatal and is unrecoverable here.
            $this->logger->warning('Trash folder walk failed: ' . $e->getMessage(), LogCategory::forClass(self::class));
            return null;
        }

        return null;
    }
}
