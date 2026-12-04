<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Timing;

use App\MediaProcessing\Subtitles\Timing\PgsCutter;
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
