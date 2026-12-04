<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\Files;

use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoMusic;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\Web\Services\Files\MediaFormatClassifier;
use App\Web\Services\Files\MediaInfoResponsePresenter;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see MediaInfoResponsePresenter::build}, the shared shaping of a
 * {@see MediaInfoRecord} into the mediainfo endpoint response array.
 *
 * The behavior pinned here is label composition (language name, then commercial or
 * format, then channels, then title, all trimmed), the `needs_transcode` roll-up from
 * an incompatible audio codec, the `is_default`/`index` fallbacks, the text-track
 * label precedence (language, then title, then format, then "Track N") with bitmap
 * detection, and the top-level `video_codec`/`duration_seconds` derivation.
 *
 * {@see LanguageUtils} is mocked so the ISO2 to name lookup is deterministic.
 * {@see MediaFormatClassifier} is stateless and built real, so codec classification is
 * exercised for real.
 */
#[AllowMockObjectsWithoutExpectations]
final class MediaInfoResponsePresenterTest extends TestCase
{
    private LanguageUtils&MockObject $langUtils;
    private MediaInfoResponsePresenter $presenter;

    protected function setUp(): void
    {
        $this->langUtils = $this->createMock(LanguageUtils::class);
        $this->presenter = new MediaInfoResponsePresenter($this->langUtils, new MediaFormatClassifier());
    }

