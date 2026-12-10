<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleChecks;

use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Speech\SpeechChecks;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileAsks;
use App\Tasks\Execution\TaskHandler;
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
 */
final class ReadSpeechProfilesDuty implements BackgroundDuty
{
    /** How often the duty looks, so an ask is read within seconds. */
    private const int TICK_SECONDS = 5;

    /** The first wait after a run that left asks waiting with nothing asked since. */
    private const int FIRST_WAIT_SECONDS = 60;

    /** The longest such wait. */
    private const int LONGEST_WAIT_SECONDS = 3600;

    private ?float $lastTick = null;

    /** The state of the asks when the last run started, and when that was. */
    private ?string $launchedFor = null;
    private float $launchedAt = 0.0;
    private int $wait = self::FIRST_WAIT_SECONDS;

    public function __construct(
        private readonly SpeechProfileAsks $asks,
        private readonly SpeechChecks $checks,
        private readonly ActiveLibraryScans $scans,
        private readonly TaskHandler $taskHandler,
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
        if ($state === $this->launchedFor && $now - $this->launchedAt < $this->wait) {
            return Result::noOp();
        }

        $taskKey = $this->taskRegistry->keyFor(ReadSpeechProfilesSystemTask::class);
        $active = $this->jobs->countActiveByTaskKey($taskKey)->log($this->handler, __METHOD__);
        if ($active->isFailure() || $active->getValue() > 0) {
            return Result::noOp();
        }
        $scanning = $this->scans->any()->log($this->handler, __METHOD__);
        if ($scanning->isFailure() || $scanning->getValue() === true) {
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
        $launched = $this->taskHandler->launch([
            'task_key'       => $taskKey,
            'trigger_source' => 'auto',
        ])->log($this->handler, __METHOD__);

        return $launched->isFailure() ? Result::noOp() : Result::success();
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}
}
