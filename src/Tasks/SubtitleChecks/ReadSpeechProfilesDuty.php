<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleChecks;

use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckStore;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileAsks;
use App\Tasks\Execution\AfterStartupLauncher;
use App\Tasks\Execution\BackgroundTaskRoom;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\ReadSpeechProfilesSystemTask;
use Override;

/**
 * Starts Read Audio for Subtitle Checks from the background runner while a video's speech profile is
 * asked for or a check of a subtitle against the speech waits, so a profile is read and a check
 * runs in a queued task and never on a page load, a preview, or a scan.
 *
 * Every {@see TICK_SECONDS} seconds it reads the time of the latest waiting ask and of the latest
 * waiting check, which an index answers at once. It starts nothing while a run of the task is unfinished or a library scan
 * runs or waits, and starts the run after them. When a run left asks waiting and nothing was
 * asked since, as a canceled run does, it waits before the next, twice as long each time up to
 * {@see LONGEST_WAIT_SECONDS}, so asks no run settles start no run after run.
 *
 * What a run left is what waits once it changed what waits and every waiting ask and check was
 * asked before a run of the task was queued, which it reads from the job rows as
 * {@see \App\Tasks\System\ScanFeedFollowUpDuty} does. The wait counts from then, so a run that
 * checked one subtitle and left another waiting for its track to be extracted is not followed at
 * once by a run that finds nothing to do, while an ask made during a run starts the next at once.
 *
 * A run it starts in the first minutes after Tabularr started waits until the startup wait ends,
 * through {@see AfterStartupLauncher}, unless a check a person asked for, as from Sync to Audio,
 * waits, because a person is never held by it: then the run starts at once, and a run that waits
 * for the end of the startup wait is started now. Such a check also goes first when
 * {@see BackgroundTaskRoom} has no memory for every run that asks.
 */
final class ReadSpeechProfilesDuty implements BackgroundDuty
{
    /** How often the duty looks, so an ask is read within seconds. */
    private const int TICK_SECONDS = 5;

    /** The first wait after a run that left asks waiting with nothing asked since. */
    private const int FIRST_WAIT_SECONDS = 60;

    /** The longest such wait. */
    private const int LONGEST_WAIT_SECONDS = 3600;

    /** What a run reads, on its card's Target line, which also says when a run held by the startup wait starts. */
    public const string TARGET_SUMMARY = 'Every video whose audio a subtitle check waits for.';

    /** The line on the Tasks page of a run held by the startup wait that a person's check starts now. */
    public const string BROUGHT_FORWARD_LINE = 'Starts now, because a check you asked for waits for it.';

    private ?float $lastTick = null;

    /** The state of the asks when the last run started, and when that was. */
    private ?string $launchedFor = null;
    private float $launchedAt = 0.0;
    private int $wait = self::FIRST_WAIT_SECONDS;

    public function __construct(
        private readonly SpeechProfileAsks $asks,
        private readonly SpeechCheckStore $checks,
        private readonly ActiveLibraryScans $scans,
        private readonly BackgroundTaskRoom $room,
        private readonly AfterStartupLauncher $launcher,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskJobRepository $jobs,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'read-speech-profiles';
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
        $now = $this->clock->now();
        $this->lastTick = $now;

        $owed = $this->asks->owedState()->log($this->handler, __METHOD__);
        $checks = $this->checks->owedState()->log($this->handler, __METHOD__);
        if ($owed->isFailure() || $checks->isFailure() || ($owed->getValue() === '' && $checks->getValue() === '')) {
            $this->launchedFor = null;
            $this->wait = self::FIRST_WAIT_SECONDS;

            return Result::noOp();
        }
        $state = $owed->getValue() . '#' . $checks->getValue();
        $taskKey = $this->taskRegistry->keyFor(ReadSpeechProfilesSystemTask::class);
        $waitsForMemory = $this->room->isWaiting($taskKey);
        if ($waitsForMemory) {
            // The last run ended for another one, so the next waits for nothing but the memory.
            $this->launchedFor = null;
        } elseif ($state !== $this->launchedFor && $this->leftByARun($taskKey, $owed->getValue(), $checks->getValue())) {
            // A run changed what waits and left the rest, so the next run waits for it from now.
            $this->launchedFor = $state;
            $this->launchedAt = $now;
            $this->wait = self::FIRST_WAIT_SECONDS;
        }
        if ($state === $this->launchedFor && $now - $this->launchedAt < $this->wait) {
            return Result::noOp();
        }

        $active = $this->jobs->countActiveByTaskKey($taskKey)->log($this->handler, __METHOD__);
        if ($active->isFailure()) {
            return Result::noOp();
        }
        $forAPerson = $this->personWaits();
        if ($active->getValue() > 0) {
            if ($forAPerson && ($this->launcher->holds() || $waitsForMemory) && $this->room->mayStart($taskKey, true)) {
                $this->launcher->bringForward($taskKey, self::BROUGHT_FORWARD_LINE)->log($this->handler, __METHOD__);
            }

            return Result::noOp();
        }
        $scanning = $this->scans->any()->log($this->handler, __METHOD__);
        if ($scanning->isFailure() || $scanning->getValue() === true) {
            return Result::noOp();
        }
        if (!$this->room->mayStart($taskKey, $forAPerson)) {
            return Result::noOp();
        }

        if ($state === $this->launchedFor) {
            // The last run left asks waiting and nothing was asked since, so the next waits longer.
            $this->wait = min(self::LONGEST_WAIT_SECONDS, $this->wait * 2);
        } else {
            $this->wait = self::FIRST_WAIT_SECONDS;
        }
        $this->launchedFor = $state;
        $this->launchedAt = $now;
        $launched = $this->launcher->launch([
            'task_key'       => $taskKey,
            'trigger_source' => 'auto',
            'target_summary' => self::TARGET_SUMMARY,
        ], $forAPerson)->log($this->handler, __METHOD__);

        return $launched->isFailure() ? Result::noOp() : Result::success();
    }

    /**
     * Whether a check a person asked for waits, so the run goes before every other run that
     * Tabularr starts by itself: the startup wait does not hold it, and it starts beside the runs
     * at work while there is memory for it.
     */
    private function personWaits(): bool
    {
        $waits = $this->checks->personWaits()->log($this->handler, __METHOD__);

        return $waits->isSuccess() && $waits->getValue();
    }

    /**
     * Whether every waiting ask and check was asked before a run of the task was queued, so that
     * run had them in front of it. Each state begins with the time of its latest waiting ask or
     * check, see {@see SpeechProfileAsks::owedState()}, and an empty state has none.
     */
    private function leftByARun(string $taskKey, string $owedState, string $checksState): bool
    {
        $latest = max((string) strstr($owedState . '|', '|', true), (string) strstr($checksState . '|', '|', true));
        if ($latest === '') {
            return false;
        }
        $queued = $this->jobs->countCreatedSince($taskKey, $latest)->log($this->handler, __METHOD__);

        return $queued->isSuccess() && $queued->getValue() > 0;
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}
}
