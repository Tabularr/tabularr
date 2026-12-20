<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Updates;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\RunHeldFolders;

/**
 * Takes note of a title whose files moved and whose row in the library could not take the new folder,
 * because another title holds that folder. The run goes on with every other title and tells the media
 * managers and the media servers of this one's files too. The error names the title, and the new
 * folder is owed a library scan at the end of the run, which merges the two titles.
 */
readonly class TitlesKeptFromTheirFolder
{
    public function __construct(
        private LoggerInterface $logger,
        private ResultHandler $resultHandler,
        private RunHeldFolders $runHeldFolders,
    ) {}

    public function note(string $oldFolder, string $newFolder, string $reason): void
    {
        $this->logger->error(sprintf(
            'The library could not give the title in %s its new folder %s, because another title holds that folder. The next library scan of it merges the two. %s',
            LogText::path($oldFolder),
            LogText::path($newFolder),
            $reason,
        ), LogCategory::forClass(self::class));
        $this->runHeldFolders->leave($newFolder)->log($this->resultHandler, __METHOD__);
    }
}
