<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\MediaInfo\Models\MediaInfoText;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackLineage;
use PHPUnit\Framework\TestCase;

/**
 * The lineage finds which subtitle track of a video Tabularr made holds each subtitle track of
 * the video it was made from. A remux writes new track UIDs and Edit Tracks may rename, relabel,
 * and reorder the tracks, so the pairing reads the content first, then the name, and then the
 * place, and a track that is left over was removed or added.
 */
final class EmbeddedTrackLineageTest extends TestCase
{
    public function testARemuxWithNewUidsPairsEachTrackByItsContent(): void
    {
        $before = [
            self::track(2, 'UTF-8', 'en', 'English', 612, 1426.6, '111'),
            self::track(3, 'UTF-8', 'fr', 'Français', 590, 1420.1, '222'),
        ];
        $after = [
            self::track(2, 'UTF-8', 'en', 'English', 612, 1426.6, '901'),
            self::track(3, 'UTF-8', 'fr', 'Français', 590, 1420.1, '902'),
        ];

        self::assertSame([0 => 0, 1 => 1], EmbeddedTrackLineage::pair($before, $after));
    }

    public function testEditTracksThatReordersRenamesAndRelabelsKeepsEachTrack(): void
    {
        $before = [
            self::track(2, 'UTF-8', 'en', 'English', 612, 1426.6, '111'),
            self::track(3, 'UTF-8', null, '', 590, 1420.1, '222'),
        ];
        // The track with no language became French and moved first, and the English one was retitled.
        $after = [
            self::track(2, 'UTF-8', 'fr', 'French', 590, 1420.1, '901'),
            self::track(3, 'UTF-8', 'en', 'English SDH', 612, 1426.6, '902'),
        ];

        self::assertSame([0 => 1, 1 => 0], EmbeddedTrackLineage::pair($before, $after));
    }

    /** Two translations of one subtitle have one number of lines, and neither stands for the other while its own track is there. */
    public function testATrackIsNotTakenForItsTranslationWithTheSameNumberOfLines(): void
    {
        $before = [
            self::track(2, 'UTF-8', 'en', '', 612, 1426.6, '111'),
            self::track(3, 'UTF-8', 'fr', '', 612, 1426.6, '222'),
        ];
        $changed = [
            self::track(2, 'UTF-8', 'en', '', 615, 1426.6, '901'),
            self::track(3, 'UTF-8', 'fr', '', 612, 1426.6, '902'),
        ];
        $removed = [self::track(2, 'UTF-8', 'fr', '', 612, 1426.6, '902')];

        self::assertSame([0 => 0, 1 => 1], EmbeddedTrackLineage::pair($before, $changed));
        self::assertSame([1 => 0], EmbeddedTrackLineage::pair($before, $removed));
    }

    public function testTwoTracksWithTheSameContentPairInTheirOrder(): void
    {
        $before = [
            self::track(2, 'UTF-8', 'en', '', 400, 1300.0, '1'),
            self::track(3, 'UTF-8', 'en', '', 400, 1300.0, '2'),
        ];
        $after = [
            self::track(2, 'UTF-8', 'en', '', 400, 1300.0, '7'),
            self::track(3, 'UTF-8', 'en', '', 400, 1300.0, '8'),
        ];

        self::assertSame([0 => 0, 1 => 1], EmbeddedTrackLineage::pair($before, $after));
    }

    public function testARemovedTrackHasNoPairAndAnAddedTrackIsLeftOver(): void
    {
        $before = [
            self::track(2, 'UTF-8', 'en', 'English', 612, 1426.6, '111'),
            self::track(3, 'PGS', 'de', 'Deutsch', 900, 1425.0, '222'),
        ];
        // The German track was removed and a Spanish file was embedded after the English one.
        $after = [
            self::track(2, 'UTF-8', 'en', 'English', 612, 1426.6, '901'),
            self::track(3, 'UTF-8', 'es', 'Spanish', 577, 1419.0, '902'),
        ];

        self::assertSame([0 => 0], EmbeddedTrackLineage::pair($before, $after));
        self::assertSame([1], EmbeddedTrackLineage::added($before, $after));
    }

    public function testACleaningThatRemovesLinesKeepsTheTrackByItsName(): void
    {
        $before = [self::track(2, 'UTF-8', 'en', 'English', 612, 1426.6, '111')];
        $after = [self::track(2, 'UTF-8', 'en', 'English', 598, 1426.6, '901')];

        self::assertSame([0 => 0], EmbeddedTrackLineage::pair($before, $after));
    }

    public function testAConversionToMp4PairsTheTrackOfOneLanguageAtOnePlace(): void
    {
        // An MP4 holds a text track as Timed Text with no line count and no UID.
        $before = [
            self::track(2, 'UTF-8', 'en', 'English', 612, 1426.6, '111'),
            self::track(3, 'UTF-8', 'fr', '', 590, 1420.1, '222'),
        ];
        $after = [
            self::track(2, 'Timed Text', 'en', '', null, 1426.6, null),
            self::track(3, 'Timed Text', 'fr', '', null, 1420.1, null),
        ];

        self::assertSame([0 => 0, 1 => 1], EmbeddedTrackLineage::pair($before, $after));
    }

    public function testAUidTheMuxerKeptPairsTheTrackEvenWhenItsContentChanged(): void
    {
        $before = [
            self::track(2, 'UTF-8', 'en', 'English', 612, 1426.6, '111'),
            self::track(3, 'UTF-8', 'en', 'English', 300, 700.0, '222'),
        ];
        $after = [
            self::track(2, 'UTF-8', 'en', 'English', 290, 700.0, '222'),
            self::track(3, 'UTF-8', 'en', 'English', 600, 1426.6, '111'),
        ];

        self::assertSame([0 => 1, 1 => 0], EmbeddedTrackLineage::pair($before, $after));
    }

