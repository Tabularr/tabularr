<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleChecks;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertRepository;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSettings;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFactsService;
use App\MediaProcessing\Subtitles\Facts\SubtitleFactsRules;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\SubtitleChecks\ReadNewSubtitlesDuty;
use App\Tasks\System\ReadNewSubtitlesSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Tasks\FixedBackgroundRoom;
use Tests\Support\Tasks\HoldsRunsForTheStartupWait;
use Tests\Support\Tasks\TaskKeys;

/**
 * The duty starts Read New Subtitles once a row of New Subtitles is owed a read, never beside a
 * run of it or a library scan, asks whether a row is owed only when a subtitle was listed or a
 * while after its last look, and does not start run after run for rows no read settles.
 */
final class ReadNewSubtitlesDutyTest extends TestCase
{
    use HoldsRunsForTheStartupWait;
    private SettableMonotonicClock $clock;
    private string $latest = '2026-12-07 10:00:00';
    private bool $owed = true;
    private bool $owesLanguages = false;
    private bool $scanning = false;
    private int $active = 0;
    private int $looks = 0;
    private bool $listing = true;
    /** @var list<array<array-key, mixed>> */
    private array $launched = [];

    private FixedBackgroundRoom $room;

    protected function setUp(): void
    {
        $this->room = new FixedBackgroundRoom();
        $this->clock = new SettableMonotonicClock();
    }

    public function testAnOwedRowStartsTheTask(): void
    {
        $duty = $this->duty();

        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame([['task_key' => TaskKeys::of(ReadNewSubtitlesSystemTask::class), 'trigger_source' => 'auto', 'target_summary' => ReadNewSubtitlesDuty::TARGET_SUMMARY]], $this->launched);
    }

    public function testALibraryScanHoldsTheRunUntilItEnds(): void
    {
        $this->scanning = true;
        $duty = $this->duty();

        self::assertTrue($duty->tick()->isNoOp());
        self::assertSame(0, $this->looks, 'Nothing is asked while the scan runs.');

        $this->scanning = false;
        $this->clock->advance(5);
        $this->tick($duty);
        self::assertCount(1, $this->launched);
    }

    /** Without memory for a run it starts none, makes no row, and asks again at the next look. */
    public function testNothingStartsWithoutMemoryForIt(): void
    {
        $this->room->hasRoom = false;
        $duty = $this->duty();
        self::assertTrue($duty->tick()->isNoOp());
        self::assertSame([], $this->launched);

        $this->room->hasRoom = true;
        $this->room->waits = true;
        $this->clock->advance(5);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertCount(1, $this->launched);
    }

    /** A run that ended for another task is followed as soon as there is room, whatever wait a run that settled nothing has. */
    public function testARunThatEndedForAnotherTaskIsFollowedOnceThereIsRoom(): void
    {
        $duty = $this->duty();
        self::assertTrue($duty->tick()->isSuccess());
        $this->room->waits = true;
        $this->clock->advance(5);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertCount(2, $this->launched);
    }

    /** While New Subtitles lists nothing, the page is hidden, so nothing is read for it. */
    public function testNothingStartsWhileNewSubtitlesIsOff(): void
    {
        $this->listing = false;

        self::assertTrue($this->duty()->tick()->isNoOp());
        self::assertSame([], $this->launched);
        self::assertSame(0, $this->looks);
    }

    public function testAnUnfinishedRunHoldsTheNext(): void
    {
        $this->active = 1;

        self::assertTrue($this->duty()->tick()->isNoOp());
        self::assertSame([], $this->launched);
    }

    /** After a look that found nothing owed, the next look waits for a listing or for five minutes. */
    public function testNothingIsAskedAgainUntilASubtitleIsListed(): void
    {
        $this->owed = false;
        $duty = $this->duty();
        $this->tick($duty);
        self::assertSame(1, $this->looks);

        $this->clock->advance(5);
        $this->tick($duty);
        self::assertSame(1, $this->looks, 'Nothing was listed, so nothing is asked.');

        $this->owed = true;
        $this->latest = '2026-12-07 10:00:07';
        $this->clock->advance(5);
        $this->tick($duty);
        self::assertSame(2, $this->looks);
        self::assertCount(1, $this->launched);
    }

    /** A VobSub file whose languages are still to be read starts a run, although every row has its alerts. */
    public function testAVobSubFileWhoseLanguagesAreOwedStartsARun(): void
    {
        $this->owed = false;
        $this->owesLanguages = true;
        $this->tick($this->duty());

        self::assertCount(1, $this->launched);
    }

