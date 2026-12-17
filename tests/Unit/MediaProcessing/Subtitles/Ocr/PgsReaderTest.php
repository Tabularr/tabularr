<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Ocr;

use App\MediaProcessing\Subtitles\Ocr\PgsReader;
use App\MediaProcessing\Subtitles\Ocr\PictureCue;
use PHPUnit\Framework\TestCase;

/**
 * The PGS reader turns a Blu-ray subtitle stream into cues drawn on black: each display set that
 * shows objects starts a cue, the next display set ends it, a palette-only update continues it,
 * and the picture is gray over black, cropped to what it shows.
 */
final class PgsReaderTest extends TestCase
{
    /** White, fully opaque, in BT.709 studio-range Y, Cr, Cb. */
    private const array WHITE = [235, 128, 128, 255];

    /** Black, fully opaque, the edge around a letter. */
    private const array BLACK = [16, 128, 128, 255];

    public function testACueIsDrawnOnBlackAndCroppedToWhatItShows(): void
    {
        // A 6 x 3 object whose first and last columns and first row are transparent, so the cue is
        // the 4 x 2 block of white and black it shows, at x 101 and y 901 of the frame.
        $rows = [
            [0, 0, 0, 0, 0, 0],
            [0, 1, 1, 2, 1, 0],
            [0, 2, 1, 1, 1, 0],
        ];
        $stream = self::displaySet(90_000, [[1, 100, 900]], [1 => self::WHITE, 2 => self::BLACK], [1 => $rows])
            . self::displaySet(180_000, [], [], []);

        $cues = (new PgsReader())->read($stream);

        self::assertIsArray($cues);
        self::assertCount(1, $cues);
        self::assertSame([1000, 2000, 4, 2, 901], [$cues[0]->startMs, $cues[0]->endMs, $cues[0]->width, $cues[0]->height, $cues[0]->top]);
        self::assertSame("\xFF\xFF\x00\xFF\x00\xFF\xFF\xFF", $cues[0]->gray);
    }

    public function testAPaletteOnlyUpdateContinuesTheCueAndTheNextCueStartsAnew(): void
    {
        $rows = [[1, 1], [1, 1]];
        $stream = self::displaySet(90_000, [[1, 0, 0]], [1 => self::WHITE], [1 => $rows])
            . self::displaySet(135_000, [[1, 0, 0]], [1 => [180, 128, 128, 255]], [], paletteOnly: true)
            . self::displaySet(180_000, [], [], [])
            . self::displaySet(270_000, [[1, 0, 0]], [1 => self::WHITE], [1 => $rows])
            . self::displaySet(360_000, [], [], []);

        $cues = (new PgsReader())->read($stream);

        self::assertIsArray($cues);
        self::assertSame([[1000, 2000], [3000, 4000]], array_map(static fn(PictureCue $cue): array => [$cue->startMs, $cue->endMs], $cues));
    }

    public function testTwoObjectsOfOneCueAreDrawnInTheirPlaces(): void
    {
        $stream = self::displaySet(90_000, [[1, 10, 10], [2, 10, 14]], [1 => self::WHITE], [1 => [[1, 1]], 2 => [[1, 1]]])
            . self::displaySet(180_000, [], [], []);

        $cues = (new PgsReader())->read($stream);

        self::assertIsArray($cues);
        self::assertSame([2, 5], [$cues[0]->width, $cues[0]->height]);
        self::assertSame("\xFF\xFF" . "\x00\x00" . "\x00\x00" . "\x00\x00" . "\xFF\xFF", $cues[0]->gray);
    }

    public function testTheMarginIsBlackAroundThePicture(): void
    {
        $pgm = (new PictureCue(0, 1, 2, 1, "\xFF\xFF"))->pgm(1);

        self::assertSame("P5\n4 3\n255\n" . "\x00\x00\x00\x00" . "\x00\xFF\xFF\x00" . "\x00\x00\x00\x00", $pgm);
    }

    public function testAStreamThatIsNotPgsIsRefused(): void
    {
        self::assertSame('it is not a PGS stream at byte 0', (new PgsReader())->read(str_repeat('x', 40)));
    }

    /**
     * One display set: a presentation segment placing each object, a palette, the objects as
     * run-length code, and the end segment.
     *
     * @param list<array{0: int, 1: int, 2: int}> $placed Object id, x, and y.
     * @param array<int, array{0: int, 1: int, 2: int, 3: int}> $palette
     * @param array<int, list<list<int>>> $objects Each object's rows of palette indexes.
     */
    private static function displaySet(int $pts, array $placed, array $palette, array $objects, bool $paletteOnly = false): string
    {
        $pcs = pack('nnCnCCCC', 1920, 1080, 0x10, 1, $placed === [] ? 0 : 0x80, $paletteOnly ? 0x80 : 0, 0, count($placed));
        foreach ($placed as [$id, $x, $y]) {
            $pcs .= pack('nCCnn', $id, 0, 0, $x, $y);
        }
        $out = self::segment(0x16, $pts, $pcs);
        if ($palette !== []) {
            $pds = "\x00\x00";
            foreach ($palette as $index => [$y, $cr, $cb, $alpha]) {
                $pds .= pack('CCCCC', $index, $y, $cr, $cb, $alpha);
            }
            $out .= self::segment(0x14, $pts, $pds);
        }
        foreach ($objects as $id => $rows) {
            $code = '';
            foreach ($rows as $row) {
                foreach ($row as $index) {
                    // A pixel of index 0 is a run of one, and any other index is its own byte.
                    $code .= $index === 0 ? "\x00\x01" : chr($index);
                }
                $code .= "\x00\x00";
            }
            $data = pack('nn', count($rows[0]), count($rows)) . $code;
            $length = strlen($data);
            $out .= self::segment(0x15, $pts, pack('nCC', $id, 0, 0xC0) . chr($length >> 16) . chr(($length >> 8) & 0xFF) . chr($length & 0xFF) . $data);
        }

        return $out . self::segment(0x80, $pts, '');
    }

    private static function segment(int $type, int $pts, string $body): string
    {
        return 'PG' . pack('NNCn', $pts, 0, $type, strlen($body)) . $body;
    }
}
