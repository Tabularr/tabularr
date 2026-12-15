<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\Artwork\PosterSavesOwed;
use App\Library\Artwork\TitlePosterSaver;
use App\Tasks\Execution\AfterStartupLauncher;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\Jobs\TaskJobRepository;
use Override;

/**
 * Starts Save Posters from the background runner while a title that a library scan or Get Latest
 * fetched has a poster that is not saved, and saves nothing itself.
 *
 * Every {@see TICK_SECONDS} seconds it looks for the titles {@see PosterSavesOwed} names. It starts
 * nothing while a library scan or a run of the task is unfinished, and nothing when the poster of
 * every such title is saved, so a scan that found nothing new puts no row on the Tasks page. It
 * looks up {@see SettingsRegistry::SAVE_POSTERS_LOOK_TITLES} titles a pass, newest first, until it
 * finds one, so the pass after a scan of a large library holds no other duty for long, and once
 * none is found it deletes the files that name them.
 *
 * A run a person stopped is not started again for the titles it had: each file written by the
 * time the stopped run started, or was canceled before it started, is deleted. The next scan or Get
 * Latest owes the titles it fetches as usual. A run that ended for a library scan, its time limit,
 * or a fault left its files, and the next run goes on with them. When nothing was owed since, that
 * next run waits, twice as long each time up to {@see LONGEST_WAIT_SECONDS}, so a run that always
 * fails is not started over and over.
 *
 * A run it starts in the first minutes after Tabularr started waits until the startup wait ends,
 * through {@see AfterStartupLauncher}.
 */
final class SavePostersDuty implements BackgroundDuty
{
    /** How often the duty looks. */
    private const int TICK_SECONDS = 15;

    /** The first wait after a run that left titles owed with nothing owed since. */
    private const int FIRST_WAIT_SECONDS = 60;

    /** The longest such wait. */
    private const int LONGEST_WAIT_SECONDS = 3600;

    /** What a run saves, on its card's Target line. */
    public const string TARGET_SUMMARY = 'Every title a library scan or Get Latest fetched whose poster is not saved yet.';

    private ?float $lastTick = null;

    /** @var list<int> the owed titles the passes of this look have not looked up yet, newest first */
    private array $unlooked = [];

    /** @var list<string> the files that name the titles of this look */
    private array $paths = [];

    /** The files the last run was started for, and when that was. */
    private ?string $launchedFor = null;
    private float $launchedAt = 0.0;
    private int $wait = self::FIRST_WAIT_SECONDS;

    public function __construct(
        private readonly PosterSavesOwed $owed,
        private readonly TitlePosterSaver $saver,
        private readonly ActiveLibraryScans $scans,
        private readonly AfterStartupLauncher $launcher,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskJobRepository $jobs,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'save-posters';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastTick === null || $this->unlooked !== [] ? 0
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
        $taskKey = $this->taskRegistry->keyFor(SavePostersSystemTask::class);
        if ($this->unlooked === [] && !$this->look($taskKey)) {
            return Result::noOp();
        }
        if ($this->isHeld($taskKey)) {
            // The run or the scan may change what is saved, so the next look starts over.
            $this->unlooked = [];

            return Result::noOp();
        }
        $batch = array_splice($this->unlooked, 0, SettingsRegistry::SAVE_POSTERS_LOOK_TITLES);
        if ($this->saver->waiting($batch) === []) {
            if ($this->unlooked === []) {
                $this->owed->settle($this->paths);
            }

            return Result::noOp();
        }
        $this->unlooked = [];
        $owedNow = implode("\n", $this->paths);
        $this->wait = $owedNow === $this->launchedFor ? min(self::LONGEST_WAIT_SECONDS, $this->wait * 2) : self::FIRST_WAIT_SECONDS;
        $this->launchedFor = $owedNow;
        $this->launchedAt = $this->clock->now();
        $launched = $this->launcher->launch([
            'task_key'       => $taskKey,
            'target_paths'   => [],
            'trigger_source' => 'auto',
            'target_summary' => self::TARGET_SUMMARY,
        ])->log($this->handler, __METHOD__);

        return $launched->isFailure() ? Result::noOp() : Result::success();
    }

    /** The files stay, so the next runner looks them up again. */
    #[Override]
    public function shutdown(): void
    {
        $this->unlooked = [];
        $this->paths = [];
    }

    /** Takes the titles that are owed now, and answers whether there are any to look up. */
    private function look(string $taskKey): bool
    {
        $owed = $this->owed->owed();
        if ($owed === []) {
            $this->launchedFor = null;

            return false;
        }
        if ($this->isHeld($taskKey)) {
            return false;
        }
        $stopped = $this->jobs->latestCanceledStart($taskKey)->log($this->handler, __METHOD__);
        if ($stopped->isFailure()) {
            return false;
        }
        $given = array_filter($owed, static fn(array $file): bool => DbClock::fromTimestamp($file['at']) <= $stopped->getValue());
        $this->owed->settle(array_keys($given));
        $owed = array_diff_key($owed, $given);
        $this->paths = array_keys($owed);
        if ($this->launchedFor === implode("\n", $this->paths) && $this->clock->now() - $this->launchedAt < $this->wait) {
            return false;
        }
        $this->unlooked = PosterSavesOwed::newestFirst($owed);
        if ($this->unlooked === []) {
            $this->owed->settle($this->paths);
        }

        return $this->unlooked !== [];
    }

    /** Whether a run of the task or a library scan is unfinished, or that could not be read. */
    private function isHeld(string $taskKey): bool
    {
        $active = $this->jobs->countActiveByTaskKey($taskKey)->log($this->handler, __METHOD__);
        if ($active->isFailure() || $active->getValue() > 0) {
            return true;
        }
        $scan = $this->scans->any()->log($this->handler, __METHOD__);

        return $scan->isFailure() || $scan->getValue() === true;
    }
}