    public function testALookFindsAFewMinutesLaterWhatNoListingAnnounced(): void
    {
        $this->owed = false;
        $duty = $this->duty();
        $this->tick($duty);

        $this->owed = true;
        $this->clock->advance(300);
        $this->tick($duty);

        self::assertCount(1, $this->launched);
    }

    /** A run that left rows owed with nothing listed since is followed after a minute, then two, and so on. */
    public function testRowsNoRunSettlesWaitLongerEachTime(): void
    {
        $duty = $this->duty();
        $this->tick($duty);
        self::assertCount(1, $this->launched);

        $this->clock->advance(30);
        $this->tick($duty);
        self::assertCount(1, $this->launched, 'The first wait is a minute.');

        $this->clock->advance(30);
        $this->tick($duty);
        self::assertCount(2, $this->launched);

        $this->clock->advance(65);
        $this->tick($duty);
        self::assertCount(2, $this->launched, 'The second wait is two minutes.');

        $this->clock->advance(60);
        $this->tick($duty);
        self::assertCount(3, $this->launched);

        $this->latest = '2026-12-07 10:05:00';
        $this->clock->advance(5);
        $this->tick($duty);
        self::assertCount(4, $this->launched, 'A new listing starts a run at once.');
    }


    /**
     * In the first five minutes after the background runner first started, the run waits on its row
     * until the startup wait ends. A recycled runner keeps the first start, so a run its successor
     * starts waits only for the rest of the wait, and once the wait has ended a run starts at once.
     */
    public function testARunStartedDuringTheStartupWaitWaitsForItsEnd(): void
    {
        $this->sinceRunnerStart = 60;
        self::assertTrue($this->duty()->tick()->isSuccess());
        self::assertSame([SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 60], $this->startDelays);

        $this->sinceRunnerStart = 200;
        self::assertTrue($this->duty()->tick()->isSuccess(), 'The runner recycled, and its successor looks at once.');
        self::assertSame([SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 60, SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 200], $this->startDelays, 'The successor does not begin the wait again.');

        $this->sinceRunnerStart = SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS;
        self::assertTrue($this->duty()->tick()->isSuccess());
        self::assertSame([SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 60, SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 200, null], $this->startDelays, 'The wait has ended, so the run starts at once.');
        self::assertCount(3, $this->launched);
    }
    /** Runs one pass of the duty, whose answer each test reads from what it launched. */
    private function tick(ReadNewSubtitlesDuty $duty): void
    {
        self::assertFalse($duty->tick()->isFailure());
    }

    /**
     * The duty runs in the background runner for the life of the process, and it needs only the key
     * of the rules the facts were read under, so it takes nothing that reads a subtitle. The reader
     * and its cleaner, language detector, and checks cost the runner about 3 MB it never used.
     */
    public function testTheDutyTakesNothingThatReadsASubtitle(): void
    {
        $types = array_map(
            static fn(\ReflectionParameter $parameter): string => (string) $parameter->getType(),
            (new \ReflectionMethod(ReadNewSubtitlesDuty::class, '__construct'))->getParameters(),
        );

        self::assertNotContains(SubtitleContentFactsService::class, $types);
        self::assertContains(SubtitleFactsRules::class, $types);
    }

    private function duty(): ReadNewSubtitlesDuty
    {
        $alerts = $this->createStub(NewSubtitleAlertRepository::class);
        $alerts->method('latestListing')->willReturnCallback(fn(): Result => Result::successWithString($this->latest));
        $alerts->method('anyOwed')->willReturnCallback(function (): Result {
            $this->looks++;

            return Result::successWithBool($this->owed);
        });
        $checks = $this->createStub(SubtitleChecks::class);
        $checks->method('settings')->willReturnCallback(fn(): NewSubtitleSettings => new NewSubtitleSettings($this->listing, ['EN'], true, false));
        $checks->method('owesLanguages')->willReturnCallback(fn(): Result => Result::successWithBool($this->owesLanguages));
        $config = $this->createStub(\App\Config\Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 4));
        $facts = new SubtitleFactsRules($config);
        $scans = $this->createStub(ActiveLibraryScans::class);
        $scans->method('any')->willReturnCallback(fn(): Result => Result::successWithBool($this->scanning));
        $jobs = $this->createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturnCallback(fn(): Result => Result::successWithInt($this->active));
        $handler = $this->createStub(TaskHandler::class);
        $this->recordLaunchesOf($handler, function (array $options): Result {
            $this->launched[] = $options;

            return Result::successWithArray(['job_id' => count($this->launched), 'status' => 'starting']);
        });

        return new ReadNewSubtitlesDuty($alerts, $checks, $facts, $scans, $this->room, $this->afterStartupLauncher($handler), new TaskRegistry(), $jobs, $this->clock, new ResultHandler($this->createStub(LoggerInterface::class)));
    }
}
