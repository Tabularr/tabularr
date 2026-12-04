<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Timing;

use App\MediaProcessing\Subtitles\Timing\VobSubCutter;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\PictureSubtitles;

/**
 * A VobSub subtitle cut at a stretch of its video keeps the pictures of the stretch in a new index
 * and a new `.sub` file, with their times moved back by the start and their places moved to where
 * their packs now are.
 */
final class VobSubCutterTest extends TestCase
{
    private const string HEADER = "# VobSub index file, v7 (do not modify this line!)\r\nsize: 720x480\r\npalette: 000000, 828282, 828282, 828282\r\n\r\n";

    public function testEachPartKeepsThePicturesOfItsStretchInEveryLanguage(): void
    {
        $sub = self::picture(0x20, 2_000) . self::picture(0x21, 2_000) . self::picture(0x20, 2_000) . self::picture(0x21, 2_000);
        $idx = self::HEADER
            . "id: en, index: 0\r\ntimestamp: 00:00:01:000, filepos: 000000000\r\ntimestamp: 00:01:10:000, filepos: 000001000\r\n\r\n"
            . "id: fr, index: 1\r\ntimestamp: 00:00:01:500, filepos: 000000800\r\ntimestamp: 00:01:10:500, filepos: 000001800\r\n";

        [$firstIdx, $firstSub] = $this->cut($idx, $sub, 0, 61_000);
        [$secondIdx, $secondSub] = $this->cut($idx, $sub, 61_000, null);

        self::assertSame(
            self::HEADER . "id: en, index: 0\r\ntimestamp: 00:00:01:000, filepos: 000000000\r\n\r\nid: fr, index: 1\r\ntimestamp: 00:00:01:500, filepos: 000000800\r\n",
            $firstIdx,
        );
        self::assertSame(substr($sub, 0, 0x1000), $firstSub);
        self::assertSame(
            self::HEADER . "id: en, index: 0\r\ntimestamp: 00:00:09:000, filepos: 000000000\r\n\r\nid: fr, index: 1\r\ntimestamp: 00:00:09:500, filepos: 000000800\r\n",
            $secondIdx,
        );
        self::assertSame(substr($sub, 0x1000), $secondSub);
    }

    /** A picture on screen across the cut is in both parts, and one already cleared is not. */
    public function testAPictureStillOnScreenAtTheStartIsKeptAtItsFirstMoment(): void
    {
        $sub = self::picture(0x20, 2_000) . self::picture(0x20, 3_000);
        $idx = "id: en, index: 0\ntimestamp: 00:00:55:000, filepos: 000000000\ntimestamp: 00:01:00:000, filepos: 000000800\n";

        self::assertSame(
            ["id: en, index: 0\ntimestamp: 00:00:00:000, filepos: 000000000\n", substr($sub, 0x800)],
            $this->cut($idx, $sub, 61_000, null),
        );
        self::assertSame([], $this->cut(
            "id: en, index: 0\ntimestamp: 00:00:55:000, filepos: 000000000\n",
            self::picture(0x20, 2_000),
            61_000,
            null,
        ));
    }

    /** A delay line moves the later times of its language, so it is added into them. */
    public function testADelayIsAddedIntoTheTimesItMoves(): void
    {
        $sub = self::picture(0x20, 1_000) . self::picture(0x20, 1_000);
        $idx = "id: en, index: 0\ntimestamp: 00:00:01:000, filepos: 000000000\ndelay: 00:01:00:000\ntimestamp: 00:00:10:000, filepos: 000000800\n";

        self::assertSame(
            ["id: en, index: 0\ntimestamp: 00:00:09:000, filepos: 000000000\n", substr($sub, 0x800)],
            $this->cut($idx, $sub, 61_000, null),
        );
    }

    /**
     * In a `.sub` file whose languages interleave their packs, a picture keeps its later packs
     * that come after another language's next picture starts, and leaves that language's packs out.
     */
    public function testAPictureKeepsItsPacksThatComeAfterAnotherLanguagesNextPicture(): void
    {
        [$englishFirst, $englishSecond] = self::splitPicture(0x20, 2_000);
        [$frenchFirst, $frenchSecond] = self::splitPicture(0x21, 2_000);
        $sub = $englishFirst . $frenchFirst . $englishSecond . $frenchSecond;
        $idx = "id: en, index: 0\ntimestamp: 00:00:01:000, filepos: 000000000\n\n"
            . "id: fr, index: 1\ntimestamp: 00:01:10:000, filepos: 000000800\n";

        self::assertSame(
            ["id: en, index: 0\ntimestamp: 00:00:01:000, filepos: 000000000\n\nid: fr, index: 1\n", $englishFirst . $englishSecond],
            $this->cut($idx, $sub, 0, 61_000),
        );
        self::assertSame(
            ["id: en, index: 0\n\nid: fr, index: 1\ntimestamp: 00:00:09:000, filepos: 000000000\n", $frenchFirst . $frenchSecond],
            $this->cut($idx, $sub, 61_000, null),
        );
    }

    public function testAnIndexWithNoPictureOrAPlacePastTheSubFileIsRefused(): void
    {
        $cutter = new VobSubCutter();

        self::assertTrue($cutter->cut(self::HEADER . "id: en, index: 0\n", self::picture(0x20, 1_000), 0, null)->isParsingFailure());
        self::assertTrue($cutter->cut("id: en, index: 0\ntimestamp: 00:00:01:000, filepos: 000004000\n", self::picture(0x20, 1_000), 0, null)->isParsingFailure());
    }

    /** @return list<string> */
    private function cut(string $idx, string $sub, int $fromMs, ?int $untilMs): array
    {
        $cut = (new VobSubCutter())->cut($idx, $sub, $fromMs, $untilMs);
        self::assertTrue($cut->isSuccess(), $cut->getMessage());

        return $cut->getValue();
    }

    /**
     * One picture of this stream carried in two packs of 2,048 bytes, the first holding the
     * start of its bytes and the second the rest.
     *
     * @param int<0, 255> $stream
     * @return array{string, string}
     */
    private static function splitPicture(int $stream, int $shownForMs): array
    {
        $whole = self::picture($stream, $shownForMs);
        $payloadStart = 14 + 6 + 3 + 5;
        $size = (ord($whole[$payloadStart + 1]) << 8) | ord($whole[$payloadStart + 2]);
        $unit = substr($whole, $payloadStart + 1, $size);
        $half = intdiv(strlen($unit), 2);

        return [self::pack($stream, substr($unit, 0, $half), true), self::pack($stream, substr($unit, $half), false)];
    }

    /** @param int<0, 255> $stream */
    private static function pack(int $stream, string $bytes, bool $first): string
    {
        $header = $first ? "\x81\x80\x05\x21\x00\x01\x00\x01" : "\x81\x00\x00";
        $payload = $header . chr($stream) . $bytes;
        $pack = "\x00\x00\x01\xBA\x44\x00\x04\x00\x04\x01\x01\x89\xC3\xF8" . "\x00\x00\x01\xBD" . pack('n', strlen($payload)) . $payload;
        $padding = 2048 - strlen($pack) - 6;

        return $pack . "\x00\x00\x01\xBE" . pack('n', $padding) . str_repeat("\xFF", $padding);
    }

    /** @param int<0, 255> $stream */
    private static function picture(int $stream, int $shownForMs): string
    {
        return PictureSubtitles::vobSubPicture($stream, $shownForMs);
    }
}
