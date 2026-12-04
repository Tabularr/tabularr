<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\ResultHandler;
use App\Library\Scanner\ScanMediaInfoSwitch;
use App\MediaInfo\Database\MediaInfoRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\MediaInfoSyncSystemTask;

/**
 * The callout on Settings → Libraries that says library scans leave MediaInfo out, while Read
 * MediaInfo in Library Scans is off, and how many files wait for it.
 *
 * The count is what the gap fill of a scan of every library would read, from
 * {@see MediaInfoRepository::countLiveMediaFilesWithoutMediaInfo()}, so it falls as Read Missing
 * MediaInfo reads the files and rises as scans add new ones. Counting reads every live file row,
 * so the page loads the callout after it paints, and only while the setting is off.
 */
final readonly class MediaInfoWaitingCallout
{
    public function __construct(
        private ScanMediaInfoSwitch $mediaInfoSwitch,
        private MediaInfoRepository $mediainfoRepository,
        private TaskRegistry $taskRegistry,
        private ResultHandler $resultHandler,
    ) {}

    /** Whether the page shows the callout, which is while library scans leave MediaInfo out. */
    public function isShown(): bool
    {
        return !$this->mediaInfoSwitch->readsMediaInfo();
    }

    /**
     * What the callout shows: the files that wait, or null when they could not be counted, and
     * the key of Read Missing MediaInfo, which its button starts. It is null while the setting
     * is on, because the callout is then not shown.
     *
     * @return array{waiting: int|null, task_key: string}|null
     */
    public function state(): ?array
    {
        if (!$this->isShown()) {
            return null;
        }
        $count = $this->mediainfoRepository->countLiveMediaFilesWithoutMediaInfo()->log($this->resultHandler, __METHOD__);

        return [
            'waiting'  => $count->isSuccess() ? $count->getValue() : null,
            'task_key' => $this->taskRegistry->keyFor(MediaInfoSyncSystemTask::class),
        ];
    }
}
