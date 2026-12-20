<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Core\Process\ProcessIdentity;
use App\Core\Utils\ResultHandler;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaManager\FileRecords\OwedFileRecord;
use App\MediaManager\FileRecords\OwedFileRecordRepository;
use App\MediaManager\MediaManagerChangeSink;

/**
 * Gives renamed files their records at Sonarr, Radarr, or Lidarr again where the run that renamed them could
 * not, because it was stopped, Tabularr was restarted, or the media manager did not answer, see
 * {@see KeptFileRecords}.
 *
 * A title of a run that asks connections to rescan is scanned first, as that run would have had it, and
 * nothing is scanned for any other. What still cannot be given back waits for the next attempt, however
 * long that takes.
 */
class StoppedFileRecords
{
    public function __construct(
        private readonly OwedFileRecordRepository $owed,
        private readonly KeptFileRecords $records,
        private readonly MediaManagerChangeSink $mediaManagers,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Gives back what is due at `$now`, a Unix time, a title at a time.
     *
     * @return list<StoppedFileRecord>
     */
    public function finish(int $now): array
    {
        $rows = $this->owed->all()->log($this->resultHandler, __METHOD__);
        $titles = [];
        foreach ($rows->isSuccess() ? $rows->getValue() : [] as $row) {
            if ($row->note->isDue($now) && $this->records->isLeft($row)) {
                $titles[$row->titlePath][] = $row;
            }
        }
        $done = [];
        foreach ($titles as $titlePath => $files) {
            $files = $this->taken($files);
            if ($files !== []) {
                $done[] = $this->ofTitle((string) $titlePath, $files);
            }
        }

        return $done;
    }

    /**
     * The rows this process has taken over, so of two that look at once only one gives a record back.
     *
     * @param list<OwedFileRecord> $files
     * @return list<OwedFileRecord>
     */
    private function taken(array $files): array
    {
        $self = ProcessIdentity::current();

        return array_values(array_filter($files, function (OwedFileRecord $file) use ($self): bool {
            $taken = $this->owed->rows->takeOver($file->id, $file->writer, $self)->log($this->resultHandler, __METHOD__);

            return $taken->isSuccess() && $taken->getValue();
        }));
    }

    /** @param non-empty-list<OwedFileRecord> $files */
    private function ofTitle(string $titlePath, array $files): StoppedFileRecord
    {
        if (array_any($files, static fn(OwedFileRecord $file): bool => $file->note->asks)) {
            $this->mediaManagers->afterInPlaceChange([$titlePath]);
        }
        $why = $this->records->settle($titlePath);
        if ($why !== null) {
            $this->records->leave($titlePath, $why);
        }
        $renamed = count(array_filter($files, static fn(OwedFileRecord $file): bool => $file->oldPath !== $file->newPath));

        return new StoppedFileRecord(
            $this->records->managerOf($titlePath),
            basename($titlePath),
            max(1, $renamed),
            $why,
            $why === null || array_any($files, static fn(OwedFileRecord $file): bool => $file->note->why !== $why),
        );
    }
}
