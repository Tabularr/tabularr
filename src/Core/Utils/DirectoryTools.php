<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\Files\FilesystemLink;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Logging\LoggerInterface;
use FilesystemIterator;
use Generator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use UnexpectedValueException;

/**
 * The filesystem primitives the cleanup steps share: measure a tree, delete a tree,
 * truncate a file that a live process is still appending to.
 *
 * The sweepers stay about policy, which entries qualify, rather than each carrying its own
 * recursion. Every method is best-effort and total: a permission error on one entry never
 * aborts the pass, because a cleanup that stops at the first unreadable directory would
 * leave everything after it forever.
 *
 * truncate() does not rename. The runtime logs it truncates are open file descriptors
 * owned by a detached child that keeps appending for hours, and renaming one does not give
 * the writer a new file: on POSIX the descriptor follows the inode, so the child keeps
 * writing into the renamed file and the fresh log stays empty, while on Windows the rename
 * is refused outright. Truncating in place is the only operation that frees the bytes and
 * leaves the writer's descriptor valid, and `ftruncate()` is used rather than a delete and
 * recreate for the same reason.
 */
final class DirectoryTools
{
    /**
     * Entries walked before a measurement gives up and reports what it has.
     *
     * The trash directory is user-controlled, lives on the media filesystem and can hold an
     * entire library's worth of files. This runs inside a scheduled task rather than a
     * request, so the budget is generous, and unbounded recursion over a network mount is
     * how a cleanup task becomes the thing that never finishes.
     */
    public const int MAX_MEASURED_ENTRIES = 2000000;

    /**
     * @param int $measuredEntryBudget A seam rather than a setting, and production always
     *     takes the default. Two million entries cannot be arranged in a test, so the
     *     budget and the `complete: false` answer that reports it would otherwise be
     *     unobservable, in the one method whose job is to survive a tree it cannot finish.
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly int             $measuredEntryBudget = self::MAX_MEASURED_ENTRIES,
    ) {}

    /**
     * Total size in bytes and file count beneath `$directory`, following no symlinks.
     *
     * @return array{bytes: int, files: int, complete: bool} `complete` is false when the
     *     entry budget ran out, so a caller can say "at least" rather than state a total
     *     it did not finish computing.
     */
    public function measure(string $directory): array
    {
        if ($directory === '' || !is_dir($directory)) {
            return ['bytes' => 0, 'files' => 0, 'complete' => true];
        }

        $bytes = 0;
        $files = 0;
        $walked = 0;

        foreach ($this->stream($directory) as $entry) {
            if (++$walked > $this->measuredEntryBudget) {
                return ['bytes' => $bytes, 'files' => $files, 'complete' => false];
            }
            try {
                if ($entry->isLink() || !$entry->isFile()) {
                    continue;
                }
                $files++;
                $bytes += $entry->getSize();
            } catch (RuntimeException $e) {
                // The file went away between being listed and being stat'ed, which is
                // ordinary in the trash that Sonarr and Radarr write to while this runs.
                // The catch is per entry rather than around the loop, because an abort
                // here would report a fraction of the tree as the total.
                $this->logger->debug('Skipped an entry that vanished mid-measure: ' . $e->getMessage(), LogCategory::forClass(self::class));
                continue;
            }
        }

        return ['bytes' => $bytes, 'files' => $files, 'complete' => true];
    }

    /**
     * Delete `$directory` and everything beneath it.
     *
     * Children first, then the directory itself. `rmdir()` succeeds only on an empty
     * directory, which is what keeps a partial failure honest: anything inside that could
     * not be removed leaves the directory standing, and the next pass retries it.
     *
     * `removed` is reported from `rmdir()`'s own answer rather than a follow-up `is_dir()`.
     * Re-statting a path the caller has already tested is a wasted syscall and is
     * unprovable to a static analyzer, which cannot know the filesystem changed under it.
     *
     * @return array{files: int, removed: bool}
     */
    public function deleteTree(string $directory): array
    {
        if ($directory === '' || !is_dir($directory)) {
            return ['files' => 0, 'removed' => true];
        }
        // A linked folder leads somewhere nobody asked to delete, so it stays, link and all.
        if (FilesystemLink::isLink($directory)) {
            return ['files' => 0, 'removed' => false];
        }

        $deleted = 0;
        foreach ($this->walk($directory, true) as $entry) {
            if ($entry->isDir()) {
                // A link to a folder reads as a folder. Windows removes the link with rmdir(),
                // and Linux and macOS refuse that and remove it with unlink().
                if (!@rmdir($entry->getPathname()) && $entry->isLink()) {
                    @unlink($entry->getPathname());
                }
                continue;
            }
            if (@unlink($entry->getPathname())) {
                $deleted++;
            }
        }

        return ['files' => $deleted, 'removed' => @rmdir($directory)];
    }

    /**
     * Empty a file without closing it, returning the bytes reclaimed (0 when nothing
     * was done). See the class docblock for why this is not a rename.
     */
    public function truncate(string $path): int
    {
        if (!is_file($path)) {
            return 0;
        }

        $size = @filesize($path);
        if ($size === false || $size < 1) {
            return 0;
        }

        // 'r+' rather than 'w': 'w' truncates at open, before the lock, so a writer
        // appending at that instant could have its offset land past the new end and
        // leave a multi-gigabyte hole of NULs behind.
        $handle = @fopen($path, 'r+b');
        if ($handle === false) {
            return 0;
        }

        $truncated = @ftruncate($handle, 0);
        @fclose($handle);

        return $truncated ? $size : 0;
    }

