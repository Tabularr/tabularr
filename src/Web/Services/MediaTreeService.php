<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathGuard;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\SystemFolderNames;
use App\Library\Libraries\LibraryRepository;
use App\Library\Paths\TitlePathResolver;
use App\MediaTable\Presets\AdditionalFiles;
use App\Web\Config\WebSettingsReader;
use App\Web\Models\MediaQueryState;

/**
 * Builds the tree-view row structures for the Media Table: the root payload,
 * pre-expanded title subtrees, immediate children, and filesystem placeholder
 * rows. Extracted from MediaTableController so the controller keeps only
 * request parsing and response building for its tree endpoints.
 */
final class MediaTreeService
{
    /**
     * Safety cap for descendant and child fetches. It mirrors
     * MediaTableService::DESCENDANTS_CAP, kept in step by hand, and is used only for the
     * "showing first N files" truncation message.
     */
    private const int DESCENDANTS_CAP = 2_000;

    public function __construct(
        private readonly MediaTableService     $mediaTableService,
        private readonly LibraryRepository       $libraryRepository,
        private readonly TitlePathResolver       $titlePathResolver,
        private readonly WebSettingsReader       $webSettings,
        private readonly ResultHandler           $resultHandler,
        private readonly LoggerInterface          $logger,
        private readonly UnreachableRootGuard     $rootGuard,
    ) {}

