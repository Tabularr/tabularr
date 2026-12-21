<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaManager\FileRecords\RecordBeforeRename;
use App\MediaManager\FileRecords\RenamedFileRecordJournal;
use App\Tasks\Results\TaskResultRepository;

/**
 * Keeps each renamed file's earlier record in the list `records` of the run's group `renamed-file-records`,
 * one item for each file, `{"path": …, "before": …, "after": …}`. The group goes with the run's other data
 * when its task history is pruned, which is when its Undo goes too.
 *
 * An Undo reads the list of the run it undoes once, because it asks about each of that run's files in turn.
 */
final class RenamedFileRecordsOfRuns implements RenamedFileRecordJournal
{
    public const string GROUP_KEY = 'renamed-file-records';

    public const string LIST_KEY = 'records';

    /** @var array<int, array<string, RecordBeforeRename>> What a run kept, by the run and each file's path as the disk tells paths apart. */
    private array $read = [];

    public function __construct(
        private readonly TaskResultRepository $results,
        private readonly ResultHandler $resultHandler,
    ) {}

    public function keep(int $jobId, string $path, RecordBeforeRename $record): void
    {
        $this->results->appendToGroupList($jobId, self::GROUP_KEY, self::LIST_KEY, ['path' => $path] + $record->stored())->log($this->resultHandler, __METHOD__);
        unset($this->read[$jobId]);
    }

    public function of(int $jobId, string $path): ?RecordBeforeRename
    {
        if (!isset($this->read[$jobId])) {
            // Only the run an Undo takes back is asked about, so one is held at a time.
            $this->read = [$jobId => []];
            $items = $this->results->groupListItemsOfJob($jobId, self::GROUP_KEY, self::LIST_KEY)->log($this->resultHandler, __METHOD__);
            foreach ($items->isSuccess() ? $items->getValue() : [] as $item) {
                $record = RecordBeforeRename::fromStored($item);
                if ($record !== null) {
                    $this->read[$jobId][PathNormalizer::onDiskKey(Cast::toString($item['path'] ?? ''))] = $record;
                }
            }
        }

        return $this->read[$jobId][PathNormalizer::onDiskKey($path)] ?? null;
    }
}
