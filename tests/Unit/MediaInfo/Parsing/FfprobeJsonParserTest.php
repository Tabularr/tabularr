<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Parsing;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Parsing\FfprobeJsonParser;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Drives the ffprobe parser with real captured ffprobe output, not hand-written
 * arrays.
 *
 * That is deliberate and it is the whole value of this test. The failure mode this
 * mapping invites is a fixture written to the spelling the code already expects. The
 * exact trap {@see MusicTagDialectCoverageTest} exists for, where four MusicBrainz
 * columns were structurally unreachable for months behind tests that passed. Every
 * fixture under `tests/Fixtures/Ffprobe/` came out of the real binary against a real file
 * from the reference library, so a wrong assumption about ffprobe's vocabulary fails here
 * rather than in production.
 *
 * The files, and why each is in the set:
 *  - `mp3-big-id3-tag`      the actual defect: a 27.8 MB MP3 with a 17.8 MB ID3v2 tag
 *                           that mediainfo returns nothing for.
 *  - `mp3-picard-tagged`    a healthy Picard-tagged MP3, for the full tag dialect.
 *  - `mkv-dual-audio-subs`  two audio tracks, two PGS subtitle tracks, chapters,
 *                           Matroska statistics tags.
 *  - `mkv-hdr10`            HDR10, 8-bit-vs-10-bit, ASS subtitles.
 *  - `jpeg-artwork`         the artwork trap.
 *  - `non-media-refused`    what ffprobe emits for a `.txt`.
 */
final class FfprobeJsonParserTest extends TestCase
{
    private const string FIXTURE_DIR = __DIR__ . '/../../../Fixtures/Ffprobe/';

    private function parse(string $fixture, int $mediaFileId = 7): MediaInfoRecord
    {
        $raw = file_get_contents(self::FIXTURE_DIR . $fixture . '.json');
        self::assertIsString($raw, 'Missing fixture: ' . $fixture);
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        $json = [];
        foreach ($decoded as $key => $value) {
            self::assertIsString($key);
            $json[$key] = $value;
        }

        $parser = new FfprobeJsonParser(
            self::createStub(LoggerInterface::class),
            new LanguageUtils(),
            new MusicTagNormalizer(),
        );

        return $parser->parse($json, $mediaFileId, 111, 222);
    }

    /** The General track, asserted present. Every caller here needs it non-null. */
    private function general(string $fixture): MediaInfoGeneral
    {
        $general = $this->parse($fixture)->general;
        self::assertInstanceOf(MediaInfoGeneral::class, $general);

        return $general;
    }

    // ---------------------------------------------------------------- the defect itself

    public function testRecoversTheMp3MediaInfoCannotRead(): void
    {
        $record = $this->parse('mp3-big-id3-tag');
        $general = $record->general;

        self::assertFalse($record->describesNoContent(), 'This file is the whole point of the fallback.');
        self::assertNotNull($general);
        // mediainfo returns none of these four for this file.
        self::assertSame('MPEG Audio', $general->format);
        self::assertSame(250.3, $general->duration);
        self::assertSame(27811732, $general->fileSize);
        self::assertSame(888908, $general->overallBitRate);

        self::assertCount(1, $record->audioTracks);
        $audio = $record->audioTracks[0];
        self::assertSame('MPEG Audio', $audio->format);
        self::assertSame(2, $audio->channels);
        self::assertSame(44100, $audio->samplingRate);
        self::assertSame(320000, $audio->bitRate);
    }

    public function testRecoversTheMusicTagsThatCostTwentySixAlbumsTheirMetadata(): void
    {
        $music = $this->parse('mp3-big-id3-tag')->music;

        self::assertNotNull($music);
        self::assertSame('Porch Sessions', $music->album);
        self::assertSame("When I'm Away", $music->trackTitle);
        self::assertSame('Lantern Yard', $music->performer);
        self::assertSame('Lantern Yard', $music->albumPerformer);
        // MusicBrainz ids arrive in ffprobe's spaces dialect ("MusicBrainz Album Id").
        self::assertSame('f11fc8de-3eb4-49c8-8f8d-e0e973e1d036', $music->musicbrainzReleaseId);
        self::assertSame('2e7abed5-658e-430d-8569-80bb0977e471', $music->musicbrainzArtistId);
        self::assertSame('f99e6ae5-c3c7-4558-bad3-67d4ab3e1d35', $music->musicbrainzReleaseGroupId);
        self::assertSame('9fddb5fe-f121-4709-8c1d-5c6a1f99f50d', $music->musicbrainzTrackId);
    }

