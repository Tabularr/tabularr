<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\MediaInfo\Models\MediaInfoText;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedSidecar;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackCarry;
use App\MediaProcessing\Subtitles\Inventory\TrackCarry;
use App\MediaProcessing\Subtitles\Inventory\TrackCarryDecision;
use App\MediaProcessing\Subtitles\Inventory\VideoChange;
use PHPUnit\Framework\TestCase;

/**
 * The carry decides what happens to the check of each subtitle track when a video is replaced.
 * A task of Tabularr's that keeps the timing keeps every track's check, a track it retimed goes
 * back on the list wherever the retime was asked for, a file it embedded brings its own
 * check, and a cut or a video from outside puts the tracks back on the list.
 */
final class EmbeddedTrackCarryTest extends TestCase
{
    public function testARemuxThatKeepsTheTimingKeepsEveryTrack(): void
    {
        $decisions = EmbeddedTrackCarry::decide(self::two(), self::two('9'), VideoChange::KeptTiming);

        self::assertSame([[0, 0, TrackCarry::Keep, ''], [1, 1, TrackCarry::Keep, '']], self::shape($decisions));
    }

    public function testACutOrAVideoFromOutsidePutsEveryPairedTrackBack(): void
    {
        self::assertSame(
            [[0, 0, TrackCarry::VideoCut, ''], [1, 1, TrackCarry::VideoCut, '']],
            self::shape(EmbeddedTrackCarry::decide(self::two(), self::two('9'), VideoChange::Cut)),
        );
        self::assertSame(
            [[0, 0, TrackCarry::VideoChanged, ''], [1, 1, TrackCarry::VideoChanged, '']],
            self::shape(EmbeddedTrackCarry::decide(self::two(), self::two('9'), VideoChange::Outside)),
        );
    }

    /** A retime goes back on the list wherever it was asked for, Edit Subtitles included, because only a person checks a track. */
    public function testARetimedTrackGoesBack(): void
    {
        $retimed = EmbeddedTrackCarry::decide(self::two(), self::two('9'), VideoChange::KeptTiming, retimed: [1]);

        self::assertSame([[0, 0, TrackCarry::Keep, ''], [1, 1, TrackCarry::TimingChanged, '']], self::shape($retimed));
    }

    public function testAnEmbeddedFileBringsItsCheckIntoTheTrackItBecame(): void
    {
        $after = [...self::two('9'), self::track(4, 'de', 'German', 7, '93')];

        $decisions = EmbeddedTrackCarry::decide(
            self::two(),
            $after,
            VideoChange::KeptTiming,
            sidecars: [new EmbeddedSidecar('/tv/Show/E02.de.srt', 'de', 7)],
        );

        self::assertSame(
            [[0, 0, TrackCarry::Keep, ''], [1, 1, TrackCarry::Keep, ''], [null, 2, TrackCarry::FromSidecar, '/tv/Show/E02.de.srt']],
            self::shape($decisions),
        );
    }

    public function testTwoEmbeddedFilesAreMatchedByLanguageAndLinesWhateverTheirOrder(): void
    {
        $after = [self::track(2, 'en', 'English', 612, '91'), self::track(3, 'es', '', 400, '92'), self::track(4, null, '', 300, '93')];

        $decisions = EmbeddedTrackCarry::decide(
            [self::track(2, 'en', 'English', 612, '11')],
            $after,
            VideoChange::KeptTiming,
            sidecars: [new EmbeddedSidecar('/tv/E02.srt', '', 300), new EmbeddedSidecar('/tv/E02.es.srt', 'es', 400)],
        );

        self::assertSame(
            [[0, 0, TrackCarry::Keep, ''], [null, 1, TrackCarry::FromSidecar, '/tv/E02.es.srt'], [null, 2, TrackCarry::FromSidecar, '/tv/E02.srt']],
            self::shape($decisions),
        );
    }

