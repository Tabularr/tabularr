<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\DetailedMediaInfoField;
use App\MediaInfo\DetailedMediaInfoMode;
use App\MediaInfo\DetailedMediaInfoNeed;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Contracts\UsesDetailedMediaInfoInterface;
use App\Tasks\Batch\DetailedMediaInfoCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * A task checks a file's Detailed MediaInfo only when it is about to act on the file by a field
 * a fast read can hide: a run a trigger started reads it there, and a run a person or a
 * schedule started leaves the file out with a sentence that says what to do.
 */
final class DetailedMediaInfoCheckTest extends TestCase
{
    private const array DTS = ['audio' => [['format' => 'DTS', 'format_commercial_if_any' => '']], 'video' => [], 'unreadable' => false];
    private const array AAC = ['audio' => [['format' => 'AAC', 'format_commercial_if_any' => '']], 'video' => [], 'unreadable' => false];

    /** @return iterable<string, array{string, bool, bool, bool, string}> */
    public static function refusals(): iterable
    {
        yield 'a person, the background read on' => ['after', false, false, false, DetailedMediaInfoCheck::STILL_BEING_READ];
        yield 'a person, the background read off' => ['never', false, false, false, DetailedMediaInfoCheck::NEEDS_DETAILED];
        yield 'a schedule, the background read on' => ['after', true, false, false, DetailedMediaInfoCheck::SCHEDULE_TAKES_IT_NEXT];
        yield 'a schedule, the background read off' => ['never', true, false, false, DetailedMediaInfoCheck::NEEDS_DETAILED];
        yield 'a dry run by a person' => ['after', false, true, false, DetailedMediaInfoCheck::STILL_BEING_READ];
        yield 'a file whose last detailed read failed' => ['after', false, false, true, DetailedMediaInfoCheck::LAST_READ_FAILED];
    }

    #[DataProvider('refusals')]
    public function testARunAPersonOrAScheduleStartedLeavesTheFileOutAndSaysWhy(string $mode, bool $schedule, bool $dryRun, bool $lastReadFailed, string $sentence): void
    {
        $service = self::upToDate($this->createMock(MediaInfoService::class));
        $service->expects(self::never())->method('readDetailed');
        $check = $this->check($mode, ['unreadable' => $lastReadFailed] + self::DTS, $service, byPersonOrSchedule: true, bySchedule: $schedule, dryRun: $dryRun);

        $outcome = $check->outcomeFor(self::processor(DetailedMediaInfoNeed::ofEveryTrack(DetailedMediaInfoField::AudioFormat)), self::file());

        self::assertNotNull($outcome);
        self::assertTrue($outcome->isDeferred());
        self::assertSame($sentence, $outcome->report?->summary);
        self::assertSame($sentence, $outcome->deferredReason);
        self::assertSame(\App\Library\FileUse\FileUseCause::DetailedMediaInfo, $outcome->deferredCause, 'The closing line of the run names the wait, never a program that uses the file.');
    }

    public function testADryRunATriggerStartedReadsNothingAndSaysTheSame(): void
    {
        $service = self::upToDate($this->createMock(MediaInfoService::class));
        $service->expects(self::never())->method('readDetailed');
        $check = $this->check('after', self::DTS, $service, byPersonOrSchedule: false, bySchedule: false, dryRun: true);

        $outcome = $check->outcomeFor(self::processor(DetailedMediaInfoNeed::ofEveryTrack(DetailedMediaInfoField::AudioFormat)), self::file());

        self::assertSame(DetailedMediaInfoCheck::STILL_BEING_READ, $outcome?->report?->summary);
    }

    /** @return iterable<string, array{string}> */
    public static function modes(): iterable
    {
        yield 'the background read on' => ['after'];
        yield 'the background read off' => ['never'];
    }

    #[DataProvider('modes')]
    public function testARunATriggerStartedReadsTheFileItselfAndActs(string $mode): void
    {
        $service = self::upToDate($this->createMock(MediaInfoService::class));
        $service->expects(self::once())->method('readDetailed')->with(41, '/media/Films/A (2020)/A.mkv')->willReturn(Result::successWithBool(true));
        $check = $this->check($mode, self::DTS, $service, byPersonOrSchedule: false, bySchedule: false, dryRun: false);

        self::assertNull($check->outcomeFor(self::processor(DetailedMediaInfoNeed::ofEveryTrack(DetailedMediaInfoField::AudioFormat)), self::file()));
    }

    /** @return iterable<string, array{bool}> */
    public static function dryRuns(): iterable
    {
        yield 'a run' => [false];
        yield 'a dry run' => [true];
    }

