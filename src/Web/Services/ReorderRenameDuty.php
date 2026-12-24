<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Background\BackgroundDuty;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\EpisodeRename\OwedReorder;
use App\MetadataProvider\EpisodeRename\OwedReorderRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\User\Rename\RenameToEpisodeOrder;
use Override;

/**
 * Queues the rename a person asked for in Reorder Files when the process that kept the choices was
 * killed before it queued it.
 *
 * {@see ReorderFiles} writes down what the person chose before it keeps the first choice, so a row whose
 * process is gone names a request that did not end. The choices are kept again, because the process may
 * have kept only some of them, and the rename is queued once: a run of it on the series since then with
 * the same parts says that the process was killed after it queued the run and before it deleted the row.
 * The rename works on the folder the series is in now, and a series the library no longer has needs none.
 */
final class ReorderRenameDuty implements BackgroundDuty
{
    private const int TICK_SECONDS = 30;

    /**
     * When a row counts as left although its process runs, because a request that failed inside a server
     * that goes on leaves its row too, and no request works this long.
     */
    private const int LONGEST_REQUEST_SECONDS = 600;

    private ?float $lastTick = null;

    /**
     * @param \Closure(): ReorderRename $rename Made only when a row is left, because it brings the review of the episode orders with it.
     * @param ?\Closure(ProcessIdentity): ProcessPresence $presenceOf Reads whether the process that wrote a row runs.
     */
    public function __construct(
        private readonly OwedReorderRepository $owed,
        private readonly \Closure              $rename,
        private readonly TaskJobRepository     $jobs,
        private readonly TaskRegistry          $taskRegistry,
        private readonly MonotonicClock        $clock,
        private readonly ResultHandler         $resultHandler,
        private readonly LoggerInterface       $logger,
        private readonly ?\Closure             $presenceOf = null,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'reorder-renames';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastTick === null ? 0
            : max(0, (int) ceil(self::TICK_SECONDS - ($this->clock->now() - $this->lastTick)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $this->lastTick = $this->clock->now();
        $rows = $this->owed->all()->log($this->resultHandler, __METHOD__);
        $left = array_filter($rows->isSuccess() ? $rows->getValue() : [], $this->isLeft(...));
        foreach ($left as $reorder) {
            $this->finish($reorder);
        }

        return $left === [] ? Result::noOp() : Result::success();
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}

    private function isLeft(OwedReorder $reorder): bool
    {
        $presence = $this->presenceOf !== null ? ($this->presenceOf)($reorder->writer) : $reorder->writer->presence();

        return $presence === ProcessPresence::Gone || $reorder->writtenAt + self::LONGEST_REQUEST_SECONDS < time();
    }

    private function finish(OwedReorder $reorder): void
    {
        $category = LogCategory::forClass(self::class);
        $runs = $this->jobs->createdSince($this->taskRegistry->keyFor(RenameToEpisodeOrder::class), DbClock::fromTimestamp($reorder->writtenAt))->log($this->resultHandler, __METHOD__);
        if ($runs->isFailure()) {
            return;
        }
        $rename = ($this->rename)();
        $now = $rename->inItsFolderNow($reorder)->log($this->resultHandler, __METHOD__);
        if ($now->isFailure()) {
            return;
        }
        $asked = $now->getValue();
        $folders = array_map(PathNormalizer::normalize(...), [$reorder->titlePath, $asked->titlePath ?? $reorder->titlePath]);
        $isQueued = array_any($runs->getValue(), static fn(TaskJob $run): bool => Cast::toString($run->options[RenameToEpisodeOrder::CHOSEN_PARTS] ?? '') === $reorder->chosenParts
            && array_any($run->targetPaths, static fn(string $path): bool => in_array(PathNormalizer::normalize($path), $folders, true)));
        if ($asked === null) {
            $this->logger->info(NameMark::fromStars('Tabularr was stopped before *Reorder Files* queued its rename, and the library no longer has the series that was in ') . LogText::path($reorder->titlePath) . ', so nothing is renamed.', $category);
        } elseif (!$isQueued) {
            $queued = $rename->carryOut($asked);
            // A database that is busy now is free again at a later pass.
            if ($queued->isDatabaseFailure()) {
                $queued->log($this->resultHandler, __METHOD__);

                return;
            }
            if ($queued->isSuccess()) {
                $this->logger->info(NameMark::fromStars('Tabularr was stopped before *Reorder Files* queued its rename, so *Rename Files to Episode Order* is queued now for ') . LogText::path($asked->titlePath) . '.', $category);
            } else {
                $this->logger->warning(NameMark::fromStars('Tabularr was stopped before *Reorder Files* queued its rename for ') . LogText::path($asked->titlePath) . NameMark::fromStars(', and *Rename Files to Episode Order* could not be queued now: ') . rtrim(ReaderMessage::of($queued), '.') . NameMark::fromStars('. Open *Reorder Files* again on the series.'), $category);
            }
        }
        $this->owed->delete($reorder->id)->log($this->resultHandler, __METHOD__);
    }
}