    /**
     * Build the tree-view root payload: fetch page shell, apply path guard,
     * construct root folder rows from library paths or path-jump, and return
     * the shared payload shape with a tree_table_vars sub-array.
     *
     * @return Result<array<string, mixed>>
     */
    public function buildTreeRootPayload(MediaQueryState $state): Result
    {
        // Use fetchPageShell to get column context, libraries, presets, etc.
        $shellResult = $this->mediaTableService->fetchPageShell($state);
        if ($shellResult->isFailure()) {
            return $shellResult;
        }
        $payload = $shellResult->getValue();
        /** @var array<string, mixed> $payload */

        // Get library paths for this library (or all if no library selected)
        $treeLibraryId = $state->activeLibraryIds !== [] ? $state->activeLibraryIds[0] : null;
        $treeLibraryIds = $state->activeLibraryIds !== [] ? $state->activeLibraryIds : null;
        $pathsResult = $this->libraryRepository->listPathStrings($treeLibraryIds)
            ->log($this->resultHandler, __METHOD__);
        $libraryPaths = $pathsResult->isSuccess() ? $pathsResult->getValue() : [];

        // Always load all library paths for path-guard validation (needed even when a
        // specific library is selected, so cross-library navigation stays restricted).
        $allPathsResult = $treeLibraryIds !== null
            ? $this->libraryRepository->listPathStrings(null)->log($this->resultHandler, __METHOD__)
            : $pathsResult;
        $allLibraryPaths = $allPathsResult->isSuccess() ? $allPathsResult->getValue() : $libraryPaths;

        // Path-scope guard (PHP-enforced)
        // A requested path outside every configured library path is dropped, so the user
        // lands on the library-root view instead.
        if ($state->path !== '' && !PathGuard::isAllowed($state->path, $allLibraryPaths)) {
            $state->path = '';
        }

        $preExpandDepth = max(0, $this->webSettings->int('ui.tree_title_pre_expand_depth'));

        // Build tree root rows
        $treeRows = [];
        if ($state->path !== '') {
            // Path-jump: show the specified path itself as the single root folder
            // (full path used as the display name so the user sees where they landed).
            $jumpPath = rtrim($state->path, '/');

            // Resolve shared context needed by both title-path and non-title-path branches.
            /** @var string[] $visibleColumnKeys */
            $visibleColumnKeys = (array) ($payload['visible_column_keys'] ?? []);
            /** @var list<array<string, mixed>> $visibleColumnConfigs */
            $visibleColumnConfigs = (array) ($payload['visible_column_configs'] ?? []);
            /** @var StyleEvaluator|null $styleEvaluator */
            $styleEvaluator = $payload['style_evaluator'] ?? null;

            // fetchPageShell() resolved the preset and the temporary filter into the state, and
            // failed on a filter it could not apply.
            $filterRules = $state->filterRules;

            // The root's files follow the header's sort, as every folder expansion does.
            $sort = $state->sort;
            $dir = $state->dir;

            // A folder the database lists nothing under shows its disk entries or the filter's
            // message only inside the libraries in view, so a jump into another library's
            // folder does not list that library's files.
            $jumpInScope = PathGuard::isAllowed($jumpPath, $libraryPaths);

            // Root folder row (shared shape; depth / expansion differs per branch).
            $rootRow = [
                'type'            => 'folder',
                'item_name'       => $jumpPath,
                'full_path'       => $jumpPath,
                'file_count'      => 0,
                'depth'           => 1,
                'parent_path'     => '',
                'is_library_root' => true,
            ];

            if ($preExpandDepth > 0 && $this->isPathATitlePath($jumpPath)) {
                // Title path with pre-expand depth: build the full subtree
                // server-side with recursive expansion up to $preExpandDepth.
                $rootRow['pre_expanded'] = true;
                $treeRows[] = $rootRow;

                $childRows = $this->buildPreExpandedTitleRows(
                    $jumpPath,
                    2,
                    $preExpandDepth,
                    $treeLibraryIds,
                    $visibleColumnKeys,
                    $visibleColumnConfigs,
                    $filterRules,
                    $sort,
                    $dir,
                    $styleEvaluator instanceof StyleEvaluator ? $styleEvaluator : null,
                    $state->additionalFiles,
                );
                if ($childRows === [] && $jumpInScope) {
                    $childRows = $this->emptyFolderRows($jumpPath, 2, $filterRules !== []);
                }
                foreach ($childRows as $childRow) {
                    $treeRows[] = $childRow;
                }

                $this->logger->debug(sprintf(
                    'Pre-expanded title path=%s depth=%d rows=%s',
                    LogText::path($jumpPath),
                    $preExpandDepth,
                    CountFormatter::format(count($treeRows)),
                ), LogCategory::forClass(self::class));
            } else {
                // On a non-title path, or with pre-expand disabled, fetch direct files
                // from the database in pages and discover subdirectories from the
                // filesystem. That avoids the fetchAllDescendants query, which
                // materializes every file under this path and exhausted 256 MB of memory.
                // A folder row carries no file count, because the badge cost a
                // per-subdirectory tally pass.
                $rootRow['pre_expanded'] = true;
                $treeRows[] = $rootRow;

                $childRows = $this->buildImmediateChildRows(
                    $jumpPath,
                    $treeLibraryIds,
                    $visibleColumnKeys,
                    $visibleColumnConfigs,
                    $filterRules,
                    $sort,
                    $dir,
                    $styleEvaluator instanceof StyleEvaluator ? $styleEvaluator : null,
                    $state->additionalFiles,
                );
                if ($childRows === [] && $jumpInScope) {
                    $childRows = $this->emptyFolderRows($jumpPath, 2, $filterRules !== []);
                }
                foreach ($childRows as $childRow) {
                    $treeRows[] = $childRow;
                }

                $this->logger->debug(sprintf(
                    'Immediate children for path=%s rows=%s',
                    LogText::path($jumpPath),
                    CountFormatter::format(count($treeRows)),
                ), LogCategory::forClass(self::class));
            }
        } else {
            // No path: show each library path as a root folder using its full path as the label.
            foreach ($libraryPaths as $libraryPath) {
                $rootPath = rtrim($libraryPath, '/');
                $treeRows[] = [
                    'type'               => 'folder',
                    'item_name'          => $rootPath,
                    'full_path'          => $rootPath,
                    'file_count'         => 0,
                    'depth'              => 1,
                    'parent_path'        => '',
                    'is_library_root'    => true,
                    'is_hard_drive_icon' => true,
                ];
            }
        }

        $columnPresetId = Cast::toString((is_array($payload['state'] ?? null) ? ($payload['state']['column_preset_id'] ?? '') : ''));

        $payload['defer_initial_table_fetch'] = false;
        $payload['tree_table_vars'] = [
            'rows'                 => [],
            'treeRows'             => $treeRows,
            'meta'                 => [
                'page'          => 1,
                'per_page'      => 'all',
                'total_rows'    => count($treeRows),
                'returned_rows' => count($treeRows),
                'total_pages'   => 1,
                'mode'          => 'tree',
                'filter_narrows' => (bool) (((array) ($payload['meta'] ?? []))['filter_narrows'] ?? false),
            ],
            'state'                => array_merge((array) ($payload['state'] ?? []), ['view' => 'tree']),
            'visibleColumnKeys'    => $payload['visible_column_keys'] ?? [],
            'visibleColumnConfigs' => $payload['visible_column_configs'] ?? [],
            'columnMetadata'       => $payload['column_metadata'] ?? [],
            'treeLibraryId'        => $treeLibraryId,
            'treeColumnPresetId'   => $columnPresetId,
            'treePathPrefix'       => $state->path,
            'libraryPaths'         => $allLibraryPaths,
        ];

        return Result::successWithArray($payload);
    }