    /**
     * Read Detailed MediaInfo and Run Again is a person's run that asks for the read, so it reads
     * each file that waits itself and acts on it, also as a dry run, rather than leave the file
     * out again with the sentence that offered the button.
     */
    #[DataProvider('dryRuns')]
    public function testReadDetailedMediaInfoAndRunAgainReadsTheFileItselfAndActs(bool $dryRun): void
    {
        $service = self::upToDate($this->createMock(MediaInfoService::class));
        $service->expects(self::once())->method('readDetailed')->with(41, '/media/Films/A (2020)/A.mkv')->willReturn(Result::successWithBool(true));
        $check = $this->check('after', self::DTS, $service, byPersonOrSchedule: true, bySchedule: false, dryRun: $dryRun, readsDetailedFirst: true);

        self::assertNull($check->outcomeFor(self::processor(DetailedMediaInfoNeed::ofEveryTrack(DetailedMediaInfoField::AudioFormat)), self::file()));
    }

    /**
     * A detailed read is not stored when the file's row was written again while it ran, as when
     * another program replaced the file and a scan or a task read the new one fast. The row the
     * task would act by is then still a fast read that can hide what the task uses, so the file is
     * left out, as a file whose detailed read still waits is. A row another read stored in detail
     * meanwhile lets the task act.
     */
    public function testATriggerRunWhoseReadWasNotStoredActsOnlyOnARowReadInDetail(): void
    {
        foreach ([[self::DTS, false], [null, true]] as [$rowAfter, $acts]) {
            $service = self::upToDate(self::createStub(MediaInfoService::class));
            $service->method('readDetailed')->willReturn(Result::successWithBool(false));
            $repository = self::createStub(MediaInfoRepository::class);
            $repository->method('fastReadTracks')->willReturnOnConsecutiveCalls(
                Result::successWithArray(self::DTS),
                $rowAfter === null ? Result::success() : Result::successWithArray($rowAfter),
            );
            $check = new DetailedMediaInfoCheck(self::config('auto'), self::options(false, false, false), $repository, $service, new ResultHandler(self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class));

            $outcome = $check->outcomeFor(self::processor(DetailedMediaInfoNeed::ofEveryTrack(DetailedMediaInfoField::AudioFormat)), self::file());

            if ($acts) {
                self::assertNull($outcome, 'A row read in detail by another read lets the task act.');
                continue;
            }
            self::assertTrue($outcome?->isDeferred(), 'A row that is still a fast read leaves the file out.');
            self::assertSame(DetailedMediaInfoCheck::STILL_BEING_READ, $outcome->report?->summary);
        }
    }

    public function testATriggerRunWhoseReadFailsLeavesTheFileOutAndSaysWhy(): void
    {
        $service = self::upToDate(self::createStub(MediaInfoService::class));
        $service->method('readDetailed')->willReturn(Result::invalidMetadataFailure('MediaInfo answered nothing.'));
        $check = $this->check('after', self::DTS, $service, byPersonOrSchedule: false, bySchedule: false, dryRun: false);

        $outcome = $check->outcomeFor(self::processor(DetailedMediaInfoNeed::ofEveryTrack(DetailedMediaInfoField::AudioFormat)), self::file());

        self::assertTrue($outcome?->isDeferred());
        self::assertSame(DetailedMediaInfoCheck::READ_FAILED_NOW . ': MediaInfo answered nothing.', $outcome->report?->summary);
    }

    public function testAnAacFileNeverWaits(): void
    {
        $service = self::upToDate($this->createMock(MediaInfoService::class));
        $service->expects(self::never())->method('readDetailed');

        foreach ([true, false] as $byPerson) {
            $check = $this->check('after', self::AAC, $service, byPersonOrSchedule: $byPerson, bySchedule: false, dryRun: false);
            self::assertNull($check->outcomeFor(self::processor(DetailedMediaInfoNeed::ofEveryTrack(DetailedMediaInfoField::AudioFormat)), self::file()));
        }
    }

    public function testAFileReadInDetailNeverWaits(): void
    {
        $check = $this->check('after', null, self::upToDate(self::createStub(MediaInfoService::class)), byPersonOrSchedule: true, bySchedule: false, dryRun: false);

        self::assertNull($check->outcomeFor(self::processor(DetailedMediaInfoNeed::ofEveryTrack(DetailedMediaInfoField::AudioFormat)), self::file()));
    }

    /**
     * A file with no stored MediaInfo, or one that changed since it was read, is read by the
     * task as it acts, at the level a scan reads at. The check reads it first, so it judges
     * the row the task is about to act by, and never passes a file whose fast read the task
     * then makes itself.
     */
    public function testAFileWithNoStoredMediaInfoIsReadFirstAndThenJudged(): void
    {
        $stored = false;
        $service = $this->createMock(MediaInfoService::class);
        $service->expects(self::once())->method('bringStoredUpToDate')->with(41, '/media/Films/A (2020)/A.mkv')
            ->willReturnCallback(static function () use (&$stored): Result {
                $stored = true;

                return Result::successWithBool(true);
            });
        $service->expects(self::never())->method('readDetailed');
        $repository = self::createStub(MediaInfoRepository::class);
        $repository->method('fastReadTracks')->willReturnCallback(static function () use (&$stored): Result {
            return $stored ? Result::successWithArray(self::DTS) : Result::success();
        });
        $check = new DetailedMediaInfoCheck(self::config('after'), self::options(true, false, false), $repository, $service, new ResultHandler(self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class));

        $outcome = $check->outcomeFor(self::processor(DetailedMediaInfoNeed::ofEveryTrack(DetailedMediaInfoField::AudioFormat)), self::file());

        self::assertTrue($outcome?->isDeferred());
        self::assertSame(DetailedMediaInfoCheck::STILL_BEING_READ, $outcome->report?->summary);
    }

