<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleChecks;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaInfo\History\MediaInfoSnapshot;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaProcessing\Subtitles\Checks\EmbeddedTrackChecks;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedSidecar;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts;
use App\MediaProcessing\Subtitles\Inventory\VideoChange;
use App\Tasks\Batch\Results\MediaMutationFact;
use App\Tasks\SubtitleChecks\TaskTrackCheckFollower;
use App\Tasks\User\Convert\Remux;
use App\Tasks\User\Manage\AcceptStagedOutput;
use App\Tasks\User\Manage\JoinVideoParts;
use App\Tasks\User\Manage\RenameFiles;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use App\Tasks\User\Subtitles\SyncEmbeddedSubtitles;
use PHPUnit\Framework\TestCase;

/**
 * Each video a task's batch replaced reaches the track checks once its new MediaInfo is read:
 * the old video's tracks come from its MediaInfo History snapshot, what the task recorded comes
 * with them, a task that cuts the video says so, and a renamed or moved video takes its rows.
 */
final class TaskTrackCheckFollowerTest extends TestCase
{
    /** @var list<array{0: string, 1: list<mixed>}> */
    private array $calls = [];

    private int $notices = 0;

    /** @var array<int, list<MediaInfoText>> */
    private array $records = [];

    /** @var array<int, list<MediaInfoText>> */
    private array $snapshots = [];

    public function testARemuxCarriesTheTracksFromTheSnapshotToTheNewVideo(): void
    {
        $this->snapshots[10] = [self::text(2, '1001')];
        $this->records[11] = [self::text(2, '1001')];

        $this->follower()->follow(Remux::class, [MediaMutationFact::contentReplaced(10, 11)]);

        self::assertEquals([['videoRewritten', [10, 11, VideoChange::KeptTiming, [self::text(2, '1001')], [self::text(2, '1001')], new EmbeddedTrackFacts(), false]]], $this->calls);
        self::assertSame(1, $this->notices);
    }

    public function testWhatTheTaskRecordedComesWithTheVideo(): void
    {
        $this->snapshots[10] = [self::text(2, '1001')];
        $this->records[11] = [self::text(2, '1001')];
        $facts = (new EmbeddedTrackFacts())->withRetimed('uid:1001');

        $this->follower()->follow(SyncEmbeddedSubtitles::class, [MediaMutationFact::contentReplaced(10, 11)], [10 => $facts]);

        self::assertEquals([['videoRewritten', [10, 11, VideoChange::KeptTiming, [self::text(2, '1001')], [self::text(2, '1001')], $facts, false]]], $this->calls);
    }

    public function testWithoutASnapshotTheOldTracksAreUnknown(): void
    {
        $this->records[11] = [self::text(2, '1001')];

        $this->follower()->follow(Remux::class, [MediaMutationFact::contentReplaced(10, 11)]);

        self::assertEquals([['videoRewritten', [10, 11, VideoChange::KeptTiming, null, [self::text(2, '1001')], new EmbeddedTrackFacts(), false]]], $this->calls);
    }

    public function testAJoinAndASplitCutTheVideo(): void
    {
        $this->snapshots[10] = [self::text(2, '1001')];
        $this->snapshots[20] = [self::text(2, '2001')];
        $this->records = [11 => [self::text(2, '1001')], 21 => [self::text(2, '2001')], 22 => [self::text(2, '2001')]];

        $this->follower()->follow(JoinVideoParts::class, [MediaMutationFact::renamed(10, 11)]);
        $this->follower()->follow(SplitMultiEpisodeFile::class, [MediaMutationFact::splitIntoIndependent(20, [21, 22])]);

        self::assertEquals([
            ['videoRewritten', [10, 11, VideoChange::Cut, [self::text(2, '1001')], [self::text(2, '1001')], new EmbeddedTrackFacts(), false]],
            ['videoRewritten', [20, 21, VideoChange::Cut, [self::text(2, '2001')], [self::text(2, '2001')], new EmbeddedTrackFacts(), true]],
            ['videoRewritten', [20, 22, VideoChange::Cut, [self::text(2, '2001')], [self::text(2, '2001')], new EmbeddedTrackFacts(), true]],
        ], $this->calls);
    }

    /** A joined video takes the rows of every later part, after its own follow the first part. */
    public function testAJoinCarriesTheTracksOfEveryPart(): void
    {
        $this->records = [11 => [self::text(2, '1001')]];

        $this->follower()->follow(JoinVideoParts::class, [
            MediaMutationFact::contentReplaced(10, 11),
            MediaMutationFact::auxConsumed(12),
            MediaMutationFact::auxConsumed(13),
        ]);

        self::assertSame(['videoRewritten', 'partJoined', 'partJoined'], array_column($this->calls, 0));
        self::assertEquals([12, 11, [self::text(2, '1001')]], $this->calls[1][1]);
        self::assertSame(13, $this->calls[2][1][0]);
    }