    /**
     * The newest mtime anywhere beneath `$directory`, or null when it is empty or
     * unreadable.
     *
     * A directory's own mtime only tracks its immediate children, so a session whose
     * segments are still being written can look untouched from the top. The sweepers
     * need the deepest answer before they call anything abandoned.
     */
    public function newestMtime(string $directory): ?int
    {
        if ($directory === '' || !is_dir($directory)) {
            return null;
        }

        $own = @filemtime($directory);
        $newest = $own === false ? null : $own;

        foreach ($this->stream($directory) as $entry) {
            try {
                $mtime = $entry->getMTime();
            } catch (RuntimeException $e) {
                // Vanished mid-walk, as in measure(). Skipping it can only make the answer
                // older, which biases every caller toward leaving the entry alone.
                $this->logger->debug('Skipped an entry that vanished mid-walk: ' . $e->getMessage(), LogCategory::forClass(self::class));
                continue;
            }
            if ($mtime === false) {
                continue;
            }
            if ($newest === null || $mtime > $newest) {
                $newest = $mtime;
            }
        }

        return $newest;
    }

    /**
     * Remove the now-empty directories above `$fromPath`, stopping below `$stopAtDir`.
     *
     * Trash backups live at `{trash}/{Task}/{Title}/{Season}/…`, so expiring the last file
     * of a title leaves an empty folder chain that nothing else would collect. After a few
     * months of runs that is thousands of empty directories in a tree a person opens in a
     * file manager.
     *
     * `rmdir()` failing on a non-empty directory is the safety mechanism. There is no
     * separate emptiness test to get wrong, and a sibling file halts the climb.
     * `$stopAtDir` is never itself removed, because the trash root and the task folder are
     * structure rather than garbage.
     *
     * @return int directories removed
     */
    public function pruneEmptyParents(string $fromPath, string $stopAtDir): int
    {
        return self::pruneEmptyParentsBelow($fromPath, $stopAtDir);
    }

    /**
     * {@see pruneEmptyParents()} for a caller with no instance, such as the trash survey's
     * child, which loads only the autoloader.
     *
     * @return int directories removed
     */
    public static function pruneEmptyParentsBelow(string $fromPath, string $stopAtDir): int
    {
        $stop = PathNormalizer::normalize($stopAtDir);
        if ($stop === '') {
            return 0;
        }

        $removed = 0;
        $current = PathNormalizer::normalize(dirname($fromPath));

        // Bounded by the stop directory, and by the loop only moving up. dirname() of a
        // root path returns itself, which the length test below rejects.
        while ($current !== '' && strlen($current) > strlen($stop) && str_starts_with($current, $stop . '/')) {
            // Windows removes a link to an empty folder with rmdir(), and the link is a person's.
            if (FilesystemLink::isLink($current) || !@rmdir($current)) {
                break;
            }
            $removed++;
            $current = PathNormalizer::normalize(dirname($current));
        }

        return $removed;
    }

    /**
     * Lazily yield every entry beneath `$directory`, leaves only.
     *
     * The materialized {@see walk()} holds one `SplFileInfo` per entry for the whole pass.
     * That is fine for a scratch directory and wrong for the trash, which sits on the media
     * filesystem and can hold a whole library. It also makes {@see MAX_MEASURED_ENTRIES}
     * decorative, because a budget applied while consuming a list that was already built in
     * full bounds nothing.
     *
     * @return Generator<int, SplFileInfo>
     */
    private function stream(string $directory): Generator
    {
        $iterator = $this->iterator($directory, false);
        if ($iterator === null) {
            return;
        }

        try {
            foreach ($iterator as $entry) {
                if ($entry instanceof SplFileInfo) {
                    yield $entry;
                }
            }
        } catch (UnexpectedValueException $e) {
            // Same race as below, but reachable mid-iteration now that the walk is lazy.
            $this->logger->debug('Stopped walking ' . LogText::path($directory) . ': ' . $e->getMessage(), LogCategory::forClass(self::class));
        }
    }

    /**
     * @param bool $childFirst Deepest entries first, which deletion requires and reading
     *     does not. It is a flag rather than a mode integer, so the two legal constants are
     *     named here instead of traveling through the call sites.
     * @return list<SplFileInfo>
     */
    private function walk(string $directory, bool $childFirst): array
    {
        $iterator = $this->iterator($directory, $childFirst);
        if ($iterator === null) {
            return [];
        }

        try {
            $entries = [];
            foreach ($iterator as $entry) {
                if ($entry instanceof SplFileInfo) {
                    $entries[] = $entry;
                }
            }

            return $entries;
        } catch (UnexpectedValueException $e) {
            $this->logger->debug('Stopped walking ' . LogText::path($directory) . ': ' . $e->getMessage(), LogCategory::forClass(self::class));

            return $entries;
        }
    }

    /**
     * The configured recursive iterator, or null when the directory cannot be opened.
     *
     * Constructing it is what throws for an unreadable root, so both walkers get that
     * failure in the same place and answer it the same way. It logs at debug rather than
     * warning, because for a sweeper an unreadable or vanished directory is an ordinary
     * race with something that cleaned up first, and the next pass sees the current truth.
     *
     * @return RecursiveIteratorIterator<RecursiveDirectoryIterator>|null
     */
    private function iterator(string $directory, bool $childFirst): ?RecursiveIteratorIterator
    {
        try {
            return new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(
                    $directory,
                    FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO,
                ),
                $childFirst ? RecursiveIteratorIterator::CHILD_FIRST : RecursiveIteratorIterator::LEAVES_ONLY,
                RecursiveIteratorIterator::CATCH_GET_CHILD,
            );
        } catch (UnexpectedValueException $e) {
            $this->logger->debug('Could not walk ' . LogText::path($directory) . ': ' . $e->getMessage(), LogCategory::forClass(self::class));

            return null;
        }
    }
}
