<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\SettingsRegistry;
use App\Core\Files\FileTypeService;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\SystemFolderNames;
use App\Library\Libraries\TitleFolderEvidence;
use App\Library\Libraries\TitleFolderSuggestions;
use App\Library\Libraries\TopLevelFolderRepository;

/**
 * The folders the path dialog's title folder exceptions list shows for one library path.
 *
 * The All view is the union of three sources: the folders on disk directly under the path,
 * the first folder of every live file under it, and the stored exceptions. The Changed view
 * holds the exceptions and the suggested folders. A folder {@see TitleFolderEvidence} places
 * takes that suggestion and its reason, and any other takes what {@see TitleFolderSuggestions}
 * reads from its media. See docs/LIBRARY_SCAN_CONTRACT.md "Title folder exceptions".
 *
 * A listing of a share is cheap and a stat of each entry is not: over SMB, `scandir()` of
 * 4,169 entries took 270 ms and an `is_dir()` of each took 9 s. A name the index already
 * holds as a folder or as a file is therefore never stat'ed, and only a name it has never
 * seen is, up to {@see SettingsRegistry::TITLE_FOLDER_EXCEPTIONS_STAT_LIMIT}. Every probe
 * goes through {@see UnreachableRootGuard}, so a share that is down costs one timeout rather
 * than one per row. A suggested folder holds live indexed media, so the Changed view does not
 * check it on disk.
 */
