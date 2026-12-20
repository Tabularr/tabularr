<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleChecks;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Checks\SubtitleArrival;
use App\MediaProcessing\Subtitles\Checks\SubtitleArrivalKind;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Checks\SubtitleRewrite;
use App\MediaProcessing\Subtitles\Checks\VideoRewrite;
use App\Tasks\Batch\Results\MediaMutationFact;
use App\Tasks\SubtitleChecks\TaskSubtitleCheckFollower;
use App\Tasks\User\Convert\Remux;
use App\Tasks\User\Manage\AcceptStagedOutput;
use App\Tasks\User\Manage\JoinVideoParts;
use App\Tasks\User\Manage\MoveFiles;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use App\Tasks\User\Subtitles\SyncSubtitleFiles;
use PHPUnit\Framework\TestCase;

/**
 * Each fact a task's batch records reaches the subtitle checks as the rule for that task says:
 * a rewrite follows the task's timing, a move or an added subtitle is reported as arrived, a
 * split puts the subtitles back, and an output Accept Staged Output installed follows the task
 * that made it.
 */
final class TaskSubtitleCheckFollowerTest extends TestCase
{
    /** @var list<array{0: string, 1: list<mixed>}> */
    private array $calls = [];

    private int $notices = 0;

    /** Whether the page holds a subtitle of the files a batch changed, or null when the database does not answer. */
    private ?bool $held = true;

    /** @var list<list<int>> The files the page was asked about. */
    private array $asked = [];

    /** @var list<int> The rows whose Bazarr toast was raised. */
    private array $toasts = [];

    public function testARemuxCarriesTheChecksOfItsVideo(): void
    {
        $this->follower()->follow(Remux::class, [MediaMutationFact::contentReplaced(10, 11)]);

        self::assertSame([['fileRewritten', [10, 11, VideoRewrite::TimingKept, SubtitleRewrite::TimingKept]]], $this->calls);
    }

    public function testAJoinAndASplitPutTheSubtitlesBack(): void
    {
        $this->follower()->follow(JoinVideoParts::class, [MediaMutationFact::renamed(10, 11)]);
        $this->follower()->follow(SplitMultiEpisodeFile::class, [MediaMutationFact::splitIntoIndependent(20, [21, 22])]);

        self::assertSame([
            ['fileRewritten', [10, 11, VideoRewrite::Cut, SubtitleRewrite::TimingChanged]],
            ['videoRewritten', [20, 21, VideoRewrite::Cut]],
        ], $this->calls);
    }

    /** A part's subtitle cut from the multi-episode subtitle takes that subtitle's row, and an add made from nothing arrives. */
    public function testAPartSubtitleTakesTheRowOfTheSubtitleItWasCutFrom(): void
    {
        $this->follower()->follow(SplitMultiEpisodeFile::class, [
            MediaMutationFact::splitIntoIndependent(20, [21, 22]),
            MediaMutationFact::independentAdded(23, 19),
            MediaMutationFact::independentAdded(24, 19),
            MediaMutationFact::auxConsumed(19),
            MediaMutationFact::independentAdded(25),
        ]);

        self::assertSame([
            ['videoRewritten', [20, 21, VideoRewrite::Cut]],
            ['subtitleCut', [19, 23]],
            ['subtitleCut', [19, 24]],
            ['subtitleArrived', [25, NewSubtitleSource::Task, null]],
        ], $this->calls);
    }

    /** A sync is a timing change whoever started it, so the subtitle waits for a person to mark it as checked. */
    public function testASyncFromEditSubtitlesLeavesTheSubtitleWaiting(): void
    {
        $this->follower()->follow(SyncSubtitleFiles::class, [MediaMutationFact::contentReplaced(10, 11)]);

        self::assertSame([['fileRewritten', [10, 11, VideoRewrite::Cut, SubtitleRewrite::TimingChanged]]], $this->calls);
    }

    /** A moved subtitle arrives with the file it was moved from, so its row follows it to another title. */
    public function testAnExtractedOrMovedSubtitleArrives(): void
    {
        $this->follower()->follow(ExtractSubtitles::class, [MediaMutationFact::sidecarAdded(30), MediaMutationFact::moved(31, 32), MediaMutationFact::trashed(33)]);

        self::assertSame([
            ['subtitleArrived', [30, NewSubtitleSource::Extraction, null]],
            ['subtitleArrived', [32, NewSubtitleSource::Extraction, 31]],
        ], $this->calls);
    }

