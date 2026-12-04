<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteFreeSpace;
use App\Core\Utils\ResultHandler;
use App\Library\Files\FileHistoryStorage;
use App\Library\Files\FileHistoryStorageRepository;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaInfo\History\MediaInfoSnapshotRepository;
use App\MediaInfo\History\MediaInfoSnapshotStorage;
use App\Web\Models\DatabaseFileUsage;

/**
 * What the app's databases occupy on disk, for the Database settings page.
 *
 * Both paths come from the class that owns them, {@see MainDatabase} and
 * {@see RuntimeDatabase::getDatabasePath()}, rather than from a directory this class joins
 * itself. So a machine whose `db_dir` points somewhere unusual, as the development host's
 * does, is measured where it reads and writes rather than where a default would put it.
 *
 * There are two files and not more: the metadata caches were folded into the
 * main library database (see DatabaseOptimizeSystemTask, which vacuums the same
 * two), so a third entry here would be measuring something the app no longer
 * keeps separately.
 */
class DatabaseStorageService
{
    public function __construct(
        private readonly MainDatabase  $mainDatabase,
        private readonly RuntimeDatabase  $runtimeDatabase,
        private readonly FileHistoryStorageRepository $fileHistoryStorageRepository,
        private readonly MediaInfoSnapshotRepository $mediaInfoSnapshotRepository,
        private readonly MediaInfoHistory $mediaInfoHistory,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** Measures file history afresh whenever the Storage card loads. */
    public function fileHistory(): ?FileHistoryStorage
    {
        $result = $this->fileHistoryStorageRepository->measure()->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return null;
        }

        return $result->getValue();
    }

    /** Measures the MediaInfo snapshots of replaced versions whenever the Storage card loads. */
    public function mediaInfoHistory(): ?MediaInfoSnapshotStorage
    {
        $result = $this->mediaInfoSnapshotRepository->measure()->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return null;
        }

        return $result->getValue();
    }

    /** How many days a snapshot is kept, where 0 keeps none. */
    public function mediaInfoHistoryDays(): int
    {
        return $this->mediaInfoHistory->retentionDays();
    }

    /**
     * Both files, each with the size on disk and the free space inside it.
     *
     * The freelist is read from the one connection the app already holds, which carries
     * `main` and `runtime` together, rather than by opening either file again. A second
     * handle on a multi-gigabyte WAL database for two header reads is a cost and a
     * checkpoint hazard for a number the live connection can answer.
     *
     * @return list<DatabaseFileUsage>
     */
    public function usage(): array
    {
        $db = $this->mainDatabase->getDb();

        return [
            DatabaseFileUsage::measure(
                'Library',
                $this->mainDatabase->getDatabasePath(),
                SqliteFreeSpace::bytes($db),
            ),
            DatabaseFileUsage::measure(
                'Runtime',
                $this->runtimeDatabase->getDatabasePath(),
                SqliteFreeSpace::bytes($db, RuntimeDatabase::SCHEMA_ALIAS),
            ),
        ];
    }

    /**
     * Every measured file plus its write-ahead log, which is the number that changes when
     * the disk fills up.
     *
     * @param list<DatabaseFileUsage> $usage
     */
    public function totalBytes(array $usage): int
    {
        $total = 0;
        foreach ($usage as $entry) {
            $total += $entry->totalBytes();
        }

        return $total;
    }
}
