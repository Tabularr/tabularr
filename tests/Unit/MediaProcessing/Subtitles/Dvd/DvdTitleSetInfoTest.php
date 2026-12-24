<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Dvd;

use App\MediaProcessing\Subtitles\Dvd\DvdSubtitleStream;
use App\MediaProcessing\Subtitles\Dvd\DvdTitleSetInfo;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\DvdFiles;

/**
 * What an IFO file says of a title set's subtitles, and that a damaged one, or one made to do harm,
 * is read inside its own bytes and in little time.
 */
final class DvdTitleSetInfoTest extends TestCase
{
    public function testEachSubtitleHasItsLanguageAndTheColorsOfItsChain(): void
    {
        $streams = self::info(['en', 'fr'], [['streams' => [[0, 0, 0, 0], [0, 1, 1, 0]], 'cells' => [[0, 99]]]])->subtitlesOf(0, 99);

        self::assertSame([0x20 => 'en', 0x21 => 'fr'], array_map(static fn(DvdSubtitleStream $stream): string => $stream->language, $streams));
        self::assertSame([0xEAEC3C, 0x101010, 0xF0F0F0, 0], array_slice($streams[0x20]->palette, 0, 4));
        self::assertCount(16, $streams[0x20]->palette);
        self::assertSame(
            "# VobSub index file, v7 (do not modify this line!)\nsize: 720x576\npalette: eaec3c, 101010, f0f0f0" . str_repeat(', 000000', 13) . "\nlangidx: 0\n\nid: en, index: 0\n",
            $streams[0x20]->indexHeader(),
        );
    }

    /** A wide video may hold a wide and a letterbox form of one subtitle, which are two substreams of one language. */
    public function testAWideAndALetterboxFormAreOneSubtitle(): void
    {
        $chains = [['streams' => [[0, 0, 1, 0], [0, 2, 3, 0]], 'cells' => [[0, 9]]]];

        self::assertSame([0x20 => 'en', 0x21 => 'en', 0x22 => 'de', 0x23 => 'de'], self::languages(self::info(['en', 'de'], $chains, 0x5E)));
        // Shown in pan and scan alone, the file's letterbox numbers mean nothing.
        self::assertSame([0x20 => 'en', 0x22 => 'de'], self::languages(self::info(['en', 'de'], $chains, 0x5D)));
    }

    /** A 4:3 video names its substream in the first byte, whose other bytes mean nothing. */
    public function testAFourByThreeVideoTakesTheFirstNumber(): void
    {
        $info = self::info(['nl', 'sv'], [['streams' => [[4, 0, 0, 0], [5, 0, 0, 0]], 'cells' => [[0, 9]]]], 0x40);

        self::assertSame([0x24 => 'nl', 0x25 => 'sv'], self::languages($info));
        self::assertSame(480, $info->subtitlesOf(0, 9)[0x24]->height);
    }

    public function testOldCodesAndMissingLanguages(): void
    {
        $chain = ['streams' => array_fill(0, 5, [0, 0, 0, 0]), 'cells' => [[0, 9]]];
        foreach ($chain['streams'] as $i => $numbers) {
            $chain['streams'][$i] = [0, $i, $i, $i];
        }

        self::assertSame([0x20 => 'he', 0x21 => 'id', 0x22 => '', 0x23 => '', 0x24 => ''], self::languages(self::info(['iw', 'in', '', "\xFF\xFF"], [$chain])));
    }

    /** The colors are those of the chain that plays the most of the file, and a chain that plays none of it has no say. */
    public function testTheChainThatPlaysTheMostOfTheFileGivesTheColors(): void
    {
        $chain = static fn(int $y, int $first, int $last): array => ['palette' => [[$y, 128, 128]], 'streams' => [[0, 0, 0, 0]], 'cells' => [[$first, $last]]];
        $info = self::info(['en'], [$chain(60, 0, 40), $chain(120, 41, 99), $chain(200, 100, 900)]);

        self::assertSame(0x797979, $info->subtitlesOf(0, 99)[0x20]->palette[0]);
        self::assertSame(0x333333, $info->subtitlesOf(0, 50)[0x20]->palette[0]);
        self::assertSame([], $info->subtitlesOf(901, 950));
    }