    /**
     *  ffprobe's `track` tag is `"1/6"`. A POSITION. mediainfo's `Track` field is the
     * track NAME, which is why `MusicTagNormalizer::SINGLE_FIELDS['track_title']` lists
     * `'track'` as a source. Fed through unrenamed, this file would get `"1/6"` written
     * into `track_title` the moment its `title` tag went missing. A wrong value that
     * looks entirely plausible in the UI.
     */
    public function testCombinedTrackTagBecomesAPositionAndNeverATitle(): void
    {
        $music = $this->parse('mp3-big-id3-tag')->music;

        self::assertNotNull($music);
        self::assertSame(1, $music->trackPosition);
        self::assertSame(6, $music->trackPositionTotal);
        self::assertSame(1, $music->partPosition);
        self::assertSame(1, $music->partPositionTotal);
        self::assertStringNotContainsString('/', (string) $music->trackTitle);
    }

    /**
     * The ID3 frames ffmpeg passes through as raw four-character IDs. mediainfo cooks
     * them; without the alias table these columns are silently NULL on every recovered
     * file, and their fill rates across the library are 67 %, 94 %, 93 % and 94 %.
     */
    public function testRawId3FrameIdsReachTheirColumns(): void
    {
        $music = $this->parse('mp3-picard-tagged')->music;

        self::assertNotNull($music);
        self::assertSame('ZZ0AB9100002', $music->isrc, 'TSRC');
        self::assertSame('1991-11-12', $music->originalReleasedDate, 'TDOR');
        self::assertSame(1991, $music->originalYear, 'TDOR year');
        self::assertSame('CD', $music->media, 'TMED');
        self::assertSame('Northbound', $music->albumPerformerSort, 'TSO2');
        self::assertSame('Alex Rivera', $music->lyricist, 'TEXT');
        self::assertSame('Example Records', $music->label, 'publisher');
    }

    /**
     * Not a limitation of this parser but of both probers: Picard writes the recording
     * MBID into ID3's UFID frame, and neither ffprobe nor mediainfo surfaces UFID at all
     * (verified 2026-08-14 with a mutagen-built fixture carrying one). Asserted so that
     * a future reader finds the answer here instead of re-testing it.
     */
    public function testRecordingIdStaysNullBecauseNeitherProberCanSeeUfid(): void
    {
        self::assertNull($this->parse('mp3-picard-tagged')->music?->musicbrainzRecordingId);
    }

    public function testCoverArtFieldsComeFromTheAttachedPictureStream(): void
    {
        $music = $this->parse('mp3-big-id3-tag')->music;

        self::assertNotNull($music);
        self::assertSame(1, $music->cover);
        self::assertSame('Cover (front)', $music->coverType);
        self::assertSame('image/jpeg', $music->coverMime);
    }

    // ---------------------------------------------------------------- the artwork trap

    /**
     *  ffprobe reports embedded cover art as `codec_type: "video"`. Counted as video,
     * every recovered music file would gain a phantom video track, and every one of the
     * library's 20,000 standalone JPEGs would lose the `image_count` that keeps it out of
     * the re-probe queue.
     */
    public function testEmbeddedCoverArtIsAnImageAndNotAVideoTrack(): void
    {
        $general = $this->general('mp3-big-id3-tag');

        self::assertSame([], $this->parse('mp3-big-id3-tag')->videoTracks);
        self::assertSame(0, $general->videoCount);
        self::assertSame(1, $general->imageCount);
    }