    /**
     * The check of a file goes to the track that came from that file and to no other, so a French
     * text file does not give its check to the French pictures beside it. Both tracks of a VobSub
     * file with two languages came from it.
     */
    public function testACheckGoesOnlyToTheTracksOfItsOwnFile(): void
    {
        $english = new MediaInfoText(streamOrder: 2, uniqueId: '91', format: 'VobSub', codecId: 'S_VOBSUB', language: 'en');
        $french = new MediaInfoText(streamOrder: 3, uniqueId: '92', format: 'VobSub', codecId: 'S_VOBSUB', language: 'fr');
        $idx = [new EmbeddedSidecar('/tv/E02.en.idx', 'en', null, 'a', true), new EmbeddedSidecar('/tv/E02.en.idx', 'fr', null, 'a', true)];
        $text = new EmbeddedSidecar('/tv/E02.fr.srt', 'fr', null, 'b');

        self::assertSame(['E02.en.idx', 'E02.en.idx', 'E02.fr.srt'], self::carried([$english, $french, self::track(4, 'fr', 'French', 7, '93')], [...$idx, $text]));
        // With fewer tracks than files, the place says nothing and the language and kind decide.
        self::assertSame(['E02.en.idx', 'E02.en.idx'], self::carried([$english, $french], [...$idx, $text]));
        self::assertSame([''], self::carried([self::track(4, 'fr', 'French', 7, '93')], [$text, new EmbeddedSidecar('/tv/E02.fr.sdh.srt', 'fr', null, 'c')]), 'Neither of two files that could have become the track gives it a check.');
    }

    /**
     * The file each new track takes its check from, or an empty name.
     *
     * @param list<MediaInfoText> $after
     * @param list<EmbeddedSidecar> $sidecars
     * @return list<string>
     */
    private static function carried(array $after, array $sidecars): array
    {
        return array_values(array_map(
            static fn(TrackCarryDecision $decision): string => basename($decision->sidecarPath),
            EmbeddedTrackCarry::decide([], $after, VideoChange::KeptTiming, sidecars: $sidecars),
        ));
    }

    public function testAnAddedTrackNoEmbeddedFileExplainsIsNew(): void
    {
        $after = [...self::two('9'), self::track(4, 'de', 'German', 7, '93')];

        $decisions = EmbeddedTrackCarry::decide(
            self::two(),
            $after,
            VideoChange::KeptTiming,
            sidecars: [new EmbeddedSidecar('/tv/E02.de.srt', 'de', 70)],
        );

        self::assertSame([null, 2, TrackCarry::New, ''], self::shape($decisions)[2]);
    }

    public function testAnAddedTrackOfACutVideoIsNewAndNoFileBringsACheckIntoIt(): void
    {
        $after = [...self::two('9'), self::track(4, 'de', 'German', 7, '93')];

        $decisions = EmbeddedTrackCarry::decide(self::two(), $after, VideoChange::Cut, sidecars: [new EmbeddedSidecar('/tv/E02.de.srt', 'de', 7)]);

        self::assertSame([null, 2, TrackCarry::New, ''], self::shape($decisions)[2]);
    }

    public function testARemovedTrackIsNamedSoItsCheckIsDropped(): void
    {
        $after = [self::track(2, 'en', 'English', 612, '9')];

        self::assertSame([1], EmbeddedTrackCarry::removed(self::two(), $after));
        self::assertSame([[0, 0, TrackCarry::Keep, '']], self::shape(EmbeddedTrackCarry::decide(self::two(), $after, VideoChange::KeptTiming)));
    }

    /** @return list<MediaInfoText> */
    private static function two(string $uidPrefix = '1'): array
    {
        return [self::track(2, 'en', 'English', 612, $uidPrefix . '1'), self::track(3, 'fr', 'Francais', 590, $uidPrefix . '2')];
    }

    private static function track(int $streamOrder, ?string $language, string $title, ?int $elements, string $uid): MediaInfoText
    {
        return new MediaInfoText(
            streamOrder : $streamOrder,
            uniqueId    : $uid,
            format      : 'UTF-8',
            duration    : $elements === null ? null : $elements * 2.0,
            elementCount: $elements,
            title       : $title === '' ? null : $title,
            language    : $language,
        );
    }

    /**
     * @param list<TrackCarryDecision> $decisions
     * @return list<array{int|null, int, TrackCarry, string}>
     */
    private static function shape(array $decisions): array
    {
        return array_map(static fn(TrackCarryDecision $d): array => [$d->before, $d->after, $d->carry, $d->sidecarPath], $decisions);
    }
}
