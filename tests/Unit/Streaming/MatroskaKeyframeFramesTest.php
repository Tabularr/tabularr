<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Streaming\MatroskaKeyframeFrame;
use App\Streaming\MatroskaKeyframeFrames;
use App\Streaming\MatroskaKeyframeIndex;
use App\Streaming\MatroskaKeyframeList;
use App\Streaming\MatroskaVideoIndex;
use PHPUnit\Framework\TestCase;
use Tests\Support\Streaming\MatroskaClusterFixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * MatroskaKeyframeFrames reads files {@see MatroskaClusterFixture} assembles.
 *
 * The open GOP cluster holds a keyframe at tick 1100, two video frames that show before it,
 * an audio block between them, and a frame that shows after it.
 */
final class MatroskaKeyframeFramesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int V = MatroskaClusterFixture::VIDEO;
    private const int A = MatroskaClusterFixture::AUDIO;

    public function testAKeyframeReportsItsSizeTheNextFrameItsLeadingFramesAndTheFirstShown(): void
    {
        $frames = $this->read([$this->openGopCluster(1000)]);

        self::assertEquals([new MatroskaKeyframeFrame(1100, 500, 80, 2, 1020)], $frames);
    }

    public function testEveryKeyframeGetsAnEntryInDecodeOrder(): void
    {
        $frames = $this->read([$this->openGopCluster(1000), $this->openGopCluster(11000)]);

        self::assertSame([1100, 11100], array_map(static fn(MatroskaKeyframeFrame $frame): int => $frame->ticks, $frames ?? []));
    }

    /**
     * mkvmerge's `--cues 0:all` cues every frame. Read as keyframes, those cues turned each
     * frame after a keyframe into one, with the frames before it as leading frames.
     */
    public function testACueOnEveryFrameMakesNoFrameAKeyframe(): void
    {
        $frames = $this->read([$this->openGopCluster(1000), $this->openGopCluster(11000)], cueEveryFrame: true);

        self::assertEquals([new MatroskaKeyframeFrame(1100, 500, 80, 2, 1020), new MatroskaKeyframeFrame(11100, 500, 80, 2, 11020)], $frames);
    }

    /** A muxer that cues fewer keyframes than it writes leaves the others for the walk to find. */
    public function testAKeyframeWithoutACueIsFound(): void
    {
        $frames = $this->read([$this->openGopCluster(1000), $this->openGopCluster(11000, keyframeCued: false), $this->openGopCluster(21000)]);

        self::assertSame([1100, 11100, 21100], array_map(static fn(MatroskaKeyframeFrame $frame): int => $frame->ticks, $frames ?? []));
    }

    public function testAFileWithoutCuesIsWalked(): void
    {
        self::assertEquals([new MatroskaKeyframeFrame(1100, 500, 80, 2, 1020)], $this->read([$this->openGopCluster(1000, keyframeCued: false)]));
    }

    public function testFramesAfterTheKeyframeAreReadFromTheNextCluster(): void
    {
        $frames = $this->read([
            ['ticks' => 1000, 'blocks' => [['track' => self::A, 'offset' => 0, 'bytes' => 30], ['track' => self::V, 'offset' => 100, 'bytes' => 500, 'key' => true]]],
            ['ticks' => 1050, 'blocks' => [['track' => self::V, 'offset' => 0, 'bytes' => 90], ['track' => self::V, 'offset' => 100, 'bytes' => 70]]],
        ]);

        self::assertEquals([new MatroskaKeyframeFrame(1100, 500, 90, 1, 1050)], $frames);
    }

    public function testBlockGroupsCountAsFrames(): void
    {
        $frames = $this->read([['ticks' => 0, 'blocks' => [
            ['track' => self::V, 'offset' => 100, 'bytes' => 500, 'key' => true, 'group' => true],
            ['track' => self::V, 'offset' => 20, 'bytes' => 80, 'group' => true],
            ['track' => self::V, 'offset' => 140, 'bytes' => 70],
        ]]]);

        self::assertEquals([new MatroskaKeyframeFrame(100, 500, 80, 1, 20)], $frames);
    }

    /** A BlockGroup has no keyframe flag. A ReferenceBlock in it names a frame it depends on. */
    public function testABlockGroupWithAReferenceIsNotAKeyframeEvenWhenCued(): void
    {
        $frames = $this->read([['ticks' => 0, 'blocks' => [
            ['track' => self::V, 'offset' => 0, 'bytes' => 500, 'key' => true],
            ['track' => self::V, 'offset' => 40, 'bytes' => 80, 'group' => true, 'cue' => true],
        ]]]);

        self::assertEquals([new MatroskaKeyframeFrame(0, 500, 80, 0, 0)], $frames);
    }

    public function testAKeyframeFlagOnAnotherTrackIsIgnored(): void
    {
        $frames = $this->read([['ticks' => 0, 'blocks' => [
            ['track' => self::A, 'offset' => 0, 'bytes' => 30, 'key' => true],
            ['track' => self::V, 'offset' => 0, 'bytes' => 500, 'key' => true],
            ['track' => self::A, 'offset' => 32, 'bytes' => 30, 'key' => true],
            ['track' => self::V, 'offset' => 40, 'bytes' => 80],
        ]]]);

        self::assertEquals([new MatroskaKeyframeFrame(0, 500, 80, 0, 0)], $frames);
    }

    public function testAClosedGopKeyframeHasNoLeadingFrames(): void
    {
        $frames = $this->read([['ticks' => 0, 'blocks' => [
            ['track' => self::V, 'offset' => 0, 'bytes' => 500, 'key' => true],
            ['track' => self::V, 'offset' => 125, 'bytes' => 80],
        ]]]);

        self::assertEquals([new MatroskaKeyframeFrame(0, 500, 80, 0, 0)], $frames);
    }

    public function testTheLastFrameOfTheFileHasNoNextFrame(): void
    {
        $frames = $this->read([['ticks' => 0, 'blocks' => [['track' => self::V, 'offset' => 0, 'bytes' => 500, 'key' => true]]]]);

        self::assertEquals([new MatroskaKeyframeFrame(0, 500, 0, 0, 0)], $frames);
    }

    public function testANegativeBlockOffsetCountsBackFromTheClusterTimestamp(): void
    {
        $frames = $this->read([['ticks' => 1000, 'blocks' => [
            ['track' => self::V, 'offset' => 100, 'bytes' => 500, 'key' => true],
            ['track' => self::V, 'offset' => -20, 'bytes' => 80],
            ['track' => self::V, 'offset' => 140, 'bytes' => 70],
        ]]]);

        self::assertEquals([new MatroskaKeyframeFrame(1100, 500, 80, 1, 980)], $frames);
    }

    /** Leading frames are counted for 64 frames at most, so a stream that never moves on ends. */
    public function testLeadingFramesStopBeingCountedAfterSixtyFourFrames(): void
    {
        $blocks = [['track' => self::V, 'offset' => 100, 'bytes' => 500, 'key' => true]];
        for ($i = 0; $i < 70; $i++) {
            $blocks[] = ['track' => self::V, 'offset' => 50, 'bytes' => 10];
        }

        self::assertEquals([new MatroskaKeyframeFrame(100, 500, 10, 63, 50)], $this->read([['ticks' => 0, 'blocks' => $blocks]]));
    }

    public function testALacedVideoBlockMakesTheFileUnreadable(): void
    {
        $frames = $this->read([['ticks' => 0, 'blocks' => [
            ['track' => self::V, 'offset' => 100, 'bytes' => 500, 'key' => true],
            ['track' => self::V, 'offset' => 20, 'bytes' => 80, 'laced' => true],
        ]]]);

        self::assertNull($frames);
    }

    public function testALacedAudioBlockIsSteppedOver(): void
    {
        $frames = $this->read([['ticks' => 0, 'blocks' => [
            ['track' => self::V, 'offset' => 100, 'bytes' => 500, 'key' => true],
            ['track' => self::A, 'offset' => 0, 'bytes' => 30, 'laced' => true],
            ['track' => self::V, 'offset' => 140, 'bytes' => 70],
        ]]]);

        self::assertEquals([new MatroskaKeyframeFrame(100, 500, 70, 0, 100)], $frames);
    }

    public function testAnUnknownSizeClusterMakesTheFileUnreadable(): void
    {
        $bytes = MatroskaClusterFixture::bytes([$this->openGopCluster(1000)]);
        $cluster = strpos($bytes, "\x1F\x43\xB6\x75");
        self::assertNotFalse($cluster);
        // The cluster's eight-byte size becomes the all-ones value that means unknown.
        $bytes = substr_replace($bytes, "\x01\xFF\xFF\xFF\xFF\xFF\xFF\xFF", $cluster + 4, 8);

        self::assertNull($this->value($this->readBytes($bytes)));
    }

    public function testAClusterThatRunsPastTheEndOfTheFileFails(): void
    {
        $path = $this->write(MatroskaClusterFixture::bytes([$this->openGopCluster(1000), $this->openGopCluster(11000)]));
        $index = $this->trackOf($path);
        $bytes = (string) file_get_contents($path);
        file_put_contents($path, substr($bytes, 0, (int) strrpos($bytes, "\x1F\x43\xB6\x75") + 20));

        $result = (new MatroskaKeyframeFrames(self::createStub(LoggerInterface::class)))->read($path, $index);

        self::assertTrue($result->isParsingFailure());
        self::assertMatchesRegularExpression('/^A Cluster at byte [\d,]+ runs past the end of the file$/', $result->getMessage());
    }

    public function testAClusterTimestampTooLargeToBeAPositionFails(): void
    {
        $result = $this->readBytes(MatroskaClusterFixture::bytes([
            ['ticks' => 0, 'blocks' => [['track' => self::V, 'offset' => 0, 'bytes' => 500, 'key' => true]]],
            ['ticks' => PHP_INT_MAX, 'blocks' => [['track' => self::V, 'offset' => 0, 'bytes' => 80]]],
        ]));

        self::assertTrue($result->isParsingFailure());
        self::assertMatchesRegularExpression('/^The cluster at byte [\d,]+ has a timestamp too large to be a position in the video$/', $result->getMessage());
    }

    public function testAFileThatCannotBeOpenedFailsWithTheReason(): void
    {
        $index = $this->trackOf($this->write(MatroskaClusterFixture::bytes([$this->openGopCluster(1000)])));

        $result = (new MatroskaKeyframeFrames(self::createStub(LoggerInterface::class)))->read($this->createTemporaryDirectory('frames-missing') . '/missing.mkv', $index);

        self::assertTrue($result->isFileSystemFailure());
        self::assertStringStartsWith('Could not open the file: ', $result->getMessage());
    }

    /**
     * A file without Cues says where its video starts by its first video block, which the walk
     * finds past the audio before it and past a first cluster with no video.
     */
    public function testTheFirstVideoBlockGivesTheTimeTheVideoStarts(): void
    {
        $path = $this->write(MatroskaClusterFixture::bytes([
            ['ticks' => 0, 'blocks' => [['track' => self::A, 'offset' => 0, 'bytes' => 30]]],
            ['ticks' => 1000, 'blocks' => [['track' => self::A, 'offset' => 0, 'bytes' => 30], ['track' => self::V, 'offset' => 5, 'bytes' => 500, 'key' => true, 'cue' => false], ['track' => self::V, 'offset' => 47, 'bytes' => 80]]],
        ]));

        $first = (new MatroskaKeyframeFrames(self::createStub(LoggerInterface::class)))->firstVideoTicks($path, $this->trackOf($path));

        self::assertTrue($first->isSuccess(), $first->getMessage());
        self::assertSame(1005, $first->getValue());
    }

    /**
     * The search for the first video block reads at most the clusters of the first minute after the
     * first cluster, because a start and every seek of the player read it again, and a file whose
     * video track holds no block for long would otherwise be read to its end each time.
     */
    public function testTheSearchForTheFirstVideoBlockEndsAMinuteIntoTheFile(): void
    {
        $audio = static fn(int $second): array => ['ticks' => $second * 1000, 'blocks' => [['track' => self::A, 'offset' => 0, 'bytes' => 30]]];
        $video = static fn(int $second): array => ['ticks' => $second * 1000, 'blocks' => [['track' => self::V, 'offset' => 0, 'bytes' => 500, 'key' => true, 'cue' => false]]];
        $frames = new MatroskaKeyframeFrames(self::createStub(LoggerInterface::class));
        $within = $this->write(MatroskaClusterFixture::bytes([...array_map($audio, range(0, 59)), $video(60)]));
        $past = $this->write(MatroskaClusterFixture::bytes([...array_map($audio, range(0, 60)), $video(61)]));

        self::assertSame(60000, $frames->firstVideoTicks($within, $this->trackOf($within))->getValue());
        $late = $frames->firstVideoTicks($past, $this->trackOf($past));
        self::assertTrue($late->isSuccess(), $late->getMessage());
        self::assertNull($late->getValue());
    }

    public function testAFileWithNoVideoBlockHasNoFirstVideoTime(): void
    {
        $path = $this->write(MatroskaClusterFixture::bytes([['ticks' => 0, 'blocks' => [['track' => self::A, 'offset' => 0, 'bytes' => 30]]]]));

        $first = (new MatroskaKeyframeFrames(self::createStub(LoggerInterface::class)))->firstVideoTicks($path, $this->trackOf($path));

        self::assertTrue($first->isSuccess(), $first->getMessage());
        self::assertNull($first->getValue());
    }

    /** @return array{ticks: int, blocks: list<array{track: int, offset: int, bytes: int, key?: bool, cue?: bool}>} */
    private function openGopCluster(int $ticks, bool $keyframeCued = true): array
    {
        return ['ticks' => $ticks, 'blocks' => [
            ['track' => self::A, 'offset' => 0, 'bytes' => 30],
            ['track' => self::V, 'offset' => 100, 'bytes' => 500, 'key' => true, 'cue' => $keyframeCued],
            ['track' => self::V, 'offset' => 20, 'bytes' => 80],
            ['track' => self::A, 'offset' => 32, 'bytes' => 30],
            ['track' => self::V, 'offset' => 60, 'bytes' => 60],
            ['track' => self::V, 'offset' => 140, 'bytes' => 70],
            ['track' => self::V, 'offset' => 180, 'bytes' => 75],
        ]];
    }

    /**
     * @param list<array{ticks: int, blocks: list<array{track: int, offset: int, bytes: int, key?: bool, group?: bool, laced?: bool, cue?: bool}>}> $clusters
     * @return list<MatroskaKeyframeFrame>|null
     */
    private function read(array $clusters, bool $cueEveryFrame = false): ?array
    {
        $list = $this->value($this->readBytes(MatroskaClusterFixture::bytes($clusters, cueEveryFrame: $cueEveryFrame)));
        if ($list === null) {
            return null;
        }
        $frames = [];
        for ($i = 0; $i < count($list); $i++) {
            $frames[] = $list->at($i);
        }

        return $frames;
    }

    /** @return Result<MatroskaKeyframeList|null> */
    private function readBytes(string $bytes): Result
    {
        $path = $this->write($bytes);

        return (new MatroskaKeyframeFrames(self::createStub(LoggerInterface::class)))->read($path, $this->trackOf($path));
    }

    private function trackOf(string $path): MatroskaVideoIndex
    {
        $track = (new MatroskaKeyframeIndex(self::createStub(LoggerInterface::class)))->videoTrack($path);
        self::assertTrue($track->isSuccess(), $track->getMessage());
        $index = $track->getValue();
        self::assertNotNull($index);

        return $index;
    }

    /** @param Result<MatroskaKeyframeList|null> $result */
    private function value(Result $result): ?MatroskaKeyframeList
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    private function write(string $bytes): string
    {
        $path = $this->createTemporaryDirectory('keyframe-frames') . '/file.mkv';
        file_put_contents($path, $bytes);

        return $path;
    }
}