    public function testStandaloneJpegIsAnImageWithMediaInfosFormatName(): void
    {
        $record = $this->parse('jpeg-artwork');
        $general = $this->general('jpeg-artwork');

        self::assertSame([], $record->videoTracks);
        self::assertSame(1, $general->imageCount);
        self::assertSame(0, $general->videoCount);
        // `jpeg_pipe` is the demuxer, not a format anyone filters on.
        self::assertSame('JPEG', $general->format);
        self::assertSame('jpg', $general->fileExtension);
        // Artwork has no duration and no streams, and must still not read as an empty probe.
        self::assertFalse($record->describesNoContent());
    }

    // ---------------------------------------------------------------- containers/streams

    public function testMkvStreamsMapWithMediaInfoVocabularyAndPerKindOrdering(): void
    {
        $record = $this->parse('mkv-dual-audio-subs');
        $general = $this->general('mkv-dual-audio-subs');

        self::assertSame('Matroska', $general->format);
        self::assertSame(83.764, $general->duration);
        self::assertSame(1, $general->videoCount);
        self::assertSame(2, $general->audioCount);
        self::assertSame(2, $general->textCount);
        // Chapters are the only source for menu_count.
        self::assertSame(1, $general->menuCount);
        self::assertSame(0, $general->imageCount);

        self::assertSame('HEVC', $record->videoTracks[0]->format);
        self::assertSame(['AAC', 'AAC'], array_map(static fn($a) => $a->format, $record->audioTracks));
        self::assertSame(['PGS', 'PGS'], array_map(static fn($t) => $t->format, $record->textTracks));
        // stream_kind_order is per kind, while stream_order is the container index.
        self::assertSame([0, 1], array_map(static fn($a) => $a->streamKindOrder, $record->audioTracks));
        self::assertSame([1, 2], array_map(static fn($a) => $a->streamOrder, $record->audioTracks));
    }

    public function testVideoGeometryProfileAndLevelAreConvertedToMediaInfoSpelling(): void
    {
        $video = $this->parse('mkv-dual-audio-subs')->videoTracks[0];

        self::assertSame(1920, $video->width);
        self::assertSame(1080, $video->height);
        self::assertSame('Main 10', $video->formatProfile);
        // ffprobe reports level 186; mediainfo writes "6.2" (186/30), and writes "5" not "5.0".
        self::assertSame('6.2', $video->formatLevel);
        self::assertSame(23.976, $video->frameRate);
        self::assertSame(24000, $video->frameRateNum);
        self::assertSame(1001, $video->frameRateDen);
        // "16:9" as mediainfo's decimal.
        self::assertSame(1.778, $video->displayAspectRatio);
        // From pix_fmt (yuv420p10le); ffprobe omits bits_per_raw_sample for HEVC in MKV.
        self::assertSame(10, $video->bitDepth);
    }

    public function testEightBitPixelFormatYieldsEightBitDepth(): void
    {
        // yuv420p carries no depth suffix, which IS the definition of 8-bit planar.
        self::assertSame(8, $this->parse('mkv-hdr10')->videoTracks[0]->bitDepth);
    }

    /**
     * ffprobe omits per-stream `duration` for Matroska; the value is in the `DURATION`
     * statistics tag as `"00:01:23.750708333"`. Without that second reading every
     * recovered MKV track loses a 100 %-filled column.
     */
    public function testMatroskaStatisticsTagsSupplyDurationBitrateAndSize(): void
    {
        $video = $this->parse('mkv-dual-audio-subs')->videoTracks[0];

        self::assertEqualsWithDelta(83.75, $video->duration ?? 0.0, 0.01);
        self::assertSame(589232, $video->bitRate);
        self::assertSame(2008, $video->frameCount);
        self::assertSame(6168532, $video->streamSize);
    }

    public function testTrackLanguagesAreStoredRawAndNormalized(): void
    {
        $audio = $this->parse('mkv-dual-audio-subs')->audioTracks;

        self::assertSame(['eng', 'jpn'], array_map(static fn($a) => $a->language, $audio));
        self::assertSame(['EN', 'JA'], array_map(static fn($a) => $a->languageNormalized, $audio));
        self::assertSame(['English', 'Japanese'], array_map(static fn($a) => $a->title, $audio));
        self::assertSame([true, false], array_map(static fn($a) => $a->default, $audio));
    }

