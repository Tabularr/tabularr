<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Files\FilesystemLink;
use App\Core\Files\FolderListing;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Paths\LinkedFolderTargets;
use App\Library\ValueObjects\ScanSlice;

/**
 * Splits a scan's scope into bounded {@see ScanSlice} batches, so the reconcile phase holds one
 * slice's worth of state at a time rather than the whole library's.
 *
 * The slices a plan returns partition the scope. Every live database row under a configured
 * root, and every file on disk under it, belongs to exactly one slice. That invariant is what
 * lets {@see ScannedFilePipeline} throw a slice's snapshot and missing-path index away before
 * building the next one and still detect missing files correctly.
 *
 * It holds by construction, because a directory is only ever split into children drawn from the
 * union of two independent enumerations.
 * {@see LiveFileSnapshotRepository::liveChildEntriesUnderDirectory()} gives every child the live
 * table knows about, and without it a folder deleted wholesale from disk would appear in no
 * slice, never be seeded into a missing-path index and never be soft-deleted.
 * {@see diskChildEntries()} gives every child present on disk, and without it a new folder with
 * no rows yet would appear in no slice and its files would never be discovered. Either
 * enumeration alone is a data bug in the opposite direction, and the union is complete.
 *
 * A directory's own loose files are covered by an explicit file scope, because a path range
 * covering the entries directly inside a directory would swallow the child subtrees again.
 *
 * A linked folder is a slice root like any other child, and it is never split. The walk decides
 * a link only where it meets the link itself. See docs/LIBRARY_SCAN_CONTRACT.md "A linked
 * folder is walked under one path".
 *
 * Splitting is driven by live row counts, so a scope the database knows nothing about, such as a
 * first scan or a rescan after a purge, is returned whole. Sizing such a scan would mean either
 * walking the tree twice or reporting progress against a denominator that moves, and the memory
 * it saves is the walk's path list alone. The larger cost on an empty database is the mediainfo
 * populate feed, which is bounded separately by
 * {@see SettingsRegistry::MEDIAINFO_POPULATE_CHUNK_SIZE}. The first scan populates the table, so
 * every scan after it slices normally.
 */
final class ScanSlicePlanner
{
    public function __construct(
        private readonly LiveFileSnapshotRepository $liveFileSnapshotRepository,
        private readonly LoggerInterface            $logger,
        private readonly LibraryRegistry            $libraryRegistry,
    ) {}

    /**
     * Plans the reconcile batches for a scan's configured scope.
     *
     * It always returns at least one slice. A single slice means the scan runs as an unsliced
     * scan would, because nothing downstream special-cases that shape.
     *
     * @param array<array-key, string> $directories Raw configured directory scope.
     * @param array<array-key, string> $files       Raw configured file scope.
     * @return non-empty-list<ScanSlice>
     */
    public function plan(array $directories, array $files): array
    {
        $libraries = $this->libraryRegistry->getLibrariesAndWorkFolders();
        $normalizedDirectories = ScanScopeNormalizer::normalizeDirectories($libraries, $directories);
        $normalizedFiles = ScanScopeNormalizer::normalizeFiles($libraries, $files);
        $whole = ScanSlice::whole(array_values($normalizedDirectories), array_values($normalizedFiles));

        // No directory scope means either the whole library, with nothing configured, or an
        // explicit file list. Neither is splittable by directory range.
        if ($normalizedDirectories === []) {
            return [$whole];
        }

        $roots = $this->dropNestedRoots(array_values($normalizedDirectories));
        $linkTargets = new LinkedFolderTargets($libraries);

        $slices = [];
        foreach ($roots as $root) {
            foreach ($this->planDirectory($root, $this->liveCountOf($root), 0, $linkTargets) as $slice) {
                $slices[] = $slice;
            }
        }

        if ($normalizedFiles !== []) {
            $slices[] = new ScanSlice([], array_values($normalizedFiles), count($normalizedFiles));
        }

        if (count($slices) <= 1) {
            return [$whole];
        }

        // Every slice sized 0 means the live table knows nothing about this scope. Splitting
        // it would bound only the walk list while costing an honest progress denominator. See
        // the class docblock.
        $estimated = 0;
        foreach ($slices as $slice) {
            $estimated += $slice->estimatedFiles;
        }
        if ($estimated === 0) {
            $this->logger->verbose('Scope holds no live rows yet. Reconciling it in one pass.', LogCategory::forClass(self::class));
            return [$whole];
        }

        $this->logger->verbose(sprintf(
            'Planned %s over %s, ~%s, target %d per slice.',
            CountFormatter::withNoun(count($slices), 'reconcile slice', 'reconcile slices'),
            CountFormatter::withNoun(count($roots), 'root', 'roots'),
            CountFormatter::withNoun($estimated, 'live file', 'live files'),
            SettingsRegistry::SCAN_SLICE_TARGET_FILES,
        ), LogCategory::forClass(self::class));

        return $slices;
    }

