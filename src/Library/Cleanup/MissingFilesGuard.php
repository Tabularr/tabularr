<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Config\AppSettingsRepository;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\RecentlyMissingFileRepository;
use App\Library\ValueObjects\ScanStart;

/**
 * Decides whether a scan may mark its missing files, over {@see BulkDeletionGuard}.
 *
 * A person's scan is judged by its own files. An automatic scan is judged by its own files
 * together with the ones automatic scans marked missing in the last day that are still missing,
 * so several small scans are held to the limit one large scan is. The earlier files are read
 * from `media_files`. See docs/LIBRARY_BULK_DELETION_GUARD.md "What in one go means".
 */
final readonly class MissingFilesGuard
{
    public const string STATE_KEY = 'library.missing_files_guard';

    public function __construct(
        private BulkDeletionGuard             $bulkDeletionGuard,
        private MediaFileScopeRepository      $mediaFileScopeRepository,
        private RecentlyMissingFileRepository $recentlyMissingFiles,
        private AppSettingsRepository         $appSettings,
    ) {}

    /** Whether the guard is on, asked before {@see judge()} counts anything. */
    public function isEnabled(): bool
    {
        return $this->bulkDeletionGuard->isEnabled();
    }

    /**
     * Measures `$paths` against the limit, outside the write transaction, because counting the
     * live files of a large library takes 0.2 s.
     *
     * @param non-empty-list<string> $paths
     * @return Result<MissingFilesJudgment>
     */
    public function judge(array $paths, ScanStart $start): Result
    {
        $now = time();
        $judgedAt = DbClock::fromTimestamp($now);
        [$since, $until] = self::window($now);
        $marked = 0;
        $deleted = 0;
        if ($start === ScanStart::Automatic) {
            // The files already marked in this second, which are among the earlier ones below.
            $markedRead = $this->recentlyMissingFiles->countMarkedSince($judgedAt);
            if ($markedRead->isFailure()) {
                return $markedRead;
            }
            $marked = $markedRead->getValue();
            $deletedRead = $this->recentlyMissingFiles->countDeletedBetween($since, $until);
            if ($deletedRead->isFailure()) {
                return $deletedRead;
            }
            $deleted = $deletedRead->getValue();
        }
        $live = $this->mediaFileScopeRepository->countLiveFiles();
        if ($live->isFailure()) {
            return $live;
        }

        // The earlier files are counted one by one only when every row deleted in the window
        // would be past the limit with these, which a library's ordinary day is not.
        $most = $this->bulkDeletionGuard->assess(count($paths), $live->getValue(), $deleted);
        if ($deleted === 0 || !$most->trips()) {
            return self::judged(new MissingFilesJudgment($most, $judgedAt, $marked));
        }

        $stored = $this->state();
        if ($stored->isFailure()) {
            return $stored;
        }
        $earlier = $this->recentlyMissingFiles->countStillMissing($since, $until, $stored->getValue()->within($since, $until)->counts(...));
        if ($earlier->isFailure()) {
            return $earlier;
        }
        // A file of this scan that another scan has marked by now is among the earlier ones.
        $own = $this->recentlyMissingFiles->countLiveAmong($paths);
        if ($own->isFailure()) {
            return $own;
        }

        return self::judged(new MissingFilesJudgment(
            $this->bulkDeletionGuard->assess($own->getValue(), $live->getValue(), $earlier->getValue()),
            $judgedAt,
            $marked,
        ));
    }

    /**
     * `$judgment` with the files other scans marked since it was made, read in the write
     * transaction that marks this scan's. Past the limit, the caller judges again outside the
     * transaction, where each file is counted once.
     *
     * @return Result<BulkDeletionAssessment>
     */
    public function withMarkedSince(MissingFilesJudgment $judgment, ScanStart $start): Result
    {
        $assessment = $judgment->assessment;
        if ($start === ScanStart::Automatic) {
            $marked = $this->recentlyMissingFiles->countMarkedSince($judgment->judgedAt);
            if ($marked->isFailure()) {
                return $marked;
            }
            $since = max(0, $marked->getValue() - $judgment->markedBefore);
            $assessment = $this->bulkDeletionGuard->assess(
                $assessment->affected,
                $assessment->liveTotal - $since,
                $assessment->earlier + $since,
            );
        }

        return Result::successWithObject($assessment, 'Judged with the files marked since.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Picks the `deleted_at` of the files a scan is about to mark, and records whose they are.
     * Runs in the write transaction that marks them.
     *
     * A person's scan and an automatic one never share a value, because it is what tells their
     * files apart. Passing an automatic scan settles a refusal that its files would fit beside.
     * Either one settles the refused scans whose folders it read.
     *
     * @param MissingFilesConfirmation|null $read What the scan read, or null when it read no
     *        folder or nothing awaits it.
     * @return Result<string>
     */
    public function beginMarking(ScanStart $start, int $files, ?MissingFilesJudgment $judgment, ?MissingFilesConfirmation $read): Result
    {
        $now = time();
        $stored = $this->state();
        if ($stored->isFailure()) {
            return $stored;
        }
        $before = $stored->getValue();
        $state = $before->within(...self::window($now));
        if ($read !== null) {
            $state = $state->settledBy($read);
        }
        $at = DbClock::fromTimestamp($now);

        if ($start === ScanStart::Automatic) {
            while (in_array($at, $state->personMarks, true)) {
                $at = DbClock::fromTimestamp(++$now);
            }
            if ($state->refusalStands() && $judgment !== null && !$this->wouldStillRefuse($judgment->assessment, $state)) {
                $state = $state->withoutRefusal();
            }

            return $this->store($before, $state, $at);
        }

        if ($files > 0) {
            for (;;) {
                $taken = $this->recentlyMissingFiles->anyMissingAt($at);
                if ($taken->isFailure()) {
                    return $taken;
                }
                if (!$taken->getValue()) {
                    break;
                }
                $at = DbClock::fromTimestamp(++$now);
            }
            $state = $state->withPersonMark($at, $files);
        }
        if ($read !== null && $read->canBeKept() && $state->refusalStands()) {
            $state = $state->withConfirmation($read);
        }

        return $this->store($before, $state, $at);
    }

    /**
     * Records that a scan was refused, and answers whether to warn about it. A scan past the
     * limit by itself always is. One stopped by the scans before it is once, until the refusal
     * is settled or a day passes. Runs in a write transaction, so two scans refused at once warn
     * once.
     *
     * @param list<string> $paths The folders that hold its files. No path means every library.
     * @param list<string> $unread The folders it could not read.
     * @return Result<bool>
     */
    public function recordRefusal(BulkDeletionAssessment $assessment, ScanStart $start, array $paths, array $unread = []): Result
    {
        $now = time();
        $stored = $this->state();
        if ($stored->isFailure()) {
            return $stored;
        }
        $before = $stored->getValue();
        $state = $before->within(...self::window($now));
        $at = DbClock::fromTimestamp($now);
        // A person's refused scan holds back no automatic one, so it is reported and no more.
        $refused = $start === ScanStart::Automatic
            ? $state->withRefusal($at, $assessment->affected, !$assessment->tripsAlone())
            : $state;
        $write = $this->store($before, $refused->withRefusedScan(MissingFilesRefusal::of($at, $paths, $unread, $assessment)), $at);
        if ($write->isFailure()) {
            return $write;
        }

        return Result::successWithBool($assessment->tripsAlone() || !$state->reported, 'Refusal recorded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a scan has a refusal to settle, asked before it works out what it read.
     *
     * @return Result<bool>
     */
    public function awaitsReading(ScanStart $start): Result
    {
        $stored = $this->state();
        if ($stored->isFailure()) {
            return $stored;
        }

        $state = $stored->getValue();

        return Result::successWithBool(
            $state->refusals !== [] || ($start === ScanStart::Person && $state->within(...self::window(time()))->refusalStands()),
            'Read whether a refusal stands.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** Whether the files of the standing refusal would be refused again beside this scan's. */
    private function wouldStillRefuse(BulkDeletionAssessment $assessment, MissingFilesGuardState $state): bool
    {
        return $this->bulkDeletionGuard
            ->assess($assessment->affected + $state->refusedFiles, $assessment->liveTotal, $assessment->earlier)
            ->trips();
    }

    /**
     * What counts as lately: the last day, and a time still to come no further off than that. A
     * row a wrong clock dated years ahead would otherwise count until then.
     *
     * @return array{string, string}
     */
    private static function window(int $now): array
    {
        return [
            DbClock::fromTimestamp($now - SettingsRegistry::BULK_DELETE_GUARD_WINDOW_SECONDS),
            DbClock::fromTimestamp($now + SettingsRegistry::BULK_DELETE_GUARD_WINDOW_SECONDS),
        ];
    }

    /** @return Result<MissingFilesGuardState> */
    private function state(): Result
    {
        $stored = $this->appSettings->getByKey(self::STATE_KEY);
        if ($stored->isFailure()) {
            return $stored;
        }
        $value = $stored->getValue()['value'] ?? [];

        return Result::successWithObject(
            MissingFilesGuardState::fromStored(is_array($value) ? $value : []),
            'Loaded the missing files guard state.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<string> */
    private function store(MissingFilesGuardState $before, MissingFilesGuardState $state, string $at): Result
    {
        if ($state->toStored() !== $before->toStored()) {
            $write = $this->appSettings->upsertJson(self::STATE_KEY, $state->toStored());
            if ($write->isFailure()) {
                return $write;
            }
        }

        return self::marked($at);
    }

    /** @return Result<string> */
    private static function marked(string $at): Result
    {
        return Result::successWithString($at, 'Picked the time the files are marked at.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<MissingFilesJudgment> */
    private static function judged(MissingFilesJudgment $judgment): Result
    {
        return Result::successWithObject($judgment, 'Judged the missing files.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
