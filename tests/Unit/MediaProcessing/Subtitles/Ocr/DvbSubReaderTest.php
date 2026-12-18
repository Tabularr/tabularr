<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Ocr;

use App\MediaProcessing\Subtitles\Ocr\DvbSubReader;
use App\MediaProcessing\Subtitles\Ocr\PictureCue;
use PHPUnit\Framework\TestCase;

/**
 * The DVB reader turns a television recording's subtitle track, as FFmpeg copies it alone into a
 * transport stream, into cues drawn on black: a display set whose regions show something starts a
 * cue, the next display set or the page's time out ends it, and the picture is gray over black,
 * cropped to what it shows. A damaged stream gives a reason or fewer cues, never an exception, a
 * loop, or memory beyond what the frame needs.
 */
final class DvbSubReaderTest extends TestCase
{
    /** White and black, fully opaque, in BT.601 studio-range Y, Cr, Cb, and transparency. */
    private const array WHITE = [235, 128, 128, 0];
    private const array BLACK = [16, 128, 128, 0];

    /** The rows of a 6 by 3 picture whose first row and outer columns are transparent. */
    private const array ROWS = [
        [0, 0, 0, 0, 0, 0],
        [0, 1, 1, 2, 1, 0],
        [0, 2, 1, 1, 1, 0],
    ];

    public function testACueIsDrawnOnBlackAndCroppedToWhatItShows(): void
    {
        $stream = self::ts([
            [90_000, self::picture(self::ROWS, 100, 500)],
            [180_000, self::clear()],
        ]);

        $cues = (new DvbSubReader())->read($stream);

        self::assertIsArray($cues);
        self::assertCount(1, $cues);
        self::assertSame([1000, 2000, 4, 2, 501], [$cues[0]->startMs, $cues[0]->endMs, $cues[0]->width, $cues[0]->height, $cues[0]->top]);
        self::assertSame("\xFF\xFF\x00\xFF\x00\xFF\xFF\xFF", $cues[0]->gray());
    }

    public function testAPageWithNoLaterDisplaySetShowsUntilItsTimeOut(): void
    {
        $cues = (new DvbSubReader())->read(self::ts([[90_000, self::picture(self::ROWS, 0, 0, timeout: 4)]]));

        self::assertIsArray($cues);
        self::assertSame([[1000, 5000]], self::times($cues));
    }

    public function testATimeOutEndsACueBeforeTheNextDisplaySet(): void
    {
        $stream = self::ts([
            [90_000, self::picture(self::ROWS, 0, 0, timeout: 2)],
            [900_000, self::clear()],
        ]);

        $cues = (new DvbSubReader())->read($stream);

        self::assertIsArray($cues);
        self::assertSame([[1000, 3000]], self::times($cues));
    }

    public function testEachDisplaySetThatShowsAnotherPictureStartsACue(): void
    {
        $other = [[1, 1], [1, 1]];
        $stream = self::ts([
            [90_000, self::picture(self::ROWS, 0, 0)],
            [180_000, self::picture($other, 0, 0)],
            [270_000, self::clear()],
            [360_000, self::picture(self::ROWS, 0, 0)],
            [450_000, self::clear()],
        ]);

        $cues = (new DvbSubReader())->read($stream);

        self::assertIsArray($cues);
        self::assertSame([[1000, 2000], [2000, 3000], [4000, 5000]], self::times($cues));
    }

    public function testThePictureDrawnAgainContinuesTheCue(): void
    {
        $stream = self::ts([
            [90_000, self::picture(self::ROWS, 0, 0)],
            [135_000, self::picture(self::ROWS, 0, 0)],
            [180_000, self::clear()],
        ]);

        $cues = (new DvbSubReader())->read($stream);

        self::assertIsArray($cues);
        self::assertSame([[1000, 2000]], self::times($cues));
    }

