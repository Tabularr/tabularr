<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Speech;

use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechChannel;
use App\MediaProcessing\Subtitles\Speech\SpeechProfile;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileEncoder;
use PHPUnit\Framework\TestCase;

/**
 * Profiles from the f32le FFmpeg 7.1 wrote on a lab guest for the command
 * {@see \App\MediaProcessing\Subtitles\Speech\SpeechProfileCommand} builds, over 40 seconds of
 * generated audio: half-second bursts of a 1 kHz tone, inside the band of speech, at 5.0, 12.3,
 * 20.0, and 33.7 seconds, under a loud 100 Hz hum, below it. The stereo file has the bursts and
 * the hum on both sides, an AAC track; the surround files have the bursts on the center channel
 * alone and the hum on every other, a 5.1 E-AC-3 track and a 7.1 FLAC track. The late file holds
 * a FLAC copy of the stereo audio that starts one second into the container.
 *
 * No test runs FFmpeg on this computer. The fixtures are tests/Fixtures/SpeechProfile/*.f32, and
 * their hashes were checked against a second implementation of the conversion written apart.
 */
final class SpeechProfileFixturesTest extends TestCase
{
    /** The hundredths each burst covers, from its start to its end. */
    private const array BURSTS = [[500, 550], [1230, 1280], [2000, 2050], [3370, 3420]];

    /**
     * @return iterable<string, array{string, int, float, string}>
     */
    public static function fixtures(): iterable
    {
        yield 'stereo AAC, the downmix' => ['stereo', 4000, -6.0, '7cd9526b39d88432a77b6f9d86fe8984fdaa630a'];
        yield '5.1 E-AC-3, the center' => ['surround51-center', 4000, -9.0, '7b7d849e6c6ed642e4113c16294772c5e83e9dab'];
        yield '5.1 E-AC-3, the downmix' => ['surround51-downmix', 4000, -9.0, '2edf08f11f4acca53ce28d08198c3ae35ea9a7f0'];
        yield '7.1 FLAC, the center' => ['surround71-center', 4000, -9.0, '01350facc7baafe448529687917c27fcc37e675c'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('fixtures')]
    public function testTheBurstsStandAtTheirHundredthsAndTheHumIsOutOfTheBand(string $name, int $length, float $topDb, string $sha1): void
    {
        $profile = self::profile($name);

        self::assertSame($length, $profile->length(), 'One byte for each hundredth of 40 seconds.');
        self::assertSame($topDb, $profile->topDb);
        self::assertSame($sha1, sha1($profile->bytes));
        foreach (self::BURSTS as [$from, $to]) {
            for ($at = $from + 2; $at < $to - 2; $at++) {
                self::assertGreaterThan($profile->topDb - 10, $profile->decibelsAt($at), 'Hundredth ' . $at . ' is inside a burst.');
            }
            self::assertLessThan($profile->topDb - 25, $profile->decibelsAt($to + 40), 'Hundredth ' . ($to + 40) . ' is between bursts.');
        }
    }

    /** The center channel holds the dialogue alone, so the hum on the other channels never reaches it. */
    public function testTheCenterChannelLeavesOutWhatTheOtherChannelsCarry(): void
    {
        $center = self::profile('surround51-center');
        $downmix = self::profile('surround51-downmix');

        self::assertLessThan(self::median($downmix) - 40, self::median($center), 'Between the bursts, the center is 40 dB quieter than the downmix.');
    }

    /** The read pads a track that starts late with silence from time 0, so its bytes keep the container's clock. */
    public function testATrackThatStartsOneSecondLateKeepsItsPlaceOnTheClock(): void
    {
        $stereo = self::profile('stereo');
        $late = self::profile('late');

        self::assertSame(4100, $late->length());
        self::assertSame('5e0c2f99abd1344164904215eb1f120f3ed5b177', sha1($late->bytes));
        foreach (self::BURSTS as [$from, $to]) {
            self::assertGreaterThan($late->topDb - 10, $late->decibelsAt($from + 100 + 10), 'The burst at ' . $from . ' is 100 hundredths later.');
            self::assertLessThan($late->topDb - 25, $late->decibelsAt($from + 10 - 30), 'Nothing stands 30 hundredths before it.');
            self::assertGreaterThan($stereo->topDb - 10, $stereo->decibelsAt($from + 10));
        }
        for ($at = 0; $at < 90; $at++) {
            self::assertLessThan($late->topDb - 35, $late->decibelsAt($at), 'Hundredth ' . $at . ' is the silence before the track starts.');
        }
    }

    private static function profile(string $name): SpeechProfile
    {
        $f32le = file_get_contents(dirname(__DIR__, 4) . '/Fixtures/SpeechProfile/' . $name . '.f32');
        self::assertIsString($f32le);
        $encoded = SpeechProfileEncoder::encode($f32le);
        self::assertTrue($encoded->isSuccess());
        ['bytes' => $bytes, 'topDb' => $topDb] = $encoded->getValue();
        $surround = str_starts_with($name, 'surround');
        $channel = str_ends_with($name, 'center') ? SpeechChannel::Center : SpeechChannel::Downmix;

        return new SpeechProfile($bytes, $topDb, new SpeechAudioTrack(0, 'flac', $surround ? 6 : 2, $surround ? '5.1(side)' : 'stereo', null, ''), $channel);
    }

    private static function median(SpeechProfile $profile): float
    {
        // count_chars() counts each byte value, so the median is the value the running count passes half at.
        $half = intdiv($profile->length(), 2);
        $seen = 0;
        $median = 0;
        foreach (count_chars($profile->bytes, 1) as $value => $count) {
            $seen += $count;
            if ($seen > $half) {
                $median = $value;
                break;
            }
        }

        return $profile->topDb - (SpeechProfile::LOUDEST - $median) * SpeechProfile::DECIBELS_PER_STEP;
    }
}