    public function testAnAcceptedOutputFollowsTheTaskThatMadeIt(): void
    {
        $this->follower()->follow(AcceptStagedOutput::class, [MediaMutationFact::contentReplaced(10, 11), MediaMutationFact::contentReplaced(40, 41)], [40 => JoinVideoParts::class]);

        self::assertSame([
            ['fileRewritten', [10, 11, VideoRewrite::TimingKept, SubtitleRewrite::TimingKept]],
            ['fileRewritten', [40, 41, VideoRewrite::Cut, SubtitleRewrite::TimingChanged]],
        ], $this->calls);
    }

    public function testABatchThatChangedAFileTellsThePagesOnce(): void
    {
        $this->follower()->follow(Remux::class, [MediaMutationFact::contentReplaced(10, 11), MediaMutationFact::sidecarAdded(12)]);
        self::assertSame(1, $this->notices);

        $this->follower()->follow(Remux::class, []);
        self::assertSame(1, $this->notices, 'A batch that changed no file tells nobody.');

        $this->follower()->follow(Remux::class, [MediaMutationFact::trashed(13)]);
        self::assertSame(2, $this->notices, 'A trashed subtitle leaves the list of what waits.');
    }

    /** A notice is a request to the hub for each batch, so a move of videos the page holds nothing of sends none. */
    public function testABatchOfFilesThePageHoldsNothingOfTellsNobody(): void
    {
        $this->held = false;
        $this->follower()->follow(MoveFiles::class, [MediaMutationFact::moved(10, 11), MediaMutationFact::trashed(12)]);
        self::assertSame(0, $this->notices);
        self::assertSame([[11, 10, 12]], $this->asked, 'The page is asked once, about each file before and after the change.');

        $this->held = null;
        $this->follower()->follow(MoveFiles::class, [MediaMutationFact::moved(10, 11)]);
        self::assertSame(1, $this->notices, 'A page never misses a change because the database did not answer.');
    }

    public function testEveryFileARunRegistersArrivesAndABazarrRunsArrivesFromBazarr(): void
    {
        $this->follower()->inputRegistered(60, 'bazarr');
        $this->follower()->inputRegistered(61, 'manual');
        $this->follower()->inputRegistered(62, 'sonarr');

        self::assertSame([
            ['subtitleArrived', [60, NewSubtitleSource::Bazarr, null]],
            ['subtitleArrived', [61, NewSubtitleSource::Task, null]],
            ['subtitleArrived', [62, NewSubtitleSource::Task, null]],
        ], $this->calls, 'A file no scan had found is new to Tabularr, whichever run registers it.');
        self::assertSame(3, $this->notices, 'The pages hear of each one at once, because the task may change nothing.');
        self::assertSame([1], $this->toasts, 'Only the subtitle Bazarr downloaded raises the toast of a download.');
    }

    private function follower(): TaskSubtitleCheckFollower
    {
        $checks = $this->createStub(SubtitleChecks::class);
        $arrival = Result::successWithObject(new SubtitleArrival(SubtitleArrivalKind::Waiting, 1), 'arrived', LogLevel::Debug);
        $checks->method('fileRewritten')->willReturnCallback(function (mixed ...$args): Result {
            $this->calls[] = ['fileRewritten', array_values($args)];

            return Result::success('followed', LogLevel::Debug);
        });
        $checks->method('videoRewritten')->willReturnCallback(function (mixed ...$args): Result {
            $this->calls[] = ['videoRewritten', array_values($args)];

            return Result::successWithInt(1, 'reopened', LogLevel::Debug);
        });
        $checks->method('subtitleCut')->willReturnCallback(function (mixed ...$args) use ($arrival): Result {
            $this->calls[] = ['subtitleCut', array_values($args)];

            return $arrival;
        });
        $checks->method('subtitleArrived')->willReturnCallback(function (mixed ...$args) use ($arrival): Result {
            $this->calls[] = ['subtitleArrived', array_values($args)];

            return $arrival;
        });

        $checks->method('holdsAnyOf')->willReturnCallback(function (array $files): Result {
            /** @var list<int> $files */
            $this->asked[] = $files;

            return $this->held === null ? Result::databaseFailure('no answer') : Result::successWithBool($this->held);
        });

        $notifier = $this->createStub(NewSubtitlesNotifier::class);
        $notifier->method('changed')->willReturnCallback(function (): void {
            $this->notices++;
        });
        $notifier->method('bazarrDownloaded')->willReturnCallback(function (int $id): void {
            $this->toasts[] = $id;
        });

        return new TaskSubtitleCheckFollower($checks, $notifier, new ResultHandler($this->createStub(LoggerInterface::class)));
    }
}
