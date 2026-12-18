<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Ocr;

use App\MediaProcessing\Subtitles\Ocr\PictureCue;
use App\MediaProcessing\Subtitles\Ocr\VobSubReader;
use PHPUnit\Framework\TestCase;

/**
 * The VobSub reader turns a DVD subtitle track, an `.idx` file and its `.sub` file, into cues drawn
 * on black: each unit's start and stop give the cue's times after the index's timestamp, its two
 * fields of run-length code give the picture's even and odd lines, and its colors and opacities
 * turn the four pixel values into gray over black, cropped to what shows.
 */
final class VobSubReaderTest extends TestCase
{
    /** Palette entry 1 is white and entry 2 black, and every other entry gray. */
    private const string PALETTE = '808080, ffffff, 000000, 808080, 808080, 808080, 808080, 808080, 808080, 808080, 808080, 808080, 808080, 808080, 808080, 808080';

    public function testACueIsDrawnOnBlackAndCroppedToWhatItShows(): void
    {
        // Value 0 is the transparent background, 1 the white letter, 2 its black edge, so the cue
        // is the 4 x 3 block the letter and its edge cover, at y 401 of the frame.
        $rows = [
            [0, 0, 0, 0, 0, 0],
            [0, 1, 1, 2, 1, 0],
            [0, 2, 1, 1, 1, 0],
            [0, 1, 0, 0, 1, 0],
            [0, 0, 0, 0, 0, 0],
        ];
        [$idx, $sub] = self::track([[1000, self::unit($rows, 10, 400, startMs: 0, stopMs: 1536)]]);

        $cues = (new VobSubReader())->read($idx, $sub);

        self::assertIsArray($cues);
        self::assertCount(1, $cues);
        self::assertSame([1000, 2536, 4, 3, 401], [$cues[0]->startMs, $cues[0]->endMs, $cues[0]->width, $cues[0]->height, $cues[0]->top]);
        self::assertSame("\xFF\xFF\x00\xFF" . "\x00\xFF\xFF\xFF" . "\xFF\x00\x00\xFF", $cues[0]->gray());
    }

    public function testARunLongerThanAFewPixelsKeepsItsLength(): void
    {
        // Runs of 70 and 20 pixels take the four and three nibble codes.
        $row = array_merge(array_fill(0, 70, 1), array_fill(0, 20, 2), [1]);
        [$idx, $sub] = self::track([[0, self::unit([$row, $row], 0, 0, startMs: 0, stopMs: 1000)]]);

        $cues = (new VobSubReader())->read($idx, $sub);

        self::assertIsArray($cues);
        self::assertSame(91, $cues[0]->width);
        self::assertSame(str_repeat(str_repeat("\xFF", 70) . str_repeat("\x00", 20) . "\xFF", 2), $cues[0]->gray());
    }

    public function testAUnitSplitAcrossPacketsIsPutBackTogether(): void
    {
        $rows = [array_fill(0, 40, 1), array_fill(0, 40, 2), array_fill(0, 40, 1)];
        [$idx, $sub] = self::track([[2000, self::unit($rows, 0, 0, startMs: 0, stopMs: 1024)]], packetBytes: 7);

        $cues = (new VobSubReader())->read($idx, $sub);

        self::assertIsArray($cues);
        self::assertSame([2000, 3024, 40, 3], [$cues[0]->startMs, $cues[0]->endMs, $cues[0]->width, $cues[0]->height]);
    }

    public function testACueWithNoStopEndsAtTheNextCueAndTheLastAfterFiveSeconds(): void
    {
        $rows = [[1, 1], [1, 1]];
        $other = [[1, 2], [2, 1]];
        [$idx, $sub] = self::track([
            [1000, self::unit($rows, 0, 0, startMs: 0, stopMs: null)],
            [3000, self::unit($other, 0, 0, startMs: 0, stopMs: null)],
        ]);

        $cues = (new VobSubReader())->read($idx, $sub);

        self::assertIsArray($cues);
        self::assertSame([[1000, 3000], [3000, 8000]], array_map(static fn(PictureCue $cue): array => [$cue->startMs, $cue->endMs], $cues));
    }

    public function testTheIndexDelayMovesTheCuesAfterIt(): void
    {
        [$idx, $sub] = self::track([[1000, self::unit([[1, 1]], 0, 0, startMs: 0, stopMs: 512)]]);
        $idx = str_replace('timestamp:', "delay: 00:00:02:000\ntimestamp:", $idx);

        $cues = (new VobSubReader())->read($idx, $sub);

        self::assertIsArray($cues);
        self::assertSame([3000, 3512], [$cues[0]->startMs, $cues[0]->endMs]);
    }

