<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\MediaInfo\Models\MediaInfoText;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedSidecar;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts;
use PHPUnit\Framework\TestCase;

/**
 * A task records on the file it works on which subtitle files it embedded and which tracks it
 * retimed, and the record names a track the way Edit Subtitles names it, by its UID or else by
 * its stream order, so the carry finds the old track it means.
 */
final class EmbeddedTrackFactsTest extends TestCase
{
    public function testATrackIsNamedByItsUidOrElseByItsStreamOrder(): void
    {
        self::assertSame('uid:9876', EmbeddedTrackFacts::trackKey(' 9876 ', 3));
        self::assertSame('order:3', EmbeddedTrackFacts::trackKey(null, 3));
        self::assertSame('order:3', EmbeddedTrackFacts::trackKey('', 3));
        self::assertSame('order:-1', EmbeddedTrackFacts::trackKey(null, null));
    }

    public function testTheFactsAddUpOnTheFileAndAFileWithNoneHasNone(): void
    {
        $file = new TaskRunFile('/tv/Show/E02.mkv');
        self::assertEquals(new EmbeddedTrackFacts(), EmbeddedTrackFacts::of($file));

        EmbeddedTrackFacts::of($file)->withSidecar(new EmbeddedSidecar('/tv/Show/E02.de.srt', 'de', 7))->recordOn($file);
        EmbeddedTrackFacts::of($file)->withRetimed('uid:11', planned: false)->withRetimed('order:4', planned: true)->withRetimed('uid:11', planned: false)->recordOn($file);

        $facts = EmbeddedTrackFacts::of($file);
        self::assertEquals([new EmbeddedSidecar('/tv/Show/E02.de.srt', 'de', 7)], $facts->sidecars);
        self::assertSame(['uid:11', 'order:4'], $facts->retimed);
        self::assertSame(['order:4'], $facts->planned);
    }

    public function testKeysBecomeTheIndexesOfTheOldTracksTheyName(): void
    {
        $before = [
            4 => new MediaInfoText(streamOrder: 2, uniqueId: '11'),
            7 => new MediaInfoText(streamOrder: 4, uniqueId: null),
        ];

        self::assertSame([7, 4], EmbeddedTrackFacts::indexesOf(['order:4', 'uid:11', 'uid:99'], $before));
    }

    /**
     * A track a task read without its UID, as ffprobe reads an MP4, is named by its stream order,
     * and that order also finds a track whose stored MediaInfo has a UID.
     */
    public function testAnOrderKeyFindsATrackThatHasAUid(): void
    {
        $before = [new MediaInfoText(streamOrder: 2, uniqueId: '10084867706321309304'), new MediaInfoText(streamOrder: 3, uniqueId: '16049043429633129279')];

        self::assertSame([1, 0], EmbeddedTrackFacts::indexesOf(['order:3', 'order:2', 'order:9'], $before));
    }

    public function testAnotherValueUnderTheKeyReadsAsNoFacts(): void
    {
        $file = new TaskRunFile('/tv/Show/E02.mkv');
        $file->setItemDataValue(EmbeddedTrackFacts::ITEM_DATA_KEY, 'not facts');

        self::assertEquals(new EmbeddedTrackFacts(), EmbeddedTrackFacts::of($file));
    }
}
