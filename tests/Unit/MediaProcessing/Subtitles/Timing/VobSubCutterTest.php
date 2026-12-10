<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Timing;

use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncPart;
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

    /**
     * Each picture of the index is a line. Three parts move their pictures by their own offsets,
     * the delay is added into the times, and the pictures between the parts are taken out of the
     * index and their packs out of the `.sub` file. The last part's factor of 2 doubles how long its
     * picture shows, from 87 ticks to 174, which is the length the fixture writes for 1,980 ms.
     */
    public function testAChangeInThreePartsMovesEachPictureByItsPart(): void
    {
        $sub = self::picture(0x20, 1_000) . self::picture(0x20, 1_000) . self::picture(0x20, 1_000) . self::picture(0x20, 1_000) . self::picture(0x20, 1_000);
        $idx = self::HEADER . "id: en, index: 0\r\ndelay: 00:00:00:500\r\n"
            . "timestamp: 00:00:00:500, filepos: 000000000\r\ntimestamp: 00:00:04:500, filepos: 000000800\r\n"
            . "timestamp: 00:00:09:500, filepos: 000001000\r\ntimestamp: 00:00:14:500, filepos: 000001800\r\n"
            . "timestamp: 00:00:19:500, filepos: 000002000\r\n";

        $retimed = $this->retime($idx, $sub, [
            SubtitleSyncPart::range(1, 1, 1.0, 1_000),
            SubtitleSyncPart::range(3, 3, 1.0, -6_000),
            SubtitleSyncPart::range(5, null, 2.0, -30_000),
        ]);

        self::assertSame([
            self::HEADER . "id: en, index: 0\r\n"
            . "timestamp: 00:00:02:000, filepos: 000000000\r\ntimestamp: 00:00:04:000, filepos: 000000800\r\n"
            . "timestamp: 00:00:10:000, filepos: 000001000\r\n",
            substr($sub, 0, 0x800) . substr($sub, 0x1000, 0x800) . self::picture(0x20, 1_980),
        ], $retimed);
    }

    /**
     * A part's factor changes how long each of its pictures shows as well as when, in the stop
     * command of the picture's own bytes, also when those bytes are carried in two packs, and a
     * part with no factor keeps its pictures' bytes as they are.
     */
    public function testAPartsFactorScalesHowLongEachOfItsPicturesShows(): void
    {
        [$firstHalf, $secondHalf] = self::splitPicture(0x20, 2_048);
        $sub = self::picture(0x20, 1_024) . self::picture(0x20, 1_024) . $firstHalf . $secondHalf;
        $idx = "id: en, index: 0\ntimestamp: 00:00:01:000, filepos: 000000000\ntimestamp: 00:00:10:000, filepos: 000000800\ntimestamp: 00:00:20:000, filepos: 000001000\n";

        [$retimedIdx, $retimedSub] = $this->retime($idx, $sub, [
            SubtitleSyncPart::range(1, 1, 1.0, 0),
            SubtitleSyncPart::range(2, null, 2.0, -5_000),
        ]);
        [$expectedFirstHalf, $expectedSecondHalf] = self::splitPicture(0x20, 4_096);

        self::assertSame("id: en, index: 0\ntimestamp: 00:00:01:000, filepos: 000000000\ntimestamp: 00:00:15:000, filepos: 000000800\ntimestamp: 00:00:35:000, filepos: 000001000\n", $retimedIdx);
        self::assertSame(self::picture(0x20, 1_024) . self::picture(0x20, 2_048) . $expectedFirstHalf . $expectedSecondHalf, $retimedSub);
    }

    /** A picture moved before the start is kept at zero while it is still on screen then, and left out when it is not. */
    public function testAPictureMovedBeforeTheStartIsKeptAtZeroOnlyWhileItIsShown(): void
    {
        $sub = self::picture(0x20, 2_000) . self::picture(0x20, 2_000);
        $idx = "id: en, index: 0\ntimestamp: 00:00:01:000, filepos: 000000000\ntimestamp: 00:00:04:000, filepos: 000000800\n";

        self::assertSame(
            ["id: en, index: 0\ntimestamp: 00:00:00:000, filepos: 000000000\n", substr($sub, 0x800)],
            $this->retime($idx, $sub, [SubtitleSyncPart::range(1, null, 1.0, -4_500)]),
        );
    }

    /** The parts number the pictures of one language, so an index of several takes only one part over every picture. */
    public function testAChangeInPartsOfAnIndexOfSeveralLanguagesIsRefused(): void
    {
        $sub = self::picture(0x20, 2_000) . self::picture(0x21, 2_000);
        $idx = "id: en, index: 0\ntimestamp: 00:00:01:000, filepos: 000000000\nid: fr, index: 1\ntimestamp: 00:00:01:000, filepos: 000000800\n";
        $change = SubtitleSyncChange::inParts([SubtitleSyncPart::range(1, 1, 1.0, 0), SubtitleSyncPart::range(2, null, 1.0, 500)])->getValue();

        $result = (new VobSubCutter())->retime($idx, $sub, $change);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame('The index holds pictures in 2 languages, and a change in parts numbers the pictures of one.', $result->getMessage());
        self::assertSame(
            ["id: en, index: 0\ntimestamp: 00:00:01:500, filepos: 000000000\nid: fr, index: 1\ntimestamp: 00:00:01:500, filepos: 000000800\n", $sub],
            $this->retime($idx, $sub, [SubtitleSyncPart::range(1, null, 1.0, 500)]),
        );
    }

    /** A part that moves its first picture before a picture of the part before it is refused. */
    public function testPartsThatPutAPictureBeforeThePictureBeforeItAreRefused(): void
    {
        $sub = self::picture(0x20, 1_000) . self::picture(0x20, 1_000);
        $idx = "id: en, index: 0\ntimestamp: 00:00:05:000, filepos: 000000000\ntimestamp: 00:00:07:000, filepos: 000000800\n";
        $change = SubtitleSyncChange::inParts([SubtitleSyncPart::range(1, 1, 1.0, 0), SubtitleSyncPart::range(2, null, 1.0, -3_000)])->getValue();

        $result = (new VobSubCutter())->retime($idx, $sub, $change);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame('Picture 2 would show before picture 1, so the parts would put the pictures out of order.', $result->getMessage());
    }

    /**
     * @param list<SubtitleSyncPart> $parts
     * @return list<string>
     */
    private function retime(string $idx, string $sub, array $parts): array
    {
        $change = SubtitleSyncChange::inParts($parts);
        self::assertTrue($change->isSuccess(), $change->getMessage());
        $retimed = (new VobSubCutter())->retime($idx, $sub, $change->getValue());
        self::assertTrue($retimed->isSuccess(), $retimed->getMessage());

        return $retimed->getValue();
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
