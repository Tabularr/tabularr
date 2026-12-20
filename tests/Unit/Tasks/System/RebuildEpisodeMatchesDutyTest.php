<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\EpisodeMap\EpisodeMapBuilder;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\RebuildEpisodeMatchesDuty;
use App\Tasks\System\RebuildEpisodeMatchesSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Tasks\FixedBackgroundRoom;
use Tests\Support\Tasks\HoldsRunsForTheStartupWait;

/**
 * While a series has a map an earlier matcher built, the duty starts Rebuild Episode Matches by itself,
 * one run at a time, a while after the last one ended, and never while a library scan runs or waits.
 * Once no series waits it looks only once an hour.
 */
final class RebuildEpisodeMatchesDutyTest extends TestCase
{
    use HoldsRunsForTheStartupWait;
    use AssertsResults;

    /** @var list<array<mixed>> */
    private array $launched = [];

    /** @var list<string> The key marks the duty asked about. */
    private array $asked = [];

    private bool $waiting = true;

    private bool $scanning = false;

    private int $active = 0;

    private int $recent = 0;

    private FixedBackgroundRoom $room;

    protected function setUp(): void
    {
        parent::setUp();
        $this->room = new FixedBackgroundRoom();
    }

    public function testItStartsTheTaskWhileASeriesWaitsAndRestsBetweenRuns(): void
    {
        $clock = new SettableMonotonicClock();
        $duty = $this->duty($clock);

        self::assertSame('rebuild-episode-matches', $duty->name());
        $first = $duty->tick();
        self::assertTrue($first->isSuccess() && !$first->isNoOp());
        self::assertSame([[
            'task_key'       => (new TaskRegistry())->keyFor(RebuildEpisodeMatchesSystemTask::class),
            'target_paths'   => [],
            'trigger_source' => 'auto',
            'target_summary' => 'Every series an earlier version of Tabularr matched, once after the update.',
        ]], $this->launched);
        self::assertSame(['v' . EpisodeMapBuilder::VERSION . ':'], $this->asked, 'It asks about the maps the matcher of this version did not build.');

        $clock->advance(30);
        self::assertNoOp($duty->tick(), 'A look waits a minute after the last.');

        $clock->advance(30);
        $this->active = 1;
        self::assertNoOp($duty->tick(), 'A run is unfinished.');

        $clock->advance(60);
        $this->active = 0;
        $this->recent = 1;
        self::assertNoOp($duty->tick(), 'A run ended a short while ago, so the next one waits.');

        $clock->advance(60);
        $this->recent = 0;
        $this->scanning = true;
        self::assertNoOp($duty->tick(), 'A library scan runs or waits, and merges the series it reads itself.');

        $clock->advance(60);
        $this->scanning = false;
        self::assertTrue($duty->tick()->isSuccess(), 'The scan is over, so the next run goes on where the last one ended.');
        self::assertCount(2, $this->launched);
    }

    /** Without memory for a run it starts none, makes no row, and asks again at the next look. */
    public function testNothingStartsWithoutMemoryForIt(): void
    {
        $this->room->hasRoom = false;
        $clock = new SettableMonotonicClock();
        $duty = $this->duty($clock);
        self::assertNoOp($duty->tick());
        self::assertSame([], $this->launched);

        $this->room->hasRoom = true;
        $this->room->waits = true;
        $clock->advance(60);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertCount(1, $this->launched);
    }

    /** A run that ended for another task is followed as soon as there is room, whatever wait a run that settled nothing has. */
    public function testARunThatEndedForAnotherTaskIsFollowedOnceThereIsRoom(): void
    {
        $clock = new SettableMonotonicClock();
        $duty = $this->duty($clock);
        self::assertTrue($duty->tick()->isSuccess());
        $this->room->waits = true;
        $this->recent = 1;
        $clock->advance(60);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertCount(2, $this->launched);
    }

    public function testOnceNoSeriesWaitsItStartsNothingAndLooksOnlyOnceAnHour(): void
    {
        $clock = new SettableMonotonicClock();
        $this->waiting = false;
        $duty = $this->duty($clock);

        self::assertNoOp($duty->tick(), 'A new install, or one every series of which this matcher built, has nothing to match again.');
        self::assertSame(RebuildEpisodeMatchesDuty::SETTLED_SECONDS, $duty->secondsUntilNextTick());

        $clock->advance(RebuildEpisodeMatchesDuty::SETTLED_SECONDS - 1);
        $this->waiting = true;
        self::assertNoOp($duty->tick());
        self::assertCount(1, $this->asked, 'It does not look again before the hour is over.');

        $clock->advance(1);
        self::assertTrue($duty->tick()->isSuccess(), 'An older backup copy restored brings back maps an earlier matcher built.');
        self::assertCount(1, $this->launched);
        self::assertSame(60, $duty->secondsUntilNextTick(), 'While a series waits it looks every minute.');
    }


    /**
     * In the first five minutes after the background runner first started, the run waits on its row
     * until the startup wait ends. A recycled runner keeps the first start, so a run its successor
     * starts waits only for the rest of the wait, and once the wait has ended a run starts at once.
     */
    public function testARunStartedDuringTheStartupWaitWaitsForItsEnd(): void
    {
        $this->sinceRunnerStart = 60;
        self::assertTrue($this->duty(new SettableMonotonicClock())->tick()->isSuccess());
        self::assertSame([SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 60], $this->startDelays);

        $this->sinceRunnerStart = 200;
        self::assertTrue($this->duty(new SettableMonotonicClock())->tick()->isSuccess(), 'The runner recycled, and its successor looks at once.');
        self::assertSame([SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 60, SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 200], $this->startDelays, 'The successor does not begin the wait again.');

        $this->sinceRunnerStart = SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS;
        self::assertTrue($this->duty(new SettableMonotonicClock())->tick()->isSuccess());
        self::assertSame([SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 60, SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 200, null], $this->startDelays, 'The wait has ended, so the run starts at once.');
        self::assertCount(3, $this->launched);
    }
    private function duty(SettableMonotonicClock $clock): RebuildEpisodeMatchesDuty
    {
        $maps = self::createStub(EpisodeMapRepository::class);
        $maps->method('seriesMatchedBefore')->willReturnCallback(function (string $mark, int $after, int $limit): Result {
            $this->asked[] = $mark;

            return Result::successWithArray($this->waiting ? [7] : []);
        });
        $scans = self::createStub(ActiveLibraryScans::class);
        $scans->method('any')->willReturnCallback(fn(): Result => Result::successWithBool($this->scanning));
        $handler = self::createStub(TaskHandler::class);
        $this->recordLaunchesOf($handler, function (array $input): Result {
            $this->launched[] = $input;

            return Result::successWithInt(7);
        });
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturnCallback(fn(): Result => Result::successWithInt($this->active));
        $jobs->method('countFinishedWithinSeconds')->willReturnCallback(fn(string $key, int $seconds): Result => Result::successWithInt($seconds === RebuildEpisodeMatchesDuty::REST_SECONDS ? $this->recent : 0));

        return new RebuildEpisodeMatchesDuty(
            $maps,
            new EpisodeMapBuilder($maps),
            $scans,
            $this->room,
            $this->afterStartupLauncher($handler),
            new TaskRegistry(),
            $jobs,
            $clock,
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );
    }
}