    public function testFourAndEightBitPixelsAndTheMapOfTwoBitCodesAreDrawn(): void
    {
        // A 4-bit region: the 2-bit string's codes take the default map 0, 7, 8, 15, and the color
        // table names 15 white and 8 black; a 4-bit string's code 15 is white too.
        $four = self::segment(0x14, self::displayDefinition(720, 576))
            . self::segment(0x10, self::pageComposition(10, [[1, 10, 20]]))
            . self::segment(0x11, self::regionComposition(1, 3, 2, depth: 2, objects: [[7, 0, 0]]))
            . self::segment(0x12, self::colorTable([[15, 0x40, self::WHITE], [8, 0x40, self::BLACK]]))
            . self::segment(0x13, self::object(7, [self::fourBitLine([15, 8, 15])], [self::twoBitLine([3, 2, 3])]))
            . self::segment(0x80, '');
        $eight = self::segment(0x10, self::pageComposition(10, [[2, 10, 20]], state: 2))
            . self::segment(0x11, self::regionComposition(2, 2, 1, depth: 3, objects: [[8, 0, 0]]))
            . self::segment(0x12, self::colorTable([[200, 0x20, self::WHITE]]))
            . self::segment(0x13, self::object(8, [self::eightBitLine([200, 200])], []))
            . self::segment(0x80, '');

        $cues = (new DvbSubReader())->read(self::ts([[90_000, $four], [180_000, $eight], [270_000, self::clear()]]));

        self::assertIsArray($cues);
        self::assertCount(2, $cues);
        self::assertSame([3, 2, 20], [$cues[0]->width, $cues[0]->height, $cues[0]->top]);
        self::assertSame("\xFF\x00\xFF\xFF\x00\xFF", $cues[0]->gray());
        self::assertSame("\xFF\xFF", $cues[1]->gray());
    }

    public function testARunOfOneCodeFillsItsPixels(): void
    {
        // Twelve white pixels as one run of the 2-bit string's long run code.
        $line = self::bitsToBytes('00' . '0' . '0' . '10' . '0000' . '01' . '00' . '0' . '0' . '00');
        $sets = self::segment(0x10, self::pageComposition(10, [[1, 0, 0]]))
            . self::segment(0x11, self::regionComposition(1, 20, 1, depth: 1, objects: [[1, 0, 0]]))
            . self::segment(0x12, self::colorTable([[1, 0x80, self::WHITE]]))
            . self::segment(0x13, self::object(1, ["\x10" . $line . "\xF0"], []))
            . self::segment(0x80, '');

        $cues = (new DvbSubReader())->read(self::ts([[90_000, $sets]]));

        self::assertIsArray($cues);
        self::assertSame(str_repeat("\xFF", 12), $cues[0]->gray());
    }

    public function testOnlyTheCompositionPageTheStreamNamesIsRead(): void
    {
        // Page 2 is another language of the same packets, which the descriptor does not name.
        $stream = self::ts([
            [90_000, self::picture([[1, 1]], 0, 0, page: 2) . self::picture(self::ROWS, 100, 500)],
            [180_000, self::clear()],
        ]);

        $cues = (new DvbSubReader())->read($stream);

        self::assertIsArray($cues);
        self::assertCount(1, $cues);
        self::assertSame(4, $cues[0]->width);
    }

    public function testAStreamWithoutAProgramMapReadsTheFirstSubtitleStream(): void
    {
        $stream = self::ts([[90_000, self::picture(self::ROWS, 0, 0)], [180_000, self::clear()]], tables: false);

        $cues = (new DvbSubReader())->read($stream);

        self::assertIsArray($cues);
        self::assertSame([[1000, 2000]], self::times($cues));
    }

    public function testARegionLargerThanTheFrameIsNotKept(): void
    {
        $sets = self::segment(0x10, self::pageComposition(10, [[1, 0, 0]]))
            . self::segment(0x11, self::regionComposition(1, 721, 10, depth: 1, objects: [[1, 0, 0]]))
            . self::segment(0x12, self::colorTable([[1, 0x80, self::WHITE]]))
            . self::segment(0x13, self::object(1, [self::twoBitLine([1, 1])], []))
            . self::segment(0x80, '');

        self::assertSame([], (new DvbSubReader())->read(self::ts([[90_000, $sets]])));
    }

    public function testInputThatIsNoTransportStreamIsRefused(): void
    {
        $reader = new DvbSubReader();

        self::assertSame('it is not an MPEG transport stream', $reader->read(''));
        self::assertSame('it is not an MPEG transport stream', $reader->read(str_repeat("\x00", 1000)));
        self::assertSame('it is not an MPEG transport stream', $reader->read(str_repeat('G', 100)));
    }