    public function testAVideoAScriptMadeCameFromOutside(): void
    {
        $this->records[11] = [self::text(2, '1001')];

        $this->follower()->follow('Tabularr\\ScriptTasks\\MyScript', [MediaMutationFact::renamed(10, 11)]);

        self::assertSame(VideoChange::Outside, $this->calls[0][1][2] ?? null);
    }

    /** An MP4 file whose subtitle was embedded into an MKV file has another name and other tracks. */
    public function testAVideoWrittenAgainUnderAnotherNameIsNoPlainRename(): void
    {
        $this->records[11] = [self::text(2, '1001')];
        $facts = (new EmbeddedTrackFacts())->withSidecar(new EmbeddedSidecar('/tv/Show.en.srt', 'en', 1));

        $this->follower()->follow(EmbedSubtitles::class, [MediaMutationFact::renamed(10, 11)], [10 => $facts]);

        self::assertSame('videoRewritten', $this->calls[0][0] ?? null);
    }

    public function testARenamedOrMovedVideoTakesItsRows(): void
    {
        $this->follower()->follow(RenameFiles::class, [MediaMutationFact::renamed(10, 11), MediaMutationFact::moved(12, 13), MediaMutationFact::trashed(14)]);

        self::assertSame([['videoMoved', [10, 11]], ['videoMoved', [12, 13]]], $this->calls);
    }

    public function testAnOutputAcceptStagedOutputInstalledFollowsTheTaskThatMadeIt(): void
    {
        $this->snapshots[10] = [self::text(2, '1001')];
        $this->records[11] = [self::text(2, '1001')];

        $this->follower()->follow(AcceptStagedOutput::class, [MediaMutationFact::contentReplaced(10, 11)], [], [10 => SplitMultiEpisodeFile::class]);

        self::assertSame(VideoChange::Cut, $this->calls[0][1][2] ?? null);
    }

    public function testAFileWithNoTextTrackBeforeOrAfterAsksNothing(): void
    {
        $this->follower()->follow(Remux::class, [MediaMutationFact::contentReplaced(10, 11)]);

        self::assertSame([], $this->calls);
        self::assertSame(0, $this->notices);
    }

    private static function text(int $streamOrder, string $uid): MediaInfoText
    {
        return new MediaInfoText(streamOrder: $streamOrder, uniqueId: $uid, format: 'UTF-8', language: 'en');
    }

    private function follower(): TaskTrackCheckFollower
    {
        $tracks = $this->createStub(EmbeddedTrackChecks::class);
        $tracks->method('videoRewritten')->willReturnCallback(function (mixed ...$args): Result {
            $this->calls[] = ['videoRewritten', array_values($args)];

            return Result::successWithInt(1, 'carried', LogLevel::Debug);
        });
        $tracks->method('partJoined')->willReturnCallback(function (mixed ...$args): Result {
            $this->calls[] = ['partJoined', array_values($args)];

            return Result::successWithInt(1, 'joined', LogLevel::Debug);
        });
        $tracks->method('videoMoved')->willReturnCallback(function (mixed ...$args): Result {
            $this->calls[] = ['videoMoved', array_values($args)];

            return Result::successWithInt(1, 'moved', LogLevel::Debug);
        });

        $tracks->method('owedListingFollows')->willReturn(Result::successWithBool(false));
        $tracks->method('listOwed')->willReturn(Result::successWithInt(0));

        $history = $this->createStub(MediaInfoHistory::class);
        $history->method('find')->willReturnCallback(fn(int $id): Result => Result::successWithNullableObject(
            isset($this->snapshots[$id]) ? new MediaInfoSnapshot($id, '2026-11-28 10:00:00', new MediaInfoRecord(textTracks: $this->snapshots[$id])) : null,
            MediaInfoSnapshot::class,
        ));
        $mediaInfo = $this->createStub(MediaInfoRepository::class);
        $mediaInfo->method('findRecordByMediaFileId')->willReturnCallback(fn(int $id): Result => isset($this->records[$id])
            ? Result::successWithObject(new MediaInfoRecord(textTracks: $this->records[$id]))
            : Result::success());

        $notifier = $this->createStub(NewSubtitlesNotifier::class);
        $notifier->method('changed')->willReturnCallback(function (): void {
            $this->notices++;
        });

        return new TaskTrackCheckFollower($tracks, $history, $mediaInfo, $notifier, new ResultHandler($this->createStub(LoggerInterface::class)));
    }
}
