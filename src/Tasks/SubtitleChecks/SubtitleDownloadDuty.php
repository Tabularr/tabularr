<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleChecks;

use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\Background\DeferredService;
use App\Core\Background\DutyWithBacklog;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadReader;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadRepository;
use App\MediaProcessing\Subtitles\Downloads\SubtitleReadDeadline;
use Override;

/**
 * Reads a subtitle manager's history for the subtitles of New Subtitles, from the background
 * runner, and never from a trigger's request or a page's request.
 *
 * One pass reads at most {@see SettingsRegistry::SUBTITLE_DOWNLOAD_READ_BATCH} subtitles, and asks
 * about no further subtitle once {@see PASS_SECONDS} have passed, so a slow subtitle manager does
 * not hold the runner. It takes the subtitles in this order until the pass is full:
 *
 * 1. The rows an open New Subtitles page asked for, because a person is looking at them.
 * 2. The rows a Bazarr trigger reported in the last
 *    {@see SettingsRegistry::SUBTITLE_DOWNLOAD_READ_WINDOW_SECONDS} seconds. Bazarr calls the
 *    trigger before it writes the download into its history, so a subtitle the history does not
 *    list yet is read again {@see READS} times at least {@see REREAD_SECONDS} apart.
 * 3. Every other row with no stored read, such as a subtitle a scan found or one that was on
 *    the page before the connection existed. A subtitle the history does not list is stored as
 *    not listed, so each of these is read once. After a look that found none, these are left
 *    out for {@see SettingsRegistry::SUBTITLE_DOWNLOAD_UNREAD_IDLE_SECONDS} seconds.
 *
 * After a pass it tells the open pages which rows it stored a read of, so each draws its source
 * without a reload. A full pass is followed by the next after {@see BUSY_SECONDS} seconds, so
 * the other duties of the runner get their turn between two passes, and otherwise it looks
 * again every {@see TICK_SECONDS} seconds. A pass that stored nothing means that no subtitle
 * manager answered, so for {@see AWAY_SECONDS} seconds only the rows a page asks for are read,
 * once each, and the runner does not wait on a service that is away at every look. The asks of
 * such a pass wait those seconds too, so a page drawn again does not ask a failing subtitle
 * manager again at once, and the pages are told, so each of those rows says that the subtitle
 * manager did not answer and when Tabularr asks again. The time of that pass is kept in
 * runtime.db beside the asks, so a restart of the background runner within those seconds keeps
 * them. Nothing runs while no subtitle manager connection can answer.
 */
final class SubtitleDownloadDuty implements BackgroundDuty, DutyWithBacklog
{
    /** How long the duty waits between two looks while nothing is owed, so a row a page asked for is read within seconds. */
    private const int TICK_SECONDS = 5;

    /** How long it waits after a full pass before the next. */
    private const int BUSY_SECONDS = 2;

    /** How long only the rows a page asks for are read after a pass no subtitle manager answered. */
    private const int AWAY_SECONDS = 300;

    /** How many reads a subtitle the history does not list gets in the read window. */
    private const int READS = 4;

    /** How long a subtitle the history did not list waits for the next read. */
    private const int REREAD_SECONDS = 30;

    /**
     * How long a pass asks the subtitle manager about further subtitles. The runner counts as
     * stopped when it has not checked in for {@see SettingsRegistry::BACKGROUND_STALE_SECONDS},
     * and a pass holds it, so a subtitle manager that answers each request slowly, but within
     * {@see SettingsRegistry::BAZARR_API_TIMEOUT_SECONDS}, is asked about the rest in the next
     * pass. A request started just before this time, and the one after it of the same subtitle,
     * still end well inside the 90 seconds.
     */
    public const int PASS_SECONDS = 20;

    private ?float $lastTick = null;

    private int $wait = self::TICK_SECONDS;

    private ?float $awaySince = null;

    /** Whether the time of the last pass that stored nothing was taken from runtime.db since the runner started. */
    private bool $awayRead = false;

    private ?float $noneUnreadSince = null;

    public function __construct(
        private readonly SubtitleDownloadReader $reader,
        private readonly SubtitleDownloadRepository $repository,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
        private readonly NewSubtitlesNotifier $notifier,
    ) {}

    /** Whether the last pass read a full batch, so more downloads wait to be read at once. */
    #[Override]
    public function hasBacklog(): bool
    {
        return $this->wait === self::BUSY_SECONDS;
    }

