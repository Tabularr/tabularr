<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Metadata\Analyzers;

use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaProcessing\Metadata\Analyzers\SubtitleContainerAnalyzer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The MP4-compatibility decision for subtitle streams.
 *
 * This is what makes a `ConvertToMp4` run abort rather than silently drop tracks, so
 * each half of the verdict has a cost: a text format wrongly refused stops a conversion
 * that would have worked, and a bitmap format wrongly accepted hands ffmpeg a stream mp4
 * cannot hold. An Infection baseline had 29 escapes here, 21 of them in the two
 * long `||` chains that no test entered more than one branch of.
 */
final class SubtitleContainerAnalyzerTest extends TestCase
{
    public function testPlanMp4SubtitleMappingIncludesTextAndSkipsBitmap(): void
    {
        $analyzer = new SubtitleContainerAnalyzer();

        $mediaInfo = [
            'media' => [
                'track' => [
                    ['@type' => 'General'],
                    ['@type' => 'Video'],
                    ['@type' => 'Audio'],
                    ['@type' => 'Text', 'Format' => 'SubRip', 'CodecID' => 'S_TEXT/UTF8', 'ID' => '4'],
                    ['@type' => 'Text', 'Format' => 'ASS', 'CodecID' => 'S_TEXT/ASS', 'ID' => '5'],
                    ['@type' => 'Text', 'Format' => 'HDMV PGS', 'CodecID' => 'S_HDMV/PGS', 'ID' => '6'],
                ],
            ],
        ];

        $plan = $analyzer->planMp4SubtitleMapping($mediaInfo);

        $this->assertSame([0, 1], $plan['includeIndexes']);
        $this->assertArrayHasKey(2, $plan['skipped']);
    }

    /**
     * An MP4 keeps the words of an ASS or SSA track as plain text, so Convert to MP4 names those
     * tracks when Wait When Unsure holds its output, counted among the subtitles alone.
     */
    public function testTheStyledTracksAnMp4FlattensAreNamed(): void
    {
        $record = new MediaInfoRecord(textTracks: [
            new MediaInfoText(format: 'UTF-8', codecId: 'S_TEXT/UTF8'),
            new MediaInfoText(format: 'ASS', codecId: 'S_TEXT/ASS'),
            new MediaInfoText(format: null, codecId: 'S_TEXT/SSA'),
            new MediaInfoText(format: 'PGS', codecId: 'S_HDMV/PGS'),
        ]);

        $this->assertSame(['subtitle 2 (ASS)', 'subtitle 3 (S_TEXT/SSA)'], SubtitleContainerAnalyzer::mp4FlattenedSubtitles($record));
        $this->assertSame([], SubtitleContainerAnalyzer::mp4FlattenedSubtitles(new MediaInfoRecord(textTracks: [new MediaInfoText(format: 'UTF-8', codecId: 'S_TEXT/UTF8')])));
    }

    public function testPlanMp4SubtitleMappingHandlesNoTextTracks(): void
    {
        $analyzer = new SubtitleContainerAnalyzer();

        $plan = $analyzer->planMp4SubtitleMapping([
            'media' => [
                'track' => [
                    ['@type' => 'General'],
                    ['@type' => 'Video'],
                    ['@type' => 'Audio'],
                ],
            ],
        ]);

        $this->assertSame([], $plan['includeIndexes']);
        $this->assertSame([], $plan['skipped']);
    }

    public function testPlanMp4SubtitleMappingSkipsWebVttTracks(): void
    {
        $analyzer = new SubtitleContainerAnalyzer();

        $plan = $analyzer->planMp4SubtitleMapping([
            'media' => [
                'track' => [
                    ['@type' => 'Text', 'Format' => 'WebVTT', 'CodecID' => 'S_TEXT/WEBVTT', 'ID' => '7'],
                ],
            ],
        ]);

        $this->assertSame([], $plan['includeIndexes']);
        $this->assertArrayHasKey(0, $plan['skipped']);
    }

    // every branch of the compatibility verdict

    /**
     * One entry per alternative in the "text, therefore convertible" chain. Each is a
     * real shape mediainfo reports, and each has to carry the verdict on its own.
     * A chain that collapses to its first alternative refuses all the rest.
     *
     * @return iterable<string, array{string, string}> Format, CodecID
     */
    public static function convertibleTextSubtitles(): iterable
    {
        yield 'SubRip by format' => ['SubRip', ''];
        yield 'SRT by format' => ['SRT', ''];
        yield 'SRT by codec id' => ['', 'S_TEXT/SRT'];
        yield 'ASS by format' => ['ASS', ''];
        yield 'SSA by format' => ['SSA', ''];
        yield 'ASS by codec id' => ['', 'S_TEXT/ASS'];
        yield 'SSA by codec id' => ['', 'S_TEXT/SSA'];
        yield 'UTF-8 text by format' => ['UTF-8', ''];
        yield 'generic text by format' => ['TEXT', ''];
        yield 'timed text by format' => ['TIMED_TEXT', ''];
        yield 'mov_text by format' => ['MOV_TEXT', ''];
        yield 'tx3g by codec id' => ['', 'TX3G'];
    }

