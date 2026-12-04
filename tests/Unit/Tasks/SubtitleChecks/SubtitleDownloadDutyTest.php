<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleChecks;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadReader;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadRepository;
use App\MediaProcessing\Subtitles\Downloads\SubtitleReadDeadline;
use App\Tasks\SubtitleChecks\SubtitleDownloadDuty;
use PHPUnit\Framework\TestCase;

/**
 * The duty reads the subtitle manager's history in the background, in passes of a bounded size:
 * the rows a page asked for first, then the rows a trigger reported, then every other row with no
 * read. It tells the open pages what it stored, and it leaves a subtitle manager that is away
 * alone for a while.
 */
final class SubtitleDownloadDutyTest extends TestCase
{
    private float $now = 1000.0;

    /** @var list<int> */
    private array $asked = [];

    /** @var list<int> */
    private array $owed = [];

    /** @var list<int> */
    private array $unread = [];

    /** How many times the duty looked for the rows that only lack a read. */
    private int $unreadLooks = 0;

    /** @var list<list<int>> the passes the reader was given */
    private array $passes = [];

    /** @var list<list<int>> the asks that were ended */
    private array $ended = [];

    /** @var list<array{list<int>, int}> the asks that wait until Tabularr asks again, with how many seconds they wait */
    private array $postponed = [];

    /** @var list<list<int>> the rows the pages were told of */
    private array $told = [];

    /** @var list<SubtitleReadDeadline|null> the time each pass was given */
    private array $deadlines = [];

    /** Whether the subtitle manager answers, so a pass stores a read of each of its rows. */
    private bool $answers = true;

    /** @var list<int> the rows the subtitle manager answers an error for while it answers the rest */
    private array $failsFor = [];

    /** When runtime.db says the last pass that stored nothing ended, on the test's clock, or null for none. */
    private ?float $awayAt = null;

    public function testAPassReadsWhatAPageAskedForFirstThenTheReportedRowsThenTheRest(): void
    {
        $this->asked = [50, 51];
        $this->owed = [60, 50];
        $this->unread = range(1, 40);
        $duty = $this->duty();

        self::assertTrue($duty->tick()->isSuccess());

        $batch = SettingsRegistry::SUBTITLE_DOWNLOAD_READ_BATCH;
        self::assertSame([[50, 51, 60, ...range(1, $batch - 3)]], $this->passes, 'one pass of the bounded size, in that order, with no row twice');
        self::assertCount($batch, $this->passes[0]);
        self::assertSame([[50, 51]], $this->ended, 'The asks of the pass are ended.');
        self::assertSame([$this->passes[0]], $this->told, 'The open pages are told which rows have a read now.');
    }

    public function testAFullPassIsFollowedSoonByTheNextAndAnEmptyLookWaitsLonger(): void
    {
        $this->unread = range(1, 40);
        $duty = $this->duty();
        self::assertFalse($duty->tick()->isFailure());
        self::assertSame(2, $duty->secondsUntilNextTick(), 'More rows wait, so the next pass comes after a short rest for the other duties.');

        $this->now += 2;
        $this->unread = [];
        self::assertFalse($duty->tick()->isFailure());
        self::assertSame(5, $duty->secondsUntilNextTick());
        self::assertCount(1, $this->passes, 'Nothing was owed, so nothing was read.');
    }

    public function testNothingIsReadBetweenTwoLooks(): void
    {
        $this->unread = [1];
        $duty = $this->duty();
        self::assertFalse($duty->tick()->isFailure());
        $this->now += 1;
        self::assertFalse($duty->tick()->isFailure());

        self::assertCount(1, $this->passes);
    }

