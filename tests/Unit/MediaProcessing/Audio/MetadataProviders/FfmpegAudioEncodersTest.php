<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Audio\MetadataProviders;

use App\MediaProcessing\Audio\MetadataProviders\FfmpegAudioEncoders;
use PHPUnit\Framework\TestCase;

final class FfmpegAudioEncodersTest extends TestCase
{
    public function testACodecMapsToItsEncoderWithoutCase(): void
    {
        self::assertSame('dca', FfmpegAudioEncoders::forCodec('DTS-HD Master Audio'));
        self::assertSame('truehd', FfmpegAudioEncoders::forCodec('TrueHD Atmos'));
        self::assertSame('libmp3lame', FfmpegAudioEncoders::forCodec('mp3'));
        self::assertNull(FfmpegAudioEncoders::forCodec('A_QUICKTIME'));
    }

    public function testEveryEncoderHasExactlyOneName(): void
    {
        $encoders = array_values(array_unique(FfmpegAudioEncoders::BY_CODEC));
        sort($encoders);
        $named = array_keys(FfmpegAudioEncoders::NAMES);
        sort($named);

        self::assertSame($encoders, $named);
    }

    public function testCodecsOfListsEveryCodecThatMapsToTheEncoder(): void
    {
        self::assertSame(['truehd', 'truehd atmos'], FfmpegAudioEncoders::codecsOf('truehd'));
        self::assertSame([], FfmpegAudioEncoders::codecsOf('nothing'));
    }
}
