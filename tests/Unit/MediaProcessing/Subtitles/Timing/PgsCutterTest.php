<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Timing;

use App\MediaProcessing\Subtitles\Timing\PgsCutter;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncPart;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\PictureSubtitles;

/**
 * A PGS subtitle cut at a stretch of its video keeps the display sets of the stretch, moved back
 * by its start, and the sets a picture on screen at the start needs.
 */
final class PgsCutterTest extends TestCase
{
    private const int EPOCH_START = PictureSubtitles::EPOCH_START;

    private const int NORMAL = PictureSubtitles::NORMAL;

    public function testEachPartKeepsTheSetsOfItsStretchMovedBackByItsStart(): void
    {
        $file = self::set(1_000, self::EPOCH_START, 1) . self::set(2_000, self::NORMAL, 0)
            . self::set(70_000, self::EPOCH_START, 1) . self::set(72_000, self::NORMAL, 0);

        self::assertSame(self::set(1_000, self::EPOCH_START, 1) . self::set(2_000, self::NORMAL, 0), $this->cut($file, 0, 61_000));
        self::assertSame(self::set(9_000, self::EPOCH_START, 1) . self::set(11_000, self::NORMAL, 0), $this->cut($file, 61_000, null));
    }

    /**
     * A picture on screen across the cut is shown until the first part ends, and from the second
     * part's first moment until it is cleared.
     */
    public function testAPictureAcrossTheCutIsInBothParts(): void
    {
        $file = self::set(60_000, self::EPOCH_START, 1) . self::set(63_000, self::NORMAL, 0);

        self::assertSame(self::set(60_000, self::EPOCH_START, 1), $this->cut($file, 0, 61_000));
        self::assertSame(self::set(0, self::EPOCH_START, 1) . self::set(2_000, self::NORMAL, 0), $this->cut($file, 61_000, null));
    }

    /** A normal set after the start leans on the palette and pictures its epoch defined before it. */
    public function testASetThatLeansOnItsEpochBeforeTheStartGetsThatEpoch(): void
    {
        $file = self::set(50_000, self::EPOCH_START, 1) . self::set(55_000, self::NORMAL, 0) . self::set(62_000, self::NORMAL, 1);

        self::assertSame(
            self::set(0, self::EPOCH_START, 1) . self::set(0, self::NORMAL, 0) . self::set(1_000, self::NORMAL, 1),
            $this->cut($file, 61_000, null),
        );
    }

    /** Sets before the start that nothing after it needs are left out. */
    public function testAClearedScreenAtTheStartNeedsNothingBeforeIt(): void
    {
        $file = self::set(50_000, self::EPOCH_START, 1) . self::set(55_000, self::NORMAL, 0) . self::set(62_000, self::EPOCH_START, 1);

        self::assertSame(self::set(1_000, self::EPOCH_START, 1), $this->cut($file, 61_000, null));
    }

    public function testAStretchWithNoPictureGetsNoSubtitle(): void
    {
        $file = self::set(1_000, self::EPOCH_START, 1) . self::set(2_000, self::NORMAL, 0);

        self::assertSame('', $this->cut($file, 61_000, null));
    }

    /** A decoding time of zero means none, and a decoding time is moved with its presentation time. */
    public function testADecodingTimeIsMovedAndAZeroOneStaysZero(): void
    {
        $file = self::set(70_000, self::EPOCH_START, 1, decodeMs: 69_900) . self::set(72_000, self::NORMAL, 0);

        self::assertSame(self::set(9_000, self::EPOCH_START, 1, decodeMs: 8_900) . self::set(11_000, self::NORMAL, 0), $this->cut($file, 61_000, null));
    }

    public function testBytesThatAreNotPgsAreRefused(): void
    {
        self::assertTrue((new PgsCutter())->cut("1\n00:00:01,000 --> 00:00:02,000\nhello\n", 0, null)->isParsingFailure());
        self::assertTrue((new PgsCutter())->cut(substr(self::set(1_000, self::EPOCH_START, 1), 0, -1), 0, null)->isParsingFailure());
    }