    /**
     * A pass that stored nothing means no subtitle manager answered. For five minutes only the
     * rows a page asks for are read, once each, so the runner does not wait on a service that is
     * away at every look. The ask of such a row waits until Tabularr asks again, and the pages are
     * told, so the row says that the subtitle manager did not answer and when Tabularr asks again.
     */
    public function testASubtitleManagerThatIsAwayIsLeftAloneForAWhile(): void
    {
        $this->unread = [1, 2];
        $this->owed = [3];
        $this->answers = false;
        $duty = $this->duty();
        self::assertFalse($duty->tick()->isFailure());
        self::assertSame([[3, 1, 2]], $this->passes);
        self::assertSame([], $this->told, 'Nothing was stored, so no page is told.');

        $this->now += 5;
        self::assertFalse($duty->tick()->isFailure());
        self::assertCount(1, $this->passes, 'The rows that only lack a read are left alone.');

        $this->now += 5;
        $this->asked = [9];
        self::assertFalse($duty->tick()->isFailure());
        self::assertSame([[3, 1, 2], [9]], $this->passes, 'A row a page asks for is still read, alone.');
        self::assertSame([], $this->ended, 'Its ask is not ended.');
        self::assertSame([[[9], 300]], $this->postponed, 'Its ask waits until Tabularr asks again, so it is asked about once meanwhile.');
        self::assertSame([[9]], $this->told, 'The pages are told, so the row says that Bazarr did not answer.');

        $this->now += 301;
        $this->asked = [];
        $this->answers = true;
        self::assertFalse($duty->tick()->isFailure());
        self::assertSame([[3, 1, 2], [9], [3, 1, 2]], $this->passes, 'After five minutes the rows are read again.');
        self::assertSame([[9], [3, 1, 2]], $this->told);
    }

    /**
     * The time of a pass that stored nothing is kept in runtime.db, so a background runner that
     * restarts within the five minutes still reads only the rows a page asks for until the time
     * those rows say, and one that restarts after them reads every row again. A pass that stores a
     * read forgets the time.
     */
    public function testARestartWithinTheFiveMinutesKeepsLeavingTheSubtitleManagerAlone(): void
    {
        $this->unread = [1, 2];
        $this->answers = false;
        self::assertFalse($this->duty()->tick()->isFailure());
        self::assertSame(1000.0, $this->awayAt, 'The time of the pass is kept.');

        $this->now += 60;
        $this->asked = [9];
        self::assertFalse($this->duty()->tick()->isFailure(), 'The runner restarted.');
        self::assertSame([[1, 2], [9]], $this->passes, 'After the restart only the row a page asks for is read, and Bazarr fails again.');

        $this->now += 301;
        $this->asked = [];
        $this->answers = true;
        self::assertFalse($this->duty()->tick()->isFailure(), 'The runner restarted after the five minutes.');
        self::assertSame([[1, 2], [9], [1, 2]], $this->passes, 'Every row is read again.');
        self::assertNull($this->awayAt, 'A pass that stored a read forgets the time.');
    }

    /**
     * A pass runs inside the background runner, which counts as stopped when it has not checked
     * in for 90 seconds, so each pass has a time after which it asks the subtitle manager about
     * no further subtitle.
     */
    /**
     * A row a page asked about whose ask ended in a pass that stored the reads of other rows but
     * not its own, because the subtitle manager failed on that subtitle alone or the pass ran out
     * of time, is told to the pages too. A row that said when Tabularr asks again would otherwise
     * keep saying a time that has passed.
     */
    public function testARowWhoseAskEndedWithoutAReadIsToldToThePages(): void
    {
        $this->asked = [9];
        $this->unread = [1, 2];
        $this->failsFor = [9];
        $duty = $this->duty();

        self::assertTrue($duty->tick()->isSuccess());

        self::assertSame([[9, 1, 2]], $this->passes);
        self::assertSame([[9]], $this->ended);
        self::assertSame([[1, 2, 9]], $this->told, 'The pages draw row 9 again, which waits for a read with no time.');
    }

    public function testEachPassHasATimeAfterWhichItAsksNoFurther(): void
    {
        $this->unread = [1, 2];
        $duty = $this->duty();
        self::assertFalse($duty->tick()->isFailure());

        self::assertCount(1, $this->deadlines);
        $deadline = $this->deadlines[0];
        self::assertInstanceOf(SubtitleReadDeadline::class, $deadline, 'The pass was given a time.');
        $this->now += SubtitleDownloadDuty::PASS_SECONDS - 1;
        self::assertFalse($deadline->passed());
        $this->now += 1;
        self::assertTrue($deadline->passed());
        self::assertLessThanOrEqual(
            SettingsRegistry::BACKGROUND_STALE_SECONDS - SettingsRegistry::BAZARR_API_TIMEOUT_SECONDS * 2,
            SubtitleDownloadDuty::PASS_SECONDS,
            'A request started just before the time is up, and the one after it of the same subtitle, still end before the runner counts as stopped.',
        );
    }

