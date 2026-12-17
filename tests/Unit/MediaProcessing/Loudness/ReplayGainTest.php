<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Loudness;

use App\MediaProcessing\Loudness\ReplayGain;
use PHPUnit\Framework\TestCase;

final class ReplayGainTest extends TestCase
{
    public function testBlocksOfOneLoudnessGateToThatLoudness(): void
    {
        self::assertEqualsWithDelta(-14.0, ReplayGain::gatedLoudness(array_fill(0, 50, -14.0)), 0.0001);
    }

    public function testTheAbsoluteGateDropsSilence(): void
    {
        $blocks = [...array_fill(0, 10, -20.0), ...array_fill(0, 1000, -80.0), -INF];

        self::assertEqualsWithDelta(-20.0, ReplayGain::gatedLoudness($blocks), 0.0001);
    }

    public function testTheRelativeGateDropsBlocksMoreThanTenLuBelowTheMean(): void
    {
        // The mean of -10 and -30 LUFS in energy is about -13 LUFS, so its gate at -23 drops -30.
        self::assertEqualsWithDelta(-10.0, ReplayGain::gatedLoudness([-10.0, -10.0, -30.0, -30.0]), 0.0001);
        // A block 5 LU quieter passes the gate and lowers the loudness.
        self::assertEqualsWithDelta(-11.81, (float) ReplayGain::gatedLoudness([-10.0, -15.0]), 0.01);
    }

    public function testSilenceHasNoLoudness(): void
    {
        self::assertNull(ReplayGain::gatedLoudness([]));
        self::assertNull(ReplayGain::gatedLoudness([-75.0, -INF]));
    }

    public function testTheGainBringsTheLoudnessToTheTarget(): void
    {
        self::assertEqualsWithDelta(-6.2, ReplayGain::gain(-11.8), 1e-9);
        self::assertSame(2.0, ReplayGain::gain(-16.0, -14.0));
    }

    public function testTheTagsHoldTheValuesAsPlayersAndRsgainSpellThem(): void
    {
        self::assertSame('-6.20 dB', ReplayGain::gainText(-6.2));
        self::assertSame('10.41 dB', ReplayGain::gainText(10.405));
        self::assertSame('0.00 dB', ReplayGain::gainText(-0.001), 'A gain that rounds to zero has no minus sign.');
        self::assertSame('0.988556', ReplayGain::peakText(0.9885563));
        self::assertSame('1.137928', ReplayGain::peakText(1.137928), 'A peak past full scale is kept as measured.');
    }

    public function testAnOpusGainIsCountedFromTheR128Reference(): void
    {
        self::assertSame('-3584', ReplayGain::r128Text(-9.0));
        self::assertSame('-3799', ReplayGain::r128Text(-9.84));
        self::assertSame('32767', ReplayGain::r128Text(200.0));
        self::assertSame('-32768', ReplayGain::r128Text(-200.0));
    }
}