    public function testAHalfOpaquePixelIsHalfAsBright(): void
    {
        [$idx, $sub] = self::track([[0, self::unit([[1, 1]], 0, 0, startMs: 0, stopMs: 500, alphas: [0, 7, 15, 15])]]);

        $cues = (new VobSubReader())->read($idx, $sub);

        self::assertIsArray($cues);
        self::assertSame(chr((int) round(255 * 7 / 15)) . chr((int) round(255 * 7 / 15)), $cues[0]->gray());
    }

    public function testAnIndexWithoutAPaletteIsNotRead(): void
    {
        self::assertSame('its index file names no palette', (new VobSubReader())->read("size: 720x480\n", ''));
    }

    public function testAUnitThatShowsNothingIsNoCue(): void
    {
        [$idx, $sub] = self::track([[0, self::unit([[0, 0], [0, 0]], 0, 0, startMs: 0, stopMs: 500)]]);

        self::assertSame([], (new VobSubReader())->read($idx, $sub));
    }

    /**
     * A time or a file position past any video, as a damaged index can hold, leaves its line out
     * rather than ending the read, and the cues of the other lines are read.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('damagedIndexLines')]
    public function testAnIndexLineWithANumberPastAnyVideoIsLeftOut(string $from, string $to): void
    {
        [$idx, $sub] = self::track([
            [1000, self::unit([[1, 1]], 0, 0, startMs: 0, stopMs: 500)],
            [3000, self::unit([[1, 2]], 0, 0, startMs: 0, stopMs: 500)],
        ]);
        $damaged = preg_replace('/' . preg_quote($from, '/') . '/', $to, $idx, 1);
        self::assertIsString($damaged);
        self::assertNotSame($idx, $damaged);

        $cues = (new VobSubReader())->read($damaged, $sub);

        self::assertIsArray($cues);
        self::assertSame([3000], array_map(static fn(PictureCue $cue): int => $cue->startMs, $cues));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function damagedIndexLines(): array
    {
        return [
            'a timestamp of 20 digits' => ['timestamp: 00', 'timestamp: 99999999999999999999'],
            'a file position of 22 digits' => ['filepos: 000000000', 'filepos: ffffffffffffffffffffff'],
        ];
    }

    public function testADelayPastAnyVideoIsLeftOut(): void
    {
        [$idx, $sub] = self::track([[1000, self::unit([[1, 1]], 0, 0, startMs: 0, stopMs: 500)]]);
        $idx = str_replace('timestamp:', "delay: 99999999999999999999:00:00:000\ntimestamp:", $idx);

        $cues = (new VobSubReader())->read($idx, $sub);

        self::assertIsArray($cues);
        self::assertSame([1000], array_map(static fn(PictureCue $cue): int => $cue->startMs, $cues));
    }

    public function testAnAreaLargerThanTheVideoFrameIsNoCue(): void
    {
        // The index names a 720 x 480 frame, so a unit drawn over 4096 x 4096 pixels is not a cue.
        [$idx, $sub] = self::track([[0, self::unit([[1, 1]], 0, 0, startMs: 0, stopMs: 500, area: [0, 4095, 0, 4095])]]);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $cues = (new VobSubReader())->read($idx, $sub);

        self::assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $before);
        self::assertSame([], $cues);
    }

    public function testCuesThatFillTheFrameAreHeldInLittleMemory(): void
    {
        // 400 cues whose background shows over the whole 720 x 480 frame would hold 138 MB of
        // pictures as they are, which a track of a damaged file can list.
        $unit = self::unit([[1, 1]], 0, 0, startMs: 0, stopMs: 500, alphas: [15, 15, 15, 15], area: [0, 719, 0, 479]);
        $units = [];
        for ($i = 0; $i < 400; $i++) {
            $units[] = [$i * 1000, $unit];
        }
        [$idx, $sub] = self::track($units);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $cues = (new VobSubReader())->read($idx, $sub);

        self::assertIsArray($cues);
        self::assertCount(400, $cues);
        self::assertLessThan(32 * 1024 * 1024, memory_get_peak_usage() - $before);
        self::assertSame(720 * 480, strlen($cues[399]->gray()));
    }

    /**
     * An `.idx` text and a `.sub` stream holding each unit at its time.
     *
     * @param list<array{0: int, 1: string}> $units
     * @param positive-int $packetBytes
     * @return array{0: string, 1: string}
     */
    private static function track(array $units, int $packetBytes = 2000): array
    {
        $idx = "# VobSub index file, v7\nsize: 720x480\npalette: " . self::PALETTE . "\nid: en, index: 0\n";
        $sub = '';
        foreach ($units as [$ms, $unit]) {
            $idx .= sprintf("timestamp: %02d:%02d:%02d:%03d, filepos: %09x\n", intdiv($ms, 3_600_000), intdiv($ms, 60_000) % 60, intdiv($ms, 1000) % 60, $ms % 1000, strlen($sub));
            foreach (str_split($unit, $packetBytes) as $part) {
                $pes = "\x81\x80\x05" . "\x21\x00\x01\x00\x01" . "\x20" . $part;
                $sub .= "\0\0\1\xBA\x44\x00\x04\x00\x04\x01\x01\x89\xC3\xF8" . "\0\0\1\xBD" . pack('n', strlen($pes)) . $pes;
            }
        }

        return [$idx, $sub];
    }

