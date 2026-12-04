<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Files\FilesystemLink;
use App\Core\Files\FolderListing;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TrashDirectoryNames;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathNormalizer;
use App\Library\Paths\LinkedFolderTargets;

/** Counts disk files absent from the tracked live paths in selected folders. */
final class UntrackedFileCounter
{
    public function __construct(
        private readonly MediaFileScopeRepository $scopeRepository,
        private readonly UnreachableRootGuard $rootGuard,
        private readonly MonotonicClock $clock,
        private readonly LibraryRegistry $libraryRegistry,
    ) {}

    /**
     * The walk stops when its entry or time budget is spent.
     *
     * An unreadable subdirectory makes the count incomplete rather than failing it. A root
     * that cannot be opened logs a warning, because a missing folder is not an app fault.
     *
     * @param list<string> $folders
     * @return Result<array{checked: bool, count: int, complete: bool}>
     */
    public function count(array $folders): Result
    {
        if ($folders === []) {
            return Result::successWithArray(['checked' => true, 'count' => 0, 'complete' => true]);
        }

        $roots = [];
        foreach ($folders as $folder) {
            $folder = PathNormalizer::normalize($folder);
            if ($folder === '') {
                continue;
            }
            foreach ($roots as $root) {
                if (PathNormalizer::isDescendantOrSelf($folder, $root)) {
                    continue 2;
                }
            }
            $roots = array_values(array_filter($roots, static fn(string $root): bool => !PathNormalizer::isDescendantOrSelf($root, $folder)));
            $roots[] = $folder;
        }

        $start = $this->clock->now();
        $entries = 0;
        $count = 0;
        $complete = true;
        // Linked folders follow the scan walk's rule, so the count covers what the walk indexes.
        $linkTargets = new LinkedFolderTargets($this->libraryRegistry->getLibrariesAndWorkFolders());
        $visited = [];
        foreach ($roots as $root) {
            $tracked = [];
            $trackedCount = 0;
            $withinLimit = true;
            $read = $this->scopeRepository->streamLiveFilesByFolderPaths([$root], static function (int $id, string $path) use (&$tracked, &$trackedCount, &$withinLimit): bool {
                $trackedCount++;
                if ($trackedCount > SettingsRegistry::TRASH_PREVIEW_DISK_CHECK_MAX_TRACKED) {
                    $withinLimit = false;
                    return false;
                }
                $tracked[PathNormalizer::onDiskKey($path)] = true;
                return true;
            });
            if (!$read) {
                return Result::runtimeFailure('Tracked files could not be checked.');
            }
            // The root is asked first, a share from a child, so the walk below runs only on
            // storage that has just answered and a silent share leaves the count unchecked.
            if (!$withinLimit || $this->rootGuard->directoryExists($root) === null) {
                return Result::successWithArray(['checked' => false, 'count' => 0, 'complete' => false]);
            }

            $resolvedRoot = PathNormalizer::realpathAnyLength($root);
            if ($resolvedRoot !== false
                && FilesystemLink::isLink($root)
                && !$linkTargets->isConfiguredRoot($root)
                && !LinkedFolderTargets::isUnresolved($root, $resolvedRoot)
                && $linkTargets->libraryPathOf($resolvedRoot) !== null) {
                continue;
            }
            $openedAt = $this->clock->now();
            $handle = @opendir(WindowsLongPath::forPhp($root));
            $this->rootGuard->recordProbe($root, ($this->clock->now() - $openedAt) * 1000);
            if ($handle === false) {
                return Result::runtimeFailure('The selected folder could not be checked on disk: ' . $root, LogLevel::Warning);
            }
            if ($this->alreadyVisited($root, $visited)) {
                closedir($handle);
                continue;
            }

            $stack = [[$root, $handle]];
            while ($stack !== []) {
                if ($entries >= SettingsRegistry::TRASH_PREVIEW_DISK_CHECK_MAX_ENTRIES
                    || ($this->clock->now() - $start) * 1000 >= SettingsRegistry::TRASH_PREVIEW_DISK_CHECK_DEADLINE_MS) {
                    foreach ($stack as [, $open]) {
                        closedir($open);
                    }
                    return Result::successWithArray(['checked' => true, 'count' => $count, 'complete' => false]);
                }
                [$directory, $current] = $stack[count($stack) - 1];
                $name = @FolderListing::read($current);
                if ($name === false) {
                    [, $finished] = array_pop($stack);
                    closedir($finished);
                    continue;
                }
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $entries++;
                $path = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $name;
                if (TempDirectoryNames::isInsideOutputTemp($path) || TrashDirectoryNames::isInsideTrash($path)) {
                    continue;
                }
                $phpPath = WindowsLongPath::forPhp($path);
                $link = FilesystemLink::isLink($path);
                if ($link && @is_file($phpPath)) {
                    continue;
                }
                if ($link || @is_dir($phpPath)) {
                    if ($link) {
                        $target = PathNormalizer::realpathAnyLength($path);
                        if ($target === false) {
                            $complete = false;
                            continue;
                        }
                        // A target realpath() left unresolved is entered, and the identity check
                        // below is the only net, as in the walk.
                        if (!LinkedFolderTargets::isUnresolved($path, $target)
                            && ($linkTargets->libraryPathOf($target) !== null
                                || ($resolvedRoot !== false && PathNormalizer::isAncestorOrEqualOnDisk($target, $resolvedRoot)))) {
                            continue;
                        }
                    }
                    if ($this->alreadyVisited($path, $visited)) {
                        continue;
                    }
                    $child = @opendir($phpPath);
                    if ($child === false) {
                        $complete = false;
                        continue;
                    }
                    $stack[] = [$path, $child];
                } elseif (@is_file($phpPath) && !isset($tracked[PathNormalizer::onDiskKey($path)])) {
                    $count++;
                }
            }
        }

        return Result::successWithArray(['checked' => true, 'count' => $count, 'complete' => $complete]);
    }

    /**
     * Records a directory's target identity so loops and duplicate links are counted once.
     *
     * @param array<string, true> $visited
     */
    private function alreadyVisited(string $path, array &$visited): bool
    {
        // PHP on Windows can reuse a junction's lstat answer for stat until its cache is cleared.
        clearstatcache(false, WindowsLongPath::forPhp($path));
        $stat = @stat(WindowsLongPath::forPhp($path));
        $resolved = $stat === false || $stat['ino'] === 0 ? PathNormalizer::realpathAnyLength($path) : false;
        $key = $stat !== false && $stat['ino'] !== 0
            ? $stat['dev'] . ':' . $stat['ino']
            : ($resolved === false ? null : PathNormalizer::onDiskKey($resolved));
        if ($key === null) {
            return false;
        }
        if (isset($visited[$key])) {
            return true;
        }
        $visited[$key] = true;

        return false;
    }
}