final readonly class TitleFolderList
{
    public const string VIEW_CHANGED = 'changed';
    public const string VIEW_ALL = 'all';

    public function __construct(
        private TopLevelFolderRepository $topLevelFolders,
        private TitleFolderEvidence      $evidence,
        private UnreachableRootGuard     $rootGuard,
        private ResultHandler            $resultHandler,
    ) {}

    /**
     * One page of the list.
     *
     * @param int $titleDepth the path's Title Folders setting as the dialog holds it
     * @param array<string, int> $exceptions the dialog's working exceptions, folder => depth
     * @return Result<TitleFolderListPage>
     */
    public function page(string $root, int $titleDepth, array $exceptions, string $view, string $search, int $page): Result
    {
        $root = PathNormalizer::normalize($root);
        if ($root === '' || $root === '/') {
            return Result::invalidArgumentFailure('The title folder list needs a library path.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        $rootOnDisk = $this->rootGuard->directoryExists($root);
        $suggestions = $this->suggestions($root, $titleDepth);
        $rows = $view === self::VIEW_ALL
            ? $this->allRows($root, $exceptions, $rootOnDisk)
            : $this->exceptionRows($root, $exceptions, $rootOnDisk, $suggestions);
        $rows = array_map(
            static fn(TitleFolderRow $row): TitleFolderRow => new TitleFolderRow(
                $row->folder,
                $row->titleDepth,
                $row->onDisk,
                $suggestions[PathNormalizer::onDiskKey($row->folder)][1] ?? null,
                $suggestions[PathNormalizer::onDiskKey($row->folder)][2] ?? null,
            ),
            $rows,
        );

        $search = trim($search);
        if ($view === self::VIEW_ALL && $search !== '') {
            $rows = array_values(array_filter(
                $rows,
                static fn(TitleFolderRow $row): bool => mb_stripos($row->folder, $search) !== false,
            ));
        }
        usort($rows, static fn(TitleFolderRow $a, TitleFolderRow $b): int => strnatcasecmp($a->folder, $b->folder));

        $perPage = SettingsRegistry::TITLE_FOLDER_EXCEPTIONS_PAGE_SIZE;
        $total = count($rows);
        $page = min(max(1, $page), max(1, (int) ceil($total / $perPage)));

        return Result::successWithObject(
            new TitleFolderListPage(array_slice($rows, ($page - 1) * $perPage, $perPage), $total, $page, $perPage),
            'Listed ' . CountFormatter::withNoun($total, 'title folder row', 'title folder rows') . ' under ' . $root . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The folders a signal or the index suggests an exception for, keyed by on-disk key. A
     * signal wins over the index for one folder, and either counts only where it differs from
     * the dialog's Title Folders value.
     *
     * A failed read suggests nothing, so the list still shows the exceptions.
     *
     * @return array<string, array{0: string, 1: int, 2: ?string}> key => [folder, depth, reason]
     */
    private function suggestions(string $root, int $titleDepth): array
    {
        $suggestions = [];
        $directories = $this->topLevelFolders->mediaDirectoriesUnder($root)->log($this->resultHandler, __METHOD__);
        if ($directories->isSuccess()) {
            foreach (TitleFolderSuggestions::suggest($directories->getValue(), $titleDepth) as $folder => $depth) {
                $suggestions[PathNormalizer::onDiskKey((string) $folder)] = [(string) $folder, $depth, null];
            }
        }

        foreach ($this->evidence->forPath($root) as $key => $finding) {
            if ($finding->titleDepth + 1 === $titleDepth) {
                unset($suggestions[$key]);
                continue;
            }
            $suggestions[$key] = [$finding->folder, $finding->titleDepth, ucfirst($finding->reason()) . '.'];
        }

        return $suggestions;
    }

    /**
     * The stored exceptions, each checked on disk while the share answers, and the suggested
     * folders.
     *
     * @param array<string, int> $exceptions
     * @param array<string, array{0: string, 1: int, 2: ?string}> $suggestions
     * @return list<TitleFolderRow>
     */
    private function exceptionRows(string $root, array $exceptions, ?bool $rootOnDisk, array $suggestions): array
    {
        $rows = [];
        foreach ($exceptions as $folder => $depth) {
            $folder = (string) $folder;
            $onDisk = $rootOnDisk === true ? $this->rootGuard->directoryExists($root . '/' . $folder) : $rootOnDisk;
            $rows[PathNormalizer::onDiskKey($folder)] = new TitleFolderRow($folder, $depth, $onDisk);
        }
        foreach ($suggestions as $key => [$folder]) {
            $rows[$key] ??= new TitleFolderRow($folder, null, null);
        }

        return array_values($rows);
    }

    /**
     * The union of the disk, the index and the exceptions, one row per folder.
     *
     * @param array<string, int> $exceptions
     * @return list<TitleFolderRow>
     */
    private function allRows(string $root, array $exceptions, ?bool $rootOnDisk): array
    {
        $indexed = $this->topLevelFolders->namesUnder($root)->log($this->resultHandler, __METHOD__);
        $indexedFolders = $indexed->isSuccess() ? $indexed->getValue()['folders'] : [];
        $indexedFiles = $indexed->isSuccess() ? $indexed->getValue()['files'] : [];

        $listed = $rootOnDisk === true ? ($this->rootGuard->listFolder($root) ?? false) : false;
        /** @var array<string, string> $listedNames on-disk key => name */
        $listedNames = [];
        foreach ($listed === false ? [] : $listed as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $listedNames[PathNormalizer::onDiskKey($entry)] = $entry;
            }
        }

        /** @var array<string, TitleFolderRow> $rows */
        $rows = [];
        $add = function (string $folder, ?int $depth) use (&$rows, $listed, $listedNames): void {
            $key = PathNormalizer::onDiskKey($folder);
            if (isset($rows[$key]) || SystemFolderNames::isSystemFolder($folder)) {
                return;
            }
            $onDisk = $listed === false ? null : isset($listedNames[$key]);
            $rows[$key] = new TitleFolderRow($folder, $depth, $onDisk);
        };

        $depthByKey = [];
        foreach ($exceptions as $folder => $depth) {
            $depthByKey[PathNormalizer::onDiskKey((string) $folder)] = $depth;
            $add((string) $folder, $depth);
        }
        foreach ($indexedFolders as $folder) {
            $add($folder, $depthByKey[PathNormalizer::onDiskKey($folder)] ?? null);
        }

        $knownFiles = [];
        foreach ($indexedFiles as $file) {
            $knownFiles[PathNormalizer::onDiskKey($file)] = true;
        }
        $stats = 0;
        foreach ($listedNames as $key => $name) {
            if (isset($rows[$key]) || isset($knownFiles[$key]) || SystemFolderNames::isSystemFolder($name)) {
                continue;
            }
            // A name the index has never seen, such as a folder added since the last scan. A
            // path never scanned has thousands, so past the limit a name with a known file
            // extension is taken for a file and any other for a folder.
            if ($stats < SettingsRegistry::TITLE_FOLDER_EXCEPTIONS_STAT_LIMIT) {
                $stats++;
                if ($this->rootGuard->directoryExists($root . '/' . $name) === true) {
                    $add($name, null);
                }
            } elseif (FileTypeService::getCategory(pathinfo($name, PATHINFO_EXTENSION)) === FileTypeService::CATEGORY_OTHER) {
                $add($name, null);
            }
        }

        return array_values($rows);
    }
}
