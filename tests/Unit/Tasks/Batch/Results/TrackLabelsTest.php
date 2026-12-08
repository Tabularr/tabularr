<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Results;

use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\Tasks\Batch\Results\TrackLabels;
use PHPUnit\Framework\TestCase;

final class TrackLabelsTest extends TestCase
{
    /**
     * Each kind is numbered over all its tracks, so a track with no duration still takes its
     * number, and a track's language follows its name when it states one MediaInfo knows.
     */
    public function testEachTrackIsNumberedWithinItsKindAndNamesItsLanguage(): void
    {
        $record = new MediaInfoRecord(
            audioTracks: [
                new MediaInfoAudio(duration: 60.0, language: 'eng'),
                new MediaInfoAudio(language: 'fre'),
                new MediaInfoAudio(duration: 95.0, language: 'ja'),
            ],
            textTracks: [
                new MediaInfoText(duration: 85.0, language: 'fr'),
                new MediaInfoText(duration: 50.0),
                new MediaInfoText(duration: 40.0, language: 'und'),
            ],
        );

        self::assertSame([
            ['Audio 1 (English)', 60.0],
            ['Audio 2 (French)', null],
            ['Audio 3 (Japanese)', 95.0],
            ['Subtitle 1 (French)', 85.0],
            ['Subtitle 2', 50.0],
            ['Subtitle 3', 40.0],
        ], (new TrackLabels(new LanguageUtils()))->withDurations($record));
    }

    /** Each kind on its own keeps the number it has among every track of that kind. */
    public function testEachKindOnItsOwnNamesOnlyItsTracks(): void
    {
        $record = new MediaInfoRecord(
            audioTracks: [new MediaInfoAudio(duration: 60.0, language: 'eng'), new MediaInfoAudio()],
            textTracks: [new MediaInfoText(duration: 85.0, language: 'fr')],
        );
        $labels = new TrackLabels(new LanguageUtils());

        self::assertSame([['Audio 1 (English)', 60.0], ['Audio 2', null]], $labels->audioWithDurations($record));
        self::assertSame([['Subtitle 1 (French)', 85.0]], $labels->subtitlesWithDurations($record));
    }

    public function testAFileWithNoAudioOrSubtitleTracksHasNoLabels(): void
    {
        self::assertSame([], (new TrackLabels(new LanguageUtils()))->withDurations(new MediaInfoRecord()));
    }
}
