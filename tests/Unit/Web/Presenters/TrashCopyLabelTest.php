<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashCopyTrack;
use App\Web\Presenters\TrashCopyLabel;
use PHPUnit\Framework\TestCase;

/** The Files menu names each backup copy by the track it holds, and keeps one original per track. */
final class TrashCopyLabelTest extends TestCase
{
    public function testACopyIsNamedByItsTrackLanguageFormatAndTitle(): void
    {
        $copy = ['track' => 3, 'track_json' => (new TrashCopyTrack('eng', 'ass', false, false, 'English Dialogue'))->toJson()];

        self::assertSame('Track 3 · eng · SRT · English Dialogue', TrashCopyLabel::track($copy, 'srt'));
        self::assertSame('Track 3 · eng · ASS · English Dialogue', TrashCopyLabel::track($copy, ''));
    }

    public function testACopyWithoutARecordedTrackStillNamesItsNumberAndFormat(): void
    {
        self::assertSame('Track 2 · ASS', TrashCopyLabel::track(['track' => 2, 'track_json' => null], 'ass'));
        self::assertSame('In trash', TrashCopyLabel::track(['track' => null], 'srt'));
    }

    public function testTheTitleRoundTripsThroughTheStoredTrackAndAnUntitledTrackStoresNone(): void
    {
        $titled = new TrashCopyTrack('spa', 'ass', false, true, 'Dialogue');
        self::assertEquals($titled, TrashCopyTrack::fromJson($titled->toJson()));
        self::assertArrayNotHasKey('title', (new TrashCopyTrack('eng', 'srt', false, false))->toArray());
    }

    public function testEachTrackKeepsItsFirstOriginalAndEveryOtherCopyStays(): void
    {
        $copies = [
            ['id' => 12, 'role' => TrashCopyRole::EXTRACTED_SUBTITLE, 'track' => 3],
            ['id' => 11, 'role' => TrashCopyRole::EXTRACTED_SUBTITLE, 'track' => 3],
            ['id' => 13, 'role' => TrashCopyRole::EXTRACTED_SUBTITLE, 'track' => 4],
            ['id' => 14, 'role' => TrashCopyRole::CLEANED_SUBTITLE, 'track' => 3],
            ['id' => 15, 'role' => TrashCopyRole::ORIGINAL_SUBTITLE, 'track' => null],
            ['id' => 16, 'role' => TrashCopyRole::ORIGINAL_SUBTITLE, 'track' => null],
        ];

        self::assertSame([11, 13, 14, 15, 16], array_column(TrashCopyLabel::firstOriginalPerTrack($copies), 'id'));
    }
}
