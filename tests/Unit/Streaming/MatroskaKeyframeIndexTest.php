<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Streaming\MatroskaKeyframeIndex;
use App\Streaming\MatroskaVideoIndex;
use PHPUnit\Framework\TestCase;
use Tests\Support\Streaming\MatroskaClusterFixture;
use Tests\Support\Streaming\MatroskaFixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Reads video tracks and cue times from Matroska files {@see MatroskaFixture} assembles.
 *
 * The Cues name both tracks, so a wrong track filter or a wrong offset shows in the result.
 */
final class MatroskaKeyframeIndexTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private MatroskaKeyframeIndex $index;

    protected function setUp(): void
    {
        $this->index = new MatroskaKeyframeIndex(self::createStub(LoggerInterface::class));
    }

    public function testTheSeekHeadLeadsPastTheClustersToTheVideoCues(): void
    {
        self::assertSame([0.0, 6.632, 17.059], $this->cueSeconds(MatroskaFixture::bytes(withSeekHead: true)));
    }

    public function testCuesAreFoundByWalkingTheSegmentWithoutASeekHead(): void
    {
        self::assertSame([0.0, 6.632, 17.059], $this->cueSeconds(MatroskaFixture::bytes(withSeekHead: false)));
    }

    public function testTheTimestampScaleConvertsCueTimesToSeconds(): void
    {
        self::assertSame([0.0, 0.6632, 1.7059], $this->cueSeconds(MatroskaFixture::bytes(withSeekHead: true, timestampScale: 100000)));
    }

    public function testAnUnknownSizeSegmentIsReadToTheEndOfTheFile(): void
    {
        self::assertSame([0.0, 6.632, 17.059], $this->cueSeconds(MatroskaFixture::bytes(withSeekHead: true, unknownSizeSegment: true)));
    }

    /** A live-written cluster has no size, so nothing after it can be found without a SeekHead. */
    public function testAnUnknownSizeClusterHidesCuesTheSeekHeadDoesNotName(): void
    {
        self::assertNull($this->cueSeconds(MatroskaFixture::bytes(withSeekHead: false, unknownSizeCluster: true)));
    }

    public function testTheSeekHeadReachesCuesBehindAnUnknownSizeCluster(): void
    {
        self::assertSame([0.0, 6.632, 17.059], $this->cueSeconds(MatroskaFixture::bytes(withSeekHead: true, unknownSizeCluster: true)));
    }

    /** A SeekHead naming the wrong offset is followed once, and the walk goes on from there. */
    public function testAWrongSeekHeadOffsetFallsBackToWalking(): void
    {
        self::assertSame([0.0, 6.632, 17.059], $this->cueSeconds(MatroskaFixture::bytes(withSeekHead: true, seekHeadNamesTheSegmentStart: true)));
    }

    public function testAFileWithoutAVideoTrackHasNoIndex(): void
    {
        self::assertNull($this->cueSeconds(MatroskaFixture::bytes(withSeekHead: true, withVideoTrack: false)));
        self::assertNull($this->value($this->index->videoTrack($this->write(MatroskaFixture::bytes(withSeekHead: true, withVideoTrack: false)))));
    }

    public function testAFileWithoutCuesHasNoIndex(): void
    {
        self::assertNull($this->cueSeconds(MatroskaFixture::bytes(withSeekHead: false, withCues: false)));
    }

    public function testAFileThatIsNotMatroskaHasNoIndex(): void
    {
        self::assertNull($this->cueSeconds("\x00\x00\x00\x18ftypmp42 an mp4 header"));
        self::assertNull($this->cueSeconds(''));
    }

    public function testAFileThatCannotBeOpenedFailsWithTheReason(): void
    {
        $result = $this->index->videoIndex($this->createTemporaryDirectory('mkv-missing') . '/missing.mkv');

        self::assertTrue($result->isFileSystemFailure());
        self::assertStringStartsWith('Could not open the file: ', $result->getMessage());
        self::assertStringContainsStringIgnoringCase('no such file', $result->getMessage());
    }

    public function testASegmentThatRunsPastTheEndOfTheFileFails(): void
    {
        $bytes = MatroskaFixture::bytes(withSeekHead: true);
        $result = $this->index->videoIndex($this->write(substr($bytes, 0, -10)));

        self::assertTrue($result->isParsingFailure());
        self::assertSame('The Segment at byte 16 runs past the end of the file', $result->getMessage());
    }

    public function testAnElementThatRunsPastTheEndOfAnUnknownSizeSegmentFails(): void
    {
        $bytes = MatroskaFixture::bytes(withSeekHead: false, unknownSizeSegment: true);
        $result = $this->index->videoIndex($this->write(substr($bytes, 0, -10)));

        self::assertTrue($result->isParsingFailure());
        self::assertStringEndsWith('runs past the end of the file', $result->getMessage());
    }

    /** @return iterable<string, array{string}> */
    public static function seekPositionsPastTheEnd(): iterable
    {
        yield 'past the end' => ["\x00\x00\x00\x00\x7F\xFF\xFF\xFF"];
        yield 'within one offset of 2^63' => ["\x7F\xFF\xFF\xFF\xFF\xFF\xFF\xF0"];
        yield '2^63, which PHP wraps negative' => ["\x80\x00\x00\x00\x00\x00\x00\x00"];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('seekPositionsPastTheEnd')]
    public function testASeekHeadNamingCuesPastTheEndFailsWithoutThrowing(string $position): void
    {
        $result = $this->index->videoIndex($this->write(MatroskaFixture::bytes(withSeekHead: true, seekPositionBytes: $position)));

        self::assertTrue($result->isParsingFailure());
        self::assertSame('The SeekHead at byte 28 names Cues past the end of the file', $result->getMessage());
    }

    public function testTheTrackScanDoesNotReadTheSeekHead(): void
    {
        $result = $this->index->videoTrack($this->write(MatroskaFixture::bytes(withSeekHead: true, seekPositionBytes: "\x80\x00\x00\x00\x00\x00\x00\x00")));

        self::assertNotNull($this->value($result));
    }

    public function testACueTimeTooLargeToBeAPositionFails(): void
    {
        $result = $this->index->videoIndex($this->write(MatroskaFixture::bytes(withSeekHead: true, videoCueTicks: [0, PHP_INT_MAX])));

        self::assertTrue($result->isParsingFailure());
        self::assertSame('A cue time is too large to be a position in the video', $result->getMessage());
    }

    public function testTheVideoIndexCarriesTheVideoTracksCodecFields(): void
    {
        $index = $this->value($this->index->videoIndex($this->write(MatroskaClusterFixture::bytes([$this->keyframeCluster(0)], codecPrivateBytes: 2491))));

        self::assertNotNull($index);
        self::assertSame(MatroskaClusterFixture::VIDEO, $index->trackNumber);
        self::assertSame('V_MPEGH/ISO/HEVC', $index->codecId);
        self::assertSame(2491, $index->codecPrivateBytes);
        self::assertSame(41708333, $index->defaultDurationNs);
        self::assertSame(1000000, $index->timestampScale);
        self::assertFalse($index->contentEncoded);
    }

    public function testTheVideoIndexReportsAMissingFrameRateAndContentEncodings(): void
    {
        $index = $this->value($this->index->videoIndex($this->write(MatroskaClusterFixture::bytes([$this->keyframeCluster(0)], defaultDurationNs: null, contentEncoded: true))));

        self::assertNotNull($index);
        self::assertNull($index->defaultDurationNs);
        self::assertTrue($index->contentEncoded);
    }

    public function testTheTrackScanNamesTheFirstClusterByFileOffsetWithoutReadingCues(): void
    {
        $bytes = MatroskaClusterFixture::bytes([$this->keyframeCluster(0), $this->keyframeCluster(5000)], cueEveryFrame: true);
        $index = $this->value($this->index->videoTrack($this->write($bytes)));

        self::assertNotNull($index);
        self::assertNotNull($index->firstClusterPosition);
        self::assertSame("\x1F\x43\xB6\x75", substr($bytes, $index->firstClusterPosition, 4));
        self::assertSame(strlen($bytes), $index->segmentEnd);
        self::assertNull($index->cueTimes);
    }

    public function testTheTrackScanNeedsNoCues(): void
    {
        self::assertNotNull($this->value($this->index->videoTrack($this->write(MatroskaFixture::bytes(withSeekHead: false, withCues: false)))));
    }

    public function testAColorNamingPrimariesTransferAndMatrixIsDescribed(): void
    {
        $index = $this->value($this->index->videoIndex($this->write(MatroskaClusterFixture::bytes([$this->keyframeCluster(0)], color: [1, 1, 1]))));

        self::assertNotNull($index);
        self::assertTrue($index->colorDescribed);
    }

    public function testAColorWithAnUnspecifiedFieldIsNotDescribed(): void
    {
        foreach ([[2, 1, 1], [1, 2, 1], [1, 1, 2]] as $color) {
            $index = $this->value($this->index->videoIndex($this->write(MatroskaClusterFixture::bytes([$this->keyframeCluster(0)], color: $color))));

            self::assertNotNull($index);
            self::assertFalse($index->colorDescribed);
        }
    }

    public function testAVideoTrackWithoutColorIsNotDescribed(): void
    {
        $index = $this->value($this->index->videoIndex($this->write(MatroskaClusterFixture::bytes([$this->keyframeCluster(0)]))));

        self::assertNotNull($index);
        self::assertFalse($index->colorDescribed);
    }

    /**
     * Three hours at 60 frames a second, cued on every frame as `--cues 0:all` writes it.
     *
     * Each cue was a PHP array with copies of its bytes, about 680 bytes a cue. The packed
     * times cost 8, so the whole read stays far under the 128 MB a worker gets by default.
     */
    public function testACueOnEveryFrameOfALongFilmStaysFarUnderTheDefaultMemoryLimit(): void
    {
        $frames = 3 * 3600 * 60;
        $path = $this->createTemporaryDirectory('mkv-every-frame') . '/file.mkv';
        self::writeEveryFrameCues($path, $frames);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $index = $this->value($this->index->videoIndex($path));
        $peak = memory_get_peak_usage() - $before;

        $cueTimes = $index?->cueTimes;
        self::assertNotNull($cueTimes);
        self::assertCount($frames, $cueTimes);
        self::assertSame(16, $cueTimes->ticks(1));
        self::assertLessThan(64 * 1024 * 1024, $peak);
    }

    /** @return array{ticks: int, blocks: list<array{track: int, offset: int, bytes: int, key?: bool}>} */
    private function keyframeCluster(int $ticks): array
    {
        return ['ticks' => $ticks, 'blocks' => [
            ['track' => MatroskaClusterFixture::AUDIO, 'offset' => 0, 'bytes' => 20],
            ['track' => MatroskaClusterFixture::VIDEO, 'offset' => 100, 'bytes' => 300, 'key' => true],
        ]];
    }

    /** Writes a file whose Cues name every one of $frames video frames, 1/60 s apart. */
    private static function writeEveryFrameCues(string $path, int $frames): void
    {
        $cues = '';
        for ($frame = 0; $frame < $frames; $frame++) {
            $positions = MatroskaFixture::element(0xB7, MatroskaFixture::unsigned(0xF7, 2) . MatroskaFixture::unsigned(0xF1, 1234));
            $cues .= MatroskaFixture::element(0xBB, MatroskaFixture::unsigned(0xB3, intdiv($frame * 1000, 60)) . $positions);
        }
        $tracks = MatroskaFixture::element(0x1654AE6B, MatroskaFixture::element(0xAE, MatroskaFixture::unsigned(0xD7, 2) . MatroskaFixture::unsigned(0x83, 1)));
        $segment = MatroskaFixture::element(0x18538067, $tracks . MatroskaFixture::element(0x1C53BB6B, $cues));
        file_put_contents($path, MatroskaFixture::element(0x1A45DFA3, MatroskaFixture::element(0x4282, 'matroska')) . $segment);
    }

    /** @return list<float>|null */
    private function cueSeconds(string $bytes): ?array
    {
        return $this->value($this->index->videoIndex($this->write($bytes)))?->cueSeconds();
    }

    /** @param Result<MatroskaVideoIndex|null> $result */
    private function value(Result $result): ?MatroskaVideoIndex
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    private function write(string $bytes): string
    {
        $path = $this->createTemporaryDirectory('mkv-index') . '/file.mkv';
        file_put_contents($path, $bytes);

        return $path;
    }
}
