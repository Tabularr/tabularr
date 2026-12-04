<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Models;

use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoMusic;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pins the "this probe described nothing" test that triggers the ffprobe fallback.
 *
 * Every assertion here is really about a false positive being expensive in one direction
 * and catastrophic in the other: called empty when it is not, a healthy row is discarded
 * and re-probed on every scan forever; called non-empty when it is, a file stays
 * undescribed with no way back.
 */
final class MediaInfoRecordEmptinessTest extends TestCase
{
    private static function emptyGeneral(): MediaInfoGeneral
    {
        // Exactly what mediainfo returns for the files this fallback exists for: it
        // exits 0 and reports the filesystem's view of the file and nothing else.
        return new MediaInfoGeneral(
            mediaFileId  : 7,
            sourceMtime  : 111,
            sourceSize   : 222,
            fileExtension: 'mp3',
            fileSize     : 27811732,
        );
    }

    public function testRecordWithNothingInItDescribesNoContent(): void
    {
        self::assertTrue((new MediaInfoRecord(general: self::emptyGeneral()))->describesNoContent());
    }

    public function testRecordWithNoGeneralAtAllDescribesNoContent(): void
    {
        self::assertTrue((new MediaInfoRecord())->describesNoContent());
    }

    /**
     * One real field is enough to make a record content, and each of these is a separate
     * escape hatch in the predicate. A regression could close any one of them alone.
     *
     * @return iterable<string, array{MediaInfoRecord}>
     */
    public static function contentBearingRecords(): iterable
    {
        $general = self::emptyGeneral();

        yield 'a container format' => [new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: 7, format: 'Matroska'),
        )];
        yield 'a duration' => [new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: 7, duration: 250.3),
        )];
        yield 'a video count' => [new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: 7, videoCount: 1),
        )];
        yield 'an audio count' => [new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: 7, audioCount: 1),
        )];
        yield 'a text count' => [new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: 7, textCount: 1),
        )];
        // Artwork: no duration, no A/V streams, and 20,000 rows of it. If image_count
        // stopped counting as content, every one of them would be re-probed every scan.
        yield 'an image count (artwork)' => [new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: 7, imageCount: 1),
        )];
        // Counters are General's own values and can read zero while real track rows
        // exist, so the track lists are asked independently.
        yield 'a video track despite zero counters' => [new MediaInfoRecord(
            general: $general,
            videoTracks: [new MediaInfoVideo(mediaFileId: 7)],
        )];
        yield 'an audio track despite zero counters' => [new MediaInfoRecord(
            general: $general,
            audioTracks: [new MediaInfoAudio(mediaFileId: 7)],
        )];
        yield 'a text track despite zero counters' => [new MediaInfoRecord(
            general: $general,
            textTracks: [new MediaInfoText(mediaFileId: 7)],
        )];
        yield 'a music row despite zero counters' => [new MediaInfoRecord(
            general: $general,
            music: new MediaInfoMusic(mediaFileId: 7, album: 'Some Album'),
        )];
    }

    #[DataProvider('contentBearingRecords')]
    public function testAnythingRealMakesARecordNonEmpty(MediaInfoRecord $record): void
    {
        self::assertFalse($record->describesNoContent());
    }

    public function testUnreadableMarkerIsAddedWithoutDisturbingTheRestOfTheRow(): void
    {
        $general = new MediaInfoGeneral(
            mediaFileId  : 7,
            sourceMtime  : 111,
            sourceSize   : 222,
            fileExtension: 'txt',
            fileSize     : 99,
            misc         : ['SomeMediaInfoField' => 'kept'],
        );

        $marked = $general->withUnreadableMarker();

        self::assertTrue($marked->hasUnreadableMarker());
        self::assertSame('kept', $marked->misc['SomeMediaInfoField'] ?? null);
        // Everything else must survive verbatim. The marker is an annotation, not a
        // rewrite, and the row is still the only description this file has.
        self::assertSame(7, $marked->mediaFileId);
        self::assertSame(111, $marked->sourceMtime);
        self::assertSame(222, $marked->sourceSize);
        self::assertSame('txt', $marked->fileExtension);
        self::assertSame(99, $marked->fileSize);
        // ...and the original is untouched.
        self::assertFalse($general->hasUnreadableMarker());
    }

    /**
     * The marker says which of its two reasons it stands for: no reader could describe the
     * file, or its reads timed out, which a later read can still get past.
     */
    public function testTheMarkerSaysWhetherTheReadsTimedOut(): void
    {
        $general = self::emptyGeneral();

        $undescribed = $general->withUnreadableMarker();
        $timedOut = $general->withUnreadableMarker(timedOut: true);

        self::assertTrue($undescribed->hasUnreadableMarker());
        self::assertFalse($undescribed->readsTimedOut());
        self::assertTrue($timedOut->hasUnreadableMarker(), 'A plain scan skips either.');
        self::assertTrue($timedOut->readsTimedOut());
        self::assertFalse($general->readsTimedOut());
        self::assertTrue((new MediaInfoRecord(general: $general))->withUnreadableMarker(timedOut: true)->general?->readsTimedOut());
    }

    /**
     * A marker written before timeouts were told apart says only that the file was given up on,
     * so it reads as the marker of reads that timed out, which Scan & Update reads once more. A
     * file no reader could describe is marked with a value of its own from then on.
     */
    public function testAMarkerFromBeforeTimeoutsWereToldApartReadsAsTimedOut(): void
    {
        $general = self::emptyGeneral();
        $old = $general->withMisc([MediaInfoGeneral::UNREADABLE_MISC_KEY => MediaInfoGeneral::UNREADABLE_MISC_VALUE]);

        self::assertTrue($old->hasUnreadableMarker());
        self::assertTrue($old->readsTimedOut());
        self::assertSame(MediaInfoGeneral::NO_MEDIA_MISC_VALUE, $general->withUnreadableMarker()->misc[MediaInfoGeneral::UNREADABLE_MISC_KEY] ?? null);
    }

    public function testMarkingARecordMarksItsGeneralTrack(): void
    {
        $record = new MediaInfoRecord(general: self::emptyGeneral());

        $marked = $record->withUnreadableMarker();

        self::assertTrue($marked->general?->hasUnreadableMarker() ?? false);
        // Still empty: the marker records that nothing could read it, not that something did.
        self::assertTrue($marked->describesNoContent());
    }

    public function testMarkingARecordWithNoGeneralTrackIsANoOp(): void
    {
        $record = new MediaInfoRecord();

        // Nothing to hang a marker on, and replaceRecord() refuses such a record anyway.
        self::assertNull($record->withUnreadableMarker()->general);
    }

    public function testAnUnmarkedRowIsNotMistakenForAMarkedOne(): void
    {
        self::assertFalse(self::emptyGeneral()->hasUnreadableMarker());
        // A field that merely mentions the key's name in its VALUE must not read as a marker.
        self::assertFalse((new MediaInfoGeneral(
            mediaFileId: 7,
            misc       : ['Comment' => 'see _ffprobe notes'],
        ))->hasUnreadableMarker());
    }
}