    public function testSubtitleDispositionFlagsSurvive(): void
    {
        $text = $this->parse('mkv-dual-audio-subs')->textTracks;

        self::assertSame([true, false], array_map(static fn($t) => $t->forced, $text));
        self::assertSame([false, true], array_map(static fn($t) => $t->default, $text));
        self::assertSame(['Signs', 'Dialogue'], array_map(static fn($t) => $t->title, $text));
    }

    public function testAssSubtitlesKeepTheirOwnFormatName(): void
    {
        self::assertSame('ASS', $this->parse('mkv-hdr10')->textTracks[0]->format);
    }

    // ---------------------------------------------------------------- provenance & refusal

    public function testProvenanceRecordsFfprobeRatherThanAMediaInfoVersion(): void
    {
        $version = $this->general('mkv-hdr10')->mediainfoVersion;

        self::assertNotNull($version);
        self::assertStringStartsWith('ffprobe ', $version);
        // Windows builds report a 49-character git description; the column holds "23.11"
        // for mediainfo rows, so it stays bounded.
        self::assertLessThanOrEqual(64, strlen($version));
    }

    public function testAFileFfprobeRefusesParsesToNothingAtAll(): void
    {
        $record = $this->parse('non-media-refused');

        // ffprobe still emits its own version block, so "empty output" is not the test.
        // The absence of a format section is.
        self::assertTrue($record->describesNoContent());
        self::assertNull($record->general);
    }

    // ---------------------------------------------------------------- no fabrication

    /**
     * The columns ffprobe genuinely cannot supply must stay NULL. Every one of these is
     * between 97 % and 100 % filled by mediainfo, which is exactly what makes inventing a
     * plausible value tempting, and exactly why a wrong value here would be believed.
     *
     * @return iterable<string, array{string}>
     */
    public static function unmappableVideoColumns(): iterable
    {
        foreach ([
            'codecId',                 // V_MPEGH/ISO/HEVC. The Matroska CodecID
            'uniqueId',
            'formatTier',              // HEVC general_tier_flag
            'frameRateMode',           // CFR/VFR
            'delaySource',
            'encodedLibrary',          // the x265 settings family: mediainfo reads SEI/VUI
            'encodedLibraryName',
            'encodedLibraryVersion',
            'encodedLibrarySettings',
            'colourRangeSource',       // "Container / Stream" is a mediainfo concept
            'colourPrimariesSource',
        ] as $property) {
            yield $property => [$property];
        }
    }

    #[DataProvider('unmappableVideoColumns')]
    public function testColumnsWithNoFfprobeSourceAreLeftNull(string $property): void
    {
        $video = $this->parse('mkv-dual-audio-subs')->videoTracks[0];

        self::assertNull($video->{$property}, $property . ' has no ffprobe source and must not be invented.');
    }

    public function testAudioColumnsWithNoFfprobeSourceAreLeftNull(): void
    {
        $audio = $this->parse('mkv-dual-audio-subs')->audioTracks[0];

        self::assertNull($audio->channelPositions, 'ffprobe has no "Front: L C R" equivalent.');
        self::assertNull($audio->samplesPerFrame);
        self::assertNull($audio->bitRateMode);
        self::assertNull($audio->codecId);
        self::assertNull($audio->formatSettingsMode, '"Joint stereo" is not exposed.');
    }

    /**
     * `misc` is mediainfo's popularity radar for fields not yet routed to columns.
     * Filling it with ffprobe-shaped keys would corrupt those counts, and it has to stay
     * free for the "no prober could read this" marker.
     */
    public function testGeneralMiscIsLeftEmptyForFfprobeRows(): void
    {
        self::assertSame([], $this->general('mp3-picard-tagged')->misc);
    }

    public function testAcousticFingerprintIsStrippedFromExtra(): void
    {
        $extra = $this->general('mp3-picard-tagged')->extra;

        self::assertNotSame([], $extra, 'The tag dump should still be there.');
        foreach (array_keys($extra) as $key) {
            self::assertStringNotContainsStringIgnoringCase('fingerprint', $key);
        }
    }
}