    /**
     * Slices one directory, recursing into any child still over target.
     *
     * @return list<ScanSlice>
     */
    private function planDirectory(string $directory, int $liveCount, int $depth, LinkedFolderTargets $linkTargets): array
    {
        if ($liveCount <= SettingsRegistry::SCAN_SLICE_TARGET_FILES || $depth >= SettingsRegistry::SCAN_SLICE_MAX_DEPTH) {
            return [ScanSlice::forDirectory($directory, $liveCount)];
        }

        if (self::isLinkTheWalkMustDecide($directory, $linkTargets)) {
            $this->logger->verbose(LogText::path($directory) . ' is a linked folder. Keeping it in one slice.', LogCategory::forClass(self::class));
            return [ScanSlice::forDirectory($directory, $liveCount)];
        }

        $children = $this->childEntries($directory);
        if ($children === null || $children['directories'] === []) {
            // Nothing to split on, either an over-target directory of loose files or a probe
            // that could not be trusted. One oversized slice is correct rather than bounded.
            return [ScanSlice::forDirectory($directory, $liveCount)];
        }

        /** @var list<ScanSlice> $slices */
        $slices = [];
        /** @var list<string> $bucket */
        $bucket = [];
        $bucketCount = 0;

        $flush = static function () use (&$slices, &$bucket, &$bucketCount): void {
            if ($bucket === []) {
                return;
            }
            $slices[] = new ScanSlice($bucket, [], $bucketCount);
            $bucket = [];
            $bucketCount = 0;
        };

        foreach ($children['directories'] as $child) {
            $childCount = $this->liveCountOf($child);

            if ($childCount > SettingsRegistry::SCAN_SLICE_TARGET_FILES) {
                $flush();
                foreach ($this->planDirectory($child, $childCount, $depth + 1, $linkTargets) as $nested) {
                    $slices[] = $nested;
                }
                continue;
            }

            // Pack greedily, bounded on both axes: the file target, and the number of scope
            // entries one statement may name. A library of many small directories packs on the
            // second axis.
            if ($bucket !== [] && (
                $bucketCount + $childCount > SettingsRegistry::SCAN_SLICE_TARGET_FILES
                || count($bucket) >= SettingsRegistry::SCAN_SLICE_MAX_DIRECTORIES
            )) {
                $flush();
            }

            $bucket[] = $child;
            $bucketCount += $childCount;
        }
        $flush();

        // The directory's own loose files, as explicit file scopes, because a range covering
        // them would cover the children again.
        if ($children['files'] !== []) {
            $slices[] = new ScanSlice([], $children['files'], $this->liveDirectFileCount($children['files']));
        }

        return $slices;
    }

    /**
     * The union of what the database and the filesystem each say lives directly under
     * `$directory`, or null when the pair cannot be trusted to be complete, after a failed probe
     * or with more loose files than {@see SettingsRegistry::SCAN_SLICE_MAX_DIRECT_FILES}. A null
     * makes the caller keep the directory whole, which is always safe.
     *
     * @return array{directories: list<string>, files: list<string>}|null
     */
    private function childEntries(string $directory): ?array
    {
        $live = $this->liveFileSnapshotRepository->liveChildEntriesUnderDirectory(
            $directory,
            SettingsRegistry::SCAN_SLICE_MAX_DIRECT_FILES,
        );
        if ($live['truncated']) {
            $this->logger->verbose('Live child probe incomplete for ' . LogText::path($directory) . ': keeping it in one slice.', LogCategory::forClass(self::class));
            return null;
        }

        $disk = $this->diskChildEntries($directory);

        $directories = $this->mergeUnique($live['directories'], $disk['directories']);
        $files = $this->mergeUnique($live['files'], $disk['files']);

        if (count($files) > SettingsRegistry::SCAN_SLICE_MAX_DIRECT_FILES) {
            $this->logger->verbose(sprintf(
                '%s holds %s, above the %d cap. Keeping it in one slice.',
                LogText::path($directory),
                CountFormatter::withNoun(count($files), 'loose file', 'loose files'),
                SettingsRegistry::SCAN_SLICE_MAX_DIRECT_FILES,
            ), LogCategory::forClass(self::class));
            return null;
        }

        return ['directories' => $directories, 'files' => $files];
    }

