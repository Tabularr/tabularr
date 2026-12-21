<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Config\Cli\RunOptions;
use App\Library\Files\MediaFileScopeRepository;
use App\MediaServer\MediaServerService;

/** Records follow-up reads for the files an app operation changes and asks servers to scan. */
class MediaServerAppChangeReads
{
    /** The files of one write, which keeps each write of a large run short. */
    private const int FILES_PER_WRITE = 500;

    public function __construct(
        private readonly MediaFileScopeRepository $files,
        private readonly MediaServerOwedReads $owedReads,
        private readonly RunOptions $runOptions,
    ) {}

    /** @param list<string> $changedFilePaths The changed files at their final paths, excluding unmodified neighbors. */
    public function record(array $changedFilePaths): void
    {
        if ($changedFilePaths === [] || $this->runOptions->isDryRun()) {
            return;
        }

        // The ids are written once the read has ended, because a write made while its statement is
        // open runs on the read's snapshot, and SQLite refuses it at once as "database is locked"
        // when another task wrote in between, with no wait, so those titles were never read again.
        // The ids of a run of 50,000 files take about 1 MB.
        $ids = [];
        $this->files->streamLiveFilesByFolderPaths($changedFilePaths, static function (int $id) use (&$ids): bool {
            $ids[] = $id;

            return true;
        });
        foreach (array_chunk($ids, self::FILES_PER_WRITE) as $batch) {
            $this->owedReads->recordMisses($batch, MediaServerService::cases(), true);
        }
    }
}