    /**
     * Finding the rows that only lack a read goes through every New Subtitles row, which takes a
     * quarter of a second on a list of hundreds of thousands of read rows, so after a look that
     * found none the duty leaves them out for a while, and still reads at once what a page asks
     * for or a trigger reports.
     */
    public function testALookThatFoundNoUnreadRowIsNotRepeatedAtEveryTick(): void
    {
        $duty = $this->duty();
        self::assertFalse($duty->tick()->isFailure());
        self::assertSame(1, $this->unreadLooks);

        $this->unread = [7];
        $this->now += 5;
        self::assertFalse($duty->tick()->isFailure());
        self::assertSame(1, $this->unreadLooks, 'The rows that only lack a read are not looked for again at once.');
        self::assertSame([], $this->passes);

        $this->owed = [8];
        $this->now += 5;
        self::assertFalse($duty->tick()->isFailure());
        self::assertSame([[8]], $this->passes, 'A row a trigger reported is read meanwhile.');

        $this->owed = [];
        $this->now += SettingsRegistry::SUBTITLE_DOWNLOAD_UNREAD_IDLE_SECONDS;
        self::assertFalse($duty->tick()->isFailure());
        self::assertSame(2, $this->unreadLooks);
        self::assertSame([[8], [7]], $this->passes, 'After that time the rows that only lack a read are looked for again.');

        $this->unread = [9];
        $this->now += 5;
        self::assertFalse($duty->tick()->isFailure());
        self::assertSame(3, $this->unreadLooks, 'A look that found rows is followed by the next look.');
    }

    public function testNothingRunsWhileNoSubtitleManagerConnectionCanAnswer(): void
    {
        $this->unread = [1];
        $duty = $this->duty(hasReader: false);

        self::assertFalse($duty->tick()->isFailure());
        self::assertSame([], $this->passes);
    }

    private function duty(bool $hasReader = true): SubtitleDownloadDuty
    {
        $reader = self::createStub(SubtitleDownloadReader::class);
        $reader->method('hasReader')->willReturn($hasReader);
        $reader->method('read')->willReturnCallback(function (array $ids, ?SubtitleReadDeadline $deadline = null): Result {
            $this->passes[] = self::ints($ids);
            $this->deadlines[] = $deadline;

            return Result::successWithArray($this->answers ? array_values(array_diff(self::ints($ids), $this->failsFor)) : [], '', LogLevel::Debug);
        });
        $repository = self::createStub(SubtitleDownloadRepository::class);
        $repository->method('asked')->willReturnCallback(fn(int $limit): Result => Result::successWithArray(array_slice($this->asked, 0, $limit)));
        $repository->method('owed')->willReturnCallback(fn(int $window, int $reads, int $reread, int $limit): Result => Result::successWithArray(array_slice($this->owed, 0, $limit)));
        $repository->method('unread')->willReturnCallback(function (int $limit): Result {
            $this->unreadLooks++;

            return Result::successWithArray(array_slice($this->unread, 0, $limit));
        });
        $repository->method('endAsks')->willReturnCallback(function (array $ids): Result {
            $this->ended[] = self::ints($ids);

            return Result::successWithInt(count($ids));
        });
        $repository->method('secondsSinceAway')->willReturnCallback(fn(): Result => Result::successWithNullableInt($this->awayAt === null ? null : (int) ($this->now - $this->awayAt)));
        $repository->method('recordAway')->willReturnCallback(function (): Result {
            $this->awayAt = $this->now;

            return Result::successWithInt(1);
        });
        $repository->method('endAway')->willReturnCallback(function (): Result {
            $this->awayAt = null;

            return Result::successWithInt(1);
        });
        $repository->method('askAgainAfter')->willReturnCallback(function (array $ids, int $seconds): Result {
            $this->postponed[] = [self::ints($ids), $seconds];

            return Result::successWithInt(count($ids));
        });
        $notifier = self::createStub(NewSubtitlesNotifier::class);
        $notifier->method('downloadsRead')->willReturnCallback(function (array $ids): void {
            $this->told[] = self::ints($ids);
        });
        $clock = new class ($this) implements MonotonicClock {
            public function __construct(private readonly SubtitleDownloadDutyTest $test) {}

            public function now(): float
            {
                return $this->test->now();
            }
        };

        return new SubtitleDownloadDuty($reader, $repository, $clock, new ResultHandler(self::createStub(LoggerInterface::class)), $notifier);
    }

    public function now(): float
    {
        return $this->now;
    }

    /**
     * @param array<mixed> $ids
     * @return list<int>
     */
    private static function ints(array $ids): array
    {
        return array_values(array_map(static fn(mixed $id): int => Cast::toInt($id), $ids));
    }
}
