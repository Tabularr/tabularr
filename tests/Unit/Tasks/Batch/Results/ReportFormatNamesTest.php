<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Results;

use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ReportFormatNames;
use App\Tasks\Batch\Results\SubtitleOutput;
use App\Tasks\Execution\ItemsAdjustment;
use App\Tasks\TrackRemoval\TrackRemovalReport;
use App\Tasks\TrackSelection\SubtitleTrackSelection;
use PHPUnit\Framework\TestCase;

/**
 * The task monitor shows the media table's name for each format a report lists, such as TrueHD for
 * MediaInfo's "MLP FBA" and MP3 for "MPEG Audio" of Layer 3, while the stored report keeps
 * MediaInfo's own, so a stored report reads right after any change of the names.
 */
final class ReportFormatNamesTest extends TestCase
{
    public function testAListedFormatIsShownByTheTablesName(): void
    {
        $report = self::report(FileReportDetail::tags('Removed', [['text' => 'English', 'title' => 'Track 2, MLP FBA, Atmos']], FileReportTagTone::Removed)
            ->withFormats([['kind' => 'audio', 'format' => 'MLP FBA']]));

        $shown = ReportFormatNames::shown($report, true);

        self::assertSame('Track 2, TrueHD, Atmos', $shown->details[0]->items[0]['title']);
        self::assertSame('Track 2, MLP FBA, Atmos', $report->details[0]->items[0]['title'], 'The report keeps MediaInfo\'s format.');
    }

    public function testTheSettingOffShowsMediaInfosOwnNames(): void
    {
        $report = self::report(FileReportDetail::text('Left English, Audio 2, MLP FBA as it is')->withFormats([['kind' => 'audio', 'format' => 'MLP FBA']]));

        self::assertSame('Left English, Audio 2, MLP FBA as it is', ReportFormatNames::shown($report, false)->details[0]->text);
        self::assertSame('Left English, Audio 2, TrueHD as it is', ReportFormatNames::shown($report, true)->details[0]->text);
    }

    /** MPEG Audio is MP3, MP2, or MP1 by its layer, so the profile decides, and two layers in one row keep MediaInfo's name. */
    public function testMpegAudioIsNamedByItsLayer(): void
    {
        $layer3 = ['kind' => 'audio', 'format' => 'MPEG Audio', 'profile' => 'Layer 3'];
        $layer2 = ['kind' => 'audio', 'format' => 'MPEG Audio', 'profile' => 'Layer 2'];
        $detail = FileReportDetail::tags('Kept', [['text' => 'English', 'title' => 'Track 1, MPEG Audio']], FileReportTagTone::Kept);

        self::assertSame('Track 1, MP3', ReportFormatNames::shown(self::report($detail->withFormats([$layer3])), true)->details[0]->items[0]['title']);
        self::assertSame('Track 1, MPEG Audio', ReportFormatNames::shown(self::report($detail->withFormats([$layer3, $layer2])), true)->details[0]->items[0]['title']);
    }

    /** Only a whole format is named, so a title that holds the letters inside a longer word keeps them. */
    public function testOnlyAWholeFormatIsNamed(): void
    {
        $detail = FileReportDetail::tags('Removed', [['text' => 'English', 'title' => 'Track 3, UTF-8, UTF-8X notes']], FileReportTagTone::Removed)
            ->withFormats([['kind' => 'text', 'format' => 'UTF-8']]);

        self::assertSame('Track 3, SRT, UTF-8X notes', ReportFormatNames::shown(self::report($detail), true)->details[0]->items[0]['title']);
    }

    /** A title that is not valid UTF-8 is still named, and nothing of it is lost. */
    public function testATitleThatIsNotValidUtf8IsStillNamed(): void
    {
        $detail = FileReportDetail::tags('Removed', [['text' => 'English', 'title' => "Track 2, MLP FBA, Caf\xE9"]], FileReportTagTone::Removed)
            ->withFormats([['kind' => 'audio', 'format' => 'MLP FBA']]);

        self::assertSame("Track 2, TrueHD, Caf\xE9", ReportFormatNames::shown(self::report($detail), true)->details[0]->items[0]['title']);
    }

