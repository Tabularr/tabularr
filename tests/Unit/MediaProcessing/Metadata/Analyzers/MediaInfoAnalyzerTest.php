<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Metadata\Analyzers;

use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaProcessing\Metadata\Analyzers\MediaInfoAnalyzer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Covers typed MediaInfo analysis without filesystem or database dependencies. */
final class MediaInfoAnalyzerTest extends TestCase
{
    use \Tests\Support\Logging\AssertsNormalLogs;

    private MediaInfoAnalyzer $analyzer;

    protected function setUp(): void
    {
        $this->analyzer = new MediaInfoAnalyzer();
    }

    public function testPresenceStreamabilityAndFrameCount(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(frameCount: 100, isStreamable: true),
            videoTracks: [new MediaInfoVideo()],
            audioTracks: [new MediaInfoAudio()],
        );

        self::assertTrue($this->analyzer->hasAudioVideo($record)->getValue());
        self::assertTrue($this->analyzer->hasFrameCount($record)->getValue());
        self::assertTrue($this->analyzer->isStreamable($record)->getValue());
    }

    public function testStreamSizePreservesCompressedPgsMultiplier(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(streamSize: 100),
            videoTracks: [new MediaInfoVideo(streamSize: 700)],
            audioTracks: [new MediaInfoAudio(streamSize: 100)],
            textTracks: [new MediaInfoText(codecId: 'S_HDMV/PGS', streamSize: 200, misc: ['MuxingMode' => 'zlib'])],
        );

        self::assertTrue($this->analyzer->isValidStreamSize($record, 1000, 0.01)->getValue());
    }

    public function testVideoFormatAndResolution(): void
    {
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: 'HEVC', width: 1920, height: 1080)]);

        self::assertSame('hevc', $this->analyzer->getVideoFormat($record));
        self::assertSame('1080p', $this->analyzer->getVideoResolution($record));
    }

    public function testAudioLanguagesAreNormalizedUniqueAndOrdered(): void
    {
        $english = new MediaInfoAudio(language: 'en-US', languageNormalized: 'EN');
        $record = new MediaInfoRecord(audioTracks: [
            $english,
            new MediaInfoAudio(language: 'eng', languageNormalized: 'EN'),
            new MediaInfoAudio(language: 'jpn', languageNormalized: 'JA'),
        ]);

        self::assertSame('EN', $this->analyzer->getLanguageFromTrack($english));
        self::assertSame(['EN', 'JA'], $this->analyzer->getAudioLanguages($record));
    }

    // Each verdict, both ways

    // Every method here answers a yes/no that decides whether a task rewrites the file.
    // The tests above assert only the "yes" side of each, so nothing said a NO is
    // reachable. An analyzer that always answers true remuxes the whole library.

    /**
     * hasAudioVideo() is an AND of three independent facts; each missing one on its own
     * has to produce a false.
     *
     * @return iterable<string, array{MediaInfoRecord}>
     */
    public static function recordsThatAreNotBothAudioAndVideo(): iterable
    {
        yield 'no general section' => [new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo()],
            audioTracks: [new MediaInfoAudio()],
        )];
        yield 'no video track' => [new MediaInfoRecord(
            general: new MediaInfoGeneral(),
            audioTracks: [new MediaInfoAudio()],
        )];
        yield 'no audio track' => [new MediaInfoRecord(
            general: new MediaInfoGeneral(),
            videoTracks: [new MediaInfoVideo()],
        )];
    }

    #[DataProvider('recordsThatAreNotBothAudioAndVideo')]
    public function testEachMissingPieceOnItsOwnMakesTheRecordNotAudioVideo(MediaInfoRecord $record): void
    {
        self::assertFalse($this->analyzer->hasAudioVideo($record)->getValue());
    }

    /**
     * @return iterable<string, array{MediaInfoRecord}>
     */
    public static function recordsThatAreNotStreamable(): iterable
    {
        yield 'no video track' => [new MediaInfoRecord(
            general: new MediaInfoGeneral(isStreamable: true),
            audioTracks: [new MediaInfoAudio()],
        )];
        yield 'no audio track' => [new MediaInfoRecord(
            general: new MediaInfoGeneral(isStreamable: true),
            videoTracks: [new MediaInfoVideo()],
        )];
        yield 'the flag says no' => [new MediaInfoRecord(
            general: new MediaInfoGeneral(isStreamable: false),
            videoTracks: [new MediaInfoVideo()],
            audioTracks: [new MediaInfoAudio()],
        )];
        yield 'the flag is absent' => [new MediaInfoRecord(
            general: new MediaInfoGeneral(),
            videoTracks: [new MediaInfoVideo()],
            audioTracks: [new MediaInfoAudio()],
        )];
        yield 'there is no general section to ask' => [new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo()],
            audioTracks: [new MediaInfoAudio()],
        )];
    }

    #[DataProvider('recordsThatAreNotStreamable')]
    public function testEachMissingPieceOnItsOwnMakesTheFileUnstreamable(MediaInfoRecord $record): void
    {
        self::assertFalse($this->analyzer->isStreamable($record)->getValue());
    }

    public function testAFileWithNoFrameCountReportsSo(): void
    {
        self::assertFalse($this->analyzer->hasFrameCount(new MediaInfoRecord(general: new MediaInfoGeneral()))->getValue());
        self::assertFalse($this->analyzer->hasFrameCount(new MediaInfoRecord())->getValue());
    }

    // isValidStreamSize: the arithmetic that decides a remux

    public function testAFileWhoseSizeIsUnknownIsAFailureNotAVerdict(): void
    {
        // 0 bytes means the stat failed; answering "invalid" would remux it, and
        // answering "valid" would skip a file nobody has looked at.
        $result = $this->analyzer->isValidStreamSize(
            new MediaInfoRecord(videoTracks: [new MediaInfoVideo(streamSize: 700)]),
            0,
            0.01,
        );

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isFileSystemFailure());
    }

    public function testAFileWithNoVideoStreamSizeIsSentToBeRemuxed(): void
    {
        $result = $this->analyzer->isValidStreamSize(
            new MediaInfoRecord(
                general: new MediaInfoGeneral(streamSize: 100),
                audioTracks: [new MediaInfoAudio(streamSize: 900)],
            ),
            1000,
            0.01,
        );

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue());
        $this->assertNormalResult($result, 'The video stream size is not recorded, so the file does not pass this check.');
    }

    public function testStreamSizesThatOverrunTheFileAreRejected(): void
    {
        // The tracks claim more bytes than the file holds. The header is stale, which
        // is exactly what RebuildTrackSizeMetadata exists to repair.
        $result = $this->analyzer->isValidStreamSize(
            new MediaInfoRecord(
                general: new MediaInfoGeneral(streamSize: 100),
                videoTracks: [new MediaInfoVideo(streamSize: 900)],
                audioTracks: [new MediaInfoAudio(streamSize: 200)],
            ),
            1000,
            0.01,
        );

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue());
        $this->assertNormalResult($result, 'The stream sizes add up to more than the file size allows, so the file does not pass this check.');
    }

    public function testStreamSizesThatFallShortOfTheFileAreRejectedToo(): void
    {
        $result = $this->analyzer->isValidStreamSize(
            new MediaInfoRecord(
                general: new MediaInfoGeneral(streamSize: 10),
                videoTracks: [new MediaInfoVideo(streamSize: 500)],
            ),
            1000,
            0.01,
        );

        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue());
        $this->assertNormalResult($result, 'The stream sizes add up to less than the file size requires, so the file does not pass this check.');
    }

    public function testTheToleranceIsAppliedToBothEndsOfTheRange(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(streamSize: 0),
            videoTracks: [new MediaInfoVideo(streamSize: 1000)],
        );

        // 10% either way: 900…1100 around a 1000-byte claim.
        self::assertTrue($this->analyzer->isValidStreamSize($record, 1000, 0.1)->getValue());
        self::assertTrue($this->analyzer->isValidStreamSize($record, 920, 0.1)->getValue());
        self::assertTrue($this->analyzer->isValidStreamSize($record, 1090, 0.1)->getValue());
        // …and outside it, in both directions.
        self::assertFalse($this->analyzer->isValidStreamSize($record, 880, 0.1)->getValue());
        self::assertFalse($this->analyzer->isValidStreamSize($record, 1120, 0.1)->getValue());
    }

    public function testEveryTrackKindContributesToTheTotal(): void
    {
        // Drop any one of the four and the sum falls outside a 1% tolerance.
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(streamSize: 100),
            videoTracks: [new MediaInfoVideo(streamSize: 600), new MediaInfoVideo(streamSize: 100)],
            audioTracks: [new MediaInfoAudio(streamSize: 100), new MediaInfoAudio(streamSize: 50)],
            textTracks: [new MediaInfoText(streamSize: 50)],
        );

        self::assertTrue($this->analyzer->isValidStreamSize($record, 1000, 0.01)->getValue());
    }

    public function testTheHalvingMultiplierAppliesOnlyToACompressedPgsTrack(): void
    {
        // The zlib multiplier is per-track and reset after each one. An uncompressed
        // PGS track behind a compressed one must count in full.
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(streamSize: 0),
            videoTracks: [new MediaInfoVideo(streamSize: 600)],
            textTracks: [
                new MediaInfoText(codecId: 'S_HDMV/PGS', streamSize: 400, misc: ['MuxingMode' => 'zlib']), // to 200
                new MediaInfoText(codecId: 'S_HDMV/PGS', streamSize: 200),                                 // to 200
            ],
        );

        self::assertTrue($this->analyzer->isValidStreamSize($record, 1000, 0.01)->getValue());
    }

    public function testAZlibTrackThatIsNotPgsIsNotHalved(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(streamSize: 0),
            videoTracks: [new MediaInfoVideo(streamSize: 600)],
            textTracks: [new MediaInfoText(codecId: 'S_TEXT/UTF8', streamSize: 400, misc: ['MuxingMode' => 'zlib'])],
        );

        self::assertTrue($this->analyzer->isValidStreamSize($record, 1000, 0.01)->getValue());
    }

    public function testAPgsTrackThatIsNotZlibIsNotHalvedEither(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(streamSize: 0),
            videoTracks: [new MediaInfoVideo(streamSize: 600)],
            textTracks: [new MediaInfoText(codecId: 'S_HDMV/PGS', streamSize: 400)],
        );

        self::assertTrue($this->analyzer->isValidStreamSize($record, 1000, 0.01)->getValue());
    }

    public function testATextTrackWithNoStreamSizeContributesNothing(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(streamSize: 0),
            videoTracks: [new MediaInfoVideo(streamSize: 1000)],
            textTracks: [new MediaInfoText(codecId: 'S_TEXT/UTF8')],
        );

        self::assertTrue($this->analyzer->isValidStreamSize($record, 1000, 0.01)->getValue());
    }

    // getVideoFormat

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function videoFormats(): iterable
    {
        yield 'hevc' => ['HEVC', 'hevc'];
        yield 'avc' => ['AVC', 'avc'];
        yield 'av1' => ['AV1', 'av1'];
        yield 'already lower case' => ['hevc', 'hevc'];
        yield 'a format nobody maps' => ['VP9', ''];
        yield 'no format reported' => [null, ''];
    }

    #[DataProvider('videoFormats')]
    public function testOnlyTheThreeKnownVideoFormatsAreNamed(?string $reported, string $expected): void
    {
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(format: $reported)]);

        self::assertSame($expected, $this->analyzer->getVideoFormat($record));
    }

    public function testAFileWithNoVideoTrackHasNoFormat(): void
    {
        self::assertSame('', $this->analyzer->getVideoFormat(new MediaInfoRecord()));
    }

    // getVideoResolution

    /**
     * The exact-match rungs first, then the "at least this big" ladder below them.
     * Each rung is a different answer, and a bound off by one moves a file into the
     * wrong quality bucket.
     *
     * @return iterable<string, array{int, int, ?string}> width, height, expected
     */
    public static function resolutions(): iterable
    {
        yield 'UHD by height' => [0, 2160, '2160p'];
        yield 'UHD by 3840 width' => [3840, 0, '2160p'];
        yield 'DCI 4K by 4096 width' => [4096, 0, '2160p'];
        yield 'FHD by height' => [0, 1080, '1080p'];
        yield 'FHD by width' => [1920, 0, '1080p'];
        yield 'HD by height' => [0, 720, '720p'];
        yield 'HD by width' => [1280, 0, '720p'];
        yield 'PAL SD' => [0, 576, '576p'];
        yield 'NTSC SD' => [0, 480, '480p'];
        yield 'beyond UHD is unclassified' => [4224, 2376, ''];
        yield 'wide-crop UHD' => [2816, 1584, '2160p'];
        yield 'wide-crop FHD' => [1404, 778, '1080p'];
        yield 'wide-crop HD' => [792, 634, '720p'];
        yield 'wide-crop PAL' => [792, 528, '576p'];
        yield 'smaller than everything is 480p' => [640, 480, '480p'];
    }

    #[DataProvider('resolutions')]
    public function testTheResolutionLadderPlacesEachSizeOnItsOwnRung(
        int     $width,
        int     $height,
        ?string $expected,
    ): void {
        // A dimension of 0 stands for "the track only reported the other one"; the
        // method takes the largest of each across tracks.
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(
            width: $width > 0 ? $width : null,
            height: $height > 0 ? $height : null,
        )]);
        // …but both are needed at all, so the missing one is supplied by a second track
        // small enough not to move the verdict.
        if ($width === 0 || $height === 0) {
            $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(
                width: $width > 0 ? $width : 1,
                height: $height > 0 ? $height : 1,
            )]);
        }

        self::assertSame($expected, $this->analyzer->getVideoResolution($record));
    }

    public function testAFileReportingOnlyOneDimensionHasNoResolution(): void
    {
        // Neither can be inferred from the other; guessing would mislabel the file.
        self::assertNull($this->analyzer->getVideoResolution(
            new MediaInfoRecord(videoTracks: [new MediaInfoVideo(width: 1920)]),
        ));
        self::assertNull($this->analyzer->getVideoResolution(
            new MediaInfoRecord(videoTracks: [new MediaInfoVideo(height: 1080)]),
        ));
        self::assertNull($this->analyzer->getVideoResolution(new MediaInfoRecord()));
    }

    public function testTheLargestDimensionAcrossTracksWins(): void
    {
        // A cover-art "video" track sits alongside the real one in plenty of files.
        $record = new MediaInfoRecord(videoTracks: [
            new MediaInfoVideo(width: 600, height: 400),
            new MediaInfoVideo(width: 1920, height: 1080),
        ]);

        self::assertSame('1080p', $this->analyzer->getVideoResolution($record));
    }

    public function testATrackWithNoLanguageIsSkippedRatherThanListedAsBlank(): void
    {
        $record = new MediaInfoRecord(audioTracks: [
            new MediaInfoAudio(languageNormalized: 'EN'),
            new MediaInfoAudio(),
            new MediaInfoAudio(languageNormalized: 'FR'),
        ]);

        self::assertSame(['EN', 'FR'], $this->analyzer->getAudioLanguages($record));
    }

    public function testAFileWithNoAudioTracksHasNoLanguages(): void
    {
        self::assertSame([], $this->analyzer->getAudioLanguages(new MediaInfoRecord()));
    }
}
