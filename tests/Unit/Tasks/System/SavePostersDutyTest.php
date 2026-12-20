<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\ImageCache\ArtworkCacheStore;
use App\Library\Artwork\PosterSave;
use App\Library\Artwork\PosterSaveOutcome;
use App\Library\Artwork\PosterSavesOwed;
use App\Library\Artwork\TitleAgeRepository;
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
use Tests\Support\Tasks\FixedBackgroundRoom;
use Tests\Support\Tasks\HoldsRunsForTheStartupWait;

/**
 * While a title a scan or Get Latest fetched has a poster that is not saved, the duty starts Save
 * Posters and saves nothing itself. It starts nothing when no poster can be saved, while a scan or a
 * run is unfinished, or for the titles of a run a person stopped. The run waits for the end of the
 * startup wait unless a person started the scan that fetched a title it would save.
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

    /** When the last run a person stopped started, or '' when none was. */
    private string $canceled = '';

    /** The highest title id. A higher id is a newer title, unless the test says otherwise. */
    private int $titles = 600;

    /** @var list<int>|null every title, the newest first */
    private ?array $newestFirst = null;

    /** Whether the artwork cache has free room. */
    private bool $room = true;

    /** @var list<string> the line each run that waited was brought forward with */
    private array $broughtForward = [];

    private string $folder;

    private PosterSavesOwed $owed;

    private SettableMonotonicClock $clock;

    private FixedBackgroundRoom $memory;

    protected function setUp(): void
    {
        $this->memory = new FixedBackgroundRoom();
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

    /** A person who scans and opens the library right after Tabularr started finds the posters being saved. */
    public function testTheTitlesOfAPersonsScanDoNotWaitForTheStartupWait(): void
    {
        $this->sinceRunnerStart = 60;
        $this->unsaved = [1, 2];
        $this->owe([1, 2], byAPerson: true);

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame([null], $this->startDelays);
    }

    /** A person's scan whose posters are all saved starts nothing sooner for the titles of a schedule's. */
    public function testASchedulesTitlesWaitBesideAPersonsSavedOnes(): void
    {
        $this->sinceRunnerStart = 60;
        $this->unsaved = [9];
        $this->owe([9]);
        $this->owe([1, 2], byAPerson: true);

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame([SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 60], $this->startDelays);
        self::assertCount(2, $this->files(), 'The run reads both files.');
    }

    /** The titles of a person's scan are looked up first, however many newer ones a schedule's fetched. */
    public function testAPersonsTitlesDecideBeforeASchedules(): void
    {
        $this->sinceRunnerStart = 60;
        $this->unsaved = [1, 600];
        $this->owe(range(50, 600));
        $this->owe([1], byAPerson: true);

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame([null], $this->startDelays);
    }

    /** A run that waits for the end of the startup wait starts now once a person's scan owes titles. */
    public function testARunThatWaitsIsBroughtForwardForAPersonsScan(): void
    {
        $this->sinceRunnerStart = 60;
        $this->unsaved = [1, 2];
        $this->owe([1]);
        $duty = $this->duty();
        self::assertTrue($duty->tick()->isSuccess());
        $this->active = 1;
        $this->clock->advance(15);
        self::assertNoOp($duty->tick(), 'Only a schedule owes titles.');

        $this->owe([2], byAPerson: true);
        $this->scanning = true;
        $this->clock->advance(15);
        self::assertNoOp($duty->tick(), 'A run brought forward beside a scan would only pause for it.');
        $this->scanning = false;
        $this->clock->advance(15);
        self::assertTrue($duty->tick()->isSuccess());
        $this->clock->advance(15);
        self::assertNoOp($duty->tick());

        self::assertSame([SavePostersDuty::BROUGHT_FORWARD_LINE], $this->broughtForward);
        self::assertCount(1, $this->launched, 'The run that waited is the one that starts.');
        self::assertCount(2, $this->files(), 'The run reads both files.');
    }

    /** A person's scan that left no poster to save brings no run forward, and its file stays for the run. */
    public function testARunThatWaitsStaysWaitingWhenAPersonsPostersAreSaved(): void
    {
        $this->sinceRunnerStart = 60;
        $this->active = 1;
        $this->owe([2], byAPerson: true);
        $duty = $this->duty();

        self::assertNoOp($duty->tick());
        $this->clock->advance(15);
        self::assertNoOp($duty->tick());

        self::assertSame([], $this->broughtForward);
        self::assertSame([[2]], $this->looked, 'The same files are looked up once.');
        self::assertCount(1, $this->files());
    }

    /** When the space for artwork is full, a run starts only for one of the newest titles of the library. */
    public function testAFullCacheStartsNoRunForAnOlderTitle(): void
    {
        $always = SettingsRegistry::SAVE_POSTERS_ALWAYS_TITLES;
        $this->titles = $always + 5;
        $this->room = false;
        $this->unsaved = [5, 4, 6];
        $this->owe([5, 4]);
        $duty = $this->duty();

        self::assertNoOp($duty->tick());
        self::assertSame([], $this->launched);
        self::assertSame([], $this->files(), 'The titles are no longer owed.');

        $this->owe([6, 5]);
        $this->clock->advance(15);
        self::assertTrue($duty->tick()->isSuccess(), 'Title 6 is the oldest of the newest.');
        self::assertCount(1, $this->launched);
    }

    /** The newest titles are those added last, which Recently Added shows first, and not those with the highest ids. */
    public function testTheNewestTitlesAreThoseAddedLast(): void
    {
        $always = SettingsRegistry::SAVE_POSTERS_ALWAYS_TITLES;
        $this->newestFirst = range(1, $always + 5);
        $this->room = false;
        $this->unsaved = [1];
        $this->owe([$always + 5, 3, 1]);

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame([[1, 3, $always + 5]], $this->looked);
    }

    /** Without memory for a run it starts none, makes no row, and asks again at the next look. */
    public function testNothingStartsWithoutMemoryForIt(): void
    {
        $this->memory->hasRoom = false;
        $this->unsaved = [1];
        $this->owe([1]);
        $duty = $this->duty();
        self::assertNoOp($duty->tick());
        self::assertSame([], $this->launched);

        $this->memory->hasRoom = true;
        $this->memory->waits = true;
        $this->clock->advance(15);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertCount(1, $this->launched);
    }

    /** A run that ended for another task is followed as soon as there is room, whatever wait a run that settled nothing has. */
    public function testARunThatEndedForAnotherTaskIsFollowedOnceThereIsRoom(): void
    {
        $this->unsaved = [1];
        $this->owe([1]);
        $duty = $this->duty();
        self::assertTrue($duty->tick()->isSuccess());
        $this->memory->waits = true;
        $this->clock->advance(15);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertCount(2, $this->launched);
    }

    /** A scan ended the last run, so the next goes on once the scan is over, however soon that is. */
    public function testARunAScanPausedGoesOnAfterTheScan(): void
    {
        $this->unsaved = [1];
        $this->owe([1]);
        $duty = $this->duty();
        self::assertTrue($duty->tick()->isSuccess());

        $this->scanning = true;
        $this->clock->advance(15);
        self::assertNoOp($duty->tick());
        $this->scanning = false;
        $this->clock->advance(15);

        self::assertTrue($duty->tick()->isSuccess());
        self::assertCount(2, $this->launched);
    }

    /** @param list<int> $titles */
    private function owe(array $titles, bool $byAPerson = false): void
    {
        $before = $this->files();
        $this->owed->owe($titles, $byAPerson);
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
        $jobs->method('latestStopByAPerson')->willReturnCallback(fn(): Result => Result::successWithString($this->canceled));

        $ages = self::createStub(TitleAgeRepository::class);
        $ages->method('newestFirst')->willReturnCallback(fn(): Result => Result::successWithArray($this->newestFirst ?? range($this->titles, 1)));
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn(dirname($this->folder));
        $cache = new ArtworkCacheStore($config, self::createStub(LoggerInterface::class));
        $handler->method('wakeWaitingRuns')->willReturnCallback(function (string $taskKey, string $notBefore, string $line): Result {
            $this->broughtForward[] = $line;

            return Result::successWithInt(1);
        });

        return new SavePostersDuty(
            $this->owed,
            $saver,
            $ages,
            $cache,
            $scans,
            $this->memory,
            $this->afterStartupLauncher($handler),
            new TaskRegistry(),
            $jobs,
            $this->clock,
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $this->room ? SettingsRegistry::MEDIA_ARTWORK_CACHE_MAX_BYTES : 0,
        );
    }
}
