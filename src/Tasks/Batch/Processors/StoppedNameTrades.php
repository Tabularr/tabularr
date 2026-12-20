<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\NameTradeAside;
use App\Library\Rename\NameTradeEnd;
use App\Library\Rename\NameTradeMember;
use App\Library\Rename\NameTrades;
use App\Library\Rename\OwedNameTrade;
use App\Library\Rename\OwedNameTradeRepository;
use App\Library\Rename\ShortenedFileNameRepository;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarMove;
use App\Library\Rename\StoppedRename;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaManager\UnfinishedManagerRenames;

/**
 * Finishes the trades of names that a run left when it was stopped, so no file stays under the name it
 * waited at, see {@see NameTrades}. {@see StoppedSidecarMoves} calls it.
 *
 * Every file gets its old name back when the stopped run had renamed none of the ring, and its new one
 * otherwise, the subtitles and other files beside it included. The library row of each file follows it
 * once every file has a name, and the run's own list for Undo then says what happened. A trade whose
 * files cannot be renamed now, as on a disk that is away, or that Sonarr or Radarr may still go on
 * with, stays for a later attempt, however long that takes, because nothing else would give its files
 * a name again.
 */
class StoppedNameTrades
{
    /**
     * @param ?\Closure(ProcessIdentity): ProcessPresence $presenceOf Reads whether the process that wrote a row runs.
     */
    public function __construct(
        private readonly OwedNameTradeRepository     $owedTrades,
        private readonly NameTrades                  $nameTrades,
        private readonly StoppedMoveLibraryRows      $libraryRows,
        private readonly StoppedRenameFolders        $folders,
        private readonly UnfinishedManagerRenames    $managerRenames,
        private readonly StoppedRunRecord            $runRecord,
        private readonly ShortenedFileNameRepository $shortenedNames,
        private readonly KeptFileRecords             $fileRecords,
        private readonly ResultHandler               $resultHandler,
        private readonly LoggerInterface             $logger,
        private readonly ?\Closure                   $presenceOf = null,
    ) {}

