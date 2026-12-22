<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\FileExtension;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\PathGuard;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\MediaTable\Presets\AdditionalFiles;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\MediaGridRows;
use App\Web\Repositories\TreeRepository;
use App\Web\Services\FileIconService;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaTableService;
use App\Web\Services\MediaTreeService;
use App\Web\Services\StyleEvaluator;
use App\Web\Services\TreeExpansionPlan;

/**
 * The tree view's folder expansion: lists the children of a folder as the canvas grid's rows
 * when a folder opens in the tree view.
 *
 * {@see MediaTableController} keeps the table page, its selection endpoints and the tree's
 * root rows, which MediaTreeService builds.
 */
class MediaTreeController
{
    public function __construct(
        private readonly MediaTableService     $mediaTableService,
        private readonly TreeRepository          $treeRepository,
        private readonly MediaFilterRuleResolver $mediaFilterRuleResolver,
        private readonly LibraryRepository       $libraryRepository,
        private readonly MediaTreeService        $mediaTreeService,
        private readonly FileIconService         $fileIconService,
        private readonly ResultHandler           $resultHandler,
        private readonly LoggerInterface          $logger,
        private readonly UnreachableRootGuard     $rootGuard,
        private readonly Config                   $config,
        private readonly MediaGridRows            $gridRows,
        private readonly DateFormatterFactory     $dateFormatterFactory,
    ) {}

    /**
     * GET /ui/media/tree/rows, the children of a folder as the canvas grid's rows, for the
     * tree view.
     */
    public function treeRows(Request $request): Response
    {
        $listing = $this->listChildren($request);
        if (isset($listing['error'])) {
            $this->logger->log($listing['status'] >= 500 ? LogLevel::Warning : LogLevel::Notice, 'Tree rows were not listed: ' . $listing['error'], LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => $listing['error']], $listing['status']);
        }

