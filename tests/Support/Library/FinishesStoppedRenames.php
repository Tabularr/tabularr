<?php

declare(strict_types=1);

namespace Tests\Support\Library;

use App\Core\Files\FileTransfer;
use App\Core\Files\PathAnswer;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashLocations;
use App\Library\Cleanup\TrashRootJudgment;
use App\Library\Rename\OwedSidecarMoveRepository;
use App\Library\Rename\ShortenedFileNameRepository;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\StoppedRename;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaManager\UnfinishedManagerRenames;
use App\Tasks\Batch\Processors\StoppedMoveLibraryRows;
use App\Tasks\Batch\Processors\StoppedMoveUpdates;
use App\Tasks\Batch\Processors\StoppedRenameFolders;
use App\Tasks\Batch\Processors\StoppedRunLists;
use App\Tasks\Batch\Processors\StoppedRunRecord;
use App\Tasks\Batch\Processors\StoppedSidecarMoves;
use App\Tasks\Batch\Processors\StoppedTitleFolderMoves;
use App\Tasks\Results\TaskResultRepository;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\Logging\SpyLogger;

/** Builds what finishes the renames of stopped runs, over real files, with a stub of everything a test does not name. */
trait FinishesStoppedRenames
{
    /** Finishes the rows of `$owed`, and those of `$trades`, whose process has the number 0 or is gone. */
    private static function stoppedRenames(
        OwedSidecarMoveRepository $owed,
        ?OwedNameTradesFactory $trades = null,
        ?FileTransfer $transfer = null,
        ?TaskResultRepository $results = null,
        ?StoppedMoveLibraryRows $libraryRows = null,
        ?StoppedMoveUpdates $updates = null,
        ?StoppedRunRecord $runRecord = null,
        ?UnfinishedManagerRenames $managerRenames = null,
        ?ShortenedFileNameRepository $shortenedNames = null,
        ?SpyLogger $logger = null,
        ?int $now = null,
        ?KeptFileRecords $fileRecords = null,
        ?StoppedRunLists $runLists = null,
        ?StoppedTitleFolderMoves $titleFolderMoves = null,
    ): StoppedSidecarMoves {
        $logger ??= new SpyLogger();
        $libraryRows ??= self::createStub(StoppedMoveLibraryRows::class);
        $runRecord ??= self::createStub(StoppedRunRecord::class);
        $managerRenames ??= self::createStub(UnfinishedManagerRenames::class);
        if ($results === null) {
            $results = self::createStub(TaskResultRepository::class);
            $results->method('groupListItemsStartingWith')->willReturn(Result::successWithArray([]));
        }
        $presenceOf = static fn(ProcessIdentity $writer): ProcessPresence => $writer->pid < 1 ? ProcessPresence::Gone : ProcessPresence::Running;

        return new StoppedSidecarMoves(
            $owed,
            new SidecarFiles(FileTransferFactory::sameDevice(), new ResultHandler($logger), FixedLongNameConfig::policy(), $owed),
            $transfer ?? FileTransferFactory::sameDevice(),
            $results,
            $runRecord,
            $libraryRows,
            self::stoppedFolders(),
            $managerRenames,
            new ResultHandler($logger),
            $logger,
            $updates ?? self::createStub(StoppedMoveUpdates::class),
            ($trades ?? new OwedNameTradesFactory())->stopped($libraryRows, $logger, $presenceOf, $runRecord, $managerRenames, self::stoppedFolders(), $shortenedNames ?? self::createStub(ShortenedFileNameRepository::class), $transfer, $fileRecords),
            $runLists ?? new StoppedRunLists(OwedRenameRunsFactory::repository(), $results, $libraryRows, $runRecord, self::stoppedFolders(), new SidecarFiles(FileTransferFactory::sameDevice(), new ResultHandler($logger), FixedLongNameConfig::policy(), $owed), self::createStub(\App\Tasks\User\Rename\MovedTitleFolder::class), new ResultHandler($logger), $logger, $transfer ?? FileTransferFactory::sameDevice()),
            $titleFolderMoves ?? self::createStub(StoppedTitleFolderMoves::class),
            $presenceOf,
            $now === null ? null : static fn(): int => $now,
        );
    }

    /** Judges real folders, on disks that all answer. */
    private static function stoppedFolders(): StoppedRenameFolders
    {
        $judgment = new TrashRootJudgment();
        $locations = self::createStub(TrashLocations::class);
        $locations->method('answerOf')->willReturn(PathAnswer::Answered);
        $locations->method('stateOfFolder')->willReturnCallback(static fn(string $folder, string $volume): string => $judgment->state($folder, false, [], $volume === '' ? null : $volume));

        return new StoppedRenameFolders($locations);
    }

    /**
     * How many sidecars are beside their video now.
     *
     * @param list<StoppedRename> $renames
     */
    private static function followed(array $renames): int
    {
        return array_sum(array_map(static fn(StoppedRename $rename): int => $rename->besideCount, $renames));
    }
}