    /**
     * Each picture a set shows is a line, with the sets after it until the next picture. Three
     * parts move their pictures by their own offsets, the picture between them is taken out, and
     * a clear that would come after the next part's first picture comes at its moment instead.
     */
    public function testAChangeInThreePartsMovesEachPictureByItsPart(): void
    {
        $file = self::set(1_000, self::EPOCH_START, 1) . self::set(3_000, self::NORMAL, 0)
            . self::set(5_000, self::EPOCH_START, 1) . self::set(6_000, self::NORMAL, 0)
            . self::set(10_000, self::EPOCH_START, 1) . self::set(11_000, self::NORMAL, 0)
            . self::set(20_000, self::EPOCH_START, 1, decodeMs: 19_900) . self::set(21_000, self::NORMAL, 0);

        $retimed = $this->retime($file, [
            SubtitleSyncPart::range(1, 1, 1.0, 1_000),
            SubtitleSyncPart::range(3, 3, 1.0, -7_500),
            SubtitleSyncPart::range(4, null, 1.0, -10_000),
        ]);

        self::assertSame(
            self::set(2_000, self::EPOCH_START, 1) . self::set(2_500, self::NORMAL, 0)
            . self::set(2_500, self::EPOCH_START, 1) . self::set(3_500, self::NORMAL, 0)
            . self::set(10_000, self::EPOCH_START, 1, decodeMs: 9_900) . self::set(11_000, self::NORMAL, 0),
            $retimed,
        );
    }

    /** A part's factor scales its pictures' times from the start of the video. */
    public function testAPartsFactorScalesItsTimes(): void
    {
        $file = self::set(25_000, self::EPOCH_START, 1) . self::set(50_000, self::NORMAL, 0);

        self::assertSame(
            self::set(24_000, self::EPOCH_START, 1) . self::set(48_000, self::NORMAL, 0),
            $this->retime($file, [SubtitleSyncPart::range(1, null, 0.96, 0)]),
        );
    }

    /**
     * A kept set that leans on the palette and pictures of a picture the change takes out cannot
     * be shown without them, so the change is refused.
     */
    public function testTakingOutAPictureALaterSetLeansOnIsRefused(): void
    {
        $file = self::set(1_000, self::EPOCH_START, 1) . self::set(2_000, self::NORMAL, 0) . self::set(3_000, self::NORMAL, 1);
        $change = SubtitleSyncChange::inParts([SubtitleSyncPart::range(2, null, 1.0, 0)])->getValue();

        $result = (new PgsCutter())->retime($file, $change);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame('Picture 2 leans on the palette and pictures of picture 1, which the change takes out.', $result->getMessage());
    }

    /** A part that moves its first picture before a picture of the part before it is refused. */
    public function testPartsThatPutAPictureBeforeThePictureBeforeItAreRefused(): void
    {
        $file = self::set(5_000, self::EPOCH_START, 1) . self::set(6_000, self::NORMAL, 0) . self::set(7_000, self::EPOCH_START, 1);
        $change = SubtitleSyncChange::inParts([SubtitleSyncPart::range(1, 1, 1.0, 0), SubtitleSyncPart::range(2, null, 1.0, -3_000)])->getValue();

        $result = (new PgsCutter())->retime($file, $change);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame('Picture 2 would show before picture 1, so the parts would put the pictures out of order.', $result->getMessage());
    }

    /** @param list<SubtitleSyncPart> $parts */
    private function retime(string $bytes, array $parts): string
    {
        $change = SubtitleSyncChange::inParts($parts);
        self::assertTrue($change->isSuccess(), $change->getMessage());
        $retimed = (new PgsCutter())->retime($bytes, $change->getValue());
        self::assertTrue($retimed->isSuccess(), $retimed->getMessage());

        return $retimed->getValue();
    }

    private function cut(string $bytes, int $fromMs, ?int $untilMs): string
    {
        $cut = (new PgsCutter())->cut($bytes, $fromMs, $untilMs);
        self::assertTrue($cut->isSuccess(), $cut->getMessage());

        return $cut->getValue();
    }

    /**
     * @param int<0, 255> $state
     * @param int<0, 255> $objects
     */
    private static function set(int $ms, int $state, int $objects, int $decodeMs = 0): string
    {
        return PictureSubtitles::pgsSet($ms, $state, $objects, $decodeMs);
    }
}