        return Response::json(['ok' => true, 'data' => $this->gridData($request, $listing)]);
    }

    /**
     * GET /ui/media/tree/expand, one part of a folder and everything under it as the tree's
     * rows: Expand All. Every folder below arrives open, its folders before its files, as far as
     * the Expand All Row Limit or the fewer rows `room` names. A folder that does not fit opens
     * as far as its rows fit, and `stopped` then says how many rows everything takes.
     *
     * The rows come in parts of at most TreeExpansionPlan::PART_ROWS, which `part` counts from
     * 0, so a higher limit never makes one request hold more. Each answer names how many parts
     * there are, and the browser asks for the next one until it has them all.
     */
    public function treeExpand(Request $request): Response
    {
        $expansion = $this->expandChildren($request);
        if (isset($expansion['error'])) {
            $this->logger->log($expansion['status'] >= 500 ? LogLevel::Warning : LogLevel::Notice, 'Tree rows were not expanded: ' . $expansion['error'], LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => $expansion['error']], $expansion['status']);
        }

        return Response::json(['ok' => true, 'data' => $this->gridData($request, $expansion) + [
            'stopped' => $expansion['stopped'],
            'stopped_at_large_folder' => $expansion['stoppedAtLargeFolder'],
            'rows_total' => $expansion['rowsTotal'],
            'rows_planned' => $expansion['rowsPlanned'],
            'limit' => $expansion['limit'],
            'limit_highest' => $expansion['limit'] >= max(SettingsRegistry::TREE_EXPAND_ALL_ROW_LIMITS),
            'part' => $expansion['part'],
            'parts' => $expansion['parts'],
        ]]);
    }

    /**
     * A listing's rows as the canvas grid's rows, with the columns they fill.
     *
     * @param array{rows: list<array<string, mixed>>, context: array<string, mixed>, fileData: array<string, mixed>, visibleColumnKeys: string[], visibleColumnConfigs: list<array<string, mixed>>, additionalFiles: AdditionalFiles} $listing
     * @return array{column_keys: list<string>, rows: list<array<string, mixed>>}
     */
    private function gridData(Request $request, array $listing): array
    {
        $fileData = $listing['fileData'];
        $payload = [
            'column_metadata' => $listing['context']['column_metadata'] ?? [],
            'visible_column_keys' => $fileData['visible_column_keys'] ?? $listing['visibleColumnKeys'],
            'visible_column_configs' => $fileData['visible_column_configs'] ?? $listing['visibleColumnConfigs'],
            'style_evaluator' => $fileData['style_evaluator'] ?? null,
        ];
        $libraryPaths = $this->libraryRepository->listPathStrings(null)->log($this->resultHandler, __METHOD__);
        $paths = [];
        foreach ($libraryPaths->isSuccess() ? $libraryPaths->getValue() : [] as $libraryPath) {
            $paths[] = Cast::toString($libraryPath);
        }

        return [
            'column_keys' => $this->gridRows->columns($payload)['keys'],
            'rows' => $this->gridRows->treeRows(
                $listing['rows'],
                $payload,
                $this->fileIconService->buildExtensionMap(),
                $this->dateFormatterFactory->forBrowser((string) $request->getHeader('Accept-Language', '')),
                $paths,
                $listing['additionalFiles'],
            ),
        ];
    }

    /**
     * One part of a folder and what opens under it within the room, as tree rows. The plan comes
     * from one structure query and a count of the folder's own files, and the part's files from
     * at most two more queries: the folder's own files when the part ends with them, and the
     * files of the other open folders the part holds.
     *
     * @return array{status: int, error: string}|array{rows: list<array<string, mixed>>, context: array<string, mixed>, fileData: array<string, mixed>, visibleColumnKeys: string[], visibleColumnConfigs: list<array<string, mixed>>, additionalFiles: AdditionalFiles, stopped: bool, stoppedAtLargeFolder: bool, rowsTotal: int, rowsPlanned: int, limit: int, part: int, parts: int}
     */
    private function expandChildren(Request $request): array
    {
        $scope = $this->scope($request);
        if (isset($scope['error'])) {
            return $scope;
        }
        [
            'path' => $path, 'depth' => $depth, 'libraryIds' => $libraryIds, 'context' => $context,
            'visibleColumnKeys' => $visibleColumnKeys, 'visibleColumnConfigs' => $visibleColumnConfigs,
            'filterRules' => $filterRules, 'additionalFiles' => $additionalFiles, 'sort' => $sort, 'dir' => $dir,
            'styleEvaluator' => $styleEvaluator,
        ] = $scope;
        $limit = SettingsRegistry::treeExpandAllRows($this->config->settingInt('ui.tree_expand_all_rows'));
        $room = max(1, min($limit, $request->getIntQuery('room', $limit)));
        $partIndex = max(0, $request->getIntQuery('part', 0));
        $root = rtrim($path, '/');

        $structure = $this->treeRepository->fetchFolderStructure($path, $libraryIds, $filterRules, $additionalFiles)
            ->log($this->resultHandler, __METHOD__);
        $rootCount = $this->mediaTableService->countDirectChildren($path, $libraryIds, $filterRules, $additionalFiles)
            ->log($this->resultHandler, __METHOD__);
        if ($structure->isFailure() || $rootCount->isFailure()) {
            return self::failure(500, 'Failed to load folder contents.');
        }
        $plan = new TreeExpansionPlan($root, $rootCount->getValue(), $structure->getValue(), $this->config->settingBool('ui.table_natural_sort'), $room);
        $parts = $plan->parts();
        $entries = $parts[$partIndex] ?? [];

        $fileData = [
            'rows' => [],
            'visible_column_keys' => $visibleColumnKeys,
            'visible_column_configs' => $visibleColumnConfigs,
            'style_evaluator' => $styleEvaluator,
        ];
        $filesByFolder = [];
        $folders = [];
        $folderFiles = 0;
        foreach ($entries as $entry) {
            if ($entry['kind'] !== 'files') {
                continue;
            }
            if ($entry['path'] !== $root) {
                $folders[] = $entry['path'];
                $folderFiles += $plan->filesOf($entry['path']);
                continue;
            }
            $rootResult = $this->mediaTableService->fetchDirectChildren(
                $path,
                $libraryIds,
                $visibleColumnKeys,
                $visibleColumnConfigs,
                $filterRules,
                $sort,
                $dir,
                $styleEvaluator,
                $additionalFiles,
            )->log($this->resultHandler, __METHOD__);
            if ($rootResult->isFailure()) {
                return self::failure(500, 'Failed to load folder contents.');
            }
            /** @var array{rows: list<array<string, mixed>>, visible_column_keys: string[], visible_column_configs: list<array<string, mixed>>, style_evaluator: StyleEvaluator} $fileData */
            $fileData = $rootResult->getValue();
            $filesByFolder[$root] = $fileData['rows'];
        }
        if ($folders !== []) {
            // When one part holds every folder below, they read as one range of paths, which
            // holds the expanding folder's own files too, so the rows stop at every planned
            // file and those of the expanding folder are left out.
            $whole = count($parts) === 1 && !$plan->stopped();
            $filesResult = $this->mediaTableService->fetchFilesIn(
                $path,
                $whole ? null : $folders,
                $whole ? $plan->plannedFiles() : $folderFiles,
                $libraryIds,
                $visibleColumnKeys,
                $visibleColumnConfigs,
                $filterRules,
                $sort,
                $dir,
                $styleEvaluator,
                $additionalFiles,
            )->log($this->resultHandler, __METHOD__);
            if ($filesResult->isFailure()) {
                return self::failure(500, 'Failed to load folder contents.');
            }
            foreach ($filesResult->getValue()['rows'] as $fileRow) {
                $folder = self::folderOf($fileRow);
                if ($folder !== $root) {
                    $filesByFolder[$folder][] = $fileRow;
                }
            }
        }

        $rows = [];
        foreach ($entries as $entry) {
            if ($entry['kind'] === 'folder') {
                $rows[] = [
                    'type'         => 'folder',
                    'item_name'    => $entry['name'],
                    'full_path'    => $entry['path'],
                    'depth'        => $depth + $entry['level'] - 1,
                    'parent_path'  => $entry['parent'],
                    'pre_expanded' => $entry['open'],
                ];
                continue;
            }
            foreach ($filesByFolder[$entry['path']] ?? [] as $fileRow) {
                $fileRow['type'] = 'file';
                $fileRow['depth'] = $depth + $entry['level'] - 1;
                $fileRow['parent_path'] = $entry['path'];
                $rows[] = $fileRow;
            }
        }
        if ($rows === [] && $partIndex === 0) {
            $rows = $this->mediaTreeService->emptyFolderRows($path, $depth, $filterRules !== []);
        }

        return [
            'rows' => $rows,
            'context' => $context,
            'fileData' => $fileData,
            'visibleColumnKeys' => $visibleColumnKeys,
            'visibleColumnConfigs' => $visibleColumnConfigs,
            'additionalFiles' => $additionalFiles,
            'stopped' => $plan->stopped(),
            'stoppedAtLargeFolder' => $plan->stoppedAtLargeFolder(),
            'rowsTotal' => $plan->totalRows(),
            'rowsPlanned' => $plan->plannedRows(),
            'limit' => $limit,
            'part' => $partIndex,
            'parts' => count($parts),
        ];
    }

    /**
     * The folder a file row sits in, as the database's directory column reads it: its path
     * without its name and the separator before it.
     *
     * @param array<string, mixed> $fileRow
     */
    private static function folderOf(array $fileRow): string
    {
        $path = Cast::toString($fileRow['file_path'] ?? '');
        $name = Cast::toString($fileRow['filename'] ?? '');

        return $name !== '' && str_ends_with($path, $name) ? substr($path, 0, max(0, strlen($path) - strlen($name) - 1)) : dirname($path);
    }

    /**
     * The children of the folder a tree request names: its subfolders, then its files, a
     * placeholder listing from disk for a folder not yet scanned, or a message when the
     * filter leaves nothing. A request the tree cannot answer gets its status and error.
     *
     * @return array{status: int, error: string}|array{rows: list<array<string, mixed>>, context: array<string, mixed>, fileData: array<string, mixed>, visibleColumnKeys: string[], visibleColumnConfigs: list<array<string, mixed>>, libId: int, presetId: string, additionalFiles: AdditionalFiles, sort: string, dir: string}
     */
    private function listChildren(Request $request): array
    {
        $scope = $this->scope($request);
        if (isset($scope['error'])) {
            return $scope;
        }
        [
            'path' => $path, 'depth' => $depth, 'libId' => $libId, 'presetId' => $presetId, 'libraryIds' => $libraryIds,
            'context' => $context, 'visibleColumnKeys' => $visibleColumnKeys, 'visibleColumnConfigs' => $visibleColumnConfigs,
            'filterRules' => $filterRules, 'additionalFiles' => $additionalFiles, 'sort' => $sort, 'dir' => $dir,
            'styleEvaluator' => $styleEvaluator,
        ] = $scope;

        // Folder rows
        $naturalSort = $this->config->settingBool('ui.table_natural_sort');
        $folderResult = $this->treeRepository->fetchSubfolders($path, $libraryIds, $depth, $filterRules, $naturalSort, $additionalFiles)
            ->log($this->resultHandler, __METHOD__);
        if ($folderResult->isFailure()) {
            return self::failure(500, 'Failed to load folder contents.');
        }
        /** @var list<array<string, mixed>> $folderRows */
        $folderRows = $folderResult->getValue();

        $fileResult = $this->mediaTableService->fetchDirectChildren(
            $path,
            $libraryIds,
            $visibleColumnKeys,
            $visibleColumnConfigs,
            $filterRules,
            $sort,
            $dir,
            $styleEvaluator,
            $additionalFiles,
        )->log($this->resultHandler, __METHOD__);
        if ($fileResult->isFailure()) {
            return self::failure(500, 'Failed to load folder contents.');
        }
        /** @var array{rows: list<array<string, mixed>>, visible_column_keys: string[], visible_column_configs: list<array<string, mixed>>, style_evaluator: \App\Web\Services\StyleEvaluator} $fileData */
        $fileData = $fileResult->getValue();
        $fileRows = $fileData['rows'] ?? [];

        // Annotate file rows with tree metadata. A listing asks the disk nothing about its
        // files, and Check Files on Disk asks about the rows in view once scrolling rests.
        $parentPath = rtrim($path, '/');
        foreach ($fileRows as &$fileRow) {
            $fileRow['type'] = 'file';
            $fileRow['depth'] = $depth;
            $fileRow['parent_path'] = $parentPath;
        }
        unset($fileRow);

        // Merge: folders first, then files
        $treeRows = array_merge($folderRows, $fileRows);

        // An empty listing shows the folder's entries on disk, or says the filter left none.
        if ($treeRows === []) {
            $treeRows = $this->mediaTreeService->emptyFolderRows($path, $depth, $filterRules !== []);
        }

        return [
            'rows' => array_values($treeRows),
            'context' => $context,
            'fileData' => $fileData,
            'visibleColumnKeys' => $visibleColumnKeys,
            'visibleColumnConfigs' => $visibleColumnConfigs,
            'libId' => $libId,
            'presetId' => $presetId,
            'additionalFiles' => $additionalFiles,
            'sort' => $sort,
            'dir' => $dir,
        ];
    }

    /**
     * What a tree request names and may see: the folder, its depth, the columns, and the filter.
     * A request the tree cannot answer gets its status and error, before the disk or the
     * database is asked anything about a path outside every library.
     *
     * @return array{status: int, error: string}|array{path: string, depth: int, libId: int, presetId: string, libraryIds: int[]|null, context: array<string, mixed>, visibleColumnKeys: string[], visibleColumnConfigs: list<array<string, mixed>>, filterRules: array<int, array<string, mixed>>, additionalFiles: AdditionalFiles, sort: string, dir: string, styleEvaluator: StyleEvaluator|null}
     */
    private function scope(Request $request): array
    {
        $path = MediaGridRows::listedPath(trim($request->getStringQuery('path', '')));
        $depth = max($request->getIntQuery('depth', 2), 1);
        $libId = $request->getIntQuery('library_id', 0);
        $presetId = trim($request->getStringQuery('column_preset_id', ''));

        if ($path === '') {
            return self::failure(422, 'No folder was named.');
        }

        // Path-scope guard, before the disk is asked anything, so a request never makes the
        // server reach a path, or a share on another computer, outside every library. A file
        // inside a library passes as its own path, and its folder passes again below.
        $guardPathsResult = $this->libraryRepository->listPathStrings(null);
        $guardPaths = $guardPathsResult->isSuccess() ? $guardPathsResult->getValue() : [];
        if (!PathGuard::isAllowed($path, $guardPaths)) {
            return self::failure(403, 'The folder is outside every library.');
        }

        // If the path is a file, strip the filename and navigate to the parent dir.
        //
        // Through the guard, because each call is its own timeout when the share is down.
        // PHP caches only a successful stat, so the is_file(), is_dir() and file_exists()
        // trio this replaced blocked three times over. Measured 2026-09-16 on Windows,
        // 22.7 s per call for a UNC host that does not resolve.
        clearstatcache(true, $path);
        $pathIsFile = $this->rootGuard->fileExists($path);
        $this->logger->debug(sprintf(
            'path=%s len=%s is_file=%s',
            LogText::path($path),
            CountFormatter::format(strlen($path)),
            $pathIsFile === null ? 'not checked' : ($pathIsFile ? 'true' : 'false'),
        ), LogCategory::forClass(self::class));
        if ($pathIsFile === true) {
            $path = dirname($path);
        } elseif (
            $pathIsFile === false
            && FileExtension::of($path) !== ''
            // A release-named folder carries an extension too, so this is what tells
            // `Show.S01E01.1080p` from a file. It runs only for a path that is not a file
            // and does carry one, and a root the guard skipped keeps the path as asked.
            && $this->rootGuard->directoryExists($path) === false
            // A missing folder answers false to both probes, and a dot in its name, as in
            // `Mr. Robot (2015)`, reads as an extension. Only the index tells it from a
            // missing file, whose parent is what the tree expands.
            && !$this->isIndexedFolder($path)
        ) {
            $path = dirname($path);
        }

        // The folder a file named resolves to is checked again, as a root itself is no file.
        if (!PathGuard::isAllowed($path, $guardPaths)) {
            return self::failure(403, 'The folder is outside every library.');
        }

        // Resolve column context for rendering file rows
        $contextResult = $this->mediaTableService->resolveContextForRequest($request)
            ->log($this->resultHandler, __METHOD__);
        if ($contextResult->isFailure()) {
            return self::failure(500, 'Failed to resolve context.');
        }
        $context = $contextResult->getValue();
        /** @var array<string, mixed> $context */
        /** @var string[] $visibleColumnKeys */
        $visibleColumnKeys = (array) ($context['visible_column_keys'] ?? []);

        // Resolve filter rules from the active filter preset
        $librariesResult = $this->libraryRepository->listLibraries()->log($this->resultHandler, __METHOD__);
        $libraries = $librariesResult->isSuccess() ? $librariesResult->getValue() : [];
        /** @var array<int, array<string, mixed>> $libraries */
        $filterResolution = $this->mediaFilterRuleResolver->resolveFilterRulesWithErrorsFromContext($context, $libraries);
        if ($filterResolution['errors'] !== []) {
            $message = 'Filter could not be applied. ' . implode(' ', $filterResolution['errors']);
            return self::failure(422, $message);
        }
        $filterRules = $filterResolution['rules'];

        $libraryIds = $libId > 0 ? [$libId] : null;
        $additionalFiles = AdditionalFiles::fromRequestValue($request->getStringQuery('additional_files', ''));

        // The files follow the header's sort, as every folder of the tree does.
        $sort = \App\MediaTable\Fields\MediaTableMetadata::normalizeSortKey(
            $request->getStringQuery('sort', 'created_at'),
        );
        $dir = strtolower($request->getStringQuery('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $styleEvaluator = $context['style_evaluator'] ?? null;
        $visibleColumnConfigs = [];
        $rawVisibleColumnConfigs = $context['visible_column_configs'] ?? [];
        if (is_array($rawVisibleColumnConfigs)) {
            foreach ($rawVisibleColumnConfigs as $config) {
                if (is_array($config)) {
                    $typedConfig = [];
                    foreach ($config as $key => $value) {
                        if (is_string($key)) {
                            $typedConfig[$key] = $value;
                        }
                    }
                    $visibleColumnConfigs[] = $typedConfig;
                }
            }
        }

        return [
            'path' => $path,
            'depth' => $depth,
            'libId' => $libId,
            'presetId' => $presetId,
            'libraryIds' => $libraryIds,
            'context' => $context,
            'visibleColumnKeys' => $visibleColumnKeys,
            'visibleColumnConfigs' => $visibleColumnConfigs,
            'filterRules' => $filterRules,
            'additionalFiles' => $additionalFiles,
            'sort' => $sort,
            'dir' => $dir,
            'styleEvaluator' => $styleEvaluator instanceof StyleEvaluator ? $styleEvaluator : null,
        ];
    }

    /**
     * A failed listing, which the rows route answers as its error.
     *
     * @return array{status: int, error: string}
     */
    private static function failure(int $status, string $message): array
    {
        return ['status' => $status, 'error' => $message];
    }

    /**
     * Whether the tree holds a folder at this path. A failed read answers false, which keeps
     * the path reading as a file, as it did before the lookup.
     */
    private function isIndexedFolder(string $path): bool
    {
        $folderResult = $this->treeRepository->isIndexedFolder($path)
            ->log($this->resultHandler, __METHOD__);

        return $folderResult->isSuccess() && $folderResult->getValue();
    }
}
