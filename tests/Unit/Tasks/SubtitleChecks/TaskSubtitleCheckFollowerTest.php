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
use App\Tasks\User\Manage\ImportFiles;
use App\Tasks\User\Manage\JoinVideoParts;
use App\Tasks\User\Manage\MoveFiles;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use App\Tasks\User\Subtitles\RenameSubtitles;
use App\Tasks\User\Subtitles\SyncSubtitleFiles;
use App\Tasks\User\Subtitles\UploadSubtitles;
use PHPUnit\Framework\TestCase;

/**
 * Each fact a task's batch records reaches the subtitle checks as the rule for that task says:
 * what Tabularr's own work writes joins nothing and takes the row of what it was made from, a file
 * a person, a script, or an earlier unseen file brings arrives, and an output Accept Staged Output
 * installed follows the task that made it.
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

        self::assertSame([['fileRewritten', [10, 11, VideoRewrite::TimingKept, SubtitleRewrite::ByTabularr]]], $this->calls);
    }

    public function testAJoinAndASplitCutTheVideo(): void
    {
        $this->follower()->follow(JoinVideoParts::class, [MediaMutationFact::renamed(10, 11)]);
        $this->follower()->follow(SplitMultiEpisodeFile::class, [MediaMutationFact::splitIntoIndependent(20, [21, 22])]);

        self::assertSame([
            ['fileRewritten', [10, 11, VideoRewrite::Cut, SubtitleRewrite::ByTabularr]],
            ['fileSplit', [20, [21, 22], VideoRewrite::Cut]],
        ], $this->calls);
    }

    /** A part's subtitle cut from the multi-episode subtitle takes that subtitle's row, and any other file the task adds joins nothing. */
    public function testAPartSubtitleTakesTheRowOfTheSubtitleItWasCutFrom(): void
    {
        $this->follower()->follow(SplitMultiEpisodeFile::class, [
            MediaMutationFact::splitIntoIndependent(20, [21, 22]),
            MediaMutationFact::independentAdded(23, 19),
            MediaMutationFact::independentAdded(24, 19),
            MediaMutationFact::auxConsumed(19),
            MediaMutationFact::independentAdded(25)->madeFrom(20),
        ]);

        self::assertSame([
            ['fileSplit', [20, [21, 22], VideoRewrite::Cut]],
            ['subtitleMadeFrom', [[19], 23]],
            ['subtitleMadeFrom', [[19], 24]],
        ], $this->calls);
    }

    /** A sync is Tabularr's own work whoever started it, so the subtitle keeps its state. */
    public function testASyncIsTabularrsOwnWork(): void
    {
        $this->follower()->follow(SyncSubtitleFiles::class, [MediaMutationFact::contentReplaced(10, 11)]);

        self::assertSame([['fileRewritten', [10, 11, VideoRewrite::TimingKept, SubtitleRewrite::ByTabularr]]], $this->calls);
    }

    /** A moved subtitle's row follows it to another title, and an extracted one, which Tabularr made, joins nothing. */
    public function testAnExtractedSubtitleJoinsNothingAndAMovedOneIsFollowed(): void
    {
        $this->follower()->follow(ExtractSubtitles::class, [MediaMutationFact::sidecarAdded(30), MediaMutationFact::moved(31, 32), MediaMutationFact::trashed(33)]);

        self::assertSame([
            ['subtitleFollowed', [32, 31]],
        ], $this->calls);
    }

    /** An upload, an import, and a person's own script bring files from outside Tabularr, so they arrive. */
    public function testAFileAPersonBringsArrives(): void
    {
        $this->follower()->follow(UploadSubtitles::class, [MediaMutationFact::independentAdded(50)->madeFrom(50)]);
        $this->follower()->follow(ImportFiles::class, [MediaMutationFact::independentAdded(51)]);
        $this->follower()->follow('Tabularr\\ScriptTasks\\MyScript', [MediaMutationFact::sidecarAdded(52)->madeFrom(1), MediaMutationFact::independentAdded(53)->madeFrom(1), MediaMutationFact::contentReplaced(54, 55)]);

        self::assertSame([
            ['subtitleArrived', [50, NewSubtitleSource::Upload, null]],
            ['subtitleArrived', [51, NewSubtitleSource::Upload, null]],
            ['subtitleArrived', [52, NewSubtitleSource::Script, null]],
            ['subtitleArrived', [53, NewSubtitleSource::Script, null]],
            ['fileRewritten', [54, 55, VideoRewrite::ByScript, SubtitleRewrite::ByScript]],
        ], $this->calls);
    }

    /** A subtitle the library had no record of arrives when a rename is the first to see it, and one a move brought back takes its row along. */
    public function testAFileWithNoRecordArrivesFromARenameAndIsFollowedAfterAMove(): void
    {
        $this->follower()->follow(RenameSubtitles::class, [MediaMutationFact::independentAdded(56)]);
        $this->follower()->follow(MoveFiles::class, [MediaMutationFact::independentAdded(57)]);

        self::assertSame([['subtitleArrived', [56, NewSubtitleSource::Scan, null]], ['subtitleFollowed', [57, null]]], $this->calls);
    }

    /** The subtitles of a join are followed from every part and every subtitle that went into it, and those of the next file are not. */
    public function testAJoinFollowsItsSubtitlesFromEveryPart(): void
    {
        $facts = [
            MediaMutationFact::contentReplaced(10, 11),
            MediaMutationFact::sidecarAdded(12)->madeFrom(10),
            MediaMutationFact::auxConsumed(13),
            MediaMutationFact::auxConsumed(14),
            MediaMutationFact::contentReplaced(20, 21),
            MediaMutationFact::sidecarAdded(22)->madeFrom(20),
        ];
        $this->follower()->follow(AcceptStagedOutput::class, $facts, [10 => JoinVideoParts::class, 20 => Remux::class]);

        self::assertSame([['subtitlesJoined', [11, [10, 13, 14], [12]]]], array_slice($this->calls, 2));
    }

    public function testAnAcceptedOutputFollowsTheTaskThatMadeIt(): void
    {
        $this->follower()->follow(AcceptStagedOutput::class, [MediaMutationFact::contentReplaced(10, 11), MediaMutationFact::contentReplaced(40, 41)], [40 => JoinVideoParts::class]);

        self::assertSame([
            ['fileRewritten', [10, 11, VideoRewrite::TimingKept, SubtitleRewrite::ByTabularr]],
            ['fileRewritten', [40, 41, VideoRewrite::Cut, SubtitleRewrite::ByTabularr]],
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
            ['subtitleArrived', [61, NewSubtitleSource::Scan, null]],
            ['subtitleArrived', [62, NewSubtitleSource::Scan, null]],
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
        foreach (['subtitleMadeFrom', 'subtitleFollowed'] as $method) {
            $checks->method($method)->willReturnCallback(function (mixed ...$args) use ($arrival, $method): Result {
                $this->calls[] = [$method, array_values($args)];

                return $arrival;
            });
        }
        foreach (['fileSplit', 'subtitlesJoined'] as $method) {
            $checks->method($method)->willReturnCallback(function (mixed ...$args) use ($method): Result {
                $this->calls[] = [$method, array_values($args)];

                return Result::success('followed', LogLevel::Debug);
            });
        }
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