    public function testATrackOfAnotherLengthAndNameIsNotTakenForTheOldOne(): void
    {
        $before = [self::track(2, 'UTF-8', 'en', 'English', 612, 1426.6, '111')];
        $after = [self::track(2, 'UTF-8', 'en', 'Commentary', 612, 2200.0, '901')];

        self::assertSame([], EmbeddedTrackLineage::pair($before, $after));
        self::assertSame([0], EmbeddedTrackLineage::added($before, $after));
    }

    /**
     * Measured on lab guest 569 on 2026-11-28: ffmpeg's mux stores no line count and a duration
     * from 0 to the last cue's end, mkvmerge's stores a count and a duration from the first cue's
     * start, and Convert to MP4 drops the UID and the count. A film whose first line comes at 90
     * seconds has durations 90 seconds apart, which is no sign of other content.
     */
    public function testDurationsFromTwoMuxersAreNotComparedAndTheTrackKeepsItsPlace(): void
    {
        $ffmpegMade = [
            self::track(2, 'UTF-8', 'en', 'English', null, 1426.6, '10084867706321309304'),
            self::track(3, 'UTF-8', 'fr', 'Francais', null, 1420.1, '16049043429633129279'),
            self::track(4, 'UTF-8', null, '', null, 1419.4, '11524320814936253448'),
        ];
        // Edit Tracks wrote new UIDs and named the third track, so only the place is left.
        $remuxed = [
            self::track(2, 'UTF-8', 'en', 'English', 612, 1336.6, '901'),
            self::track(3, 'UTF-8', 'fr', 'Francais', 590, 1330.1, '902'),
            self::track(4, 'UTF-8', null, 'Unknown', 588, 1329.4, '903'),
        ];
        $mp4 = [
            self::track(2, 'Timed Text', 'en', 'English', null, 1336.8, null),
            self::track(3, 'Timed Text', 'fr', 'Francais', null, 1330.3, null),
            self::track(4, 'Timed Text', null, '', null, 1329.6, null),
        ];

        self::assertSame([0 => 0, 1 => 1, 2 => 2], EmbeddedTrackLineage::pair($ffmpegMade, $remuxed));
        self::assertSame([0 => 0, 1 => 1, 2 => 2], EmbeddedTrackLineage::pair($remuxed, $mp4));
    }

    public function testTheMeasuredEmbedOfAGermanFileAddsOneTrackAfterTheKeptOne(): void
    {
        $before = [self::track(2, 'UTF-8', 'en', 'English', null, 10.0, '7918864405405670085')];
        $after = [
            self::track(2, 'UTF-8', 'en', 'English', 10, 9.8, '7918864405405670085'),
            self::track(3, 'UTF-8', 'de', 'German', 7, 6.8, '17428655510330456192'),
        ];

        self::assertSame([0 => 0], EmbeddedTrackLineage::pair($before, $after));
        self::assertSame([1], EmbeddedTrackLineage::added($before, $after));
    }

    public function testAnEmptyBeforeOrAfterPairsNothing(): void
    {
        $one = [self::track(2, 'UTF-8', 'en', '', 10, 60.0, '1')];

        self::assertSame([], EmbeddedTrackLineage::pair([], $one));
        self::assertSame([], EmbeddedTrackLineage::pair($one, []));
        self::assertSame([0], EmbeddedTrackLineage::added([], $one));
    }

    /**
     * A property of the pairing on made-up remuxes: every pair is one to one, and a track whose
     * content and name the remux kept always finds its new self, wherever the remux put it.
     */
    public function testShuffledRemuxesAlwaysFindEveryUnchangedTrack(): void
    {
        mt_srand(20261128);
        $languages = ['en', 'fr', 'de', null, 'es'];
        for ($round = 0; $round < 300; $round++) {
            $count = mt_rand(1, 6);
            $before = [];
            for ($i = 0; $i < $count; $i++) {
                $before[] = self::track(
                    $i + 2,
                    mt_rand(0, 3) === 0 ? 'ASS' : 'UTF-8',
                    $languages[mt_rand(0, 4)],
                    mt_rand(0, 1) === 0 ? '' : 'Track ' . mt_rand(1, 3),
                    mt_rand(1, 4) * 100,
                    1000.0 + mt_rand(0, 2) * 100,
                    (string) mt_rand(1, PHP_INT_MAX),
                );
            }
            $order = range(0, $count - 1);
            shuffle($order);
            $after = [];
            foreach ($order as $position => $index) {
                $source = $before[$index];
                $after[] = self::track($position + 2, (string) $source->format, $source->language, (string) $source->title, $source->elementCount, $source->duration, (string) mt_rand(1, PHP_INT_MAX));
            }

            $pairs = EmbeddedTrackLineage::pair($before, $after);

            self::assertCount($count, $pairs, 'round ' . $round);
            self::assertSame(count($pairs), count(array_unique($pairs)), 'round ' . $round);
            foreach ($pairs as $from => $to) {
                self::assertSame(self::content($before[$from]), self::content($after[$to]), 'round ' . $round);
            }
        }
    }

    /** @return array{string, ?string, string, ?int, ?float} */
    private static function content(MediaInfoText $track): array
    {
        return [(string) $track->format, $track->language, (string) $track->title, $track->elementCount, $track->duration];
    }

    private static function track(int $streamOrder, string $format, ?string $language, string $title, ?int $elements, ?float $duration, ?string $uid): MediaInfoText
    {
        return new MediaInfoText(
            streamOrder : $streamOrder,
            uniqueId    : $uid,
            format      : $format,
            duration    : $duration,
            elementCount: $elements,
            title       : $title === '' ? null : $title,
            language    : $language,
        );
    }
}