    /**
     * A subpicture unit drawing `$rows` at x, y with palette entries 0 to 3 for the four values.
     *
     * @param list<list<int>> $rows
     * @param list<int> $alphas The opacity of values 0 to 3.
     * @param array{0: int, 1: int, 2: int, 3: int}|null $area x1, x2, y1, and y2 of the area the unit draws over, or null for the rows' own.
     */
    private static function unit(array $rows, int $x, int $y, int $startMs, ?int $stopMs, array $alphas = [0, 15, 15, 15], ?array $area = null): string
    {
        $width = count($rows[0]);
        $height = count($rows);
        $even = self::field(array_values(array_filter($rows, static fn(int $index): bool => $index % 2 === 0, ARRAY_FILTER_USE_KEY)), $width);
        $odd = self::field(array_values(array_filter($rows, static fn(int $index): bool => $index % 2 === 1, ARRAY_FILTER_USE_KEY)), $width);
        $evenAt = 4;
        $oddAt = $evenAt + strlen($even);
        $controlAt = $oddAt + strlen($odd);
        [$x, $x2, $y, $y2] = $area ?? [$x, $x + $width - 1, $y, $y + $height - 1];
        $commands = "\x03" . pack('CC', (3 << 4) | 2, (1 << 4) | 0)
            . "\x04" . pack('CC', ($alphas[3] << 4) | $alphas[2], ($alphas[1] << 4) | $alphas[0])
            . "\x05" . pack('CCCCCC', $x >> 4, (($x & 0x0F) << 4) | ($x2 >> 8), $x2 & 0xFF, $y >> 4, (($y & 0x0F) << 4) | ($y2 >> 8), $y2 & 0xFF)
            . "\x06" . pack('nn', $evenAt, $oddAt)
            . "\x01\xFF";
        $first = $controlAt;
        $second = $first + 4 + strlen($commands);
        $control = $stopMs === null
            ? pack('nn', intdiv($startMs * 90, 1024), $first) . $commands
            : pack('nn', intdiv($startMs * 90, 1024), $second) . $commands . pack('nn', intdiv($stopMs * 90, 1024), $second) . "\x02\xFF";
        $body = $even . $odd . $control;

        return pack('nn', 4 + strlen($body), $controlAt) . $body;
    }

    /**
     * Lines of pixel values as run-length code, each line starting on a whole byte.
     *
     * @param list<list<int>> $rows
     */
    private static function field(array $rows, int $width): string
    {
        $nibbles = [];
        foreach ($rows as $row) {
            $x = 0;
            while ($x < $width) {
                $value = $row[$x];
                $run = 1;
                while ($x + $run < $width && $row[$x + $run] === $value && $run < 255) {
                    $run++;
                }
                $code = ($run << 2) | $value;
                $digits = $run < 4 ? 1 : ($run < 16 ? 2 : ($run < 64 ? 3 : 4));
                for ($digit = $digits - 1; $digit >= 0; $digit--) {
                    $nibbles[] = ($code >> (4 * $digit)) & 0x0F;
                }
                $x += $run;
            }
            if (count($nibbles) % 2 === 1) {
                $nibbles[] = 0;
            }
        }
        $bytes = '';
        for ($i = 0; $i < count($nibbles); $i += 2) {
            $bytes .= pack('C', ($nibbles[$i] << 4) | $nibbles[$i + 1]);
        }

        return $bytes;
    }
}