    /** A stored report keeps the formats it lists, so it is named again when it is read back. */
    public function testAStoredReportKeepsItsFormats(): void
    {
        $removed = TrackRemovalReport::build(new LanguageUtils(), [
            new MediaInfoAudio(streamOrder: 1, trackId: 2, format: 'MPEG Audio', formatProfile: 'Layer 3', language: 'de'),
            new MediaInfoText(streamOrder: 2, trackId: 3, format: 'UTF-8', language: 'de'),
        ], false, 'German');

        $stored = FileReport::fromJson($removed->toJson(), $problem);

        self::assertNull($problem);
        self::assertNotNull($stored);
        self::assertSame(['Track 2, MPEG Audio', 'Track 3, UTF-8'], array_column($stored->details[0]->items, 'title'));
        self::assertSame(['Track 2, MP3', 'Track 3, SRT'], array_column(ReportFormatNames::shown($stored, true)->details[0]->items, 'title'));
    }

    /** The tracks Choose New Tracks and Keep Tracks list are named as the media table names them. */
    public function testTheItemsOfTheAdjustmentAreShownByTheTablesNames(): void
    {
        $report = FileReport::summary('Added 1 stereo AAC track')
            ->withAdjustment(['kind' => 'choose-items', 'items' => [
                ['id' => 'stream:1', 'label' => 'Stereo AAC track from English, Audio 1, MLP FBA', 'detail' => 'Added by the run', 'kept' => true],
            ], ItemsAdjustment::FORMATS => [['kind' => 'audio', 'format' => 'MLP FBA', 'profile' => '']]]);

        $shown = ReportFormatNames::shown($report, true);

        self::assertSame(['Stereo AAC track from English, Audio 1, TrueHD'], array_column(ItemsAdjustment::itemsOf($shown->adjustment), 'label'));
        self::assertSame(['Stereo AAC track from English, Audio 1, MLP FBA'], array_column(ItemsAdjustment::itemsOf($report->adjustment), 'label'), 'The report keeps MediaInfo\'s format.');
    }

    /** The run's log names formats as the media table does when the setting is on, because the log is written once. */
    public function testTheLogLineNamesFormatsAsTheTableDoes(): void
    {
        $report = FileReport::summary('Added 1 stereo AAC track')
            ->withDetail(FileReportDetail::text('Tabularr is unsure of the main track, because English, Audio 1, MLP FBA came first.')->withFormats([['kind' => 'audio', 'format' => 'MLP FBA']]));

        self::assertSame('Added 1 stereo AAC track (Tabularr is unsure of the main track, because English, Audio 1, TrueHD came first.)', ReportFormatNames::logLine($report, true));
        self::assertSame($report->toLogLine(), ReportFormatNames::logLine($report, false));
    }

    private static function report(FileReportDetail $detail): FileReport
    {
        return FileReport::summary('Done')->withDetail($detail);
    }

    /**
     * A report drawn with the table's format names keeps every field but its details, so the
     * subtitle tracks a run wrote still offer View, Compare, and Edit on Staged Files and in the
     * task monitor, and a selection that adds its reasons keeps them as well.
     */
    public function testAReportKeepsItsSubtitleOutputsWhenItsFormatsAreRenamedOrReasonsAdded(): void
    {
        $outputs = [new SubtitleOutput(3, 'Subtitle 4, Signs (Converted from ASS)', 2, 'ass')];
        $report = FileReport::summary('Added 1 SRT track')->withSubtitleOutputs($outputs)->withSubject('Movie');

        $shown = ReportFormatNames::shown($report, true);
        $selected = (new SubtitleTrackSelection(new SubtitleTrackCollection([]), [FileReportDetail::text('A reason')]))->report($report);

        self::assertEquals($outputs, $shown->subtitleOutputs);
        self::assertSame('Movie', $shown->subject);
        self::assertEquals($outputs, $selected->subtitleOutputs);
        self::assertSame('A reason', $selected->details[0]->text);
    }
}
