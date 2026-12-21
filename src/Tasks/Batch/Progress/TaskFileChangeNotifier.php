<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Progress;

use App\Core\Events\OutboxFlush;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\MediaFile;
use App\Notifications\NotificationEvent;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationOutbox;
use App\Tasks\Batch\Results\MediaMutationFact;
use App\Tasks\Batch\Results\MediaMutationKind;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;

/**
 * Raises one `file.changed` per {@see MediaMutationFact} a batch persisted, and flushes them.
 *
 * {@see \App\Tasks\Batch\Processors\BatchItemProcessor} calls it after each batch, beside the
 * browser's row mutations, so a long run's file events become deliveries batch by batch
 * rather than at its end. A dry run persists no fact, so it raises nothing.
 */
class TaskFileChangeNotifier
{
    /** The job whose task key and name are held, so a run reads its job once. */
    private int $jobId = 0;
    private string $taskKey = '';
    private string $taskName = '';

    public function __construct(
        private readonly NotificationOutbox $outbox,
        private readonly OutboxFlush $outboxFlush,
        private readonly TaskJobRepository $jobs,
        private readonly TaskRegistry $taskRegistry,
        private readonly MediaFileRepository $mediaFiles,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @param MediaMutationFact[] $facts */
    public function notify(int $jobId, array $facts): void
    {
        if ($facts === [] || !$this->outbox->wants(NotificationEventType::FileChanged) || !$this->holdTask($jobId)) {
            return;
        }

        foreach ($facts as $fact) {
            $file = $this->fileOf($fact);
            $previous = $fact->kind === MediaMutationKind::Renamed && $fact->sourceMediaFileId !== null
                ? $this->readFile($fact->sourceMediaFileId)
                : null;
            $this->outbox->raise(NotificationEvent::fileChanged(
                $fact->kind->value,
                $jobId,
                $this->taskKey,
                $this->taskName,
                $file !== null ? $file->filename : 'a file',
                $fact->sourceMediaFileId,
                array_values($fact->newMediaFileIds),
                $file?->libraryId,
                $previous !== null ? $previous->filename : '',
            ));
        }
        $this->outboxFlush->flushDuringRun();
    }

    /** Reads the job's task once per job, and reports whether it could. */
    private function holdTask(int $jobId): bool
    {
        if ($this->jobId === $jobId) {
            return true;
        }
        $job = $this->jobs->getById($jobId)->log($this->resultHandler, __METHOD__);
        if ($job->isFailure()) {
            return false;
        }

        $this->jobId = $jobId;
        $this->taskKey = $job->getValue()->taskKey;
        $this->taskName = $this->taskRegistry->get($this->taskKey)?->getLabel() ?? $this->taskKey;

        return true;
    }

    /**
     * The file the change names: the first version it produced, or the source of a trash or a
     * removal, which produce none, and of a split, whose parts are several files that replace the
     * one the person knows, such as "split Show - S01E25-E26.mkv".
     */
    private function fileOf(MediaMutationFact $fact): ?MediaFile
    {
        $fileId = $fact->kind === MediaMutationKind::SplitIntoIndependent && $fact->sourceMediaFileId !== null
            ? $fact->sourceMediaFileId
            : array_values($fact->newMediaFileIds)[0] ?? $fact->sourceMediaFileId ?? 0;

        return $fileId > 0 ? $this->readFile($fileId) : null;
    }

    /**
     * The row for a notification's name, or null. A row the database did not answer about is
     * logged, and the notification still goes out, naming "a file", because the change it
     * reports happened.
     */
    private function readFile(int $fileId): ?MediaFile
    {
        $read = $this->mediaFiles->findFileById($fileId)->log($this->resultHandler, __METHOD__);

        return $read->isFailure() ? null : $read->getValue();
    }
}