    public function testAChainWithNoColorsSetGivesNone(): void
    {
        self::assertSame([], self::info(['en'], [['palette' => [[16, 128, 128]], 'streams' => [[0, 0, 0, 0]], 'cells' => [[0, 9]]]])->subtitlesOf(0, 9));
    }

    public function testTheMapSaysWhereAUnitStarts(): void
    {
        $info = DvdTitleSetInfo::of(DvdFiles::ifo([], [], [0, 34, 81, 129]));
        self::assertNotNull($info);

        self::assertSame([true, false, true, true, true, false], array_map($info->hasUnitAt(...), [0, 1, 34, 81, 129, 130]));
    }

    public function testWhatIsNoTitleSetIsRefused(): void
    {
        self::assertNull(DvdTitleSetInfo::of(''));
        self::assertNull(DvdTitleSetInfo::of(str_repeat('x', 4096)));
        self::assertNull(DvdTitleSetInfo::of('DVDVIDEO-VTS'));
        self::assertNull(DvdTitleSetInfo::of(str_pad('DVDVIDEO-VMG', 4096, "\0")));
        self::assertNull(DvdTitleSetInfo::of(str_pad('DVDVIDEO-VTS', DvdTitleSetInfo::LARGEST_FILE + 1, "\0")));
    }

    /** No cut and no damage reads past the file's end, which would be a warning and fail the test. */
    public function testEveryCutAndManyDamagesAreReadInsideTheFile(): void
    {
        $ifo = DvdFiles::ifo(['en', 'fr'], [['streams' => [[0, 0, 0, 0], [0, 1, 1, 0]], 'cells' => [[0, 50], [51, 99]]]], [0, 34, 81]);
        for ($length = 0; $length < strlen($ifo); $length += 7) {
            self::assertLessThanOrEqual(33, self::readWhole(substr($ifo, 0, $length)));
        }
        mt_srand(967);
        for ($round = 0; $round < 2000; $round++) {
            $bytes = $ifo;
            for ($i = 0; $i < 12; $i++) {
                // Half the damages fall where the file's offsets and counts are.
                $bytes[$i % 2 === 0 ? mt_rand(0, strlen($ifo) - 1) : [0xCC, 0xE4, 2048, 2056, 2064, 0x254][mt_rand(0, 5)] + mt_rand(0, 3)] = chr(mt_rand(0, 255));
            }
            self::assertLessThanOrEqual(33, self::readWhole($bytes));
        }
    }

    /** A file whose thousands of chains each name 255 cells is left once it asks for more cells than any disc holds. */
    public function testAFileMadeToTakeLongIsLeft(): void
    {
        $chains = 60_000;
        $table = pack('nnN', $chains, 0, 0);
        for ($i = 0; $i < $chains; $i++) {
            $table .= pack('NN', 0, 8 + 8 * $chains + $i);
        }
        $header = substr_replace(str_pad('DVDVIDEO-VTS', 2048, "\0"), pack('N', 1), 0xCC, 4);
        $info = DvdTitleSetInfo::of($header . $table . str_repeat("\xFF", 200_000));
        self::assertNotNull($info);

        self::assertSame([], $info->subtitlesOf(0, PHP_INT_MAX));
    }

    /** Reads the subtitles and the map, and counts what came out, at most the 32 subtitles a title set can hold and the unit asked for. */
    private static function readWhole(string $bytes): int
    {
        $info = DvdTitleSetInfo::of($bytes);

        return $info === null ? 0 : count($info->subtitlesOf(0, 99)) + ($info->hasUnitAt(34) ? 1 : 0);
    }

    /**
     * @param list<string> $languages
     * @param list<array{palette?: list<array{int, int, int}>, streams: array<int, list<int>>, cells: list<array{int, int}>}> $chains
     */
    private static function info(array $languages, array $chains, int $video = 0x5E): DvdTitleSetInfo
    {
        $info = DvdTitleSetInfo::of(DvdFiles::ifo($languages, $chains, [0], $video));
        self::assertNotNull($info);

        return $info;
    }

    /** @return array<int, string> */
    private static function languages(DvdTitleSetInfo $info): array
    {
        return array_map(static fn(DvdSubtitleStream $stream): string => $stream->language, $info->subtitlesOf(0, 9));
    }
}
