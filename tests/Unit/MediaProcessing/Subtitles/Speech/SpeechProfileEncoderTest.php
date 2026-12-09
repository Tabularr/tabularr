<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Speech;

use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechChannel;
use App\MediaProcessing\Subtitles\Speech\SpeechProfile;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileEncoder;
use PHPUnit\Framework\TestCase;

/**
 * FFmpeg's power values become one byte each in half decibels under the loudest level, which is
 * the level 99.9 percent of the values reach or stay under, so one loud click does not push every
 * other value down.
 */
final class SpeechProfileEncoderTest extends TestCase
{
    public function testEachValueIsAByteInHalfDecibelsUnderTheLoudest(): void
    {
        // 900 values at -40 dB and 100 at 0 dB: 0 dB is the loudest, and -40 dB is 80 steps under it.
        $encoded = SpeechProfileEncoder::encode(self::floats([...array_fill(0, 900, 1.0e-4), ...array_fill(0, 100, 1.0)]));

        self::assertTrue($encoded->isSuccess());
        ['bytes' => $bytes, 'topDb' => $top] = $encoded->getValue();
        self::assertSame(1000, strlen($bytes));
        self::assertSame(0.0, $top);
        self::assertSame(255 - 80, ord($bytes[0]));
        self::assertSame(255, ord($bytes[999]));
        $profile = new SpeechProfile($bytes, $top, new SpeechAudioTrack(0, 'aac', 2, 'stereo', 'EN', ''), SpeechChannel::Downmix);
        self::assertSame(-40.0, $profile->decibelsAt(0));
        self::assertSame(10.0, $profile->seconds());
    }

    public function testOneLoudClickDoesNotSetTheLoudestLevel(): void
    {
        // 9,999 values at -20 dB and one at +20 dB: the loudest level stays at -20 dB, and the click is held at 255.
        $encoded = SpeechProfileEncoder::encode(self::floats([...array_fill(0, 9_999, 0.01), 100.0]));

        self::assertTrue($encoded->isSuccess());
        ['bytes' => $bytes, 'topDb' => $top] = $encoded->getValue();
        self::assertSame(-20.0, $top);
        self::assertSame(255, ord($bytes[0]));
        self::assertSame(255, ord($bytes[9_999]));
    }

    public function testSilenceNoiseAndNonsenseAreTheFloor(): void
    {
        // The loudest is 0 dB, and silence is -90 dB, 180 steps under it.
        $values = [...array_fill(0, 1000, 1.0), 0.0, -1.0e-6, NAN, INF, 1.0e-15];
        ['bytes' => $bytes] = SpeechProfileEncoder::encode(self::floats($values))->getValue();

        foreach ([1000, 1001, 1002, 1003, 1004] as $at) {
            self::assertSame(255 - 180, ord($bytes[$at]), 'Value ' . $at . ' is silence.');
        }
    }

    public function testAQuieterValueThanTheBytesReachIsByteZero(): void
    {
        // The loudest is +40 dB, so -90 dB is 260 steps under it, past byte 0.
        ['bytes' => $bytes, 'topDb' => $top] = SpeechProfileEncoder::encode(self::floats([...array_fill(0, 1000, 1.0e4), 0.0]))->getValue();

        self::assertSame(40.0, $top);
        self::assertSame(0, ord($bytes[1000]));
    }

    /** A film's million values are read in blocks, and every value keeps its own byte across the blocks. */
    public function testValuesPastOneBlockKeepTheirPlaces(): void
    {
        // One value in a hundred at 0 dB, the rest at -60 dB, 120 steps under it.
        $values = [];
        for ($i = 0; $i < 200_000; $i++) {
            $values[] = $i % 100 === 0 ? 1.0 : 1.0e-6;
        }
        ['bytes' => $bytes, 'topDb' => $top] = SpeechProfileEncoder::encode(self::floats($values))->getValue();

        self::assertSame(200_000, strlen($bytes));
        self::assertSame(0.0, $top);
        foreach ([0, 65_500, 131_000, 199_900] as $loud) {
            self::assertSame(255, ord($bytes[$loud]), 'Value ' . $loud . ' is loud.');
            self::assertSame(255 - 120, ord($bytes[$loud + 1]), 'Value ' . ($loud + 1) . ' is quiet.');
        }
    }

    public function testNoValuesIsAFailure(): void
    {
        self::assertTrue(SpeechProfileEncoder::encode('')->isFailure());
        self::assertTrue(SpeechProfileEncoder::encode("\x00\x00")->isFailure());
    }

    /** @param list<float> $values */
    private static function floats(array $values): string
    {
        return pack('g*', ...$values);
    }
}
