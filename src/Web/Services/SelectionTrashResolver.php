<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\UntrackedFileCounter;
use App\Web\Http\Request;

/** Resolves the exact tracked files described by a filtered trash selection. */
final class SelectionTrashResolver
{
    public function __construct(
        private readonly MediaTableService $browserService,
        private readonly MediaFileScopeRepository $scopeRepository,
        private readonly UntrackedFileCounter $untrackedCounter,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * A preview carries hashes and counts; the ids stay on the server side.
     *
     * `paths` holds one file per directory the selection touches, which is what the trash
     * task rescans afterwards and what the media manager option is judged against.
     *
     * @param list<int> $fileIds
     * @param list<string> $folders
     * @return Result<array{all: array{ids: list<int>, count: int, hash: string}, shown: array{ids: list<int>, count: int, hash: string}, hidden: array{count: int, sample: list<string>}, untracked: array{checked: bool, count: int, complete: bool}, paths: list<string>}>
     */
    public function resolve(Request $request, array $fileIds, array $folders, bool $includeUntracked = true): Result
    {
        $shownResult = $this->browserService->fetchSelectionIds($request, $fileIds, $folders);
        if ($shownResult->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($shownResult))->withCause($shownResult);
        }

        $matches = array_fill_keys($shownResult->getValue(), true);
        $all = [];
        $sample = [];
        /** @var array<string, string> $pathPerDirectory */
        $pathPerDirectory = [];
        $collect = static function (int $id, string $path) use (&$all, &$sample, &$pathPerDirectory, $matches, $folders): bool {
            if ($id < 1 || isset($all[$id])) {
                return true;
            }
            $all[$id] = true;
            $pathPerDirectory[dirname($path)] ??= $path;
            if (!isset($matches[$id])) {
                $display = self::samplePath($path, $folders);
                $sample[] = $display;
                sort($sample, SORT_STRING);
                if (count($sample) > 10) {
                    array_pop($sample);
                }
            }
            return true;
        };

        if (!$this->scopeRepository->streamLiveFilesByIds($fileIds, $collect)
            || !$this->scopeRepository->streamLiveFilesByFolderPaths($folders, $collect)) {
            return Result::databaseFailure(PathActionPlanBuilder::DATABASE_SILENT)->withFailureReason(MessageAudience::Reader);
        }

        $allIds = array_keys($all);
        $shownIds = array_values(array_filter($allIds, static fn(int $id): bool => isset($matches[$id])));
        $hiddenCount = count($allIds) - count($shownIds);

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
            'hidden' => ['count' => $hiddenCount, 'sample' => $sample],
            'untracked' => $untracked,
            'paths' => array_values($pathPerDirectory),
        ]);
    }

    /**
     * Returns a path relative to its selected folder or the filename.
     *
     * @param list<string> $folders
     */
    private static function samplePath(string $path, array $folders): string
    {
        $path = PathNormalizer::normalize($path);
        $ancestor = '';
        foreach ($folders as $folder) {
            $folder = PathNormalizer::normalize($folder);
            if ($folder !== '' && PathNormalizer::isDescendantOrSelf($path, $folder) && strlen($folder) > strlen($ancestor)) {
                $ancestor = $folder;
            }
        }

        return $ancestor !== '' ? ltrim(substr($path, strlen($ancestor)), '/') : basename($path);
    }
}
