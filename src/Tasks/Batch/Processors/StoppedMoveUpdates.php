<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Progress\TaskRowMutationDispatcher;
use App\Tasks\Batch\Results\MediaMutationFact;

/**
 * Sends what a finished rename sends for the moves that {@see StoppedSidecarMoves} made for a run
 * that was stopped between a video and its sidecars, because the stopped run never sent it.
 *
 * The media servers are asked to read the folders that changed, as a finished rename asks them,
 * so a media server shows the sidecars at the video's new name before its own scan. An open Media
 * Table replaces the row of each file whose library row followed it, as it does for the files of a
 * run's own rename. The media servers are asked only when the run that makes the moves asks
 * connections to rescan, as Ask Connections to Rescan says.
 */
class StoppedMoveUpdates
{
    public function __construct(
        private readonly LibraryChangeBroadcaster  $broadcaster,
        private readonly TaskRowMutationDispatcher $rowMutations,
    ) {}

    /**
     * @param list<array{kind: string, oldPath: string, newPath: string}> $pathChanges The video, each sidecar, and each folder that reached the video.
     * @param list<MediaMutationFact> $facts The library rows that followed their files.
     * @param int $jobId The run that made the moves, whose task monitor hears of them too.
     */
    public function send(array $pathChanges, array $facts, bool $askMediaServers, int $jobId): void
    {
        if ($pathChanges !== []) {
            $this->broadcaster->afterStoppedMoves($pathChanges, $askMediaServers);
        }
        $this->rowMutations->dispatch($jobId, $facts);
    }
}