    /**
     * The rows of a folder the database lists nothing under, for the tree's root and for a
     * folder opened in it. With no filter, its entries on disk are placeholder rows, because
     * the scan has not reached them. A filter that leaves out every file gets one message row
     * saying so, since a placeholder ignores the filter. A folder that is not a directory, or
     * whose root the guard skips, shows nothing.
     *
     * @param int $depth The depth of the folder's children.
     * @return list<array<string, mixed>>
     */
    public function emptyFolderRows(string $path, int $depth, bool $filtered): array
    {
        if ($this->rootGuard->directoryExists($path) !== true) {
            return [];
        }
        if (!$filtered) {
            return array_values($this->buildPlaceholderTreeRows($path, $depth));
        }

        return [[
            'type'        => 'filter-empty',
            'depth'       => $depth,
            'parent_path' => rtrim($path, '/'),
        ]];
    }

    /**
     * Returns true when $path is itself a title folder (not a library root and
     * not nested inside a title).  Uses TitlePathResolver::isTitlePath for the
     * deterministic arithmetic check, then cross-checks the media_titles table
     * so grouping folders (e.g. "ANIME-DUB") that happen to sit at the
     * title_depth boundary are not mistaken for real titles.
     */
    private function isPathATitlePath(string $path): bool
    {
        if (!$this->titlePathResolver->isTitlePath($path)) {
            return false;
        }

        // Guard: only treat the path as a title when it actually has a
        // corresponding row in media_titles.  Grouping / category folders
        // (that contain many deeper title folders) are not real titles and
        // must not trigger the expensive recursive pre-expand below.
        $titleResult = $this->mediaTableService->fetchTitleByPath($path);
        $this->resultHandler->log($titleResult, __METHOD__);
        if ($titleResult->isFailure()) {
            return false;
        }

        return $titleResult->getValue() !== [];
    }

