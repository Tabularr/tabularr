<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Utils\NameMark;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogChannel;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Paths\TitlePathResolver;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;

/**
 * Builds the Edit Subtitles tree for a scope, and one video's rows with their text read.
 *
 * A folder scope must be a title folder or a folder inside one, as Edit Tracks requires. A
 * scope over {@see SettingsRegistry::SUBTITLE_MANAGER_MAX_VIDEOS} is cut at that count and
 * marked truncated. The tree reads no subtitle file, so its first paint never waits on a
 * share.
 *
 * A task that rewrites a video installs it as a new `media_files` row, so a file id the
 * modal opened on can name a replaced file by its next refresh. Such an id is followed
 * through `media_file_events` to the file that replaced it.
 */
final readonly class SubtitleTreeService
{
    public const string FOLDER_OUT_OF_SCOPE = NameMark::OPEN . 'Edit Subtitles' . NameMark::CLOSE . ' opens on a title folder or a folder inside one.';

    /** The most replacements followed from one file id, which bounds a chain that loops. */
    private const int MAX_REPLACEMENT_HOPS = 16;

    public function __construct(
        private SubtitleInventoryService $inventoryService,
        private TitlePathResolver $titlePathResolver,
        private SubtitleTreePresenter $presenter,
        private SubtitleSourceDetailsReader $detailsReader,
        private MediaFileEventRepository $events,
        private MediaFileScopeRepository $files,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * The first videos among the selected files, in the selection's order, one more than the
     * tree lists, so a selection of the whole Media table, whose first rows are music, opens on
     * its first videos rather than on no video. A video the library no longer holds is kept for
     * the tree to follow to the file that replaced it.
     *
     * @param array<array-key, mixed> $fileIds
     * @return Result<list<int>>
     */
    public function firstVideos(array $fileIds): Result
    {
        $videos = $this->files->firstIdsWithExtension($fileIds, $this->inventoryService->videoExtensions(), SettingsRegistry::SUBTITLE_MANAGER_MAX_VIDEOS + 1, liveOnly: false);
        if ($videos === null) {
            return Result::databaseFailure('The selected files could not be read.', LogLevel::Warning)->withCategory(LogChannel::SUBTITLE_MANAGER);
        }

        return Result::successWithArray($videos, count($videos) . ' videos found among the selected files.', LogLevel::Debug)->withCategory(LogChannel::SUBTITLE_MANAGER);
    }

    /** @return Result<SubtitleTree> */
    public function tree(SubtitleManagerScope $scope): Result
    {
        $inventory = $this->inventory($scope);
        if ($inventory->isFailure()) {
            return $inventory;
        }

        return Result::successWithObject(
            $this->presenter->present(
                $inventory->getValue(),
                SettingsRegistry::SUBTITLE_MANAGER_MAX_VIDEOS,
                openedPaths: $this->openedPaths($scope),
                openedKeys: $scope->openedTrackKeys,
            ),
            'Subtitle tree built.',
            LogLevel::Debug,
        )->withCategory(LogChannel::SUBTITLE_MANAGER);
    }

    /**
     * One video's file row and subtitle rows, with each subtitle's text read.
     *
     * @return Result<SubtitleTreeVideo>
     */
    public function videoWithDetails(int $videoId, bool $open): Result
    {
        $inventory = $this->inventoryService->forVideos([$videoId])->log($this->resultHandler, __METHOD__);
        if ($inventory->isFailure()) {
            return $inventory;
        }
        $video = $inventory->getValue()->videos[0] ?? null;
        $replacement = $video === null ? $this->replacementOf($videoId) : null;
        if ($replacement !== null) {
            $inventory = $this->inventoryService->forVideos([$replacement])->log($this->resultHandler, __METHOD__);
            if ($inventory->isFailure()) {
                return $inventory;
            }
            $video = $inventory->getValue()->videos[0] ?? null;
        }
        if ($video === null) {
            return Result::fileNotFoundFailure('The video is no longer in the library.', LogLevel::Notice)->withCategory(LogChannel::SUBTITLE_MANAGER);
        }

        $tree = $this->presenter->present(new SubtitleInventory([$video], [], [], false), 1, [$video->videoId => $this->detailsReader->read($video)]);
        $row = $tree->videos[0];

        return Result::successWithObject(
            new SubtitleTreeVideo($row->videoId, $row->code, $row->title, $row->fileName, $row->tracks, $open, true),
            'Subtitle details read.',
            LogLevel::Debug,
        )->withCategory(LogChannel::SUBTITLE_MANAGER);
    }

    /**
     * Where the files the modal was opened on are. A failed read is logged, and the modal then
     * opens with nothing checked.
     *
     * @return list<string>
     */
    private function openedPaths(SubtitleManagerScope $scope): array
    {
        $paths = [];
        $ids = array_slice($scope->openedFileIds, 0, SettingsRegistry::SUBTITLE_MANAGER_MAX_VIDEOS);
        $this->files->streamLiveFilesByIds($ids, static function (int $id, string $path) use (&$paths): bool {
            $paths[$id] = $path;

            return true;
        });

        return array_values($paths);
    }

    /** @return Result<SubtitleInventory> */
    private function inventory(SubtitleManagerScope $scope): Result
    {
        $limit = SettingsRegistry::SUBTITLE_MANAGER_MAX_VIDEOS;
        if ($scope->isFolder()) {
            if (!$this->titlePathResolver->isTitleOrBelowPath($scope->folderPath)) {
                return Result::invalidArgumentFailure(self::FOLDER_OUT_OF_SCOPE, LogLevel::Notice)->withCategory(LogChannel::SUBTITLE_MANAGER);
            }

            return $this->inventoryService->forFolder($scope->folderPath, $limit)->log($this->resultHandler, __METHOD__);
        }

        $fileIds = array_slice($scope->fileIds, 0, $limit);
        $inventory = $this->inventoryService->forVideos($fileIds)->log($this->resultHandler, __METHOD__);
        $current = $fileIds;
        if ($inventory->isSuccess()) {
            $current = $this->followReplacements($fileIds, $inventory->getValue());
            if ($current !== $fileIds) {
                $inventory = $this->inventoryService->forVideos($current)->log($this->resultHandler, __METHOD__);
            }
        }
        if ($scope->keepsOrder && $inventory->isSuccess()) {
            $inventory = Result::successWithObject(self::inOrderOf($inventory->getValue(), $current), '', LogLevel::Debug);
        }
        if ($inventory->isFailure() || count($scope->fileIds) <= $limit) {
            return $inventory;
        }
        $value = $inventory->getValue();

        return Result::successWithObject(
            new SubtitleInventory($value->videos, $value->unmatched, $value->unlistedFolders, true),
            'Subtitle inventory cut at ' . $limit . ' files.',
            LogLevel::Debug,
        )->withCategory(LogChannel::SUBTITLE_MANAGER);
    }

    /**
     * The inventory with its videos, which it lists by path, in the order of these ids.
     *
     * @param list<int> $fileIds
     */
    private static function inOrderOf(SubtitleInventory $inventory, array $fileIds): SubtitleInventory
    {
        $place = array_flip($fileIds);
        $videos = $inventory->videos;
        usort($videos, static fn(VideoSubtitles $left, VideoSubtitles $right): int => ($place[$left->videoId] ?? PHP_INT_MAX) <=> ($place[$right->videoId] ?? PHP_INT_MAX));

        return new SubtitleInventory($videos, $inventory->unmatched, $inventory->unlistedFolders, $inventory->truncated);
    }

    /**
     * The file ids with each one the inventory did not list replaced by the file that
     * replaced it, when one did, in the same order and without repeats.
     *
     * @param list<int> $fileIds
     * @return list<int>
     */
    private function followReplacements(array $fileIds, SubtitleInventory $inventory): array
    {
        $listed = [];
        foreach ($inventory->videos as $video) {
            $listed[$video->videoId] = true;
        }

        $current = [];
        foreach ($fileIds as $fileId) {
            $id = isset($listed[$fileId]) ? $fileId : ($this->replacementOf($fileId) ?? $fileId);
            $current[$id] = $id;
        }

        return array_values($current);
    }

    /** The newest file in the chain of files that replaced this one, or null when none did. */
    private function replacementOf(int $fileId): ?int
    {
        $seen = [$fileId => true];
        $current = $fileId;
        for ($hop = 0; $hop < self::MAX_REPLACEMENT_HOPS; $hop++) {
            // A replacement the database did not answer about is logged and ends the walk.
            $replacement = $this->events->findForwardReplacement($current)->log($this->resultHandler, __METHOD__);
            $next = $replacement->isSuccess() ? $replacement->getValue() : null;
            if ($next === null || isset($seen[$next])) {
                break;
            }
            $seen[$next] = true;
            $current = $next;
        }

        return $current === $fileId ? null : $current;
    }
}
