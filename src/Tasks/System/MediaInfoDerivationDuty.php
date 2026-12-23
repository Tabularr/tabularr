<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Background\BackgroundDuty;
use App\Core\Background\DeferredService;
use App\Core\Background\DutyWithBacklog;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\MediaInfoDerivation;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoReadFollowUp;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\Jobs\TaskJobRepository;
use Override;

/**
 * Works out again, in the background, the MediaInfo values of every file whose general row stamps an
 * older version of {@see MediaInfoDerivation} than the present one, which every file has after an
 * update that raised the version, so a fix of a rule reaches every stored file without a schema step
 * and without a person's action.
 *
 * It takes the newest files first, {@see BATCH} at a time, and stores each batch in one transaction
 * through {@see MediaInfoRepository::storeDerived()}, which writes only the values a rule works out and
 * leaves a file that was read again meanwhile to that read. A song whose music tags change goes
 * through {@see MediaInfoReadFollowUp} as a song a read tagged does, so it moves to the disc and the
 * track its tags now name. It works out from the stored rows alone, so it reads no media file, and as many batches as {@see BUDGET_SECONDS} of work allows a pass. It
 * waits while a library scan runs or waits, so the scan has the database to itself, and it rests
 * after each batch while any other task is at work, so the task keeps most of its speed and the
 * pass still goes on, see {@see REST_MILLISECONDS}. Once no file
 * waits, it looks only every {@see SETTLED_SECONDS}, because only an update or an older backup copy
 * restored brings back files of an older version, and an update restarts the background runner,
 * which looks at once.
 */
final class MediaInfoDerivationDuty implements BackgroundDuty, DutyWithBacklog
{
    /** How long after the runner starts the duty first looks, so the start is not slowed. */
    public const int FIRST_LOOK_SECONDS = 60;

    /** How long a pass works before it gives the runner back. */
    public const float BUDGET_SECONDS = 2.0;

    /** How long a pass waits while a library scan runs or waits. */
    public const int SCAN_WAIT_SECONDS = 60;

    /** How long the duty waits between two looks once no file waits. */
    public const int SETTLED_SECONDS = 3600;

    /**
     * How many files one transaction stores. The duty holds a batch's files twice, as stored and as
     * worked out, inside the background runner, which starts a new runner once it holds 96 MB, so a
     * batch stays small enough to fit beside what the runner already holds. With the Windows
     * package's PHP and a large library, a runner working batches of 500 held 110 MB, of
     * 100 held 88 MB, and of 50 held 84 MB, and 50 took no longer in all than 100.
     */
    public const int BATCH = 50;

    /**
     * How long the duty rests after each batch while a task is at work, in milliseconds. On a
     * Debian 13 guest with 2 cores, a move of 3,000 files took 22 s alone, 46 s beside a pass that
     * never rested, 30 s with a rest of 100 ms, and 27 s with one of 400 ms. A pass of 300,000 files
     * takes about 50 s there without a rest, about 11 minutes with 100 ms, and about 41 minutes with
     * 400 ms, when tasks run the whole time.
     */
    public const int REST_MILLISECONDS = 100;

    private float $nextLook;

    private readonly NewestFirstWalk $walk;

    /** @var \Closure(int): void Rests for a number of milliseconds. */
    private readonly \Closure $rest;

    /** Whether the last look found files that wait. */
    private bool $backlog = false;

    /** How many files were worked out since the list last emptied, and how many of them changed. */
    private int $stored = 0;

    private int $changed = 0;

    public function __construct(
        private readonly MediaInfoRepository $repository,
        private readonly ActiveLibraryScans $scans,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
        private readonly LoggerInterface $logger,
        private readonly MediaInfoReadFollowUp $followUp,
        private readonly TaskJobRepository $jobs,
        ?\Closure $rest = null,
    ) {
        $this->rest = $rest ?? static function (int $milliseconds): void {
            usleep($milliseconds * 1000);
        };
        $this->nextLook = $this->clock->now() + self::FIRST_LOOK_SECONDS;
        $this->walk = new NewestFirstWalk();
    }

    #[Override]
    public function name(): string
    {
        return 'mediainfo-derivation';
    }