    /**
     * Build immediate child rows for a non-title-path tree root folder.
     *
     * It fetches direct files through fetchDirectChildren in pages and discovers
     * subdirectories from the filesystem through scandir(). A folder row carries no file
     * count, because the badge cost a per-subdirectory tally pass over all descendant
     * files.
     *
     * @param int[]|null $libraryIds Active library filter.
     * @param string[] $visibleColumnKeys Column keys from the active preset.
     * @param list<array<string, mixed>> $visibleColumnConfigs Per-column configs.
     * @param array<int, array<string, mixed>> $filterRules Resolved filter rules.
     * @param AdditionalFiles $additionalFiles The files shown around the filter's matches.
     * @return list<array<string, mixed>> Pre-order list (folders then files).
     */
    private function buildImmediateChildRows(
        string          $folderPath,
        ?array          $libraryIds,
        array           $visibleColumnKeys,
        array           $visibleColumnConfigs,
        array           $filterRules,
        string          $sort,
        string          $dir,
        ?StyleEvaluator $styleEvaluator,
        AdditionalFiles   $additionalFiles,
    ): array {
        $parentPath = rtrim($folderPath, '/');
        $depth = 2;

        // Direct file rows from DB
        $fileResult = $this->mediaTableService->fetchDirectChildren(
            $folderPath,
            $libraryIds,
            $visibleColumnKeys,
            $visibleColumnConfigs,
            $filterRules,
            $sort,
            $dir,
            $styleEvaluator,
            $additionalFiles,
        );
        if ($fileResult->isFailure()) {
            $this->resultHandler->log($fileResult, __METHOD__);
        }
        $directFiles = $fileResult->isSuccess() ? ($fileResult->getValue()['rows'] ?? []) : [];
        $truncated = $fileResult->isSuccess() && !empty($fileResult->getValue()['truncated']);

        // Annotate with tree metadata. The files are not checked on disk here, and Check
        // Files on Disk asks about the rows in view once scrolling rests.
        foreach ($directFiles as &$fr) {
            $fr['type'] = 'file';
            $fr['depth'] = $depth;
            $fr['parent_path'] = $parentPath;
        }
        unset($fr);

        // Subdirectory folder rows from filesystem
        $rows = [];
        $subdirs = $this->listSubdirectories($parentPath);
        foreach ($subdirs as $subdirName) {
            $subdirPath = $parentPath . '/' . $subdirName;
            $rows[] = [
                'type'         => 'folder',
                'item_name'    => $subdirName,
                'full_path'    => $subdirPath,
                'file_count'   => 0,
                'depth'        => $depth,
                'parent_path'  => $parentPath,
                'pre_expanded' => false,
            ];
        }

        // Pre-order: folder rows first, then direct file rows.
        foreach ($directFiles as $fr) {
            $rows[] = $fr;
        }

        if ($truncated) {
            $rows[] = [
                'type'        => 'truncated',
                'depth'       => $depth + 1,
                'parent_path' => $parentPath,
                'message'     => sprintf(
                    'Only the first %s files are shown. Navigate into subfolders or refine your filters to see more.',
                    CountFormatter::format(self::DESCENDANTS_CAP),
                ),
            ];
        }

        return $rows;
    }

