<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\EpisodeMap\EpisodeMapBuilder;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\Tasks\Execution\AfterStartupLauncher;
use App\Tasks\Execution\BackgroundTaskRoom;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\Jobs\TaskJobRepository;
use Override;

/**
 * Starts Rebuild Episode Matches by itself while a series has an episode map that an earlier version of
 * the matcher built, which every series has after an update that raised
 * {@see EpisodeMapBuilder::VERSION}, so nobody has to start it.
 *
 * It looks once a minute and starts nothing while {@see BackgroundTaskRoom} has no memory for it,
 * nothing while a library scan runs or waits, because the scan
 * merges the series it reads itself and the run would end at once, nothing while a run of the task is
 * unfinished, and nothing for {@see REST_SECONDS} after a run ended, so a run a scan, Stop, or its
 * time limit ended is followed by the next one a while later, which goes on where it ended. A run
 * that ended for the memory another run needs is followed as soon as there is room. Once no
 * series waits, it looks only every {@see SETTLED_SECONDS}, because only an update, an older backup
 * copy restored, or a provider connection turned on again brings back maps an earlier matcher built.
 * An update restarts the background runner, which looks at once, and the other two are found within
 * that wait. A run it starts in the first minutes after Tabularr started waits until the startup
 * wait ends, through {@see AfterStartupLauncher}.
 */
final class RebuildEpisodeMatchesDuty implements BackgroundDuty
{
    private const int TICK_SECONDS = 60;

    /** How long after a run ended the next one waits. */
    public const int REST_SECONDS = 600;

    /** How long the duty waits between two looks once no series waits. */
    public const int SETTLED_SECONDS = 3600;

    private ?float $lastTick = null;

    private int $wait = self::TICK_SECONDS;

    public function __construct(
        private readonly EpisodeMapRepository $maps,
        private readonly EpisodeMapBuilder $builder,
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
        return 'rebuild-episode-matches';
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
        $waiting = $this->maps->seriesMatchedBefore($this->builder->keyMark(), 0, 1)->log($this->handler, __METHOD__);
        if ($waiting->isFailure()) {
            $this->wait = self::TICK_SECONDS;

            return Result::noOp();
        }
        $this->wait = $waiting->getValue() === [] ? self::SETTLED_SECONDS : self::TICK_SECONDS;
        if ($waiting->getValue() === []) {
            return Result::noOp();
        }
        $scan = $this->scans->any()->log($this->handler, __METHOD__);
        if ($scan->isFailure() || $scan->getValue()) {
            return Result::noOp();
        }
        $taskKey = $this->taskRegistry->keyFor(RebuildEpisodeMatchesSystemTask::class);
        $active = $this->jobs->countActiveByTaskKey($taskKey)->log($this->handler, __METHOD__);
        if ($active->isFailure() || $active->getValue() > 0) {
            return Result::noOp();
        }
        if (!$this->room->isWaiting($taskKey)) {
            $recent = $this->jobs->countFinishedWithinSeconds($taskKey, self::REST_SECONDS)->log($this->handler, __METHOD__);
            if ($recent->isFailure() || $recent->getValue() > 0) {
                return Result::noOp();
            }
        }
        if (!$this->room->mayStart($taskKey)) {
            return Result::noOp();
        }
        $launched = $this->launcher->launch([
            'task_key'       => $taskKey,
            'target_paths'   => [],
            'trigger_source' => 'auto',
            'target_summary' => 'Every series an earlier version of Tabularr matched, once after the update.',
        ])->log($this->handler, __METHOD__);

        return $launched->isFailure() ? Result::noOp() : Result::success();
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}
}
