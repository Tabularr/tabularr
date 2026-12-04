<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\ChangedRows;
use App\Library\Scanner\RowUpdatePublisherFactory;

/** Tells open pages which rows a sync task changed, as a scan tells them of its own. */
class ChangedRowsAnnouncer
{
    public function __construct(
        private readonly MediaFileRepository       $files,
        private readonly RowUpdatePublisherFactory $publishers,
        private readonly ResultHandler             $resultHandler,
    ) {}

    /**
     * Announces every live file whose row shows something that changed, in the name of the run's
     * job, a page at a time. When the files of the changed titles, seasons, and episodes cannot be
     * read, the failure is logged, and the changed files themselves were announced first.
     */
    public function announce(int $jobId, ChangedRows $changes): void
    {
        $publisher = null;
        $changes->eachLiveFilePage($this->files, function (array $fileIds) use (&$publisher, $jobId): void {
            $publisher ??= $this->publishers->create((string) $jobId);
            foreach ($fileIds as $fileId) {
                $publisher->publishFileUpdated($fileId);
            }
        })->log($this->resultHandler, __METHOD__);
        $publisher?->flush();
    }
}