    /**
     * List visible subdirectory names under a path using the filesystem.
     *
     * The tree hides what the scan never indexes: a system folder anywhere, and a dot folder
     * inside a title. A dot folder above the title level is a title, such as `.hack SIGN`.
     *
     * A share is asked from a child through {@see UnreachableRootGuard}, so a silent one lists
     * nothing at once.
     *
     * @return string[] Sorted case-insensitively, excluding . and ..
     */
    private function listSubdirectories(string $path): array
    {
        $path = rtrim($path, '/');
        $entries = $path === '' ? false : $this->rootGuard->listFolder($path);
        if (!is_array($entries)) {
            return [];
        }
        $names = [];
        $insideTitle = null;
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === '' || SystemFolderNames::isSystemFolder($entry)) {
                continue;
            }
            if ($entry[0] === '.' && ($insideTitle ??= $this->titlePathResolver->isTitleOrBelowPath($path))) {
                continue;
            }
            $names[] = $entry;
        }
        $isDir = $this->rootGuard->ask(array_map(static fn(string $name): array => [DiskOps::IS_DIR, $path . '/' . $name], $names));
        $subdirs = [];
        foreach ($names as $index => $name) {
            if (($isDir[$index] ?? false) === true) {
                $subdirs[] = $name;
            }
        }
        // Case-insensitive sort to match tree-view convention
        usort($subdirs, 'strcasecmp');
        return $subdirs;
    }

    /**
     * Recursively build pre-expanded tree rows for a title folder.
     *
     * Fetches ALL descendant files under $folderPath in a single SQL query,
     * then builds the folder and file tree structure in PHP memory. One combined query
     * replaces a per-subfolder loop of fetchSubfolders and fetchDirectChildren, which
     * avoids N+1 database round-trips.
     *
     * It uses a capped page size, buildPreExpandedMaxRows, as a safety limit, and a folder
     * with more files than the cap is truncated.
     *
     * @param string $folderPath Root folder for this recursion level.
     * @param int $currentDepth Depth value for file rows at this level.
     * @param int $remainingDepth How many more levels to pre-expand (0 = stop).
     * @param int[]|null $libraryIds Active library filter.
     * @param string[] $visibleColumnKeys Column keys from the active preset.
     * @param list<array<string, mixed>> $visibleColumnConfigs Per-column configs.
     * @param array<int, array<string, mixed>> $filterRules Resolved filter rules.
     * @param AdditionalFiles $additionalFiles The files shown around the filter's matches.
     * @return list<array<string, mixed>> Flat list of rows in pre-order.
     */
    private function buildPreExpandedTitleRows(
        string          $folderPath,
        int             $currentDepth,
        int             $remainingDepth,
        ?array          $libraryIds,
        array           $visibleColumnKeys,
        array           $visibleColumnConfigs,
        array           $filterRules,
        string          $sort,
        string          $dir,
        ?StyleEvaluator $styleEvaluator,
        AdditionalFiles   $additionalFiles,
    ): array {
        // One query fetches all descendant files of this folder.
        $fileResult = $this->mediaTableService->fetchAllDescendants(
            $folderPath,
            $libraryIds,
            $visibleColumnKeys,
            $visibleColumnConfigs,
            $filterRules,
            $sort,
            $dir,
            $styleEvaluator,
            $additionalFiles,
        );
        if ($fileResult->isFailure()) {
            $this->resultHandler->log($fileResult, __METHOD__);
            return [];
        }

        /** @var list<array<string, mixed>> $allFiles */
        $allFiles = $fileResult->getValue()['rows'] ?? [];
        $truncated = !empty($fileResult->getValue()['truncated']);

        $treeRows = $this->buildTreeFromFlatDescendants(
            $allFiles,
            $folderPath,
            $currentDepth,
            $remainingDepth,
        );

        if ($truncated) {
            $treeRows[] = [
                'type'        => 'truncated',
                'depth'       => $currentDepth + 1,
                'parent_path' => rtrim($folderPath, '/'),
                'message'     => sprintf(
                    'Only the first %s files are shown. Navigate into subfolders or refine your filters to see more.',
                    CountFormatter::format(self::DESCENDANTS_CAP),
                ),
            ];
        }

        return $treeRows;
    }

    /**
     * Build a pre-order tree (folders + files) from a flat list of file rows
     * that all live under $folderPath (or deeper).
     *
     * Recurses into immediate subdirectories up to $remainingDepth levels.
     *
     * @param list<array<string, mixed>> $allFiles All descendant file rows.
     * @param string $folderPath The folder whose tree to build at this level.
     * @param int $currentDepth Depth value for rows at this level.
     * @param int $remainingDepth Pre-expand budget remaining.
     * @return list<array<string, mixed>>
     */
    private function buildTreeFromFlatDescendants(
        array  $allFiles,
        string $folderPath,
        int    $currentDepth,
        int    $remainingDepth,
    ): array {
        $parentPath = rtrim($folderPath, '/');
        $prefix = $parentPath . '/';
        $prefixLen = strlen($prefix);
        $rows = [];

        $directFiles = [];
        /** @var array<string, true> $subdirNames */
        $subdirNames = [];

        // Single pass: separate direct files from files in subdirectories.
        foreach ($allFiles as $fileRow) {
            $filePath = Cast::toString($fileRow['file_path'] ?? '');
            if (!str_starts_with($filePath, $prefix)) {
                continue; // not under this folder
            }

            $relative = substr($filePath, $prefixLen);
            $slashPos = strpos($relative, '/');

            if ($slashPos === false) {
                // Direct file of this folder
                $directFiles[] = $fileRow;
            } else {
                // This file is inside a subdirectory, so record the subdirectory name
                // and count
                $subdirName = substr($relative, 0, $slashPos);
                $subdirNames[$subdirName] = true;
            }
        }

        // Annotate direct file rows with tree metadata, as in buildImmediateChildRows().
        foreach ($directFiles as &$fileRow) {
            $fileRow['type'] = 'file';
            $fileRow['depth'] = $currentDepth;
            $fileRow['parent_path'] = $parentPath;
        }
        unset($fileRow);

        // Sort subdirectory names case-insensitively
        $sortedNames = array_keys($subdirNames);
        usort($sortedNames, 'strcasecmp');

        // Emit folder rows + children in pre-order
        foreach ($sortedNames as $subdirName) {
            $subdirPath = $prefix . $subdirName;
            $willExpand = $remainingDepth > 0;

            $folderRow = [
                'type'         => 'folder',
                'item_name'    => $subdirName,
                'full_path'    => $subdirPath,
                'file_count'   => 0,
                'depth'        => $currentDepth,
                'parent_path'  => $parentPath,
                'pre_expanded' => $willExpand,
            ];
            $rows[] = $folderRow;

            if ($willExpand) {
                $childRows = $this->buildTreeFromFlatDescendants(
                    $allFiles,      // the full list, which each level filters by path
                    $subdirPath,
                    $currentDepth + 1,
                    $remainingDepth - 1,
                );
                foreach ($childRows as $childRow) {
                    $rows[] = $childRow;
                }
            }
        }

        // Direct files come after all subfolder groups (pre-order convention)
        foreach ($directFiles as $fileRow) {
            $rows[] = $fileRow;
        }

        return $rows;
    }

    /**
     * Cheap non-recursive scandir() of a directory to produce placeholder rows
     * in the same shape TreeRepository::fetchChildren() returns. Used when the
     * user path-jumps to a directory not yet scanned into the database. The UI shows
     * immediate structure while the row publisher emits file.updated events that swap each
     * placeholder for the real row.
     *
     * @return array<int, array<string, mixed>>
     */
    public function buildPlaceholderTreeRows(string $folderPath, int $depth): array
    {
        $folderPath = rtrim($folderPath, '/\\');
        // A share is asked from a child, so a silent one gives no rows at once.
        $entries = $folderPath === '' ? false : $this->rootGuard->listFolder($folderPath);
        if (!is_array($entries)) {
            return [];
        }
        $stats = $this->rootGuard->ask(array_map(static fn(string $entry): array => [DiskOps::STAT, $folderPath . DIRECTORY_SEPARATOR . $entry], $entries));

        $rows = [];
        foreach ($entries as $position => $entry) {
            $full = $folderPath . DIRECTORY_SEPARATOR . $entry;
            $stat = $stats[$position] ?? false;
            $isDir = is_array($stat) && ($stat['type'] ?? null) === 'dir';

            $base = [
                'depth'          => $depth,
                'parent_path'    => $folderPath,
                'full_path'      => PathNormalizer::toUnix($full),
                'item_name'      => $entry,
                'is_placeholder' => true,
            ];

            if ($isDir) {
                $rows[] = array_merge($base, [
                    'type'       => 'folder',
                    'file_count' => 0,
                ]);
                continue;
            }

            $size = is_array($stat) ? ($stat['size'] ?? 0) : 0;
            $mtime = is_array($stat) ? ($stat['mtime'] ?? 0) : 0;
            $ext = '';
            $dot = strrpos($entry, '.');
            if ($dot !== false && $dot > 0 && $dot < strlen($entry) - 1) {
                $ext = strtolower(substr($entry, $dot + 1));
            }

            $rows[] = array_merge($base, [
                'type'            => 'file',
                'file_count'      => 1,
                'id'              => 0,
                'media_title_id'  => 0,
                'filename'        => $entry,
                'file_path'       => PathNormalizer::toUnix($full),
                'file_extension'  => $ext,
                'file_size'       => is_int($size) ? $size : 0,
                'file_mtime'      => is_int($mtime) ? $mtime : 0,
                'container'       => '',
                'video_codec'     => '',
                'resolution'      => '',
                'duration'        => 0,
                'created_at'      => '',
                'library_id'      => 0,
                'title'           => '',
                'basepath'        => $folderPath,
                'group_label'     => '',
                'media_type'      => 'other',
                'exists'          => true,
                'stale'           => false,
            ]);
        }

        // Sort: folders first (alpha), then files (alpha), matching the SQL
        // ordering used by TreeRepository::fetchChildren.
        usort($rows, static function (array $a, array $b): int {
            $ta = (string) ($a['type'] ?? '');
            $tb = (string) ($b['type'] ?? '');
            if ($ta !== $tb) {
                return $ta === 'folder' ? -1 : 1;
            }
            return strcasecmp((string) ($a['item_name'] ?? ''), (string) ($b['item_name'] ?? ''));
        });

        return $rows;
    }
}
