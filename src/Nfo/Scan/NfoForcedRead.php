<?php

declare(strict_types=1);

namespace App\Nfo\Scan;

use App\Core\Models\Result;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Scanner\FileSearch;
use App\Library\Scanner\ScanSlicePlanner;
use App\Library\ValueObjects\ScanScope;
use App\Nfo\Storage\NfoFileRepository;

/**
 * Reads every NFO file of a scope again, whatever its size and modification time say.
 *
 * It walks the scope for NFO files alone. The library's own files are left to a scan, and so is a
 * file that is gone, because a scan judges what is missing.
 */
class NfoForcedRead
{
    public function __construct(
        private readonly NfoWalkFactory $walks,
        private readonly NfoReadPass $pass,
        private readonly NfoFileRepository $files,
        private readonly FileSearch $search,
        private readonly ScanSlicePlanner $planner,
        private readonly MediaWriteTransaction $transaction,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * @param list<string> $unread folders and files the scan could not read, whose NFO files wait
     * @return Result<int> The files read.
     */
    public function run(ScanScope $scope, array $unread, WorkProgressListener $progress): Result
    {
        $walk = $this->walks->create();
        if ($walk === null) {
            return Result::successWithInt(0, 'No library path reads its NFO files.');
        }

        $directories = $scope->directories === [] && $scope->files === [] ? $this->search->resolvedScopeDirectories() : $scope->directories;
        foreach ($this->planner->plan($directories, $scope->files) as $slice) {
            $this->search->skipSilentFolders($scope->unopenedFolders());
            $this->search->noteNfoFiles($walk->paths());
            $this->search->searchScope($slice->directories, $slice->files, static fn(int $seen) => $progress->note($seen . ' files walked'));
            $found = $this->search->getNfoFiles();
            $scanned = $this->search->getFiles();
            $unread = [...$unread, ...$this->search->getUnreadableDirectories(), ...$this->search->getDanglingLinks()];
            $this->search->clear();
            $walk->noteSlice($slice->directories, $slice->files, $found, $scanned, $scope->files);
        }

        $owed = $this->transaction->run(fn(): Result => $this->files->oweScope($directories, $scope->files, DbClock::now()));
        if (!$owed instanceof Result || $owed->log($this->resultHandler, __METHOD__)->isFailure()) {
            return $owed ?? Result::databaseFailure('The NFO files to read again could not be recorded.');
        }

        return $this->pass->run($directories, $scope->files, [], array_values($unread), $progress);
    }
}
