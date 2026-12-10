<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\UntrackedFileCounter;
use App\Web\Http\Request;

/**
 * Resolves the exact tracked files a selection covers, and which of them the table's filters show.
 *
 * The Delete dialog's Files mode acts on the files the table shows, and its Folders mode on every
 * file, so the answer carries both with a hash of each, and every file's path for the fold that
 * names them.
 *
 * @phpstan-type Resolution array{all: array{ids: list<int>, count: int, hash: string}, shown: array{ids: list<int>, count: int, hash: string}, hidden: array{count: int, paths: list<string>}, untracked: array{checked: bool, count: int, complete: bool}, paths: list<string>, shownPaths: list<string>, entries: list<array{id: int, path: string, hidden: bool}>}
 */
final class SelectionTrashResolver
{
    public function __construct(
        private readonly MediaTableService $browserService,
        private readonly MediaFileScopeRepository $scopeRepository,
        private readonly UntrackedFileCounter $untrackedCounter,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The files among `$fileIds` and under `$folders` that the table's filters show, as a set of
     * ids. The Delete dialog asks it once for every file it lists and passes the answer to each
     * {@see self::resolve()}, because each question reads the filter again.
     *
     * @param list<int> $fileIds
     * @param list<string> $folders
     * @return Result<array<int, true>>
     */
    public function shown(Request $request, array $fileIds, array $folders): Result
    {
        $shownResult = $this->browserService->fetchSelectionIds($request, $fileIds, $folders);
        if ($shownResult->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($shownResult))->withCause($shownResult);
        }

        return Result::successWithArray(array_fill_keys($shownResult->getValue(), true));
    }

    /**
     * The live files of the selection by id, each with its path, the files named first and then
     * the files under the folders.
     *
     * @param list<int> $fileIds
     * @param list<string> $folders
     * @return Result<array<int, string>>
     */
    public function liveFiles(array $fileIds, array $folders): Result
    {
        /** @var array<int, string> $pathOf */
        $pathOf = [];
        $collect = static function (int $id, string $path) use (&$pathOf): bool {
            if ($id >= 1) {
                $pathOf[$id] ??= $path;
            }
            return true;
        };

        if (!$this->scopeRepository->streamLiveFilesByIds($fileIds, $collect)
            || !$this->scopeRepository->streamLiveFilesByFolderPaths($folders, $collect)) {
            return Result::databaseFailure(PathActionPlanBuilder::DATABASE_SILENT)->withFailureReason(MessageAudience::Reader);
        }

        return Result::successWithArray($pathOf);
    }

    /**
     * A preview carries hashes and counts, and the ids stay on the server side.
     *
     * `paths` holds one file per directory the selection touches, which is what the trash
     * task rescans afterwards and what the media manager option is judged against, and
     * `shownPaths` the same for the files the table shows. `entries` is every file with its id and whether
     * the filters hide it, and `hidden.paths` the paths of the hidden ones. `$shown` is the answer
     * of {@see self::shown()} for a set of files that holds this selection, and without it the
     * filters are asked about this selection alone.
     *
     * @param list<int> $fileIds
     * @param list<string> $folders
     * @param array<int, true>|null $shown
     * @return Result<Resolution>
     */
    public function resolve(Request $request, array $fileIds, array $folders, bool $includeUntracked = true, ?array $shown = null): Result
    {
        if ($shown === null) {
            $shownResult = $this->shown($request, $fileIds, $folders);
            if ($shownResult->isFailure()) {
                return $shownResult;
            }
            $shown = $shownResult->getValue();
        }
        $matches = $shown;

        $liveResult = $this->liveFiles($fileIds, $folders);
        if ($liveResult->isFailure()) {
            return $liveResult;
        }
        /** @var array<int, string> $pathOf */
        $pathOf = $liveResult->getValue();

        $allIds = array_keys($pathOf);
        $shownIds = [];
        $hiddenPaths = [];
        $entries = [];
        /** @var array<string, string> $pathPerDirectory */
        $pathPerDirectory = [];
        /** @var array<string, string> $shownPerDirectory */
        $shownPerDirectory = [];
        foreach ($pathOf as $id => $path) {
            $shown = isset($matches[$id]);
            $entries[] = ['id' => $id, 'path' => $path, 'hidden' => !$shown];
            $pathPerDirectory[dirname($path)] ??= $path;
            if ($shown) {
                $shownIds[] = $id;
                $shownPerDirectory[dirname($path)] ??= $path;
            } else {
                $hiddenPaths[] = $path;
            }
        }

        $untracked = ['checked' => false, 'count' => 0, 'complete' => false];
        if ($includeUntracked) {
            $untrackedResult = $this->untrackedCounter->count($folders);
            if ($untrackedResult->isFailure()) {
                $untrackedResult->log($this->resultHandler, __METHOD__);
            } else {
                $untracked = $untrackedResult->getValue();
            }
        }

        return Result::successWithArray([
            'all' => ['ids' => $allIds, 'count' => count($allIds), 'hash' => SelectionHash::ofIds($allIds)],
            'shown' => ['ids' => $shownIds, 'count' => count($shownIds), 'hash' => SelectionHash::ofIds($shownIds)],
            'hidden' => ['count' => count($hiddenPaths), 'paths' => $hiddenPaths],
            'untracked' => $untracked,
            'paths' => array_values($pathPerDirectory),
            'shownPaths' => array_values($shownPerDirectory),
            'entries' => $entries,
        ]);
    }

}