    /** Finishes every trade of a stopped run that can be, and tells `$pass` what each came to. */
    public function finish(StoppedRenamePass $pass): void
    {
        $self = null;
        $rows = $this->owedTrades->all()->log($this->resultHandler, __METHOD__);
        foreach ($rows->isSuccess() ? $rows->getValue() : [] as $trade) {
            if (!$this->isGone($trade) || ($pass->dueOnly && !$trade->note->isDue($pass->now))) {
                $pass->leaveOut($trade->paths());
                continue;
            }
            $self ??= ProcessIdentity::current();
            $taken = $this->owedTrades->rows->takeOver($trade->id, $trade->writer, $self)->log($this->resultHandler, __METHOD__);
            if ($taken->isFailure() || !$taken->getValue()) {
                $pass->leaveOut($trade->paths());
                continue;
            }
            $end = $this->endOf($trade);
            if ($end->finished) {
                $this->follow($pass, $trade, $end);
                continue;
            }
            $why = $end->why ?? 'the files could not be renamed now';
            $isNews = $why !== $trade->note->why;
            $pass->leaveOut($trade->paths());
            $pass->renames[] = new StoppedRename($trade->note->jobId, self::videosOf($trade, $end), 0, $why, $isNews, true);
            if ($isNews) {
                $this->logger->info(sprintf('Files that wait for a name at %s did not get it yet, because %s. Tabularr tries again by itself.', LogText::path(dirname($trade->paths()[0] ?? '')), $why), LogCategory::forClass(self::class));
            }
            $this->owedTrades->rows->waits($trade->id, $trade->note, $why, $pass->now)->log($this->resultHandler, __METHOD__);
            $this->owedTrades->rows->takeOver($trade->id, $self, ProcessIdentity::none())->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * The path each file of every unfinished trade had before it.
     *
     * @return list<string>
     */
    public function members(): array
    {
        $rows = $this->owedTrades->all()->log($this->resultHandler, __METHOD__);
        $paths = [];
        foreach ($rows->isSuccess() ? $rows->getValue() : [] as $trade) {
            array_push($paths, ...($trade->isHoldAlone() ? [] : array_column($trade->members, 'oldPath')));
        }

        return $paths;
    }

    /** Where the files of the trade are once as much of it is done as can be done now. */
    private function endOf(OwedNameTrade $trade): NameTradeEnd
    {
        if ($trade->ended !== null || $trade->members === []) {
            return $trade->ended ?? new NameTradeEnd([]);
        }
        $before = array_map(static fn(NameTradeMember $member): string => $member->oldPath, $trade->members);
        $folders = array_values(array_unique([
            ...array_map(static fn(string $path): string => dirname($path), $before),
            ...array_map(static fn(NameTradeAside $aside): string => dirname($aside->aside, 2), $trade->asides),
        ]));
        $away = $this->folders->whyAway($folders, $trade->note, $trade->paths());
        if ($away !== null) {
            return new NameTradeEnd($before, finished: false, why: $away);
        }
        if (StoppedRenameFolders::areGone($folders)) {
            $this->logger->info('The folder of files that a stopped run left trading names is gone, so nothing is left to rename: ' . LogText::path($folders[0]) . '.', LogCategory::forClass(self::class));

            return new NameTradeEnd($before);
        }
        // A name that a media manager was asked for is its to give while the command is left.
        $isByManager = $trade->isHoldAlone() || array_any($trade->members, static fn(NameTradeMember $member): bool => !$member->byApp);
        $left = $isByManager ? $this->managerRenames->whyWait($before[0]) : null;

        return $left !== null ? new NameTradeEnd($before, finished: false, why: $left) : $this->nameTrades->finish($trade);
    }

    /** Has the library, the run's own records, and the connections follow the files of a trade that ended. */
    private function follow(StoppedRenamePass $pass, OwedNameTrade $trade, NameTradeEnd $end): void
    {
        $videos = self::videosOf($trade, $end);
        // The library still lists such a file at the path it was to get, so the next library scan finds it
        // where it is now and it keeps its history, but nobody is told that it has that name.
        $gone = array_filter($videos, $this->nameTrades->isGoneFrom(...));
        $renamed = array_filter($videos, static fn(string $now, string|int $before): bool => $now !== (string) $before, ARRAY_FILTER_USE_BOTH);
        $moves = $renamed;
        $beside = [];
        foreach ($trade->members as $place => $member) {
            $beside[$member->oldPath] = $this->besideOf($member, $end->at[$place] ?? $member->oldPath, $end->sidecars[$place] ?? []);
            foreach ($beside[$member->oldPath] as $move) {
                $moves += $move->isFolder ? SidecarFiles::filesOf($move) : [$move->oldPath => $move->newPath];
            }
        }
        if (!$trade->note->isFollowed) {
            if ($trade->ended === null) {
                $this->owedTrades->ended($trade->id, $end)->log($this->resultHandler, __METHOD__);
            }
            array_push($pass->facts, ...$this->libraryRows->followAll($moves));
            $this->fileRecords->landed($videos);
            if ($trade->restores) {
                $this->shortenedNames->putBackTogether($renamed)->log($this->resultHandler, __METHOD__);
            }
            $this->runRecord->write($trade->note->jobId, $trade->note, $trade->isHoldAlone() ? [] : array_diff_key($videos, $gone), $beside, !$trade->isHoldAlone());
            $this->owedTrades->rows->followed($trade->id)->log($this->resultHandler, __METHOD__);
        }
        if ($trade->note->asks) {
            foreach ($moves as $oldPath => $newPath) {
                $pass->changes[] = ['kind' => 'file', 'oldPath' => (string) $oldPath, 'newPath' => $newPath];
            }
        }
        $this->logger->info('A stopped run left files that were trading names, and each has a name of its own now: ' . implode(', ', array_map(LogText::path(...), $end->at)) . '.', LogCategory::forClass(self::class));
        $pass->renames[] = new StoppedRename($trade->note->jobId, array_diff_key($videos, $gone), array_sum(array_map(count(...), $beside)), null, true, !$trade->isHoldAlone(), array_map(strval(...), array_keys($gone)));
        $pass->ends[] = function () use ($trade): void {
            $this->owedTrades->rows->delete($trade->id)->log($this->resultHandler, __METHOD__);
        };
    }

    /** @return array<string, string> */
    private static function videosOf(OwedNameTrade $trade, NameTradeEnd $end): array
    {
        $videos = [];
        foreach ($trade->members as $place => $member) {
            $videos[$member->oldPath] = $end->at[$place] ?? $member->oldPath;
        }

        return $videos;
    }

    /**
     * What went along with a member, once by the path each had. A media manager renames what it knows of
     * beside its video itself, so what the trade expected to go along and is at its new path went too.
     *
     * @param list<SidecarMove> $moved
     * @return list<SidecarMove>
     */
    private function besideOf(NameTradeMember $member, string $at, array $moved): array
    {
        $beside = [];
        foreach ([...$moved, ...$at === $member->newPath ? array_filter($member->expected, $this->nameTrades->isMade(...)) : []] as $move) {
            if ($move->oldPath !== $move->newPath) {
                $beside[$move->oldPath] ??= $move;
            }
        }

        return array_values($beside);
    }

    /** Leaves the files of every trade out of a dry run's files, which moves nothing, and says what the real run would do first. */
    public function wouldFinish(StoppedRenamePass $pass): void
    {
        $rows = $this->owedTrades->all()->log($this->resultHandler, __METHOD__);
        foreach ($rows->isSuccess() ? $rows->getValue() : [] as $trade) {
            $pass->leaveOut($trade->paths());
            if ($this->isGone($trade)) {
                $this->logger->info('Would first give the files that a stopped run left trading names in ' . LogText::path(dirname($trade->paths()[0] ?? '')) . ' names of their own.', LogCategory::forClass(self::class));
            }
        }
    }

    private function isGone(OwedNameTrade $trade): bool
    {
        return ($this->presenceOf ?? StoppedWriters::presenceOf(...))($trade->writer) === ProcessPresence::Gone;
    }
}
