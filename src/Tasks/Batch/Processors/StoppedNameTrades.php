<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\NameTrades;
use App\Library\Rename\OwedNameTrade;
use App\Library\Rename\OwedNameTradeRepository;
use App\Library\Rename\SidecarFiles;
use App\Tasks\Batch\Results\MediaMutationFact;

/**
 * Finishes the trades of names that a run left when it was stopped, at the start of the next run of a
 * task that writes files, so no file stays under the name it waited at, see {@see NameTrades}.
 *
 * Every file gets its old name back when the stopped run had renamed none of the ring, and its new one
 * otherwise, the subtitles and other files beside it included, and the library row of each file
 * follows it. A file that cannot be renamed now, as on a share that is away, stays for a later run,
 * however long that takes, because nothing else would give it a name again.
 */
class StoppedNameTrades
{
    /** @var list<string> The paths of the trades another live run has at work. */
    private array $leftOut = [];

    /**
     * @param ?\Closure(ProcessIdentity): ProcessPresence $presenceOf Reads whether the process that wrote a row runs, {@see ProcessIdentity::presence()} by default.
     */
    public function __construct(
        private readonly OwedNameTradeRepository $owedTrades,
        private readonly NameTrades              $nameTrades,
        private readonly StoppedMoveLibraryRows  $libraryRows,
        private readonly ResultHandler           $resultHandler,
        private readonly LoggerInterface         $logger,
        private readonly ?\Closure               $presenceOf = null,
    ) {}

    /**
     * Finishes every trade of a stopped run, and gives the path changes a media server hears of and
     * the library rows that followed.
     *
     * @return array{changes: list<array{kind: string, oldPath: string, newPath: string}>, facts: list<MediaMutationFact>}
     */
    public function finish(): array
    {
        $this->leftOut = [];
        $changes = [];
        $facts = [];
        $self = null;
        $rows = $this->owedTrades->all()->log($this->resultHandler, __METHOD__);
        foreach ($rows->isSuccess() ? $rows->getValue() : [] as $trade) {
            if (!$this->isGone($trade)) {
                $this->leftOut = [...$this->leftOut, ...$trade->paths()];
                continue;
            }
            $self ??= ProcessIdentity::current();
            $taken = $this->owedTrades->takeOver($trade->id, $trade->writer, $self)->log($this->resultHandler, __METHOD__);
            if ($taken->isFailure() || !$taken->getValue()) {
                $this->leftOut = [...$this->leftOut, ...$trade->paths()];
                continue;
            }
            $end = $this->nameTrades->finish($trade);
            $moves = [];
            foreach ($trade->members as $place => $member) {
                $now = $end->at[$place] ?? $member->oldPath;
                if ($now !== $member->oldPath) {
                    $moves[$member->oldPath] = $now;
                }
            }
            foreach ($end->sidecars as $sidecars) {
                foreach ($sidecars as $move) {
                    if ($move->oldPath !== $move->newPath) {
                        $moves += $move->isFolder ? SidecarFiles::filesOf($move) : [$move->oldPath => $move->newPath];
                    }
                }
            }
            $facts = [...$facts, ...$this->libraryRows->followAll($moves)];
            foreach ($moves as $oldPath => $newPath) {
                $changes[] = ['kind' => 'file', 'oldPath' => (string) $oldPath, 'newPath' => $newPath];
            }
            $this->logger->info('A stopped run left files that were trading names, and each has a name of its own now: ' . implode(', ', array_map(LogText::path(...), $end->at)) . '.', LogCategory::forClass(self::class));
            if ($end->finished) {
                $this->owedTrades->delete($trade->id)->log($this->resultHandler, __METHOD__);
                continue;
            }
            $this->leftOut = [...$this->leftOut, ...$trade->paths()];
            if ($trade->unfinishedSince < 1) {
                $this->logger->info(sprintf('Files that wait for a name at %s did not get it yet, because %s, so a later run of a task that changes files gives it to them.', LogText::path(dirname($trade->paths()[0] ?? '')), $end->why ?? 'they could not be renamed now'), LogCategory::forClass(self::class));
            }
            $this->owedTrades->markUnfinished($trade->id, time())->log($this->resultHandler, __METHOD__);
            $this->owedTrades->takeOver($trade->id, $self, $trade->writer)->log($this->resultHandler, __METHOD__);
        }

        return ['changes' => $changes, 'facts' => $facts];
    }

    /** Leaves the files of every written down trade out of a dry run's files, which moves nothing. */
    public function wouldFinish(): void
    {
        $this->leftOut = [];
        $rows = $this->owedTrades->all()->log($this->resultHandler, __METHOD__);
        foreach ($rows->isSuccess() ? $rows->getValue() : [] as $trade) {
            $this->leftOut = [...$this->leftOut, ...$trade->paths()];
            if ($this->isGone($trade)) {
                $this->logger->info('Would first give the files that a stopped run left trading names in ' . LogText::path(dirname($trade->paths()[0] ?? '')) . ' names of their own.', LogCategory::forClass(self::class));
            }
        }
    }

    /**
     * The paths this run leaves out of its own files, because another run has them in a trade, or
     * because a trade is not finished.
     *
     * @return list<string>
     */
    public function leftOut(): array
    {
        return $this->leftOut;
    }

    private function isGone(OwedNameTrade $trade): bool
    {
        return ($this->presenceOf ?? static fn(ProcessIdentity $writer): ProcessPresence => $writer->presence())($trade->writer) === ProcessPresence::Gone;
    }
}
