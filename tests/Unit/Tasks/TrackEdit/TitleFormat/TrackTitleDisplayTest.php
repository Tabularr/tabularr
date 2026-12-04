<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\TitleFormat;

use App\MediaInfo\Display\MediaInfoDisplayLabels;
use App\Tasks\TrackEdit\TitleFormat\TrackTitleDisplay;
use PHPUnit\Framework\TestCase;

final class TrackTitleDisplayTest extends TestCase
{
    public function testDisplayValuesTrimSourceWhitespace(): void
    {
        self::assertSame('MP2', TrackTitleDisplay::codec(' MPEG Audio ', ' Layer 2 '));
        self::assertSame('DD+', TrackTitleDisplay::codecFull(' Dolby Digital Plus ', 'fallback'));
        self::assertSame('Unmapped', TrackTitleDisplay::codec(' Unmapped '));
        self::assertSame('Unmapped', TrackTitleDisplay::codecFull(' Unmapped ', 'fallback'));
        self::assertSame('', TrackTitleDisplay::codec('   '));
        self::assertSame('fallback', TrackTitleDisplay::codecFull('   ', 'fallback'));
    }

    public function testEveryMappedChannelCountHasItsOwnSummary(): void
    {
        foreach ([1 => '1.0', 2 => '2.0', 3 => '2.1', 4 => '4.0', 5 => '5.0', 6 => '5.1', 7 => '6.1', 8 => '7.1'] as $count => $expected) {
            self::assertSame($expected, TrackTitleDisplay::channelSummary($count));
        }
    }

    public function testCodecMapsTheMinedNastiesAndPassesThroughTheRest(): void
    {
        $this->assertSame('SRT', TrackTitleDisplay::codec('UTF-8'));
        $this->assertSame('SRT', TrackTitleDisplay::codec('SubRip'));
        $this->assertSame('TrueHD', TrackTitleDisplay::codec('MLP FBA'));
        $this->assertSame('MP3', TrackTitleDisplay::codec('MPEG Audio', 'Layer 3'));
        $this->assertSame('MP2', TrackTitleDisplay::codec('MPEG Audio', 'Layer 2'));
        $this->assertSame('MP1', TrackTitleDisplay::codec('MPEG Audio', 'Layer 1'));
        $this->assertSame('MPEG Audio', TrackTitleDisplay::codec('MPEG Audio'));
        $this->assertSame('DTS Express', TrackTitleDisplay::codec('DTS LBR'));
        $this->assertSame('MJPEG', TrackTitleDisplay::codec('V_MJPEG'));
        $this->assertSame('QuickTime', TrackTitleDisplay::codec('V_QUICKTIME'));
        // Already-fine values pass through unchanged.
        $this->assertSame('PGS', TrackTitleDisplay::codec('PGS'));
        $this->assertSame('AC-3', TrackTitleDisplay::codec('AC-3'));
        $this->assertSame('', TrackTitleDisplay::codec(''));
    }

    public function testCodecLookupIsCaseInsensitiveOnKey(): void
    {
        $this->assertSame('SRT', TrackTitleDisplay::codec('utf-8'));
        $this->assertSame('TrueHD', TrackTitleDisplay::codec('mlp fba'));
        $this->assertSame('MP2', TrackTitleDisplay::codec('mpeg audio', 'layer 2'));
    }

    public function testCodecMapCoversEveryDisplayLabelEntry(): void
    {
        foreach (MediaInfoDisplayLabels::entries() as $entry) {
            $from = $entry['from'];
            $to = $entry['to'];
            if (preg_match('/^(.+) \((.+)\)$/', $from, $matches) === 1) {
                self::assertSame($to, TrackTitleDisplay::codec($matches[1], $matches[2]), $from);
            } else {
                self::assertSame($to, TrackTitleDisplay::codec($from), $from);
            }
        }
    }

    public function testCodecFullMapsCommercialAndFallsBackToCodec(): void
    {
        $this->assertSame('DD+', TrackTitleDisplay::codecFull('Dolby Digital Plus', 'E-AC-3'));
        $this->assertSame('TrueHD Atmos', TrackTitleDisplay::codecFull('Dolby TrueHD with Dolby Atmos', 'TrueHD'));
        $this->assertSame('DTS-HD MA', TrackTitleDisplay::codecFull('DTS-HD Master Audio', 'DTS'));
        // Empty commercial to the already-resolved codec.
        $this->assertSame('AC-3', TrackTitleDisplay::codecFull('', 'AC-3'));
        $this->assertSame('AC-3', TrackTitleDisplay::codecFull(null, 'AC-3'));
        // Unmapped but non-empty commercial passes through.
        $this->assertSame('Weird Codec', TrackTitleDisplay::codecFull('Weird Codec', 'AC-3'));
    }

    public function testChannelSummaryIsAlwaysTheNumericCount(): void
    {
        // The regression: a two-channel track must read "2.0", never its raw
        // layout ("L R"). Surround was already correct.
        $this->assertSame('2.0', TrackTitleDisplay::channelSummary(2));
        $this->assertSame('5.1', TrackTitleDisplay::channelSummary(6));
        $this->assertSame('1.0', TrackTitleDisplay::channelSummary(1));
        $this->assertSame('7.1', TrackTitleDisplay::channelSummary(8));
        // Unmapped counts fall back to "{n}ch"; unknown is blank.
        $this->assertSame('9ch', TrackTitleDisplay::channelSummary(9));
        $this->assertSame('', TrackTitleDisplay::channelSummary(0));
        $this->assertSame('', TrackTitleDisplay::channelSummary(null));
    }

    public function testChannelModeBuckets(): void
    {
        $this->assertSame('Mono', TrackTitleDisplay::channelMode(1));
        $this->assertSame('Stereo', TrackTitleDisplay::channelMode(2));
        $this->assertSame('Surround', TrackTitleDisplay::channelMode(6));
        $this->assertSame('Surround', TrackTitleDisplay::channelMode(3));
        $this->assertSame('', TrackTitleDisplay::channelMode(0));
        $this->assertSame('', TrackTitleDisplay::channelMode(null));
    }
}
