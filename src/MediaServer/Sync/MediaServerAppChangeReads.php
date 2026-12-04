<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Config\Cli\RunOptions;
use App\Library\Files\MediaFileScopeRepository;
use App\MediaServer\MediaServerService;

/** Records follow-up reads for the files an app operation changes and asks servers to scan. */
class MediaServerAppChangeReads
{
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

        $ids = [];
        $flush = function () use (&$ids): void {
            $this->owedReads->recordMisses($ids, MediaServerService::cases(), true);
            $ids = [];
        };
        $this->files->streamLiveFilesByFolderPaths($changedFilePaths, static function (int $id) use (&$ids, $flush): bool {
            $ids[] = $id;
            if (count($ids) === 500) {
                $flush();
            }

            return true;
        });
        $flush();
    }
}
