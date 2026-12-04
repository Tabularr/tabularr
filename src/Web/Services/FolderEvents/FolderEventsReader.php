<?php

declare(strict_types=1);

namespace App\Web\Services\FolderEvents;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\DeleteReason;
use App\Web\Repositories\FolderEventsRepository;

/** Reads the groups of events of a title's folder or a season's. */
final class FolderEventsReader
{
    public function __construct(
        private readonly FolderEventsRepository $folderEventsRepository,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Every group of the folder, newest first.
     *
     * @return Result<list<FolderEventGroup>>
     */
    public function groups(FolderEventScope $scope): Result
    {
        $filesResult = $this->folderEventsRepository->titleFiles($scope->titleId)->log($this->resultHandler, __METHOD__);
        if ($filesResult->isFailure()) {
            return $filesResult;
        }
        $files = $filesResult->getValue();
        $changesResult = $this->folderEventsRepository->changes(array_map(static fn(FolderFile $file): int => $file->id, $files))->log($this->resultHandler, __METHOD__);
        if ($changesResult->isFailure()) {
            return $changesResult;
        }
        $changes = $changesResult->getValue();
        $othersResult = $this->others($files, $changes);
        if ($othersResult->isFailure()) {
            return $othersResult;
        }

        $events = FolderEventTimeline::events($files, $othersResult->getValue(), $changes, $scope->isMovie);
        $events = array_values(array_filter(
            $events,
            static fn(FolderEvent $event): bool => ($event->old !== null && $scope->holds($event->old->path)) || ($event->new !== null && $scope->holds($event->new->path)),
        ));

        return Result::successWithArray(FolderEventGroups::from($events), 'Folder events read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The rows of other titles the title's files became or came from.
     *
     * @param list<FolderFile> $files
     * @param list<FolderFileChange> $changes
     * @return Result<list<FolderFile>>
     */
    private function others(array $files, array $changes): Result
    {
        $known = [];
        $stamps = [];
        $hashes = [];
        $relocated = [DeleteReason::MOVED, DeleteReason::RENAMED];
        foreach ($files as $file) {
            $known[$file->id] = true;
            $stamps[$file->foundStamp] = true;
            if ($file->edgeHash !== null && in_array($file->reason, $relocated, true)) {
                $hashes[$file->edgeHash] = true;
            }
        }
        $ids = [];
        foreach ($changes as $change) {
            foreach ([$change->fileId, $change->newFileId ?? 0] as $id) {
                if ($id > 0 && !isset($known[$id])) {
                    $ids[$id] = true;
                }
            }
        }

        $others = [];
        foreach ([
            $this->folderEventsRepository->filesById(array_keys($ids)),
            $this->folderEventsRepository->relocatedAt(array_map(strval(...), array_keys($stamps))),
            $this->folderEventsRepository->liveByContent(array_map(strval(...), array_keys($hashes))),
        ] as $read) {
            $read->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return $read;
            }
            foreach ($read->getValue() as $file) {
                if (!isset($known[$file->id])) {
                    $others[$file->id] = $file;
                }
            }
        }

        return Result::successWithArray(array_values($others), 'Folder event neighbors read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
