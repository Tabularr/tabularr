<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\TrackEdit\TrackPropertyRecorder;
use App\Tasks\TrackEdit\TrackPropertyRevert;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The snapshot reads mkvmerge's properties, and an edit leaves its record on the item. */
final class TrackPropertyRecorderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testASnapshotReadsEveryPropertyByTrackUid(): void
    {
        $snapshot = TrackPropertyRecorder::snapshot(['container' => ['properties' => ['title' => 'A Film']], 'tracks' => [['properties' => [
            'uid'                   => '18446744073709551615',
            'track_name'            => 'Director',
            'language'              => 'eng',
            'language_ietf'         => 'en-US',
            'default_track'         => false,
            'forced_track'          => true,
            'enabled_track'         => false,
            'flag_hearing_impaired' => true,
            'flag_visual_impaired'  => true,
            'flag_commentary'       => true,
            'flag_original'         => true,
        ]]]]);

        self::assertSame(['segment' => ['title' => 'A Film'], '18446744073709551615' => [
            'title'            => 'Director',
            'language'         => 'eng',
            'language_ietf'    => 'en-US',
            'default'          => false,
            'forced'           => true,
            'enabled'          => false,
            'hearing_impaired' => true,
            'visual_impaired'  => true,
            'commentary'       => true,
            'original'         => true,
        ]], $snapshot);
    }

    /** Matroska treats an absent default or enabled flag as on, and every other flag as off. */
    public function testAnAbsentPropertyReadsAsMatroskaDefinesIt(): void
    {
        $snapshot = TrackPropertyRecorder::snapshot(['tracks' => [['properties' => ['uid' => 7]]]]);

        self::assertSame(['segment' => ['title' => null], '7' => [
            'title'            => null,
            'language'         => null,
            'language_ietf'    => null,
            'default'          => true,
            'forced'           => false,
            'enabled'          => true,
            'hearing_impaired' => false,
            'visual_impaired'  => false,
            'commentary'       => false,
            'original'         => false,
        ]], $snapshot);
    }

    /**
     * A track with no UID is kept by its position, counted from 1 as mkvpropedit's `track:N`
     * counts, so File History can write back an in-place edit of it. A track mkvmerge gives no
     * number either cannot be named and is left out.
     */
    public function testATrackWithNoUidIsKeptByItsPosition(): void
    {
        $snapshot = TrackPropertyRecorder::snapshot(['tracks' => [
            ['id' => 0, 'properties' => ['uid' => 7]],
            ['id' => 1, 'properties' => ['language' => 'eng', 'default_track' => false]],
            ['properties' => ['language' => 'fre']],
        ]]);

        self::assertSame(['segment', '7', '#2'], array_map('strval', array_keys($snapshot)));
        self::assertSame('eng', $snapshot['#2']['language']);
        self::assertFalse($snapshot['#2']['default']);
    }

    public function testAFileWithNoTracksLeavesOnlyTheSegmentTitle(): void
    {
        self::assertSame(['segment' => ['title' => null]], TrackPropertyRecorder::snapshot([]));
    }

    public function testAFailedReadIsAFailure(): void
    {
        $provider = self::createStub(MkvMergeProvider::class);
        $provider->method('readFresh')->willReturn(Result::commandFailure('mkvmerge said no'));

        self::assertTrue($this->recorder($provider)->read('/x.mkv')->isFailure());
    }

    public function testAFinishedEditLeavesItsRecordWithTheFileStat(): void
    {
        $path = $this->tempFile('12345');
        $provider = self::createStub(MkvMergeProvider::class);
        $provider->method('readFresh')->willReturn(Result::successWithArray(['tracks' => [['properties' => ['uid' => '1', 'language' => 'fre']]]]));
        $item = new TaskRunFile($path);
        $before = TrackPropertyRecorder::snapshot(['tracks' => [['properties' => ['uid' => '1', 'language' => 'eng']]]]);

        $this->recorder($provider)->recordEdit($item, $before);

        self::assertSame([
            'file_size'  => 5,
            'file_mtime' => filemtime($path),
            'tracks'     => [['uid' => '1', 'changes' => ['language' => ['before' => 'eng', 'after' => 'fre']]]],
        ], $item->getItemDataValue(TrackPropertyRevert::ITEM_KEY));
    }

    /**
     * mkvpropedit gives every track a UID when it edits a file whose tracks had none, so the record
     * of the edit names each track the way the snapshot before it did, by its position, and holds
     * only the changes the edit made.
     */
    public function testAnEditOfAFileWhoseTracksHadNoUidIsRecordedByPosition(): void
    {
        $path = $this->tempFile('12345');
        $provider = self::createStub(MkvMergeProvider::class);
        $provider->method('readFresh')->willReturn(Result::successWithArray(['tracks' => [
            ['id' => 0, 'properties' => ['uid' => 901, 'language' => 'und']],
            ['id' => 1, 'properties' => ['uid' => 902, 'language' => 'eng', 'default_track' => false]],
            ['id' => 2, 'properties' => ['uid' => 903, 'language' => 'jpn', 'default_track' => true, 'flag_hearing_impaired' => true]],
        ]]));
        $item = new TaskRunFile($path);
        $before = TrackPropertyRecorder::snapshot(['tracks' => [
            ['id' => 0, 'properties' => ['language' => 'und']],
            ['id' => 1, 'properties' => ['language' => 'eng', 'default_track' => true]],
            ['id' => 2, 'properties' => ['language' => 'jpn', 'default_track' => false]],
        ]]);

        $this->recorder($provider)->recordEdit($item, $before);

        $record = $item->getItemDataValue(TrackPropertyRevert::ITEM_KEY);
        self::assertIsArray($record);
        self::assertSame([
            ['uid' => '#2', 'changes' => ['default' => ['before' => true, 'after' => false]]],
            ['uid' => '#3', 'changes' => ['default' => ['before' => false, 'after' => true], 'hearing_impaired' => ['before' => false, 'after' => true]]],
        ], $record['tracks']);
    }

    public function testAFileThatCannotBeReadBackKeepsItsEditWithNoRecord(): void
    {
        $provider = self::createStub(MkvMergeProvider::class);
        $provider->method('readFresh')->willReturn(Result::commandFailure('gone'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');
        $item = new TaskRunFile($this->tempFile('x'));

        (new TrackPropertyRecorder($provider, $logger, self::createStub(ResultHandler::class)))->recordEdit($item, []);

        self::assertNull($item->getItemDataValue(TrackPropertyRevert::ITEM_KEY));
    }

    public function testAMissingFileHasNoStat(): void
    {
        self::assertNull($this->recorder(self::createStub(MkvMergeProvider::class))->fileStat($this->tempFile('x') . '.gone'));
    }

    private function recorder(MkvMergeProvider $provider): TrackPropertyRecorder
    {
        return new TrackPropertyRecorder($provider, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class));
    }

    private function tempFile(string $bytes): string
    {
        $path = $this->createTemporaryDirectory('track-property-recorder') . '/a.mkv';
        file_put_contents($path, $bytes);

        return $path;
    }
}
