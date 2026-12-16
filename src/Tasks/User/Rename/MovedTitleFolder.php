<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationMoveRepository;

/**
 * Moves the stored paths of a title folder that a task renamed, itself or through Sonarr or Radarr.
 *
 * Every stored path at or under the old folder gets the new one in one transaction, as a media
 * location move does, so the title, its files, their kept names, and their history keep their IDs,
 * and a run that has a file of the title in its list finds it at the new folder by its ID. It runs
 * before a media server is told, because a media server's answer about a folder the library does
 * not hold yet would add a second title there.
 */
class MovedTitleFolder
{
    public function __construct(
        private readonly MediaLocationMoveRepository $storedPaths,
        private readonly MediaWriteTransaction $writeTransaction,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Moves the stored paths. A title that already stands at the new folder, which a scan the
     * folder watcher started can add, keeps the rows where they are, because two titles cannot
     * share one folder, and a warning says so.
     */
    public function follow(string $oldPath, string $newPath): void
    {
        $category = LogCategory::forClass(self::class);
        $move = MediaLocationMove::fromInput($oldPath, $newPath)->log($this->resultHandler, __METHOD__);
        if ($move->isFailure()) {
            return;
        }
        $conflicts = $this->storedPaths->conflictsUnder($newPath)->log($this->resultHandler, __METHOD__);
        if ($conflicts->isFailure()) {
            return;
        }
        $standing = $conflicts->getValue();
        if ($standing['titles'] > 0 || $standing['live_files'] > 0 || $standing['library_paths'] > 0) {
            $this->logger->warning(sprintf(
                'The library already holds a title at "%s", so the title at "%s" keeps its stored paths. Scan & Update the library, or merge the two titles, to bring its files and history together.',
                LogText::path($newPath),
                LogText::path($oldPath),
            ), $category);
            return;
        }

        $location = $move->getValue();
        $rewritten = $this->writeTransaction->run(fn(): Result => $this->storedPaths->rewrite($location));
        if (!$rewritten instanceof Result) {
            $this->logger->error(sprintf('The stored paths under "%s" were not moved to "%s", because the write did not commit.', LogText::path($oldPath), LogText::path($newPath)), $category);
            return;
        }
        $rewritten->log($this->resultHandler, __METHOD__);
    }
}
