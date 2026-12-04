<?php

declare(strict_types=1);

namespace App\Nfo\Scan;

use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LinkedFileRule;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Scanner\ScanTitlePathCache;
use App\Nfo\Storage\NfoFileRepository;
use App\Nfo\Storage\NfoIdChanges;
use App\Nfo\Storage\NfoJoin;

/** Builds the {@see NfoWalk} of one walk, and says which folders are read. */
class NfoWalkFactory
{
    public function __construct(
        private readonly LibraryRegistry $libraries,
        private readonly NfoFileRepository $files,
        private readonly NfoJoin $join,
        private readonly NfoIdChanges $idChanges,
        private readonly MediaWriteTransaction $transaction,
        private readonly ScanTitlePathCache $titlePaths,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly NfoStorage $storage,
        private readonly LinkedFileRule $linkedFileRule,
    ) {}

    /** The folders NFO files are read and noted in as the configuration says now. */
    public function paths(): NfoReadingPaths
    {
        $libraries = $this->libraries->getLibraries();
        $unread = [];
        foreach ($libraries as $library) {
            foreach ($library->paths as $path) {
                if (!$path->readsNfo()) {
                    $unread[] = $path->path;
                }
            }
        }
        $written = $this->files->writtenRoots($unread)->log($this->resultHandler, __METHOD__);

        return new NfoReadingPaths($libraries, $written->isSuccess() ? $written->getValue() : []);
    }

    /** The rule for an NFO file that is a link, as one walk or one read pass asks it. */
    public function links(): NfoLinks
    {
        return new NfoLinks($this->linkedFileRule);
    }

    /** The walk's record, or null while no library path reads its NFO files and Tabularr wrote none. */
    public function create(): ?NfoWalk
    {
        $paths = $this->paths();

        return $paths->anyNoted()
            ? new NfoWalk($paths, $this->files, $this->join, $this->idChanges, $this->transaction, $this->titlePaths, $this->logger, $this->resultHandler, $this->storage, $this->links())
            : null;
    }
}