    /**
     * What is on disk directly under `$directory`, normalized to stored-path spelling.
     *
     * It is non-recursive and unfiltered, because the discovery filters belong to the walk in
     * {@see \App\Library\Scanner\FileSearch} and a scope entry that matches nothing costs nothing.
     * An unreadable or absent directory yields nothing, because the live side of the union still
     * covers its database rows. That is the deleted-folder case, which must still reach the
     * missing-file pass.
     *
     * @return array{directories: list<string>, files: list<string>}
     */
    private function diskChildEntries(string $directory): array
    {
        $empty = ['directories' => [], 'files' => []];
        if (!is_dir($directory)) {
            return $empty;
        }

        $entries = @FolderListing::scan($directory);
        if ($entries === false) {
            $this->logger->warning('Could not read folder while planning slices: ' . LogText::path($directory), LogCategory::forClass(self::class));
            return $empty;
        }

        $directories = [];
        $files = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $directory . DIRECTORY_SEPARATOR . $entry;
            // A linked folder is a child like any other. The walk keeps the link's spelling for
            // a root and decides whether to enter it, as it does for a link it meets inside a
            // folder, so a sliced and an unsliced scan discover the same paths. A junction is
            // asked for by name, because is_dir() can answer false for one.
            if (is_dir($full) || LongPathDirectoryIterator::isJunction($full)) {
                $directories[] = PathNormalizer::normalize($full);
            } elseif (is_file($full)) {
                $files[] = PathNormalizer::normalize($full);
            }
        }

        return ['directories' => $directories, 'files' => $files];
    }

    /**
     * Whether `$directory` is a linked folder that only a slice root lets the walk decide.
     *
     * The walk records the link it enters, and keeps the rows below a link whose target is gone,
     * only when it meets the link itself. A slice below the link does neither. A configured root
     * that is a link is walked as a folder, so it splits as one.
     */
    private static function isLinkTheWalkMustDecide(string $directory, LinkedFolderTargets $linkTargets): bool
    {
        return FilesystemLink::isLink($directory) && !$linkTargets->isConfiguredRoot(PathNormalizer::normalize($directory));
    }

    /**
     * Configured roots with any root nested inside another dropped.
     *
     * An unsliced walk absorbs overlapping roots through {@see \App\Library\Scanner\FileSearch}'s
     * per-run `$seen` map. Slices are walked independently, so an overlap would walk the nested
     * tree twice and process every file in it twice.
     *
     * @param list<string> $roots
     * @return list<string>
     */
    private function dropNestedRoots(array $roots): array
    {
        // Compare through PathNormalizer rather than on the raw strings. ScanScopeNormalizer
        // emits the canonical form, so on a healthy run these already agree. The normalize stays
        // because this method's contract is to compare paths, and a caller that hands it a raw
        // configured root must not get a wrong nesting answer.
        $comparable = [];
        foreach ($roots as $index => $root) {
            $comparable[$index] = PathNormalizer::normalize($root);
        }

        // Configured order is preserved, because it is the order the scan walks the library in
        // and sorting here would reorder the whole scan as a side effect of a nesting check.
        // Each root is tested against every other. The list is a handful of library paths, so
        // the quadratic comparison is free.
        $kept = [];
        foreach ($roots as $index => $root) {
            $path = $comparable[$index];
            if ($path === '') {
                continue;
            }

            $nested = false;
            foreach ($comparable as $otherIndex => $other) {
                if ($otherIndex === $index || $other === '') {
                    continue;
                }
                // A strict ancestor wins. Exact duplicates cannot occur, because
                // ScanScopeNormalizer de-duplicates the scope before it gets here.
                if (str_starts_with($path, $other . '/')) {
                    $nested = true;
                    break;
                }
            }
            if (!$nested) {
                $kept[] = $root;
            }
        }

        return $kept;
    }

    private function liveCountOf(string $directory): int
    {
        return $this->liveFileSnapshotRepository->countLiveFilesUnderDirectory($directory);
    }

    /**
     * Loose files are already-known paths, so their live count is bounded by how many of them
     * there are. That is enough for the planner's sizing, which needs only an order of
     * magnitude.
     *
     * @param list<string> $files
     */
    private function liveDirectFileCount(array $files): int
    {
        return count($files);
    }

    /**
     * @param list<string> $first
     * @param list<string> $second
     * @return list<string>
     */
    private function mergeUnique(array $first, array $second): array
    {
        $seen = [];
        foreach ($first as $path) {
            if ($path !== '') {
                $seen[$path] = true;
            }
        }
        foreach ($second as $path) {
            if ($path !== '') {
                $seen[$path] = true;
            }
        }

        return array_keys($seen);
    }
}
