<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\NaturalCollation;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\RowCast;
use App\MediaTable\Presets\AdditionalFiles;
use App\Web\Models\MediaQueryState;
use App\Web\Query\AdditionalFilesMaterializer;
use App\Web\Query\FolderGroupQueryBuilder;

/**
 * Provides directory-tree data from media_files.directory, a generated column computed
 * from file_path and filename. See CurrentSchema::createMediaFilesIndexes(). Subfolder
 * listing goes through {@see FolderGroupQueryBuilder::buildSubfolderStructureQuery()}, which
 * uses the idx_media_files_sort_group_file_extension index for O(log n + k) seeks.
 */
class TreeRepository
{
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        MainDatabase        $mainDatabase,
        SqliteRunnerFactory    $sqliteRunnerFactory,
        private readonly FolderGroupQueryBuilder $folderGroupQueryBuilder,
        private readonly LoggerInterface        $logger,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
        );
    }

    /**
     * Fetch immediate subfolders for a given folder path.
     *
     * Delegates SQL to FolderGroupQueryBuilder::buildSubfolderStructureQuery, which
     * uses the idx_media_files_sort_group_file_extension index for an O(log n + k) range
     * seek. The query returns directories at every depth. Each matching directory maps
     * to its immediate child, which appears once.
     *
     * It returns folder rows only. File children come separately from
     * MediaTableService::fetchDirectChildren(), through the shared pipeline.
     *
     * @param string $folderPath The parent directory path.
     * @param int[]|null $libraryIds Optional library filter.
     * @param int $depth Depth value to embed in each returned row.
     * @param array<int, array<string, mixed>> $filterRules Filter preset rules to apply.
     * @param bool $naturalSort Orders the folders by {@see NaturalCollation}, as the files beside them.
     * @param AdditionalFiles $additionalFiles The files shown around the filter's matches. Whole
     *        title lists every folder holding a file of a matched title. Whole folder lists
     *        the folders Matching files lists, because a folder is shown exactly when it
     *        holds a match.
     *
     * @return Result<list<array>>
     */
    public function fetchSubfolders(
        string $folderPath,
        ?array $libraryIds = null,
        int $depth = 2,
        array $filterRules = [],
        bool $naturalSort = false,
        AdditionalFiles $additionalFiles = AdditionalFiles::MatchingFiles,
    ): Result {
        $this->logger->debug('fetchSubfolders: path=' . LogText::path($folderPath) . ' depth=' . $depth, LogCategory::forClass(self::class));

        $startedAt = $this->monotonicClock->now();
        $prefix = rtrim($folderPath, '/') . '/';
        $parentPath = rtrim($folderPath, '/');
        $prefixLen = strlen($prefix);

        $fetchResult = $this->fetchFolderStructure($folderPath, $libraryIds, $filterRules, $additionalFiles);
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $rows = [];
        $seenPaths = [];
        foreach ($fetchResult->getValue() as $row) {
            $groupLabel = $row['directory'];
            $relative = substr($groupLabel, $prefixLen);
            $itemName = explode('/', $relative, 2)[0];
            if ($itemName === '') {
                continue;
            }

            $fullPath = $parentPath . '/' . $itemName;
            if (isset($seenPaths[$fullPath])) {
                continue;
            }
            $seenPaths[$fullPath] = true;
            $rows[] = [
                'type'        => 'folder',
                'item_name'   => $itemName,
                'full_path'   => $fullPath,
                'depth'       => $depth,
                'parent_path' => $parentPath,
            ];
        }

        if ($naturalSort) {
            usort($rows, static fn(array $a, array $b): int => NaturalCollation::compare($a['item_name'], $b['item_name']));
        }

        $durationMs = ($this->monotonicClock->now() - $startedAt) * 1000;
        $this->logger->debug(sprintf(
            'Subfolders loaded in %.2fms (folders=%s depth=%d path=%s).',
            $durationMs,
            CountFormatter::format(count($rows)),
            $depth,
            LogText::path($folderPath),
        ), LogCategory::forClass(self::class));

        return Result::successWithArray($rows, 'Subfolders loaded for ' . LogText::path($folderPath), LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every folder below a path that holds a file the filter shows, with how many it holds
     * directly, in the order the tree lists folders: by path, ignoring case.
     *
     * A folder that holds only folders is not listed, and its path is a prefix of a listed one.
     * {@see self::fetchSubfolders()} reads the same rows for one level, and a tree's Expand All
     * reads them for every level at once.
     *
     * @param int[]|null $libraryIds
     * @param array<int, array<string, mixed>> $filterRules
     * @return Result<list<array{directory: string, count: int}>>
     */
    public function fetchFolderStructure(
        string $folderPath,
        ?array $libraryIds,
        array $filterRules,
        AdditionalFiles $additionalFiles,
    ): Result {
        $contextState = null;
        if ($additionalFiles === AdditionalFiles::WholeTitle && $filterRules !== []) {
            $scope = MediaQueryState::forFilterRules($filterRules);
            $scope->path = rtrim($folderPath, '/') . '/';
            $scope->activeLibraryIds = $libraryIds ?? [];
            $scope->additionalFiles = $additionalFiles;
            $scope->pathIsTreeExpansion = true;
            $contextState = AdditionalFilesMaterializer::inlineState($scope);
        }
        $query = $this->folderGroupQueryBuilder->buildSubfolderStructureQuery(
            $folderPath,
            $libraryIds,
            $contextState === null ? $filterRules : [],
            $contextState,
        );
        $fetchResult = $this->sqliteStatementRunner->fetchAll($query->sql, $query->bindings, 'fetchFolderStructure', LogCategory::forClass(self::class));
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $folders = [];
        foreach ($fetchResult->getValue() as $row) {
            $folders[] = ['directory' => RowCast::string($row['group_label'] ?? ''), 'count' => RowCast::int($row['cnt'] ?? 0)];
        }

        return Result::successWithArray($folders, 'Folder structure loaded for ' . LogText::path($folderPath), LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the tree holds a folder at this path, from the rows {@see self::fetchSubfolders()}
     * draws folders from. It tells a missing folder from a missing file, which disk cannot.
     *
     * @return Result<bool>
     */
    public function isIndexedFolder(string $folderPath): Result
    {
        $query = $this->folderGroupQueryBuilder->buildIndexedFolderQuery($folderPath);
        $countResult = $this->sqliteStatementRunner->fetchScalarInt($query->sql, $query->bindings, 'isIndexedFolder', LogCategory::forClass(self::class));
        if ($countResult->isFailure()) {
            return $countResult;
        }

        return Result::successWithBool($countResult->getValue() === 1, 'Folder lookup for ' . LogText::path($folderPath), LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
    }
}
