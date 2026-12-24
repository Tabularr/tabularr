<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Ocr;

use App\MediaProcessing\Subtitles\Ocr\CueColors;
use App\MediaProcessing\Subtitles\Ocr\CueImageMap;
use App\MediaProcessing\Subtitles\Ocr\CueImages;
use App\MediaProcessing\Subtitles\Ocr\CueInk;
use App\MediaProcessing\Subtitles\Ocr\CuePng;
use App\MediaProcessing\Subtitles\Ocr\DvbSubReader;
use App\MediaProcessing\Subtitles\Ocr\OcrReading;
use App\MediaProcessing\Subtitles\Ocr\PgsReader;
use App\MediaProcessing\Subtitles\Ocr\PictureCue;
use App\MediaProcessing\Subtitles\Ocr\VobSubReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\PictureTrackBytes;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/MediaProcessing/Subtitles/Ocr/CueImages.php, CueImageMap.php, CueInk.php, CueLines.php, CuePng.php
 *
 * The images of a few cues come out of their own parts of a track as they do out of the whole track, for
 * each kind of track, as plain ink with the place of each line, and a cue two people speak in keeps its look.
 */
final class CueImagesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return array<string, array{0: string, 1: int}> */
    public static function tracks(): array
    {
        return ['PGS' => ['sup', 1], 'PGS whose colors come once for three cues' => ['sup', 3], 'VobSub' => ['idx', 1], 'DVB' => ['ts', 1]];
    }

    #[DataProvider('tracks')]
    public function testAFewCuesAreDrawnFromTheirOwnPartsOfTheTrack(string $kind, int $perEpoch): void
    {
        $path = $this->track($kind, self::cues(9), $perEpoch);
        $map = self::images()->map($path)->getValue();

        self::assertInstanceOf(CueImageMap::class, $map);
        self::assertCount(9, $map->cues);
        self::assertEquals($map, CueImageMap::fromJson((string) $map->toJson()));

        $whole = self::images()->draw($path, $map, range(0, 8))->getValue();
        // With every other byte of the track gone, only the parts of the cues asked for can give them.
        $file = $kind === 'idx' ? substr($path, 0, -3) . 'sub' : $path;
        $bytes = (string) file_get_contents($file);
        $keep = $kind === 'idx' ? [$map->cues[4]['from'], $map->cues[5]['from']] : [$map->cues[4]['from'], $map->cues[4]['to']];
        $cut = str_repeat("\xAA", strlen($bytes));
        $cut = substr_replace($cut, substr($bytes, 0, $map->header), 0, $map->header);
        file_put_contents($file, substr_replace($cut, substr($bytes, $keep[0], $keep[1] - $keep[0]), $keep[0], $keep[1] - $keep[0]));

        $few = self::images()->draw($path, $map, [4, 99])->getValue();

        self::assertSame([4], array_keys($few));
        self::assertSame($whole[4], $few[4]);
        self::assertSame($map->cues[4]['width'], $few[4]['width']);
    }

    #[DataProvider('tracks')]
    public function testTheMapSaysWhereEachLineStandsAndWhichCueKeepsItsOwnLook(string $kind, int $perEpoch): void
    {
        $cues = [
            [1000, 2000, PictureTrackBytes::lines([5, 3])],
            [3000, 4000, PictureTrackBytes::lines([4, 6], [1 => 3])],
            [5000, 6000, PictureTrackBytes::lines([7])],
        ];
        $map = self::images()->map($this->track($kind, $cues, $perEpoch))->getValue();

        self::assertSame([1000, 3000, 5000], array_column($map->cues, 'start'));
        self::assertSame([
            ['top' => 1, 'bottom' => 13, 'left' => 1, 'right' => 27, 'base' => 13],
            ['top' => 17, 'bottom' => 29, 'left' => 1, 'right' => 15, 'base' => 29],
        ], $map->cues[0]['lines']);
        self::assertSame([false, true, false], array_column($map->cues, 'own'));
        self::assertSame(12, $map->letter);
    }

    public function testADamagedPartIsDrawnFromTheWholeTrack(): void
    {
        $path = $this->track('sup', self::cues(3));
        $map = self::images()->map($path)->getValue();
        $broken = [];
        foreach ($map->cues as $number => $cue) {
            $broken[] = ['from' => $cue['from'] + ($number === 1 ? 7 : 0)] + $cue;
        }

        $images = self::images()->draw($path, new CueImageMap($map->file, $map->letter, 0, $broken), [1])->getValue();

        self::assertSame(self::images()->draw($path, $map, [1])->getValue(), $images);
    }

    public function testATrackThatCannotBeReadIsAFailureInWords(): void
    {
        $path = $this->createTemporaryDirectory('cue-images') . '/broken.sup';
        file_put_contents($path, str_repeat('x', 200));

        $map = self::images()->map($path);

        self::assertTrue($map->isFailure());
        self::assertSame('Could not read the image-based subtitle, because it is not a PGS stream at byte 0.', $map->getMessage());
    }

    public function testTheMapNamesTheTrackAsItsReadingDoes(): void
    {
        $path = $this->track('sup', self::cues(4));
        $cues = (new PgsReader())->read((string) file_get_contents($path));

        self::assertIsArray($cues);
        self::assertSame(OcrReading::trackKeyOf($cues, 'eng'), self::images()->map($path)->getValue()->trackKey('eng'));
    }

    /**
     * Each look as its pixels of clear, edge, letter, and more, with the ink its letters, its edge, and the
     * rest have: letters of any color on any edge, a box behind them, and a shade between the two.
     *
     * @return array<string, array{0: list<array{0: int, 1: int, 2: int, 3: int}>, 1: string, 2: string|null}>
     */
    public static function looks(): array
    {
        [$white, $black, $blue] = [[240, 240, 240, 255], [0, 0, 0, 255], [0, 0, 200, 255]];
        $letter = "\2\2\2\2\2\2\2\1\1\1\1\2\2\1\1\1\1\2\2\2\2\2\2\2";
        $inked = "\0\0\0\0\0\0\0\xFF\xFF\xFF\xFF\0\0\xFF\xFF\xFF\xFF\0\0\0\0\0\0\0";
        $shaded = "\2\2\2\2\2\2\2\1\1\1\3\2\2\1\1\1\3\2\2\2\2\2\2\2";
        $two = "\2\2\2\2\2\2\2\1\1\2\3\2\2\1\1\2\3\2\2\2\2\2\2\2";

        return [
            'white letters with a black edge' => [[$white, $black], $letter, $inked],
            'black letters with a white edge' => [[$black, $white], $letter, $inked],
            'blue letters with a black edge' => [[$blue, $black], $letter, $inked],
            'white letters on a half-clear gray box' => [[$white, [90, 90, 90, 136]], $letter, $inked],
            'a shade between the letters and their edge' => [[$white, $black, [120, 120, 120, 255]], $shaded, "\0\0\0\0\0\0\0\xFF\xFF\xFF\x80\0\0\xFF\xFF\xFF\x80\0\0\0\0\0\0\0"],
            'letters of a second speaker' => [[$white, $black, [240, 240, 0, 255]], $two, null],
            'letters of a second speaker in gray' => [[$white, $black, [130, 130, 130, 255]], $two, null],
        ];
    }

    /** @param list<array{0: int, 1: int, 2: int, 3: int}> $colors */
    #[DataProvider('looks')]
    public function testLettersOfAnyLookBecomePlainInk(array $colors, string $pixels, ?string $ink): void
    {
        self::assertSame($ink, CueInk::of(new PictureCue(0, 1000, 6, 4, str_repeat("\0", 24), 0, new CueColors($pixels, $colors))));
    }

    public function testAnImageIsAPngOfSixteenLevelsOfInkAtHalfTheSizeOfADisc(): void
    {
        $ink = str_repeat("\xFF\xFF\0", 2);

        self::assertSame(["\xFF\0\x7F\0", 2, 2], CuePng::halved("\xFF\xFF\0\xFF\xFF\0\xFF\xFF\0", 3, 3));
        $png = CuePng::ink($ink, 3, 2);
        self::assertSame("\x89PNG\r\n\x1A\n", substr($png, 0, 8));
        self::assertSame(['width' => 3, 'height' => 2, 'depth' => 4, 'kind' => 3], unpack('Nwidth/Nheight/Cdepth/Ckind', $png, 16));
        $chunks = self::chunks($png);
        self::assertSame(['IHDR', 'PLTE', 'tRNS', 'IDAT', 'IEND'], array_keys($chunks));
        self::assertSame("\0\xFF\0\0\xFF\0", gzuncompress($chunks['IDAT']));
        self::assertSame([0, 17, 255], [ord($chunks['tRNS'][0]), ord($chunks['tRNS'][1]), ord($chunks['tRNS'][15])]);
    }

    /** @return array<string, string> The bytes of each part of a PNG by its name, once their check sums hold. */
    private static function chunks(string $png): array
    {
        $chunks = [];
        for ($at = 8; $at < strlen($png); $at += 12 + $length) {
            ['length' => $length] = (array) unpack('Nlength', $png, $at);
            self::assertIsInt($length);
            $chunks[substr($png, $at + 4, 4)] = substr($png, $at + 8, $length);
            self::assertSame([1 => crc32(substr($png, $at + 4, 4 + $length))], unpack('N', $png, $at + 8 + $length));
        }

        return $chunks;
    }

    /** @return list<array{0: int, 1: int, 2: list<list<int>>}> */
    private static function cues(int $count): array
    {
        return array_map(static fn(int $index): array => [1000 + $index * 3000, 3000 + $index * 3000, PictureTrackBytes::lines([3 + $index, 2 + $index % 4])], range(0, $count - 1));
    }

    /** @param list<array{0: int, 1: int, 2: list<list<int>>}> $cues */
    private function track(string $kind, array $cues, int $perEpoch = 1): string
    {
        $path = $this->createTemporaryDirectory('cue-images') . '/track.' . $kind;
        if ($kind === 'idx') {
            [$idx, $sub] = PictureTrackBytes::vobSub($cues);
            file_put_contents($path, $idx);
            file_put_contents(substr($path, 0, -3) . 'sub', $sub);
        } else {
            file_put_contents($path, $kind === 'ts' ? PictureTrackBytes::dvb($cues) : PictureTrackBytes::pgs($cues, $perEpoch));
        }

        return $path;
    }

    private static function images(): CueImages
    {
        return new CueImages(new PgsReader(), new VobSubReader(), new DvbSubReader());
    }
}