    #[Override]
    public function hasBacklog(): bool
    {
        return $this->backlog;
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return max(0, (int) ceil($this->nextLook - $this->clock->now()));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $scanning = $this->scans->any()->log($this->handler, __METHOD__);
        if ($scanning->isFailure() || $scanning->getValue() === true) {
            $this->nextLook = $this->clock->now() + self::SCAN_WAIT_SECONDS;

            return Result::noOp();
        }
        $rests = $this->aTaskIsAtWork();
        $endsAt = $this->clock->now() + self::BUDGET_SECONDS;
        $worked = false;
        while ($this->clock->now() < $endsAt) {
            $found = $this->repository->filesWaitingForDerivation(self::BATCH, $this->walk->below, $this->walk->above)->log($this->handler, __METHOD__);
            if ($found->isFailure()) {
                $this->nextLook = $this->clock->now() + self::SCAN_WAIT_SECONDS;

                return $found;
            }
            $ids = $found->getValue();
            if ($ids === []) {
                if ($this->walk->goesOn()) {
                    continue;
                }
                $this->settle();

                return $worked ? Result::success() : Result::noOp();
            }
            $this->backlog = true;
            $this->walk->took($ids);
            $stored = $this->workOut($ids);
            if ($stored->isFailure()) {
                $this->nextLook = $this->clock->now() + self::SCAN_WAIT_SECONDS;

                return $stored;
            }
            $worked = true;
            if ($rests) {
                ($this->rest)(self::REST_MILLISECONDS);
            }
        }
        $this->nextLook = $this->clock->now();

        return Result::success();
    }

    /**
     * Whether a task runs now, asked once a pass, so a task that starts meanwhile is heeded within
     * {@see BUDGET_SECONDS}. A run that only waits in the queue does not count. A count the database
     * did not answer counts as a task at work.
     */
    private function aTaskIsAtWork(): bool
    {
        $unfinished = $this->jobs->countUnfinished()->log($this->handler, __METHOD__);

        return $unfinished->isFailure() || $unfinished->getValue()['running'] > 0;
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}

    /**
     * Works out the files `$ids` names and stores them in one transaction.
     *
     * @param list<int> $ids
     * @return Result<null>
     */
    private function workOut(array $ids): Result
    {
        $files = [];
        foreach ($ids as $id) {
            $read = $this->repository->findStoredRecordByMediaFileId($id)->log($this->handler, __METHOD__);
            $stored = $read->isSuccess() ? $read->getValue() : null;
            if ($stored instanceof MediaInfoRecord && $stored->general !== null) {
                $files[] = ['stored' => $stored, 'derived' => MediaInfoDerivation::again($stored)];
            }
        }
        if ($files === []) {
            return Result::success();
        }
        // The songs whose tags change are known only once they are stored, and nothing finds them
        // again after that, so a batch that holds a song has what follows ready before.
        if (array_any($files, static fn(array $file): bool => $file['stored']->music !== null || $file['derived']->music !== null)) {
            DeferredService::make($this->followUp);
        }
        $written = $this->repository->storeDerived($files)->log($this->handler, __METHOD__);
        if ($written->isFailure()) {
            return $written;
        }
        $counts = $written->getValue();
        $this->stored += $counts['stored'];
        $this->changed += $counts['changed'];
        // A song whose music tags the present rules changed is placed on its album again, its people
        // and its album's values follow, and its album is read by its sources, as after a read.
        if ($counts['music'] !== []) {
            $this->followUp->filesRead($counts['music']);
        }

        return Result::success();
    }

    /** Waits {@see SETTLED_SECONDS} for the next look, and says how many files were worked out since the list last emptied. */
    private function settle(): void
    {
        $this->nextLook = $this->clock->now() + self::SETTLED_SECONDS;
        $this->backlog = false;
        if ($this->stored > 0) {
            $this->logger->info(sprintf(
                'Worked out the MediaInfo values of %s again by the present rules, of which %s changed.',
                CountFormatter::withNoun($this->stored, 'file', 'files'),
                CountFormatter::format($this->changed),
            ), LogCategory::forClass(self::class));
            $this->stored = 0;
            $this->changed = 0;
        }
    }
}
