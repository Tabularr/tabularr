<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Library\Files\MediaFileScopeRepository;
use App\Web\Http\Request;

/**
 * Which checked folders of the Media Table stand for the whole folder, and which stand for the
 * files of it the table shows.
 *
 * A checked folder stands for every file it holds only while the table shows every one of them.
 * While a filter, a search, or a run's results hide some of a folder's files, checking the folder
 * checks the files it shows and no more, so the folder reads as partly checked and every action
 * on the selection takes those files. The browser asks this as a folder is checked, and every
 * action on rows asks it again before it names a folder, so no action reaches a file the table
 * hides through a folder.
 *
 * @phpstan-type Coverage array{narrows: bool, ids: list<int>, folders: list<string>, paths: array<int, string>}
 */
class SelectionFolderCoverage
{
    public function __construct(
        private readonly MediaTableService $tableService,
        private readonly MediaFileScopeRepository $scopeRepository,
    ) {}

    /**
     * The selection as the table shows it. `folders` holds the checked folders the table shows
     * whole, and `ids` the checked files the table shows with the files it shows of every other
     * checked folder, whose paths `paths` holds by id. While nothing narrows the table, every
     * folder stands whole, `narrows` is false, and `ids` is empty.
     *
     * @param list<int> $fileIds
     * @param list<string> $folders
     * @return Result<Coverage>
     */
    public function cover(Request $request, array $fileIds, array $folders): Result
    {
        $shownResult = $this->tableService->fetchTaskSelection($request, $fileIds, $folders);
        if ($shownResult->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($shownResult))->withCause($shownResult);
        }
        $answer = $shownResult->getValue();
        if ($answer['narrows'] !== true || $folders === []) {
            return Result::successWithArray(['narrows' => $answer['narrows'], 'ids' => $answer['ids'], 'folders' => $answer['narrows'] ? [] : array_values($folders), 'paths' => []]);
        }

        $shown = array_fill_keys($answer['ids'], true);
        /** @var array<string, string> $byKey each checked folder by the key its files are matched on */
        $byKey = [];
        foreach ($folders as $folder) {
            $normalized = PathNormalizer::normalize($folder);
            if ($normalized !== '') {
                $byKey[PathNormalizer::onDiskKey($normalized)] = $folder;
            }
        }
        /** @var array<string, true> $partial the folders that hold a file the table hides */
        $partial = [];
        /** @var array<int, list<string>> $holders the checked folders each shown file lies in */
        $holders = [];
        /** @var array<int, string> $pathById */
        $pathById = [];
        $read = $this->scopeRepository->streamLiveFilesByFolderPaths(
            array_values($folders),
            static function (int $id, string $path) use ($byKey, $shown, &$partial, &$holders, &$pathById): bool {
                $within = self::checkedFoldersHolding($path, $byKey);
                if (!isset($shown[$id])) {
                    foreach ($within as $folder) {
                        $partial[$folder] = true;
                    }
                    return true;
                }
                $holders[$id] = $within;
                $pathById[$id] = $path;
                return true;
            },
        );
        if (!$read) {
            return Result::databaseFailure(PathActionPlanBuilder::DATABASE_SILENT)->withFailureReason(MessageAudience::Reader);
        }

        $whole = array_values(array_filter($folders, static fn(string $folder): bool => !isset($partial[$folder])));
        $wholeSet = array_fill_keys($whole, true);
        $ids = [];
        $paths = [];
        foreach ($answer['ids'] as $id) {
            $inWhole = false;
            foreach ($holders[$id] ?? [] as $folder) {
                $inWhole = $inWhole || isset($wholeSet[$folder]);
            }
            if ($inWhole) {
                continue;
            }
            $ids[] = $id;
            if (isset($pathById[$id])) {
                $paths[$id] = $pathById[$id];
            }
        }

        return Result::successWithArray(['narrows' => true, 'ids' => $ids, 'folders' => $whole, 'paths' => $paths]);
    }

    /**
     * The checked folders a file lies in, found by walking up from the file's own folder.
     *
     * @param array<string, string> $byKey
     * @return list<string>
     */
    private static function checkedFoldersHolding(string $path, array $byKey): array
    {
        $holding = [];
        $folder = PathNormalizer::normalize(dirname(PathNormalizer::normalize($path)));
        while ($folder !== '' && $folder !== '.') {
            $key = PathNormalizer::onDiskKey($folder);
            if (isset($byKey[$key])) {
                $holding[] = $byKey[$key];
            }
            $parent = PathNormalizer::normalize(dirname($folder));
            if ($parent === $folder) {
                break;
            }
            $folder = $parent;
        }

        return $holding;
    }
}