    /**
     * Pulls one row out of a collection in the response, asserting the shape so the
     * subsequent offset reads are on a typed array rather than `mixed`.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function trackAt(array $result, string $collection, int $index): array
    {
        $rows = $result[$collection];
        self::assertIsArray($rows);
        $row = $rows[$index];
        self::assertIsArray($row);

        /** @var array<string, mixed> $row */
        return $row;
    }

    public function testEmptyRecordProducesEmptyCollectionsAndNoTranscode(): void
    {
        $result = $this->presenter->build(new MediaInfoRecord());

        self::assertFalse($result['needs_transcode']);
        self::assertSame([], $result['audio_tracks']);
        self::assertSame([], $result['text_tracks']);
        self::assertNull($result['video_codec']);
        self::assertNull($result['duration_seconds']);
    }

    public function testAudioLabelComposesLanguageCommercialChannelsAndTitle(): void
    {
        $this->langUtils->expects(self::atLeastOnce())->method('getNameFromIso2')->with('en')->willReturn('English');

        $record = new MediaInfoRecord(audioTracks: [
            new MediaInfoAudio(
                streamKindOrder: 3,
                format: 'AAC',
                formatCommercialIfAny: 'Dolby Digital',
                channels: 6,
                title: 'Commentary',
                language: 'eng',
                languageNormalized: 'en',
                default: false,
            ),
        ]);

        $track = $this->trackAt($this->presenter->build($record), 'audio_tracks', 0);

        // Commercial name is preferred over the raw format; language name prefixes it;
        // channels and title are appended in that order.
        self::assertSame('English — Dolby Digital (6ch) [Commentary]', $track['label']);
        self::assertSame(3, $track['index']);          // streamKindOrder wins over the loop idx
        self::assertSame('AAC', $track['format']);
        self::assertSame('en', $track['language']);
        self::assertSame(6, $track['channels']);
        self::assertFalse($track['is_default']);
        self::assertFalse($track['needs_transcode']); // AAC is browser-compatible
    }

    public function testAudioFallsBackToUppercasedLanguageAndFormatWhenNoNameOrCommercial(): void
    {
        // Unknown ISO2: getNameFromIso2 returns null, then strtoupper($lang) fallback.
        $this->langUtils->method('getNameFromIso2')->willReturn(null);

        $record = new MediaInfoRecord(audioTracks: [
            new MediaInfoAudio(format: 'DTS', channels: null, language: 'xx'),
        ]);

        $track = $this->trackAt($this->presenter->build($record), 'audio_tracks', 0);

        // No commercial: raw format. Null channels: no "(…ch)". Empty title: no "[…]".
        self::assertSame('XX — DTS', $track['label']);
        self::assertNull($track['channels']);
        self::assertTrue($track['needs_transcode']);   // DTS requires transcoding
        self::assertSame(0, $track['index']);          // no streamKindOrder, so loop idx 0
        self::assertTrue($track['is_default']);         // default null and idx 0, so true
    }

    public function testNeedsTranscodeRollsUpFromAnySingleIncompatibleTrack(): void
    {
        $this->langUtils->method('getNameFromIso2')->willReturn(null);

        $record = new MediaInfoRecord(audioTracks: [
            new MediaInfoAudio(format: 'AAC'),   // compatible
            new MediaInfoAudio(format: 'TrueHD'), // incompatible, flips the roll-up
        ]);

        $result = $this->presenter->build($record);

        self::assertTrue($result['needs_transcode']);
        self::assertFalse($this->trackAt($result, 'audio_tracks', 0)['needs_transcode']);
        self::assertTrue($this->trackAt($result, 'audio_tracks', 1)['needs_transcode']);
    }

    public function testCompatibleAudioDoesNotSetTheTopLevelTranscodeFlag(): void
    {
        $result = $this->presenter->build(new MediaInfoRecord(audioTracks: [new MediaInfoAudio(format: 'AAC')]));

        self::assertFalse($result['needs_transcode']);
    }

    public function testSubtitleRawLanguageAndExplicitDefaultFlagArePreserved(): void
    {
        $this->langUtils->method('getNameFromIso2')->willReturn(null);
        $result = $this->presenter->build(new MediaInfoRecord(textTracks: [new MediaInfoText(format: 'SRT', language: 'xx', default: true)]));
        $track = $this->trackAt($result, 'text_tracks', 0);

        self::assertSame('xx', $track['language']);
        self::assertSame('XX', $track['label']);
        self::assertTrue($track['is_default']);
    }

    public function testSecondTrackIsNotDefaultByPositionFallback(): void
    {
        $this->langUtils->method('getNameFromIso2')->willReturn(null);

        $record = new MediaInfoRecord(audioTracks: [
            new MediaInfoAudio(format: 'AAC'),
            new MediaInfoAudio(format: 'AAC'),
        ]);

        $result = $this->presenter->build($record);

        self::assertTrue($this->trackAt($result, 'audio_tracks', 0)['is_default']);   // idx 0
        self::assertFalse($this->trackAt($result, 'audio_tracks', 1)['is_default']);  // idx 1, position fallback is false
    }

    public function testVideoCodecComesFromTheFirstVideoTrack(): void
    {
        $record = new MediaInfoRecord(videoTracks: [
            new MediaInfoVideo(format: 'HEVC'),
            new MediaInfoVideo(format: 'AVC'),
        ]);

        self::assertSame('HEVC', $this->presenter->build($record)['video_codec']);
    }

    /**
     * The probe type travels with the codec, built from the same first video track.
     *
     * The client cannot ask `MediaSource.isTypeSupported()` anything useful with a
     * mediainfo format name like "HEVC". It needs an RFC 6381 type, and it needs the
     * profile the file's bit depth implies. Getting that wrong is not cosmetic: an
     * 8-bit probe over a 10-bit library answers "supported" on machines that cannot
     * play a single file in it.
     */
    public function testTheVideoProbeMimeTypeCarriesTheProfileTheBitDepthImplies(): void
    {
        $tenBit = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC', formatProfile: 'Main 10', bitDepth: 10)]);
        self::assertSame('video/mp4; codecs="hvc1.2.4.L120.B0"', $this->presenter->build($tenBit)['video_mime']);

        $eightBit = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'AVC', formatProfile: 'High', bitDepth: 8)]);
        self::assertSame('video/mp4; codecs="avc1.640028"', $this->presenter->build($eightBit)['video_mime']);
    }

    /** No video track, or a format nothing can identify, means no probe type to offer. */
    public function testTheVideoProbeMimeTypeIsNullWhenThereIsNothingWorthAsking(): void
    {
        self::assertNull($this->presenter->build(new MediaInfoRecord())['video_mime']);
        // A raw container codec ID that reached the format column. What is inside is
        // unknown, so the client is told nothing and changes nothing.
        self::assertNull(
            $this->presenter->build(new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'V_QUICKTIME')]))['video_mime'],
        );
    }

    /**
     * A codec no browser can decode still travels, precisely so the probe answers "no".
     *
     * Nulling these would read as no opinion at the client, the file would be
     * stream-copied, and an old DivX or MPEG-2 rip would fail with the same shaka error
     * the probe exists to prevent, on files that now have a working H.264 fallback.
     */
    public function testACodecNoBrowserDecodesStillGetsAProbeType(): void
    {
        $divx = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'MPEG-4 Visual')]);
        self::assertSame('video/mp4; codecs="mp4v.20.9"', $this->presenter->build($divx)['video_mime']);
    }

    public function testDurationComesFromGeneral(): void
    {
        $withGeneral = new MediaInfoRecord(general: new MediaInfoGeneral(duration: 1234.5));
        self::assertSame(1234.5, $this->presenter->build($withGeneral)['duration_seconds']);

        // No general: null (guarded).
        self::assertNull($this->presenter->build(new MediaInfoRecord())['duration_seconds']);
    }

    public function testTextLabelPrefersLanguageNameAndAppendsForced(): void
    {
        $this->langUtils->expects(self::atLeastOnce())->method('getNameFromIso2')->with('fr')->willReturn('French');

        $record = new MediaInfoRecord(textTracks: [
            new MediaInfoText(streamKindOrder: 5, format: 'SRT', title: 'ignored', language: 'fre', languageNormalized: 'fr', forced: true),
        ]);

        $track = $this->trackAt($this->presenter->build($record), 'text_tracks', 0);

        self::assertSame('French [Forced]', $track['label']);
        self::assertSame(5, $track['index']);
        self::assertSame('fr', $track['language']);
        self::assertTrue($track['forced']);
        self::assertFalse($track['is_bitmap']); // SRT is a text subtitle format
    }

    public function testPreviewTrackFormatsFollowFriendlyLabelSetting(): void
    {
        $this->langUtils->expects(self::atLeastOnce())->method('getNameFromIso2')->with('en')->willReturn('English');
        $record = new MediaInfoRecord(
            audioTracks: [new MediaInfoAudio(format: 'MLP FBA', languageNormalized: 'en')],
            textTracks: [new MediaInfoText(format: 'UTF-8', title: 'English', languageNormalized: 'en')],
        );

        $raw = $this->presenter->build($record, false);
        $friendly = $this->presenter->build($record, true);

        self::assertSame('MLP FBA', $this->trackAt($raw, 'audio_tracks', 0)['display_format']);
        self::assertSame('TrueHD', $this->trackAt($friendly, 'audio_tracks', 0)['display_format']);
        self::assertSame('UTF-8', $this->trackAt($raw, 'text_tracks', 0)['display_format']);
        self::assertSame('SRT', $this->trackAt($friendly, 'text_tracks', 0)['display_format']);
        self::assertSame('English', $this->trackAt($friendly, 'text_tracks', 0)['language_name']);
        self::assertSame('English', $this->trackAt($friendly, 'text_tracks', 0)['title']);
    }

    public function testTrackFallbackLabelsUseTheDisplayFormat(): void
    {
        $record = new MediaInfoRecord(
            audioTracks: [new MediaInfoAudio(format: 'MPEG Audio', formatProfile: 'Layer 3')],
            textTracks: [new MediaInfoText(format: 'UTF-8')],
        );

        $friendly = $this->presenter->build($record, true);
        self::assertSame('MP3', $this->trackAt($friendly, 'audio_tracks', 0)['label']);
        self::assertSame('SRT', $this->trackAt($friendly, 'text_tracks', 0)['label']);
        self::assertSame('MPEG Audio', $this->trackAt($friendly, 'audio_tracks', 0)['format']);
        self::assertSame('UTF-8', $this->trackAt($friendly, 'text_tracks', 0)['format']);

        $raw = $this->presenter->build($record, false);
        self::assertSame('MPEG Audio', $this->trackAt($raw, 'audio_tracks', 0)['label']);
        self::assertSame('UTF-8', $this->trackAt($raw, 'text_tracks', 0)['label']);
    }

    public function testTextLabelFallsBackToTitleAndClearsIt(): void
    {
        // No language: the title becomes the label and is then cleared from the row.
        $this->langUtils->method('getNameFromIso2')->willReturn(null);

        $record = new MediaInfoRecord(textTracks: [
            new MediaInfoText(format: 'SRT', title: 'Director Notes'),
        ]);

        $track = $this->trackAt($this->presenter->build($record), 'text_tracks', 0);

        self::assertSame('Director Notes', $track['label']);
        self::assertSame('', $track['title'], 'The title is consumed into the label and blanked.');
    }

    public function testTextLabelFallsBackToTrackNumberWhenNoLanguageTitleOrFormat(): void
    {
        $this->langUtils->method('getNameFromIso2')->willReturn(null);

        $record = new MediaInfoRecord(textTracks: [
            new MediaInfoText(format: ''),   // idx 0, so "Track 1"
        ]);

        $track = $this->trackAt($this->presenter->build($record), 'text_tracks', 0);

        self::assertSame('Track 1', $track['label']);
        self::assertFalse($track['is_bitmap'], 'An empty format is not treated as bitmap.');
    }

    public function testBitmapSubtitleIsFlaggedWhenFormatIsNotTextBased(): void
    {
        $this->langUtils->method('getNameFromIso2')->willReturn(null);

        $record = new MediaInfoRecord(textTracks: [
            new MediaInfoText(format: 'PGS', language: 'en'),
        ]);

        self::assertTrue($this->trackAt($this->presenter->build($record), 'text_tracks', 0)['is_bitmap']);
    }

    // Audio fidelity, container and music tags.
    //
    // The audio preview player prints these. Anything the source did not report
    // has to arrive as null so the client can omit the pill rather than render
    // "0 kHz".

    public function testAudioTrackCarriesTheFidelityFigures(): void
    {
        $this->langUtils->method('getNameFromIso2')->willReturn(null);

        $record = new MediaInfoRecord(audioTracks: [
            new MediaInfoAudio(
                format: 'FLAC',
                bitRateMode: 'VBR',
                bitRate: 1_058_000,
                channels: 2,
                samplingRate: 44_100,
                bitDepth: 24,
            ),
        ]);

        $track = $this->trackAt($this->presenter->build($record), 'audio_tracks', 0);

        self::assertSame(44_100, $track['sampling_rate']);
        self::assertSame(24, $track['bit_depth']);
        self::assertSame(1_058_000, $track['bit_rate']);
        self::assertSame('VBR', $track['bit_rate_mode']);
    }

    public function testUnreportedFidelityFiguresStayNull(): void
    {
        $this->langUtils->method('getNameFromIso2')->willReturn(null);

        $record = new MediaInfoRecord(audioTracks: [new MediaInfoAudio(format: 'MPEG Audio')]);

        $track = $this->trackAt($this->presenter->build($record), 'audio_tracks', 0);

        self::assertNull($track['sampling_rate']);
        self::assertNull($track['bit_depth']);
        self::assertNull($track['bit_rate']);
        self::assertNull($track['bit_rate_mode']);
    }

    public function testContainerBlockCarriesFormatSizeAndBitRate(): void
    {
        $record = new MediaInfoRecord(general: new MediaInfoGeneral(
            format: 'FLAC',
            fileSize: 41_235_968,
            overallBitRate: 1_101_000,
            title: 'Remastered',
        ));

        $container = $this->presenter->build($record)['container'];

        self::assertIsArray($container);
        self::assertSame('FLAC', $container['format']);
        self::assertSame(41_235_968, $container['file_size']);
        self::assertSame(1_101_000, $container['overall_bit_rate']);
        self::assertSame('Remastered', $container['title']);
    }

    public function testContainerIsNullWithoutAGeneralTrack(): void
    {
        self::assertNull($this->presenter->build(new MediaInfoRecord())['container']);
    }

    public function testMusicBlockFlattensTheTagsThePlayerHeaderShows(): void
    {
        $record = new MediaInfoRecord(music: new MediaInfoMusic(
            album: 'Kind of Blue',
            albumPerformer: 'Miles Davis',
            trackTitle: 'So What',
            trackPosition: 1,
            trackPositionTotal: 5,
            performer: 'Miles Davis Sextet',
            genre: 'Jazz',
            originalYear: 1959,
        ));

        $music = $this->presenter->build($record)['music'];

        self::assertIsArray($music);
        self::assertSame('So What', $music['title']);
        self::assertSame('Miles Davis Sextet', $music['artist']);
        self::assertSame('Miles Davis', $music['album_artist']);
        self::assertSame('Kind of Blue', $music['album']);
        self::assertSame('Jazz', $music['genre']);
        self::assertSame(1959, $music['year']);
        self::assertSame(1, $music['track_number']);
        self::assertSame(5, $music['track_total']);
    }

    public function testMusicIsNullWhenTheFileCarriesNoTagRow(): void
    {
        self::assertNull($this->presenter->build(new MediaInfoRecord())['music']);
    }

    /**
     * mediainfo writes a `music` row for a file whose only "tag" is a stray
     * cover image. Presenting that as tagged would print an empty header, so an
     * all-empty row has to collapse back to null.
     */
    public function testMusicRowWithNothingWorthShowingCollapsesToNull(): void
    {
        $record = new MediaInfoRecord(music: new MediaInfoMusic(
            album: '   ',
            trackTitle: '',
            cover: 1,
            coverMime: 'image/jpeg',
        ));

        self::assertNull($this->presenter->build($record)['music']);
    }

    /**
     * @return array<string, array{0: MediaInfoMusic, 1: int|null}>
     */
    public static function yearSources(): array
    {
        return [
            'explicit original year' => [new MediaInfoMusic(originalYear: 1971), 1971],
            'bare recorded year'     => [new MediaInfoMusic(recordedDate: '1994'), 1994],
            'ISO recorded date'      => [new MediaInfoMusic(recordedDate: '1994-05-31'), 1994],
            'UTC-prefixed date'      => [new MediaInfoMusic(recordedDate: 'UTC 1994-05-31 00:00:00'), 1994],
            'released date only'     => [new MediaInfoMusic(originalReleasedDate: '2003-11-04'), 2003],
            'original year wins'     => [new MediaInfoMusic(recordedDate: '1994', originalYear: 1971), 1971],
            'nothing datelike'       => [new MediaInfoMusic(recordedDate: 'unknown', album: 'X'), null],
        ];
    }

    #[DataProvider('yearSources')]
    public function testYearIsResolvedFromWhicheverDateFieldTheTaggerFilled(MediaInfoMusic $music, ?int $expected): void
    {
        $block = $this->presenter->build(new MediaInfoRecord(music: $music))['music'];

        self::assertIsArray($block);
        self::assertSame($expected, $block['year']);
    }
}