    #[DataProvider('convertibleTextSubtitles')]
    public function testEveryTextSubtitleShapeIsMappedIntoTheMp4(string $format, string $codecId): void
    {
        $plan = (new SubtitleContainerAnalyzer())->planMp4SubtitleMapping([
            'media' => ['track' => [
                ['@type' => 'Text', 'Format' => $format, 'CodecID' => $codecId, 'ID' => '3'],
            ]],
        ]);

        $this->assertSame([0], $plan['includeIndexes']);
        $this->assertSame([], $plan['skipped']);
    }

    /**
     * The refusals. WebVTT is first in the method for a reason. Ffmpeg often reports
     * it with an unknown codec id, so it has to be caught before the text chain claims
     * it, and the bitmap formats cannot travel into mp4 at all.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function unconvertibleSubtitles(): iterable
    {
        yield 'WebVTT by format' => ['WebVTT', ''];
        yield 'WebVTT by codec id' => ['', 'S_TEXT/WEBVTT'];
        yield 'PGS' => ['PGS', 'S_HDMV/PGS'];
        yield 'HDMV PGS' => ['HDMV_PGS', ''];
        yield 'VobSub' => ['VOBSUB', 'S_VOBSUB'];
        yield 'DVD subtitle' => ['DVD_SUBTITLE', ''];
        yield 'a bitmap image format' => ['IMAGE', ''];
        yield 'something nobody has heard of' => ['SOME_NEW_FORMAT', 'S_SOMETHING'];
        yield 'a track reporting nothing at all' => ['', ''];
    }

    #[DataProvider('unconvertibleSubtitles')]
    public function testEveryUnconvertibleShapeIsSkippedRatherThanMapped(string $format, string $codecId): void
    {
        $plan = (new SubtitleContainerAnalyzer())->planMp4SubtitleMapping([
            'media' => ['track' => [
                ['@type' => 'Text', 'Format' => $format, 'CodecID' => $codecId, 'ID' => '3'],
            ]],
        ]);

        $this->assertSame([], $plan['includeIndexes']);
        $this->assertArrayHasKey(0, $plan['skipped']);
    }

    public function testAWebVttTrackIsRefusedEvenWhenItAlsoLooksLikeText(): void
    {
        // `S_TEXT/WEBVTT` contains "TEXT", which the convertible chain matches. The
        // WebVTT check has to run FIRST or every WebVTT track is mapped in.
        $plan = (new SubtitleContainerAnalyzer())->planMp4SubtitleMapping([
            'media' => ['track' => [
                ['@type' => 'Text', 'Format' => 'WebVTT', 'CodecID' => 'S_TEXT/WEBVTT', 'ID' => '3'],
            ]],
        ]);

        $this->assertSame([], $plan['includeIndexes']);
    }

    public function testTheVerdictIsCaseInsensitiveOnBothFields(): void
    {
        // mediainfo reports these in whatever case the muxer wrote them.
        $plan = (new SubtitleContainerAnalyzer())->planMp4SubtitleMapping([
            'media' => ['track' => [
                ['@type' => 'Text', 'Format' => 'subrip', 'CodecID' => 's_text/utf8', 'ID' => '3'],
                ['@type' => 'Text', 'Format' => 'hdmv pgs', 'CodecID' => 's_hdmv/pgs', 'ID' => '4'],
            ]],
        ]);

        $this->assertSame([0], $plan['includeIndexes']);
        $this->assertArrayHasKey(1, $plan['skipped']);
    }

    // the index the plan speaks in

    public function testTheIndexesCountSubtitleStreamsOnlyNotEveryTrack(): void
    {
        // `-map 0:s:N` is subtitle-relative. Counting all tracks would map audio.
        $plan = (new SubtitleContainerAnalyzer())->planMp4SubtitleMapping([
            'media' => ['track' => [
                ['@type' => 'General'],
                ['@type' => 'Video'],
                ['@type' => 'Audio'],
                ['@type' => 'Audio'],
                ['@type' => 'Text', 'Format' => 'SubRip', 'CodecID' => 'S_TEXT/UTF8', 'ID' => '5'],
            ]],
        ]);

        $this->assertSame([0], $plan['includeIndexes']);
    }

    public function testASkippedTrackStillAdvancesTheIndexForTheOnesBehindIt(): void
    {
        // The refused stream is still IN the file, so the ones after it keep their
        // positions. Renumbering them would map the wrong streams.
        $plan = (new SubtitleContainerAnalyzer())->planMp4SubtitleMapping([
            'media' => ['track' => [
                ['@type' => 'Text', 'Format' => 'HDMV PGS', 'CodecID' => 'S_HDMV/PGS', 'ID' => '3'],
                ['@type' => 'Text', 'Format' => 'SubRip', 'CodecID' => 'S_TEXT/UTF8', 'ID' => '4'],
            ]],
        ]);

        $this->assertSame([1], $plan['includeIndexes']);
        $this->assertArrayHasKey(0, $plan['skipped']);
    }

    public function testTheSkipMessageNamesTheStreamByItsMediaInfoIdAndWhatItSaw(): void
    {
        $plan = (new SubtitleContainerAnalyzer())->planMp4SubtitleMapping([
            'media' => ['track' => [
                ['@type' => 'Text', 'Format' => 'HDMV PGS', 'CodecID' => 'S_HDMV/PGS', 'ID' => '6'],
            ]],
        ]);

        // This string is what the aborted remux hands the user: the stream to remove,
        // and the two fields that decided it.
        $this->assertSame(
            'Skipping subtitle stream 6 for MP4 (Format=HDMV PGS CodecID=S_HDMV/PGS)',
            $plan['skipped'][0],
        );
    }

    public function testATrackWithNoIdIsNamedByItsSubtitlePositionInstead(): void
    {
        $plan = (new SubtitleContainerAnalyzer())->planMp4SubtitleMapping([
            'media' => ['track' => [
                ['@type' => 'Text', 'Format' => 'HDMV PGS', 'CodecID' => 'S_HDMV/PGS'],
                ['@type' => 'Text', 'Format' => 'VobSub', 'CodecID' => 'S_VOBSUB'],
            ]],
        ]);

        $this->assertStringContainsString('stream 0 ', $plan['skipped'][0]);
        $this->assertStringContainsString('stream 1 ', $plan['skipped'][1]);
    }

    public function testATrackReportingNeitherFieldSaysUnknownRatherThanNothing(): void
    {
        $plan = (new SubtitleContainerAnalyzer())->planMp4SubtitleMapping([
            'media' => ['track' => [['@type' => 'Text', 'ID' => '3']]],
        ]);

        $this->assertSame(
            'Skipping subtitle stream 3 for MP4 (Format=UNKNOWN CodecID=UNKNOWN)',
            $plan['skipped'][0],
        );
    }

    public function testATrackWithNoTypeAtAllIsNotTreatedAsASubtitle(): void
    {
        $plan = (new SubtitleContainerAnalyzer())->planMp4SubtitleMapping([
            'media' => ['track' => [['Format' => 'SubRip', 'CodecID' => 'S_TEXT/UTF8']]],
        ]);

        $this->assertSame([], $plan['includeIndexes']);
        $this->assertSame([], $plan['skipped']);
    }

    public function testAMediaInfoDocumentWithNoTrackListIsAnEmptyPlanNotAnError(): void
    {
        // mediainfo omits `track` entirely for a file it could not read.
        $plan = (new SubtitleContainerAnalyzer())->planMp4SubtitleMapping(['media' => ['track' => []]]);

        $this->assertSame([], $plan['includeIndexes']);
        $this->assertSame([], $plan['skipped']);
    }

    public function testLowercaseCodecIdAloneCanIdentifyConvertibleText(): void
    {
        $plan = (new SubtitleContainerAnalyzer())->planMp4SubtitleMapping([
            'media' => ['track' => [['@type' => 'Text', 'CodecID' => 'tx3g']]],
        ]);

        self::assertSame([0], $plan['includeIndexes']);
        self::assertSame([], $plan['skipped']);
    }

    public function testWebVttInEitherFieldOverridesConvertibleTextInTheOther(): void
    {
        $plan = (new SubtitleContainerAnalyzer())->planMp4SubtitleMapping([
            'media' => ['track' => [
                ['@type' => 'Text', 'Format' => 'WebVTT', 'CodecID' => 'ASS'],
                ['@type' => 'Text', 'Format' => 'Text', 'CodecID' => 'S_TEXT/WEBVTT'],
            ]],
        ]);

        self::assertSame([], $plan['includeIndexes']);
        self::assertSame([0, 1], array_keys($plan['skipped']));
    }
}