    #[Override]
    public function name(): string
    {
        return 'subtitle-downloads';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastTick === null ? 0
            : max(0, (int) ceil($this->wait - ($this->clock->now() - $this->lastTick)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $this->lastTick = $this->clock->now();
        $this->wait = self::TICK_SECONDS;
        if (!$this->reader->hasReader()) {
            return Result::noOp();
        }
        $this->readAwayOnce();
        $batch = SettingsRegistry::SUBTITLE_DOWNLOAD_READ_BATCH;
        $asked = $this->take($this->repository->asked($batch), [], $batch);
        $pass = $asked;
        if (!$this->away()) {
            $pass = $this->take(
                $this->repository->owed(SettingsRegistry::SUBTITLE_DOWNLOAD_READ_WINDOW_SECONDS, self::READS, self::REREAD_SECONDS, $batch),
                $pass,
                $batch,
            );
            $pass = $this->takeUnread($pass, $batch);
        }
        if ($pass === []) {
            return Result::noOp();
        }
        // A read that is stored is told to the pages.
        DeferredService::make($this->notifier);
        $read = $this->reader->read($pass, SubtitleReadDeadline::after($this->clock, self::PASS_SECONDS))->log($this->handler, __METHOD__);
        $stored = $read->isSuccess() ? $read->getValue() : [];
        if ($stored === []) {
            $this->awaySince = $this->clock->now();
            $this->repository->recordAway()->log($this->handler, __METHOD__);
            if ($asked !== []) {
                // The rows a person is looking at are asked about again when the subtitle manager
                // is read again, and their rows say so.
                $this->repository->askAgainAfter($asked, self::AWAY_SECONDS)->log($this->handler, __METHOD__);
                $this->notifier->downloadsRead($asked);
            }

            return Result::noOp();
        }
        if ($asked !== []) {
            $this->repository->endAsks($asked)->log($this->handler, __METHOD__);
        }
        if ($this->awaySince !== null) {
            $this->repository->endAway()->log($this->handler, __METHOD__);
            $this->awaySince = null;
        }
        // A row whose ask ended without a read, because the subtitle manager failed on that
        // subtitle alone or the pass ran out of time, is drawn again too, so it no longer says a
        // time Tabularr asks again at that has passed.
        $this->notifier->downloadsRead(array_values(array_unique([...$stored, ...$asked])));
        if (count($pass) >= $batch) {
            $this->wait = self::BUSY_SECONDS;
        }

        return Result::success();
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}

    /**
     * Takes the time of the last pass that stored nothing from runtime.db at the first look after
     * the runner starts, so a restart within {@see AWAY_SECONDS} seconds of such a pass keeps
     * reading only the rows a page asks for until the time those rows say. A kept time that is
     * older is taken too, so the next pass that stores a read forgets it. A read that fails counts
     * as no such pass, which costs one pass against a subtitle manager that may be away.
     */
    private function readAwayOnce(): void
    {
        if ($this->awayRead) {
            return;
        }
        $this->awayRead = true;
        $since = $this->repository->secondsSinceAway()->log($this->handler, __METHOD__);
        $seconds = $since->isSuccess() ? $since->getValue() : null;
        if (is_int($seconds)) {
            $this->awaySince = $this->clock->now() - $seconds;
        }
    }

    /** Whether the last pass that stored nothing is less than {@see AWAY_SECONDS} seconds ago. */
    private function away(): bool
    {
        return $this->awaySince !== null && $this->clock->now() - $this->awaySince < self::AWAY_SECONDS;
    }

    /**
     * The pass with the rows that only lack a read added, unless a look found none less than
     * {@see SettingsRegistry::SUBTITLE_DOWNLOAD_UNREAD_IDLE_SECONDS} seconds ago.
     *
     * @param list<int> $pass
     * @return list<int>
     */
    private function takeUnread(array $pass, int $limit): array
    {
        if ($this->noneUnreadSince !== null && $this->clock->now() - $this->noneUnreadSince < SettingsRegistry::SUBTITLE_DOWNLOAD_UNREAD_IDLE_SECONDS) {
            return $pass;
        }
        $unread = $this->repository->unread($limit);
        $this->noneUnreadSince = $unread->isSuccess() && $unread->getValue() === [] ? $this->clock->now() : null;

        return $this->take($unread, $pass, $limit);
    }

    /**
     * The pass with the ids of this read added after those it holds, up to the size of a pass.
     * A read that fails adds nothing.
     *
     * @param Result<list<int>> $found
     * @param list<int> $pass
     * @return list<int>
     */
    private function take(Result $found, array $pass, int $limit): array
    {
        $found->log($this->handler, __METHOD__);
        if ($found->isFailure()) {
            return $pass;
        }

        return array_slice(array_values(array_unique([...$pass, ...$found->getValue()])), 0, $limit);
    }
}
