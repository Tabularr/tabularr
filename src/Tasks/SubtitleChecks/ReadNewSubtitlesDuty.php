<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleChecks;

use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertRepository;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Facts\SubtitleFactsRules;
use App\Tasks\Execution\AfterStartupLauncher;
use App\Tasks\Execution\BackgroundTaskRoom;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\ReadNewSubtitlesSystemTask;
use Override;

/**
 * Starts Read New Subtitles once a row of New Subtitles has no alerts kept, or is a VobSub file
 * whose languages no run has tried to read yet, from the background runner, so a subtitle that a
 * scan, the folder watcher, a subtitle manager, or a task listed shows its alerts before a person
 * opens the page.
 *
 * It starts nothing while New Subtitles is turned off, because the page is hidden then. Every
 * {@see TICK_SECONDS} seconds it reads when the latest row that is not checked was listed,
 * which an index answers at once, with the rules the facts are read by and the settings that
 * decide which rows the page shows. Only when that changed, or {@see LOOK_AGAIN_SECONDS} after
 * its last look, does it ask whether a row is owed a read, which reads every row of the page
 * when none is. It starts nothing while a run of the task is unfinished or a library scan runs or
 * waits, and asks again after them, so a run a scan paused goes on once the scan ends. When a run
 * left rows owed and nothing was listed since, it waits before the next, twice as long each time
 * up to {@see LONGEST_WAIT_SECONDS}, so a row that no read can settle starts no run after run.
 * While {@see BackgroundTaskRoom} has no memory for a run it starts none and asks again.
 * A run it starts in the first minutes after Tabularr started waits until the startup wait ends,
 * through {@see AfterStartupLauncher}.
 */
final class ReadNewSubtitlesDuty implements BackgroundDuty
{
    /** How often the duty looks, so a listed subtitle is read within seconds. */
    private const int TICK_SECONDS = 5;

    /** How long after a look that found nothing owed it asks again, which finds a row whose kinds were lost or whose language came back into the settings. */
    private const int LOOK_AGAIN_SECONDS = 300;

    /** The first wait after a run that left rows owed with nothing listed since. */
    private const int FIRST_WAIT_SECONDS = 60;

    /** The longest such wait. */
    private const int LONGEST_WAIT_SECONDS = 3600;

    /** What a run reads, on its card's Target line, which also says when a run held by the startup wait starts. */
    public const string TARGET_SUMMARY = 'Every subtitle on the ' . NameMark::OPEN . 'New Subtitles' . NameMark::CLOSE . ' page whose alerts Tabularr has not read yet.';

    private ?float $lastTick = null;

    private ?float $lastLook = null;

    /** The state of the page at the last look that found nothing owed, or null before one. */
    private ?string $settled = null;

    /** The state of the page when the last run started, and when that was. */
    private ?string $launchedFor = null;
    private float $launchedAt = 0.0;
    private int $wait = self::FIRST_WAIT_SECONDS;

    public function __construct(
        private readonly NewSubtitleAlertRepository $alerts,
        private readonly SubtitleChecks $checks,
        private readonly SubtitleFactsRules $rules,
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
        return 'read-new-subtitles';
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

        $settings = $this->checks->settings();
        if (!$settings->listing) {
            return Result::noOp();
        }
        $latest = $this->alerts->latestListing()->log($this->handler, __METHOD__);
        if ($latest->isFailure()) {
            return Result::noOp();
        }
        $rulesKey = $this->rules->key();
        $state = implode('|', [$latest->getValue(), $rulesKey, implode(',', $settings->languages), $settings->listNoLanguage ? '1' : '0']);
        if ($state === $this->settled && $this->lastLook !== null && $now - $this->lastLook < self::LOOK_AGAIN_SECONDS) {
            return Result::noOp();
        }
        $taskKey = $this->taskRegistry->keyFor(ReadNewSubtitlesSystemTask::class);
        $waitsForMemory = $this->room->isWaiting($taskKey);
        if ($waitsForMemory) {
            // The last run ended for another one, so the next waits for nothing but the memory.
            $this->launchedFor = null;
        }
        if ($state === $this->launchedFor && $now - $this->launchedAt < $this->wait) {
            return Result::noOp();
        }

        $active = $this->jobs->countActiveByTaskKey($taskKey)->log($this->handler, __METHOD__);
        if ($active->isFailure() || $active->getValue() > 0) {
            return Result::noOp();
        }
        $scanning = $this->scans->any()->log($this->handler, __METHOD__);
        if ($scanning->isFailure() || $scanning->getValue() === true) {
            return Result::noOp();
        }
        if ($waitsForMemory && !$this->room->mayStart($taskKey)) {
            return Result::noOp();
        }
        $owed = $this->checks->owesLanguages()->log($this->handler, __METHOD__);
        if ($owed->isSuccess() && $owed->getValue() === false) {
            $owed = $this->alerts->anyOwed($settings, $rulesKey)->log($this->handler, __METHOD__);
        }
        if ($owed->isFailure()) {
            return Result::noOp();
        }
        $this->lastLook = $now;
        if ($owed->getValue() === false) {
            $this->settled = $state;
            $this->launchedFor = null;
            $this->wait = self::FIRST_WAIT_SECONDS;

            return Result::noOp();
        }

        if (!$this->room->mayStart($taskKey)) {
            return Result::noOp();
        }
        if ($state === $this->launchedFor) {
            // The last run left rows owed and nothing was listed since, so the next waits longer.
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
        ])->log($this->handler, __METHOD__);

        return $launched->isFailure() ? Result::noOp() : Result::success();
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}
}
