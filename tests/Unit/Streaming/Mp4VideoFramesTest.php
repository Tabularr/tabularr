<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Streaming\Mp4VideoFrames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Streaming\MatroskaFixture;
use Tests\Support\Streaming\Mp4Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Counts the frames of MP4 files {@see Mp4Fixture} assembles. */
final class Mp4VideoFramesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @param list<array{frames: int, plays_parts: bool, hidden: float}> $expected */
    #[DataProvider('files')]
    public function testTheFramesOfEachVideoAreCounted(string $bytes, array $expected): void
    {
        self::assertSame($expected, $this->read($bytes));
    }

    /** @return iterable<string, array{string, list<array{frames: int, plays_parts: bool, hidden: float}>}> */
    public static function files(): iterable
    {
        $whole = static fn(int $frames, float $hidden = 0.0, int $lead = 0): array => ['frames' => $frames, 'plays_parts' => false, 'hidden' => $hidden, 'lead' => $lead];
        $parts = static fn(int $frames): array => ['frames' => $frames, 'plays_parts' => true, 'hidden' => 0.0, 'lead' => 0];
        yield 'a film with an audio track before its video' => [Mp4Fixture::bytes([1, 49]), [$whole(240)]];
        yield 'its index at the start' => [Mp4Fixture::bytes([1, 49], moovAtTheEnd: false), [$whole(240)]];
        yield 'a still picture before the film is a video track of its own' => [Mp4Fixture::bytes([1], pictureFirst: true), [$whole(1), $whole(240)]];
        yield 'two videos' => [Mp4Fixture::videos([['frames' => 2400], ['frames' => 1200]]), [$whole(2400), $whole(1200)]];
        yield 'an edit list that starts later in the video' => [Mp4Fixture::videos([['frames' => 2400, 'edits' => [72000]]]), [$whole(2400, 3.0)]];
        yield 'an edit list that starts at the first picture of a video stored out of order' => [Mp4Fixture::videos([['frames' => 2400, 'edits' => [2002], 'offset' => 2002]]), [$whole(2400)]];
        yield 'an edit list that starts later in such a video' => [Mp4Fixture::videos([['frames' => 2400, 'edits' => [74002], 'offset' => 2002, 'long' => true]]), [$whole(2400, 3.0)]];
        yield 'an H.265 video that starts on no keyframe' => [Mp4Fixture::videos([['frames' => 2400, 'codec' => 'hvc1', 'sync' => [207, 457]]]), [$whole(2194, lead: 206)]];
        yield 'the same with Dolby Vision' => [Mp4Fixture::videos([['frames' => 2400, 'codec' => 'dvh1', 'sync' => [207, 457]]]), [$whole(2194, lead: 206)]];
        yield 'an H.265 video that starts on a keyframe' => [Mp4Fixture::videos([['frames' => 2400, 'codec' => 'hev1', 'sync' => [1, 251]]]), [$whole(2400)]];
        yield 'an H.265 video whose index names no keyframe' => [Mp4Fixture::videos([['frames' => 2400, 'codec' => 'hvc1', 'sync' => []]]), [$whole(2400)]];
        yield 'an H.264 video that starts on no keyframe, of which mkvmerge leaves out nothing' => [Mp4Fixture::videos([['frames' => 2400, 'sync' => [207, 457]]]), [$whole(2400)]];
        yield 'an empty entry that moves the video later' => [Mp4Fixture::videos([['frames' => 2400, 'edits' => [-1, 0]]]), [$whole(2400)]];
        yield 'an edit list of two parts' => [Mp4Fixture::videos([['frames' => 1000, 'edits' => [0, 4000]]]), [$parts(1000)]];
        yield 'the long form of its boxes' => [Mp4Fixture::videos([['frames' => 9, 'edits' => [-1, 5], 'long' => true], ['frames' => 8, 'edits' => [1, 5], 'long' => true]]), [$whole(9, 5 / Mp4Fixture::TIMESCALE), $parts(8)]];
        yield 'a fragmented H.265 video that starts on a keyframe' => [Mp4Fixture::videos([['frames' => 0, 'codec' => 'hvc1', 'fragments' => [250, 249], 'keys' => [0, 0]]]), [$whole(499)]];
        yield 'one whose first keyframe is inside its first fragment' => [Mp4Fixture::videos([['frames' => 0, 'codec' => 'hvc1', 'fragments' => [250, 249], 'keys' => [206, 0]]]), [$whole(293, lead: 206)]];
        yield 'one whose first fragment holds no keyframe' => [Mp4Fixture::videos([['frames' => 0, 'codec' => 'hev1', 'fragments' => [206, 250, 9], 'keys' => [null, 0, 0]]]), [$whole(259, lead: 206)]];
        yield 'one that calls no frame a keyframe' => [Mp4Fixture::videos([['frames' => 0, 'codec' => 'hvc1', 'fragments' => [206, 250], 'keys' => [null, null]]]), [$whole(456)]];
        yield 'a fragmented H.264 video that starts on no keyframe' => [Mp4Fixture::videos([['frames' => 0, 'fragments' => [206, 250], 'keys' => [null, 0]]]), [$whole(456)]];
        yield 'a fragmented file whose index lists none' => [Mp4Fixture::videos([['frames' => 0, 'fragments' => [250, 250, 249]]]), [$whole(749)]];
        yield 'a fragmented file whose index lists the first part' => [Mp4Fixture::videos([['frames' => 249, 'fragments' => [250, 100]], ['frames' => 5, 'fragments' => [7], 'long' => true]]), [$whole(599), $whole(12)]];
        yield 'a Matroska file' => [MatroskaFixture::bytes(withSeekHead: true), []];
        yield 'a file too short for a box' => ['ftyp', []];
        yield 'an MP4 with sound alone' => [Mp4Fixture::bytes([1], handler: 'soun'), []];
    }

    public function testAFileThatCannotBeOpenedAndAnIndexThatIsCutOffAreFailures(): void
    {
        self::assertTrue(new Mp4VideoFrames()->of($this->createTemporaryDirectory('mp4-frames') . '/none.mp4')->isFailure());

        $path = $this->createTemporaryDirectory('mp4-frames') . '/cut.mp4';
        file_put_contents($path, substr(Mp4Fixture::videos([['frames' => 2400]]), 0, 200));
        self::assertTrue(new Mp4VideoFrames()->of($path)->isFailure());
    }

    /** @return list<array{frames: int, plays_parts: bool, hidden: float}> */
    private function read(string $bytes): array
    {
        $path = $this->createTemporaryDirectory('mp4-frames') . '/film.mp4';
        file_put_contents($path, $bytes);
        $read = new Mp4VideoFrames()->of($path);
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return $read->getValue();
    }
}
