<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Artwork\PosterSave;
use App\Library\Artwork\PosterSaveOutcome;
use App\Library\Artwork\PosterSavesOwed;
use App\Library\Artwork\TitlePosterSaver;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\SavePostersDuty;
use App\Tasks\System\SavePostersSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Tasks\HoldsRunsForTheStartupWait;

/**
 * While a title a scan or Get Latest fetched has a poster that is not saved, the duty starts Save
 * Posters and saves nothing itself. It starts nothing when every poster is saved, while a scan or a
 * run is unfinished, or for the titles of a run a person stopped.
 */
final class SavePostersDutyTest extends TestCase
{
    use AssertsResults;
    use HoldsRunsForTheStartupWait;

    /** @var list<array<mixed>> */
    private array $launched = [];

    /** @var list<list<int>> the titles of each lookup, in order */
    private array $looked = [];

    /** @var list<int> the titles whose poster is not saved */
    private array $unsaved = [];

    /** @var list<int> the titles whose poster the duty saved itself */
    private array $saved = [];

    private bool $scanning = false;

    private int $active = 0;

    /** When the last canceled run started, or '' when none was. */
    private string $canceled = '';

    private string $folder;

    private PosterSavesOwed $owed;

    private SettableMonotonicClock $clock;

    protected function setUp(): void
    {
        $this->folder = $this->createTemporaryDirectory('poster-saves-duty') . '/owed';
        $this->owed = new PosterSavesOwed($this->folder);
        $this->clock = new SettableMonotonicClock();
    }

    public function testItStartsTheTaskAndSavesNothingItself(): void
    {
        $this->unsaved = [3, 8];
        $this->owe([3, 8, 5]);
        $duty = $this->duty();

        $tick = $duty->tick();

        self::assertTrue($tick->isSuccess() && !$tick->isNoOp());
        self::assertSame([[
            'task_key'       => (new TaskRegistry())->keyFor(SavePostersSystemTask::class),
            'target_paths'   => [],
            'trigger_source' => 'auto',
            'target_summary' => SavePostersDuty::TARGET_SUMMARY,
        ]], $this->launched);
        self::assertSame([], $this->saved);
        self::assertSame([[8, 5, 3]], $this->looked, 'The newest title is looked up first.');
        self::assertCount(1, $this->files(), 'The run reads the files, so the duty leaves them.');
        self::assertSame(15, $duty->secondsUntilNextTick());
    }

    /** A scan that found nothing new puts no row on the Tasks page, and its titles are settled. */
    public function testNoRunStartsWhenEveryPosterIsSaved(): void
    {
        $duty = $this->duty();
        self::assertNoOp($duty->tick(), 'Nothing is owed.');

        $this->owe([1, 2]);
        $this->clock->advance(15);
        self::assertNoOp($duty->tick());

        self::assertSame([], $this->launched);
        self::assertSame([], $this->files());
    }

    /** A large library is looked up a part at a time, and the passes follow each other at once. */
    public function testALargeLibraryIsLookedUpAPartAPass(): void
    {
        $part = SettingsRegistry::SAVE_POSTERS_LOOK_TITLES;
        $this->owe(range(1, $part + 1));
        $this->unsaved = [1];
        $duty = $this->duty();

        self::assertNoOp($duty->tick());
        self::assertSame(0, $duty->secondsUntilNextTick());
        self::assertCount($part, $this->looked[0] ?? []);
        self::assertCount(1, $this->files());

        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame([1], $this->looked[1] ?? null);
        self::assertCount(1, $this->launched);
    }

    public function testItStartsNothingWhileAScanOrARunIsUnfinished(): void
    {
        $this->unsaved = [1];
        $this->owe([1]);
        $duty = $this->duty();

        $this->scanning = true;
        self::assertNoOp($duty->tick(), 'A library scan runs or waits.');
        $this->scanning = false;
        $this->active = 1;
        $this->clock->advance(15);
        self::assertNoOp($duty->tick(), 'A run is unfinished.');
        self::assertSame([], $this->launched);

        $this->active = 0;
        $this->clock->advance(15);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertCount(1, $this->launched);
    }

    /** A run a person stopped is not started again for its titles, and a later scan owes its own. */
    public function testAStoppedRunIsNotStartedAgainForTheSameTitles(): void
    {
        $this->unsaved = [1, 2];
        $this->owe([1]);
        $this->canceled = DbClock::now();
        $duty = $this->duty();

        self::assertNoOp($duty->tick());
        self::assertSame([], $this->launched);
        self::assertSame([], $this->files());

        $this->canceled = DbClock::fromTimestamp(time() - 3600);
        $this->owe([2]);
        $this->clock->advance(15);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame([[2]], $this->looked);
        self::assertCount(1, $this->launched);
    }

    /** A run that left its titles, as one a fault ended, is followed by the next after a longer wait each time. */
    public function testARunThatLeftItsTitlesIsFollowedAfterAWait(): void
    {
        $this->unsaved = [1, 2];
        $this->owe([1]);
        $duty = $this->duty();
        self::assertTrue($duty->tick()->isSuccess());

        $this->clock->advance(59);
        self::assertNoOp($duty->tick());
        $this->clock->advance(15);
        self::assertTrue($duty->tick()->isSuccess());
        $this->clock->advance(119);
        self::assertNoOp($duty->tick(), 'The second wait is twice as long.');
        self::assertCount(2, $this->launched);

        $this->owe([2]);
        $this->clock->advance(15);
        self::assertTrue($duty->tick()->isSuccess(), 'A scan owed more since, so nothing waits.');
        self::assertCount(3, $this->launched);
    }

    /** In the first minutes after Tabularr started, the run waits on its row until the startup wait ends. */
    public function testARunStartedDuringTheStartupWaitWaitsForItsEnd(): void
    {
        $this->sinceRunnerStart = 60;
        $this->unsaved = [1];
        $this->owe([1]);

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame([SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 60], $this->startDelays);
    }

    /** @param list<int> $titles */
    private function owe(array $titles): void
    {
        $before = $this->files();
        $this->owed->owe($titles);
        foreach (array_diff($this->files(), $before) as $file) {
            touch($file, time() - 60);
        }
        clearstatcache();
    }

    /** @return list<string> */
    private function files(): array
    {
        return glob($this->folder . '/*.ledger') ?: [];
    }

    private function duty(): SavePostersDuty
    {
        $saver = self::createStub(TitlePosterSaver::class);
        $saver->method('save')->willReturnCallback(function (int $title): PosterSave {
            $this->saved[] = $title;

            return new PosterSave(PosterSaveOutcome::Saved);
        });
        $saver->method('waiting')->willReturnCallback(function (array $titles): array {
            $looked = array_values(array_filter($titles, is_int(...)));
            $this->looked[] = $looked;

            return array_values(array_intersect($looked, $this->unsaved));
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
        $jobs->method('latestCanceledStart')->willReturnCallback(fn(): Result => Result::successWithString($this->canceled));

        return new SavePostersDuty(
            $this->owed,
            $saver,
            $scans,
            $this->afterStartupLauncher($handler),
            new TaskRegistry(),
            $jobs,
            $this->clock,
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );
    }
}
