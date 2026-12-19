<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Waveform;

use App\MediaProcessing\Subtitles\Waveform\WaveformEncoder;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/MediaProcessing/Subtitles/Waveform/WaveformEncoder.php
 *
 * The encoder turns FFmpeg's floats into one byte each on a scale of decibels, from 0 at 60 dB
 * below full scale to 255 at full scale, because on a straight scale the quiet speech of a film
 * is a flat line. FFmpeg's output arrives in chunks that may split a float.
 */
final class WaveformEncoderTest extends TestCase
{
    public function testALevelIsAByteOnAScaleOfDecibels(): void
    {
        self::assertSame(255, WaveformEncoder::byteOf(1.0));
        self::assertSame(128, WaveformEncoder::byteOf(10 ** (-30 / 20)));
        self::assertSame(0, WaveformEncoder::byteOf(0.001));
        self::assertSame(0, WaveformEncoder::byteOf(0.00001));
        self::assertSame(0, WaveformEncoder::byteOf(0.0));
        self::assertSame(0, WaveformEncoder::byteOf(NAN));
        self::assertSame(255, WaveformEncoder::byteOf(-2.0));
    }

    public function testAFloatSplitBetweenTwoChunksIsReadWhole(): void
    {
        $encoder = new WaveformEncoder();
        // 0.1 is 20 dB below full scale.
        $floats = pack('g*', 1.0, 0.0, 0.1);

        $encoder->add(substr($floats, 0, 6));
        self::assertSame("\xFF", $encoder->bytes());
        $encoder->add(substr($floats, 6));

        self::assertSame("\xFF\x00\xAA", $encoder->bytes());
    }
}