    public function testEveryTruncationAndFlippedByteEndsWithCuesOrAReason(): void
    {
        $stream = self::ts([
            [90_000, self::picture(self::ROWS, 100, 500)],
            [180_000, self::clear()],
            [270_000, self::picture([[1, 2, 3, 1], [3, 3, 3, 3]], 50, 400)],
            [360_000, self::clear()],
        ]);
        $reader = new DvbSubReader();
        for ($cut = 0; $cut <= strlen($stream); $cut += 7) {
            $result = $reader->read(substr($stream, 0, $cut));
            self::assertTrue(is_array($result) || $result !== '', 'A refusal names its reason.');
        }
        mt_srand(766);
        for ($i = 0; $i < 3000; $i++) {
            $damaged = $stream;
            for ($flips = mt_rand(1, 8); $flips > 0; $flips--) {
                $damaged[mt_rand(0, strlen($damaged) - 1)] = chr(mt_rand(0, 255));
            }
            $result = $reader->read($damaged);
            self::assertTrue(is_array($result) || $result !== '', 'A refusal names its reason.');
        }
    }

    public function testADamagedStreamThatNamesHugeRegionsStaysWithinTheFrame(): void
    {
        // A display definition of the largest frame and 200 regions of it, each with an object
        // whose runs never end: the regions together stay within two frames.
        $sets = self::segment(0x14, self::displayDefinition(4096, 4096));
        $regions = [];
        for ($id = 0; $id < 200; $id++) {
            $regions[] = [$id, 0, 0];
            $sets .= self::segment(0x11, self::regionComposition($id, 4096, 4096, depth: 3, objects: [[1, 0, 0]]));
        }
        $sets = self::segment(0x10, self::pageComposition(10, $regions)) . $sets
            . self::segment(0x13, self::object(1, ["\x12" . str_repeat("\x00\xFF\xFF", 2000)], []))
            . self::segment(0x80, '');
        $before = memory_get_usage();

        $cues = (new DvbSubReader())->read(self::ts([[90_000, $sets]]));

        self::assertIsArray($cues);
        self::assertLessThan(200 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /**
     * @param list<PictureCue> $cues
     * @return list<array{0: int, 1: int}>
     */
    private static function times(array $cues): array
    {
        return array_map(static fn(PictureCue $cue): array => [$cue->startMs, $cue->endMs], $cues);
    }

    /**
     * A display set of one 2-bit region showing `$rows` at `$x`, `$y`, white for code 1 and black for 2.
     *
     * @param list<list<int>> $rows
     */
    private static function picture(array $rows, int $x, int $y, int $timeout = 10, int $page = 1): string
    {
        $top = [];
        $bottom = [];
        foreach ($rows as $index => $row) {
            if ($index % 2 === 0) {
                $top[] = self::twoBitLine($row);
            } else {
                $bottom[] = self::twoBitLine($row);
            }
        }

        return self::segment(0x10, self::pageComposition($timeout, [[1, $x, $y]], state: 1), $page)
            . self::segment(0x11, self::regionComposition(1, count($rows[0]), count($rows), depth: 1, objects: [[1, 0, 0]]), $page)
            . self::segment(0x12, self::colorTable([[1, 0x80, self::WHITE], [2, 0x80, self::BLACK]]), $page)
            . self::segment(0x13, self::object(1, $top, $bottom), $page)
            . self::segment(0x80, '', $page);
    }

    /** A display set whose page shows no region. */
    private static function clear(): string
    {
        return self::segment(0x10, self::pageComposition(10, [])) . self::segment(0x80, '');
    }

    private static function segment(int $type, string $body, int $page = 1): string
    {
        return "\x0F" . self::byte($type) . pack('n', $page) . pack('n', strlen($body)) . $body;
    }

    /** @param list<array{0: int, 1: int, 2: int}> $regions */
    private static function pageComposition(int $timeout, array $regions, int $state = 0): string
    {
        $body = self::byte($timeout) . self::byte($state << 2);
        foreach ($regions as [$id, $x, $y]) {
            $body .= self::byte($id) . "\x00" . pack('n', $x) . pack('n', $y);
        }

        return $body;
    }

    /** @param list<array{0: int, 1: int, 2: int}> $objects */
    private static function regionComposition(int $id, int $width, int $height, int $depth, array $objects): string
    {
        $body = self::byte($id) . "\x00" . pack('n', $width) . pack('n', $height) . self::byte($depth << 2) . "\x00" . "\x00\x00";
        foreach ($objects as [$objectId, $x, $y]) {
            $body .= pack('n', $objectId) . self::byte($x >> 8) . self::byte($x & 0xFF) . self::byte($y >> 8) . self::byte($y & 0xFF);
        }

        return $body;
    }

    /** @param list<array{0: int, 1: int, 2: array{0: int, 1: int, 2: int, 3: int}}> $entries */
    private static function colorTable(array $entries): string
    {
        $body = "\x00\x00";
        foreach ($entries as [$entry, $depthFlag, [$y, $cr, $cb, $t]]) {
            $body .= self::byte($entry) . self::byte($depthFlag | 1) . self::byte($y) . self::byte($cr) . self::byte($cb) . self::byte($t);
        }

        return $body;
    }

    /**
     * @param list<string> $top The even lines' pixel strings.
     * @param list<string> $bottom The odd lines'.
     */
    private static function object(int $id, array $top, array $bottom): string
    {
        $topData = implode('', $top);
        $bottomData = implode('', $bottom);

        return pack('n', $id) . "\x00" . pack('n', strlen($topData)) . pack('n', strlen($bottomData)) . $topData . $bottomData;
    }

    private static function displayDefinition(int $width, int $height): string
    {
        return "\x00" . pack('n', $width - 1) . pack('n', $height - 1);
    }

    /** @param list<int> $codes */
    private static function twoBitLine(array $codes): string
    {
        $bits = '';
        foreach ($codes as $code) {
            $bits .= $code === 0 ? '0001' : sprintf('%02b', $code);
        }

        return "\x10" . self::bitsToBytes($bits . '000000') . "\xF0";
    }

    /** @param list<int> $codes */
    private static function fourBitLine(array $codes): string
    {
        $bits = '';
        foreach ($codes as $code) {
            $bits .= $code === 0 ? '00001100' : sprintf('%04b', $code);
        }

        return "\x11" . self::bitsToBytes($bits . '00000000') . "\xF0";
    }

    /** @param list<int> $codes */
    private static function eightBitLine(array $codes): string
    {
        return "\x12" . implode('', array_map(self::byte(...), $codes)) . "\x00\x00" . "\xF0";
    }

    private static function bitsToBytes(string $bits): string
    {
        $bits = str_pad($bits, (int) ceil(strlen($bits) / 8) * 8, '0');

        return implode('', array_map(static fn(string $byte): string => self::byte((int) bindec($byte)), str_split($bits, 8)));
    }

    /**
     * A transport stream of one subtitle stream on packet id 0x100: its program tables, which
     * name page 1 to compose and to share, unless `$tables` is false, and a PES packet for each
     * display set at its time in 90 kHz ticks.
     *
     * @param list<array{0: int, 1: string}> $sets
     */
    private static function ts(array $sets, bool $tables = true): string
    {
        $out = '';
        if ($tables) {
            $pat = "\x00\xB0\x0D\x00\x01\xC1\x00\x00\x00\x01\xF0\x00" . "\x00\x00\x00\x00";
            $out .= self::packets(0, "\x00" . $pat);
            $pmt = "\x02\xB0\x1C\x00\x01\xC1\x00\x00\xE1\x00\xF0\x00"
                . "\x06\xE1\x00\xF0\x0A" . "\x59\x08eng\x10\x00\x01\x00\x01" . "\x00\x00\x00\x00";
            $out .= self::packets(0x1000, "\x00" . $pmt);
        }
        foreach ($sets as [$pts, $segments]) {
            $data = "\x20\x00" . $segments . "\xFF";
            $pes = "\x00\x00\x01\xBD" . pack('n', strlen($data) + 8) . "\x81\x80\x05" . self::pts($pts) . $data;
            $out .= self::packets(0x100, $pes);
        }

        return $out;
    }

    /** The payload split into packets of `$pid`, the last one filled by an adaptation field. */
    private static function packets(int $pid, string $payload): string
    {
        $out = '';
        $first = true;
        foreach (str_split($payload, 184) as $chunk) {
            $header = "\x47" . self::byte(($first ? 0x40 : 0) | ($pid >> 8)) . self::byte($pid & 0xFF);
            $first = false;
            if (strlen($chunk) === 184) {
                $out .= $header . "\x10" . $chunk;
                continue;
            }
            $stuffing = 183 - strlen($chunk);
            $adaptation = $stuffing === 0 ? "\x00" : self::byte($stuffing) . "\x00" . str_repeat("\xFF", $stuffing - 1);
            $out .= $header . "\x30" . $adaptation . $chunk;
        }

        return $out;
    }

    private static function pts(int $pts): string
    {
        return self::byte(0x21 | (($pts >> 29) & 0x0E)) . self::byte(($pts >> 22) & 0xFF) . self::byte((($pts >> 14) & 0xFE) | 1)
            . self::byte(($pts >> 7) & 0xFF) . self::byte((($pts << 1) & 0xFE) | 1);
    }

    /** The low eight bits of a value as one byte. */
    private static function byte(int $value): string
    {
        return chr($value & 0xFF);
    }
}