    /** The task meets a file that cannot be read itself, and says so in its own words. */
    public function testAFileThatCannotBeBroughtUpToDateIsJudgedByWhatIsStored(): void
    {
        $service = self::createStub(\App\MediaInfo\Services\MediaInfoService::class);
        $service->method('bringStoredUpToDate')->willReturn(Result::fileNotFoundFailure('File does not exist: /media/Films/A (2020)/A.mkv'));
        $check = $this->check('after', null, $service, byPersonOrSchedule: true, bySchedule: false, dryRun: false);

        self::assertNull($check->outcomeFor(self::processor(DetailedMediaInfoNeed::ofEveryTrack(DetailedMediaInfoField::AudioFormat)), self::file()));
    }

    public function testAStepThatUsesNoSuchFieldAsksNothing(): void
    {
        $repository = $this->createMock(MediaInfoRepository::class);
        $repository->expects(self::never())->method('fastReadTracks');
        $check = new DetailedMediaInfoCheck(self::config('after'), self::options(true, false, false), $repository, self::upToDate(self::createStub(MediaInfoService::class)), new ResultHandler(self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class));

        self::assertNull($check->outcomeFor(self::processor(DetailedMediaInfoNeed::none()), self::file()));
        self::assertNull($check->outcomeFor(self::createStub(ProcessorInterface::class), self::file()));
    }

    public function testAQuestionTheDatabaseDoesNotAnswerFailsTheFile(): void
    {
        $repository = self::createStub(MediaInfoRepository::class);
        $repository->method('fastReadTracks')->willReturn(Result::databaseFailure('database is locked'));
        $check = new DetailedMediaInfoCheck(self::config('after'), self::options(true, false, false), $repository, self::upToDate(self::createStub(MediaInfoService::class)), new ResultHandler(self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class));

        $outcome = $check->outcomeFor(self::processor(DetailedMediaInfoNeed::ofEveryTrack(DetailedMediaInfoField::AudioFormat)), self::file());

        self::assertTrue($outcome?->isFailed());
        self::assertStringStartsWith(DetailedMediaInfoCheck::NOT_ANSWERED, (string) $outcome->report?->summary);
    }

    /** @param array{audio: list<array<string, string>>, video: list<array<string, string>>, unreadable: bool}|null $fast */
    private function check(string $mode, ?array $fast, MediaInfoService $service, bool $byPersonOrSchedule, bool $bySchedule, bool $dryRun, bool $readsDetailedFirst = false): DetailedMediaInfoCheck
    {
        $repository = self::createStub(MediaInfoRepository::class);
        $repository->method('fastReadTracks')->willReturn($fast === null ? Result::success() : Result::successWithArray($fast));

        return new DetailedMediaInfoCheck(
            self::config($mode),
            self::options($byPersonOrSchedule, $bySchedule, $dryRun, $readsDetailedFirst),
            $repository,
            $service,
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
        );
    }

    /**
     * The service with a stored row that is up to date, which is every test's file but one.
     *
     * @template T of MediaInfoService&Stub
     * @param T $service
     * @return T
     */
    private static function upToDate(MediaInfoService&Stub $service): MediaInfoService&Stub
    {
        $service->method('bringStoredUpToDate')->willReturn(Result::successWithBool(false));

        return $service;
    }

    private static function config(string $mode): Config
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(static fn(string $key): string => $key === DetailedMediaInfoMode::SETTING ? $mode : '');

        return $config;
    }

    private static function options(bool $byPersonOrSchedule, bool $bySchedule, bool $dryRun, bool $readsDetailedFirst = false): RunOptions
    {
        $options = self::createStub(RunOptions::class);
        $options->method('readsDetailedMediaInfoFirst')->willReturn($readsDetailedFirst);
        $options->method('isStartedByPersonOrSchedule')->willReturn($byPersonOrSchedule);
        $options->method('isStartedBySchedule')->willReturn($bySchedule);
        $options->method('isDryRun')->willReturn($dryRun);

        return $options;
    }

    private static function file(): TaskRunFile
    {
        $file = self::createStub(TaskRunFile::class);
        $file->method('getMediaFileId')->willReturn(41);
        $file->method('getRealPath')->willReturn('/media/Films/A (2020)/A.mkv');

        return $file;
    }

    private static function processor(DetailedMediaInfoNeed $need): ProcessorInterface
    {
        $processor = self::createStubForIntersectionOfInterfaces([ProcessorInterface::class, UsesDetailedMediaInfoInterface::class]);
        $processor->method('detailedMediaInfoNeed')->willReturn($need);
        self::assertInstanceOf(ProcessorInterface::class, $processor);

        return $processor;
    }
}
