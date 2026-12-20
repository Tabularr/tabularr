<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\ImageCache\ArtworkCacheStore;
use App\Library\Artwork\PosterSavesOwed;
use App\Library\Artwork\TitleAgeRepository;
use App\Library\Artwork\TitlePosterSaver;
use App\Tasks\Execution\AfterStartupLauncher;
use App\Tasks\Execution\BackgroundTaskRoom;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\Jobs\TaskJobRepository;
use Override;

/**
 * Starts Save Posters from the background runner while a title that a library scan or Get Latest
 * fetched has a poster that is not saved, and saves nothing itself.
 *
 * Every {@see TICK_SECONDS} seconds it looks for the titles {@see PosterSavesOwed} names. It starts
 * nothing while a library scan or a run of the task is unfinished, nothing while
 * {@see BackgroundTaskRoom} has no memory for a run, and nothing when no such title
 * has a poster that can be saved, so a scan that found nothing new puts no row on the Tasks page.
 * That is so when every poster is saved, and also when the artwork cache has no free room and none
 * of the titles is one of the newest, whose posters alone are saved then. It looks up
 * {@see SettingsRegistry::SAVE_POSTERS_LOOK_TITLES} titles a pass, newest first, until it finds one,
 * so the pass after a scan of a large library holds no other duty for long, and once none is found
 * it deletes the files that name them.
 *
 * A run a person stopped is not started again for the titles it had: each file written by the
 * time the stopped run started, or was canceled before it started, is deleted. The next scan or Get
 * Latest owes the titles it fetches as usual. A run that ended for a library scan, a restart, its
 * time limit, or a fault left its files, and the next run goes on with them. When no scan ran and
 * nothing was owed since, that next run waits, twice as long each time up to
 * {@see LONGEST_WAIT_SECONDS}, so a run that always fails is not started over and over.
 *
 * A run it starts in the first minutes after Tabularr started waits until the startup wait ends,
 * through {@see AfterStartupLauncher}, unless a person started the scan or the Get Latest run that
 * fetched one of the titles. Then the run starts at once, and a run that waits for the end of the
 * startup wait is started now.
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

    /** The line on the Tasks page of a run held by the startup wait that a person's scan starts now. */
    public const string BROUGHT_FORWARD_LINE = 'Starts now, because you started the scan or the Get Latest run that fetched these titles.';

    private ?float $lastTick = null;

    /** @var list<int> the owed titles the passes of this look have not looked up yet */
    private array $unlooked = [];

    /** @var list<string> the files that name the titles of this look */
    private array $paths = [];

    /** @var array<int, true> the titles of this look that a person's scan fetched while the startup wait lasts */
    private array $ofAPerson = [];

    /** @var array<int, true> the titles whose posters are saved also when the cache has no free room */
    private array $newest = [];

    /** Whether the cache has free room, or null while this look has not asked. */
    private ?bool $hasRoom = null;

    /** Whether this look is for a run that waits for the end of the startup wait. */
    private bool $runWaits = false;

    /** The files of a person's scans that such a run was looked at for, so each is looked at once. */
    private ?string $broughtForwardFor = null;

    /** The files the last run was started for, and when that was. */
    private ?string $launchedFor = null;
    private float $launchedAt = 0.0;
    private int $wait = self::FIRST_WAIT_SECONDS;

    /**
     * @param int $cacheLimit The artwork cache's limit, which a test makes smaller.
     */
    public function __construct(
        private readonly PosterSavesOwed $owed,
        private readonly TitlePosterSaver $saver,
        private readonly TitleAgeRepository $ages,
        private readonly ArtworkCacheStore $cache,
        private readonly ActiveLibraryScans $scans,
        private readonly BackgroundTaskRoom $room,
        private readonly AfterStartupLauncher $launcher,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskJobRepository $jobs,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
        private readonly int $cacheLimit = SettingsRegistry::MEDIA_ARTWORK_CACHE_MAX_BYTES,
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
        $owed = $this->unlooked === [] ? $this->owed->owed() : null;
        if ($owed === []) {
            $this->launchedFor = null;

            return Result::noOp();
        }
        $taskKey = $this->taskRegistry->keyFor(SavePostersSystemTask::class);
        if ($owed !== null && $this->room->isWaiting($taskKey)) {
            // The last run may have ended for another one, so the next waits for nothing but the memory.
            $this->launchedFor = null;
            if (!$this->room->mayStart($taskKey)) {
                return Result::noOp();
            }
        }
        $run = $this->isHeldByAScan() ? null : $this->hasUnfinishedRun($taskKey);
        if ($run === null || ($owed === null && $run !== $this->runWaits)) {
            // A scan or a run may change what is saved, so a look it interrupts starts over.
            if ($owed === null) {
                $this->unlooked = [];
                $this->broughtForwardFor = null;
            }

            return Result::noOp();
        }
        if ($owed !== null && !$this->look($taskKey, $owed, $run)) {
            return Result::noOp();
        }
        $batch = array_splice($this->unlooked, 0, SettingsRegistry::SAVE_POSTERS_LOOK_TITLES);
        $waiting = $this->savable($this->saver->waiting($batch));
        if ($waiting === []) {
            if ($this->unlooked === [] && !$this->runWaits) {
                $this->owed->settle($this->paths);
            }

            return Result::noOp();
        }
        $this->unlooked = [];
        $forAPerson = array_any($waiting, fn(int $id): bool => isset($this->ofAPerson[$id]));

        return $this->runWaits ? $this->bringForward($taskKey) : $this->launch($taskKey, $forAPerson);
    }

    /** The files stay, so the next runner looks them up again. */
    #[Override]
    public function shutdown(): void
    {
        $this->unlooked = [];
        $this->paths = [];
    }

    /** @return Result<null> */
    private function launch(string $taskKey, bool $forAPerson): Result
    {
        if (!$this->room->mayStart($taskKey)) {
            return Result::noOp();
        }
        $owedNow = implode("\n", $this->paths);
        $this->wait = $owedNow === $this->launchedFor ? min(self::LONGEST_WAIT_SECONDS, $this->wait * 2) : self::FIRST_WAIT_SECONDS;
        $this->launchedFor = $owedNow;
        $this->launchedAt = $this->clock->now();
        $launched = $this->launcher->launch([
            'task_key'       => $taskKey,
            'target_paths'   => [],
            'trigger_source' => 'auto',
            'target_summary' => self::TARGET_SUMMARY,
        ], $forAPerson)->log($this->handler, __METHOD__);

        return $launched->isFailure() ? Result::noOp() : Result::success();
    }

    /** @return Result<null> */
    private function bringForward(string $taskKey): Result
    {
        $woken = $this->launcher->bringForward($taskKey, self::BROUGHT_FORWARD_LINE)->log($this->handler, __METHOD__);
        if ($woken->isFailure()) {
            $this->broughtForwardFor = null;
        }

        return $woken->isSuccess() && $woken->getValue() > 0 ? Result::success() : Result::noOp();
    }

    /**
     * Takes the titles that are owed now, and answers whether there are any to look up. While a run
     * is unfinished, those are only the titles of a person's scans, for which a run that waits for
     * the end of the startup wait is brought forward. While that wait lasts and no run is
     * unfinished, they are looked up first, because they decide whether the run starts at once.
     *
     * @param array<string, array{titles: list<int>, at: int, byAPerson: bool}> $owed
     */
    private function look(string $taskKey, array $owed, bool $runWaits): bool
    {
        $holds = $this->launcher->holds();
        if ($runWaits && !$holds) {
            return false;
        }
        $stopped = $this->jobs->latestStopByAPerson($taskKey)->log($this->handler, __METHOD__);
        if ($stopped->isFailure()) {
            return false;
        }
        $given = array_filter($owed, static fn(array $file): bool => DbClock::fromTimestamp($file['at']) <= $stopped->getValue());
        $this->owed->settle(array_keys($given));
        $owed = array_diff_key($owed, $given);
        $ofAPerson = $holds ? array_filter($owed, static fn(array $file): bool => $file['byAPerson']) : [];
        if ($runWaits) {
            $owed = $ofAPerson;
            $files = implode("\n", array_keys($owed));
            if ($owed === [] || $files === $this->broughtForwardFor) {
                return false;
            }
        }
        $this->paths = array_keys($owed);
        if (!$runWaits && $this->launchedFor === implode("\n", $this->paths) && $this->clock->now() - $this->launchedAt < $this->wait) {
            return false;
        }
        $ages = $this->ages->newestFirst()->log($this->handler, __METHOD__);
        if ($ages->isFailure()) {
            return false;
        }
        $this->broughtForwardFor = $runWaits ? implode("\n", $this->paths) : null;
        $this->runWaits = $runWaits;
        $this->hasRoom = null;
        $this->newest = array_fill_keys(array_slice($ages->getValue(), 0, SettingsRegistry::SAVE_POSTERS_ALWAYS_TITLES), true);
        $first = PosterSavesOwed::titlesOf($ofAPerson, $ages->getValue());
        $this->ofAPerson = array_fill_keys($first, true);
        $this->unlooked = [...$first, ...array_values(array_filter(
            PosterSavesOwed::titlesOf($owed, $ages->getValue()),
            fn(int $id): bool => !isset($this->ofAPerson[$id]),
        ))];
        if ($this->unlooked === [] && !$runWaits) {
            $this->owed->settle($this->paths);
        }

        return $this->unlooked !== [];
    }

    /**
     * The titles among these whose poster a run would save. While the cache has no free room those
     * are the newest of the library alone, so the rest of the look leaves every other title out.
     *
     * @param list<int> $waiting
     * @return list<int>
     */
    private function savable(array $waiting): array
    {
        $isNewest = fn(int $id): bool => isset($this->newest[$id]);
        if (array_all($waiting, $isNewest)) {
            return $waiting;
        }
        $this->hasRoom ??= $this->cache->hasFreeRoomToSaveAhead($this->cacheLimit);
        if ($this->hasRoom) {
            return $waiting;
        }
        $this->unlooked = array_values(array_filter($this->unlooked, $isNewest));

        return array_values(array_filter($waiting, $isNewest));
    }

    /**
     * Whether a library scan is unfinished, or that could not be read. The scan may have paused the
     * last run, which the next one then goes on with at once.
     */
    private function isHeldByAScan(): bool
    {
        $scan = $this->scans->any()->log($this->handler, __METHOD__);
        if ($scan->isSuccess() && $scan->getValue()) {
            $this->launchedFor = null;
        }

        return $scan->isFailure() || $scan->getValue();
    }

    /** Whether a run of the task is unfinished, or null when that could not be read. */
    private function hasUnfinishedRun(string $taskKey): ?bool
    {
        $active = $this->jobs->countActiveByTaskKey($taskKey)->log($this->handler, __METHOD__);

        return $active->isFailure() ? null : $active->getValue() > 0;
    }
}
