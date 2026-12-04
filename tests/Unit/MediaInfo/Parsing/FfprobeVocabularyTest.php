<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Parsing;

use App\MediaInfo\Parsing\FfprobeVocabulary;
use PHPUnit\Framework\TestCase;

/** Verifies codec-derived fields and level boundaries. */
final class FfprobeVocabularyTest extends TestCase
{
    public function testLosslessAndLossyCodecsHaveDifferentModes(): void
    {
        foreach (['flac', 'alac', 'truehd', 'wavpack', 'ape', 'tta', 'mlp'] as $codec) {
            self::assertSame('Lossless', FfprobeVocabulary::compressionMode($codec));
        }
        self::assertSame('Lossy', FfprobeVocabulary::compressionMode('aac'));
        self::assertSame('Lossy', FfprobeVocabulary::compressionMode('unknown'));
        self::assertSame('image/jpeg', FfprobeVocabulary::imageMimeType('mjpeg'));
        self::assertSame('image/png', FfprobeVocabulary::imageMimeType('png'));
        self::assertNull(FfprobeVocabulary::imageMimeType('webp'));
    }

    public function testLevelsRespectCodecConventionsAndUnsetValues(): void
    {
        self::assertSame('4', FfprobeVocabulary::formatLevel('h264', 40));
        self::assertSame('4.1', FfprobeVocabulary::formatLevel('h264', 41));
        self::assertSame('6.2', FfprobeVocabulary::formatLevel('hevc', 186));
        self::assertSame('1.4', FfprobeVocabulary::formatLevel('hevc', 41));
        self::assertSame('0', FfprobeVocabulary::formatLevel('h264', 0));
        self::assertNull(FfprobeVocabulary::formatLevel('h264', null));
        self::assertNull(FfprobeVocabulary::formatLevel('h264', -99));
        self::assertNull(FfprobeVocabulary::formatLevel('unknown', 40));
        self::assertSame(12, FfprobeVocabulary::bitDepth('gbrp12be'));
        self::assertSame(8, FfprobeVocabulary::bitDepth('gbrp12be-extra'));
        self::assertNull(FfprobeVocabulary::bitDepth(null));
    }
}
