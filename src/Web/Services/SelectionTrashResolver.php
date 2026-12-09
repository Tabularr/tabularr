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
     * A preview carries hashes and counts, and the ids stay on the server side.
     *
     * `paths` holds one file per directory the selection touches, which is what the trash
     * task rescans afterwards and what the media manager option is judged against, and
     * `shownPaths` the same for the files the table shows. `entries` is every file with its id and whether
     * the filters hide it, and `hidden.paths` the paths of the hidden ones.
     *
     * @param list<int> $fileIds
     * @param list<string> $folders
     * @return Result<Resolution>
     */
    public function resolve(Request $request, array $fileIds, array $folders, bool $includeUntracked = true): Result
    {
        $shownResult = $this->browserService->fetchSelectionIds($request, $fileIds, $folders);
        if ($shownResult->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($shownResult))->withCause($shownResult);
        }

        $matches = array_fill_keys($shownResult->getValue(), true);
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
