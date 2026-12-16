<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Core\Logging\LoggerInterface;
use App\Streaming\Mp4KeyframeIndex;
use App\Streaming\Mp4Keyframes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Streaming\MatroskaFixture;
use Tests\Support\Streaming\Mp4Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Reads keyframe times from MP4 files {@see Mp4Fixture} assembles.
 *
 * The expected times are the ones ffmpeg 7.1 gave the copied segments of files with the same
 * tables, so a test here that fails means the player seeks to a time no segment starts at.
 */
final class Mp4KeyframeIndexTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** One frame at 23.976 frames a second, in seconds. */
    private const float FRAME = 1001 / 24000;

    private Mp4KeyframeIndex $index;

    protected function setUp(): void
    {
        $this->index = new Mp4KeyframeIndex(self::createStub(LoggerInterface::class));
    }

    public function testTheKeyframesAreReadFromAMoovAtEitherEndOfTheFile(): void
    {
        $expected = [0.0, 48 * self::FRAME, 120 * self::FRAME];

        self::assertSame($expected, $this->times(Mp4Fixture::bytes([1, 49, 121])));
        self::assertSame($expected, $this->times(Mp4Fixture::bytes([1, 49, 121], moovAtTheEnd: false)));
    }

    public function testBoxesOfTheWideVersionsAreRead(): void
    {
        $bytes = Mp4Fixture::bytes([1, 49], edits: [[5000, -1], [10010, 0]], wide: true);

        self::assertEqualsWithDelta([5.0, 5.0 + 48 * self::FRAME], $this->times($bytes), 1e-9);
    }

    /**
     * While a file is copied, its moov can be there before its media, with keyframes the file does
     * not hold yet. Bytes that are no box after a whole file change nothing.
     */
    public function testAFileWhoseMediaIsCutShortHasNoList(): void
    {
        $whole = Mp4Fixture::bytes([1, 49], moovAtTheEnd: false);

        self::assertNull($this->times(substr($whole, 0, -1)));
        self::assertNull($this->times(substr($whole, 0, -20000)));
        self::assertSame([0.0, 48 * self::FRAME], $this->times($whole . str_repeat("\0", 40)));
        self::assertSame([0.0, 48 * self::FRAME], $this->times($whole . Mp4Fixture::box('free', 'x')));
    }

    public function testAMediaBoxPastFourGigabytesSizeIsSteppedOver(): void
    {
        $bytes = Mp4Fixture::bytes([1, 49], moovAtTheEnd: false);
        $ftyp = substr($bytes, 0, 20);
        $moov = substr($bytes, 20, -20008);

        self::assertSame([0.0, 48 * self::FRAME], $this->times($ftyp . Mp4Fixture::box('mdat', 'media', wide: true) . $moov));
    }

    /**
     * A B-frame file decodes two frames before it shows the first one. Its edit list starts at
     * that first one, so the first keyframe is at 0 and not at 0.083.
     */
    public function testTheEditListTakesOffTheDelayOfBFrames(): void
    {
        $offsets = [[1, 2002], [1, 4004], [2, 0], [1, 2002], [43, 1001], [1, 2002], [191, 1001]];

        self::assertEqualsWithDelta([0.0, 48 * self::FRAME], $this->times(Mp4Fixture::bytes([1, 49], offsets: $offsets, edits: [[10010, 2002]])), 1e-9);
        self::assertEqualsWithDelta([2 * self::FRAME, 50 * self::FRAME], $this->times(Mp4Fixture::bytes([1, 49], offsets: $offsets)), 1e-9);
    }

    public function testAnEmptyEditMovesTheVideoLater(): void
    {
        self::assertEqualsWithDelta(
            [5.0, 5.0 + 48 * self::FRAME],
            $this->times(Mp4Fixture::bytes([1, 49], edits: [[2000, -1], [3000, -1], [10010, 0]])),
            1e-9,
        );
    }

    /**
     * An edit list that starts inside a group of pictures plays from the keyframe before, whose
     * time is then below 0, and leaves out the keyframes before that one.
     */
    public function testAnEditInTheMiddleOfAGroupKeepsItsKeyframeBelowZero(): void
    {
        self::assertEqualsWithDelta(
            [-12 * self::FRAME, 60 * self::FRAME],
            $this->times(Mp4Fixture::bytes([1, 49, 121], edits: [[10010, 60 * 1001]])),
            1e-9,
        );
    }

    /** The first frame at or after the start is the one at 0, so a start between two frames adds no time. */
    public function testAnEditBetweenTwoFramesStartsAtTheNextOne(): void
    {
        self::assertEqualsWithDelta([-self::FRAME, 47 * self::FRAME], $this->times(Mp4Fixture::bytes([1, 49], edits: [[10010, 500]])), 1e-9);
    }

    /** @return iterable<string, array{list<array{int, int}>|null, list<float>}> */
    public static function editsThatEndEarly(): iterable
    {
        // ffmpeg goes on to the first keyframe past the end, and to one more when the file
        // has offsets, because frames shown before the end may be stored after it.
        yield 'without offsets' => [null, [0.0, 2.002, 4.004]];
        yield 'with offsets' => [[[240, 0]], [0.0, 2.002, 4.004, 6.006]];
    }

    /**
     * @param list<array{int, int}>|null $offsets
     * @param list<float> $expected
     */
    #[DataProvider('editsThatEndEarly')]
    public function testAnEditThatEndsEarlyKeepsTheKeyframesFfmpegGoesOnTo(?array $offsets, array $expected): void
    {
        self::assertEqualsWithDelta(
            $expected,
            $this->times(Mp4Fixture::bytes([1, 49, 97, 145, 193], offsets: $offsets, edits: [[3000, 0]])),
            1e-9,
        );
    }

    /** Offsets below zero move the decode times and never the time a frame is shown. */
    public function testOffsetsBelowZeroAreRead(): void
    {
        $offsets = [[1, 0], [1, 2002], [2, -1001], [44, 0], [1, 0], [191, 0]];

        self::assertEqualsWithDelta([0.0, 48 * self::FRAME], $this->times(Mp4Fixture::bytes([1, 49], offsets: $offsets, edits: [[10010, 0]])), 1e-9);
    }

    public function testFramesOfDifferentLengthsAddUp(): void
    {
        // 48 frames of 1001 ticks, then frames of a second, whose last entry covers the rest.
        self::assertEqualsWithDelta(
            [0.0, 1001 * 48 / 24000, 1001 * 48 / 24000 + 10.0],
            $this->times(Mp4Fixture::bytes([1, 49, 59], lengths: [[48, 1001], [1, 24000]])),
            1e-9,
        );
    }

    /**
     * The distance between decoding and showing a keyframe follows the frame rate, so a seek a
     * fixed step past a keyframe finds the one after it where frames are slow. Each seek must be
     * at or past its own keyframe in ffmpeg's search and before the next one.
     */
    public function testEverySeekFindsItsOwnKeyframeInAVariableFrameRate(): void
    {
        $keyframes = $this->value(Mp4Fixture::bytes(
            [1, 4, 5, 10, 60],
            samples: 100,
            lengths: [[12, 24024], [88, 1001]],
            offsets: [[12, 48048], [88, 2002]],
            edits: [[600000, 48048]],
        ));

        self::assertNotNull($keyframes);
        // ffmpeg takes the last keyframe decoded at or before the seek less the first offset.
        $decoded = [0, 3 * 24024, 4 * 24024, 9 * 24024, 12 * 24024 + 47 * 1001];
        foreach ($keyframes->seeks as $at => $seek) {
            $found = array_keys(array_filter($decoded, static fn(int $tick): bool => $tick <= $seek * 24000));
            self::assertSame($at, end($found), 'seek ' . $seek);
        }
    }

    /** Two frames of a second each come before the first shown one, so the keyframe at 1.001 is decoded before 0. */
    public function testTheKeyframesDecodedBeforeZeroAreKnown(): void
    {
        $slow = ['samples' => 20, 'lengths' => [[20, 24024]], 'offsets' => [[20, 48048]], 'edits' => [[20000, 48048]]];

        self::assertSame(1.001, $this->value(Mp4Fixture::bytes([1, 2, 5], ...$slow))?->earlyUntil);
        self::assertSame(0.0, $this->value(Mp4Fixture::bytes([1, 5], ...$slow))?->earlyUntil);
        self::assertSame(0.0, $this->value(Mp4Fixture::bytes([1, 49]))?->earlyUntil);
    }

    public function testEvenlySpacedKeyframesSayHowFarApartTheyAre(): void
    {
        self::assertSame(48 * 1001, $this->value(Mp4Fixture::bytes([1, 49, 97]))?->evenGapTicks);
        self::assertNull($this->value(Mp4Fixture::bytes([1, 49, 98]))?->evenGapTicks);
        self::assertNull($this->value(Mp4Fixture::bytes([1]))?->evenGapTicks);
    }

    public function testEveryFrameIsAKeyframeWithoutAnStss(): void
    {
        $times = $this->times(Mp4Fixture::bytes(null));

        self::assertNotNull($times);
        self::assertCount(240, $times);
        self::assertEqualsWithDelta(239 * self::FRAME, $times[239], 1e-9);
    }

    /** ffmpeg finds such a file's keyframes by reading the video itself. */
    public function testAnEmptyStssIsNoList(): void
    {
        self::assertNull($this->times(Mp4Fixture::bytes([])));
    }

    public function testPartialSyncSamplesAndRandomAccessPointsCountAsKeyframes(): void
    {
        $partial = Mp4Fixture::box('stps', pack('NNN', 0, 1, 97));
        $group = Mp4Fixture::box('sbgp', pack('N', 0) . 'rap ' . pack('N', 4) . pack('N*', 144, 0, 1, 1, 10, 0, 2, 3));
        $other = Mp4Fixture::box('sbgp', pack('N', 0) . 'roll' . pack('N', 1) . pack('N*', 240, 1));

        self::assertEqualsWithDelta(
            [0.0, 48 * self::FRAME, 96 * self::FRAME, 144 * self::FRAME, 155 * self::FRAME, 156 * self::FRAME],
            $this->times(Mp4Fixture::bytes([1, 49], tables: ['stps' => $partial, 'sbgp' => $group, 'roll' => $other])),
            1e-9,
        );
    }

    /** ffmpeg waits for the frame after an entry that is out of order and never meets it. */
    public function testNothingAfterAnEntryOutOfOrderCounts(): void
    {
        self::assertSame([0.0, 48 * self::FRAME], $this->times(Mp4Fixture::bytes([1, 49, 49, 121])));
        self::assertSame([0.0, 48 * self::FRAME], $this->times(Mp4Fixture::bytes([1, 49, 500])));
        self::assertSame([0.0, 49 * self::FRAME], $this->times(Mp4Fixture::bytes([0, 49])));
    }

    /** @return iterable<string, array{string}> */
    public static function filesWithoutAList(): iterable
    {
        yield 'nothing' => [''];
        yield 'a transport stream' => [str_repeat("\x47\x40\x11\x10" . str_repeat("\xFF", 184), 20)];
        yield 'a Matroska file' => [MatroskaFixture::bytes(withSeekHead: true)];
        yield 'a fragmented file' => [Mp4Fixture::bytes([1, 49], fragmented: true)];
        yield 'a file with sound alone' => [Mp4Fixture::bytes([1, 49], handler: 'soun')];
        yield 'an edit list of two parts' => [Mp4Fixture::bytes([1, 49], edits: [[1000, 0], [1000, 48048]])];
        yield 'a part followed by a pause' => [Mp4Fixture::bytes([1, 49], edits: [[1000, 0], [1000, -1]])];
        yield 'an edit of no length' => [Mp4Fixture::bytes([1, 49], edits: [[0, 0]])];
        yield 'an edit that starts after the video' => [Mp4Fixture::bytes([1, 49], edits: [[1000, 900000]])];
        yield 'two descriptions of the codec' => [Mp4Fixture::bytes([1, 49], tables: ['stsd' => Mp4Fixture::box('stsd', pack('NN', 0, 2))])];
        yield 'no frames' => [Mp4Fixture::bytes([1, 49], samples: 0)];
        yield 'more frames than a video has' => [Mp4Fixture::bytes(null, samples: 0xFFFFFFFF)];
        yield 'more keyframes than are kept' => [Mp4Fixture::bytes(null, samples: 500001)];
        yield 'a table longer than is read' => [Mp4Fixture::bytes([1, 49], tables: ['ctts' => Mp4Fixture::box('ctts', pack('NN', 0, 3000001) . str_repeat("\0", 24000008))])];
        yield 'a time scale of 0' => [Mp4Fixture::bytes([1, 49], timescale: 0)];
        yield 'a frame longer than ffmpeg takes' => [Mp4Fixture::bytes([1, 49], lengths: [[240, 0xFFFFFFF0]])];
        yield 'an offset larger than ffmpeg takes' => [Mp4Fixture::bytes([1, 49], offsets: [[240, 0x20000000]])];
        yield 'a table of no lengths' => [Mp4Fixture::bytes([1, 49], lengths: [])];
    }

    #[DataProvider('filesWithoutAList')]
    public function testAFileWithoutAListHasNoIndex(string $bytes): void
    {
        $result = $this->index->videoKeyframes($this->write($bytes));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($result->getValue());
    }

    /** @return iterable<string, array{string, string}> */
    public static function damagedFiles(): iterable
    {
        $whole = Mp4Fixture::bytes([1, 49], moovAtTheEnd: false);
        yield 'cut off inside its moov' => [substr($whole, 0, 400), 'does not fit in the file'];
        yield 'a box smaller than its header' => [substr($whole, 0, 20) . pack('N', 4) . 'moov' . substr($whole, 28), 'does not fit in the file'];
        yield 'a box of 2^63 bytes' => [substr($whole, 0, 20) . pack('N', 1) . 'mdat' . "\x80" . str_repeat("\0", 30), 'does not fit in the file'];
        yield 'an stss with more entries than it holds' => [
            Mp4Fixture::bytes([1, 49], tables: ['stss' => Mp4Fixture::box('stss', pack('NNN', 0, 0xFFFFFFFF, 1))]), 'The stss table',
        ];
        yield 'an stts with more entries than it holds' => [
            Mp4Fixture::bytes([1, 49], tables: ['stts' => Mp4Fixture::box('stts', pack('NNNN', 0, 0x7FFFFFFF, 240, 1001))]), 'The stts table',
        ];
        yield 'a ctts with more entries than it holds' => [
            Mp4Fixture::bytes([1, 49], tables: ['ctts' => Mp4Fixture::box('ctts', pack('NN', 0, 5))]), 'The ctts table',
        ];
    }

    #[DataProvider('damagedFiles')]
    public function testADamagedFileFailsWithAWarning(string $bytes, string $message): void
    {
        $result = $this->index->videoKeyframes($this->write($bytes));

        self::assertTrue($result->isParsingFailure());
        self::assertStringContainsString($message, $result->getMessage());
    }

    public function testAFileThatCannotBeOpenedFailsWithTheReason(): void
    {
        $result = $this->index->videoKeyframes($this->createTemporaryDirectory('mp4-missing') . '/missing.mp4');

        self::assertTrue($result->isFileSystemFailure());
        self::assertStringStartsWith('Could not open the file: ', $result->getMessage());
    }

    /** A table that claims the most it can while it holds it stays within a few megabytes. */
    public function testALongTableIsNeverInMemoryWhole(): void
    {
        $runs = 300000;
        $path = $this->write(Mp4Fixture::bytes([1, 49], samples: $runs, tables: [
            'stts' => Mp4Fixture::box('stts', pack('NN', 0, $runs) . str_repeat(pack('NN', 1, 1001), $runs)),
        ]));
        memory_reset_peak_usage();
        $before = memory_get_usage();

        self::assertSame([0.0, 48 * self::FRAME], $this->read($path)?->times);
        self::assertLessThan(4 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /** @return list<float>|null */
    private function times(string $bytes): ?array
    {
        return $this->value($bytes)?->times;
    }

    private function value(string $bytes): ?Mp4Keyframes
    {
        return $this->read($this->write($bytes));
    }

    private function read(string $path): ?Mp4Keyframes
    {
        $result = $this->index->videoKeyframes($path);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    private function write(string $bytes): string
    {
        $path = $this->createTemporaryDirectory('mp4-index') . '/video.mp4';
        file_put_contents($path, $bytes);

        return $path;
    }
}
