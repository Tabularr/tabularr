<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Ocr;

use App\MediaProcessing\Subtitles\Ocr\CueImageMap;
use App\MediaProcessing\Subtitles\Ocr\CuePictures;
use App\MediaProcessing\Subtitles\Ocr\DvbSubReader;
use App\MediaProcessing\Subtitles\Ocr\PgsReader;
use App\MediaProcessing\Subtitles\Ocr\PictureCue;
use App\MediaProcessing\Subtitles\Ocr\VobSubReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\PictureTrackBytes;

/**
 * Mirrors: src/MediaProcessing/Subtitles/Ocr/CuePictures.php, CueLook.php
 *
 * The pictures of a long film do not fit in the memory of the process that maps them, so a reader keeps none
 * for a map, and only those of the cues a page asks for, and the cues come out the same either way.
 */
final class CuePicturesTest extends TestCase
{
    /** @return array<string, array{0: \Closure(CuePictures): (list<PictureCue>|string)}> */
    public static function readers(): array
    {
        $cues = [
            [1000, 2000, PictureTrackBytes::lines([5, 3])],
            // The same picture right after the cue before it is one cue with it.
            [2000, 3000, PictureTrackBytes::lines([5, 3])],
            [4000, 5000, PictureTrackBytes::lines([4, 6], [1 => 3])],
            [6000, 7000, PictureTrackBytes::lines([7])],
        ];
        [$idx, $sub] = PictureTrackBytes::vobSub($cues);

        return [
            'PGS' => [static fn(CuePictures $pictures): array|string => (new PgsReader())->read(PictureTrackBytes::pgs($cues), $pictures)],
            'VobSub' => [static fn(CuePictures $pictures): array|string => (new VobSubReader())->read($idx, $sub, $pictures)],
            'DVB' => [static fn(CuePictures $pictures): array|string => (new DvbSubReader())->read(PictureTrackBytes::dvb($cues), $pictures)],
        ];
    }

    /** @param \Closure(CuePictures): (list<PictureCue>|string) $read */
    #[DataProvider('readers')]
    public function testAMapIsMadeWithoutKeepingAPicture(\Closure $read): void
    {
        $whole = $read(CuePictures::colors());
        $looks = $read(CuePictures::looks());

        self::assertIsArray($whole);
        self::assertIsArray($looks);
        self::assertCount(3, $looks);
        foreach ($looks as $cue) {
            self::assertSame('', $cue->gray());
            self::assertNull($cue->colors);
        }
        self::assertSame(CueImageMap::of('images', $whole)->toJson(), CueImageMap::of('images', $looks)->toJson());
    }

    /** @param \Closure(CuePictures): (list<PictureCue>|string) $read */
    #[DataProvider('readers')]
    public function testOnlyThePicturesAskedForAreKept(\Closure $read): void
    {
        $whole = $read(CuePictures::colors());
        self::assertIsArray($whole);

        $few = $read(CuePictures::colors([$whole[1]->to => true]));

        self::assertIsArray($few);
        self::assertSame(array_map(self::times(...), $whole), array_map(self::times(...), $few));
        self::assertSame([null, $whole[1]->colors?->pixels(), null], array_map(static fn(PictureCue $cue): ?string => $cue->colors?->pixels(), $few));
    }

    /** @return array{0: int, 1: int, 2: int, 3: int} */
    private static function times(PictureCue $cue): array
    {
        return [$cue->startMs, $cue->endMs, $cue->width, $cue->height];
    }
}
