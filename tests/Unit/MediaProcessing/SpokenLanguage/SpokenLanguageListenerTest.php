<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\SpokenLanguage;

use App\MediaProcessing\SpokenLanguage\SpokenLanguageListener;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The listener's rule for a language, and how it reads the programs' answers. */
final class SpokenLanguageListenerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** Two stretches with speech that agree name the language. */
    public function testTwoAgreeingStretchesNameTheLanguage(): void
    {
        $heard = SpokenLanguageListener::verdict(['de', 'de'], 3);

        self::assertSame('de', $heard->language);
        self::assertSame(['de', 'de'], $heard->stretches);
    }

    /** One stretch that names another language leaves the track, however many agree. */
    public function testAStretchThatNamesAnotherLanguageLeavesTheTrack(): void
    {
        $heard = SpokenLanguageListener::verdict(['ko', 'ko', 'en'], 3);

        self::assertNull($heard->language);
        self::assertSame('its stretches sounded like different languages', $heard->why);
    }

    /** A track with too little speech names nothing, and says how many stretches were heard. */
    public function testTooLittleSpeechNamesNothing(): void
    {
        self::assertSame('none of 7 stretches of the track held enough speech', SpokenLanguageListener::verdict([], 7)->why);
        self::assertSame('only 1 of 7 stretches of the track held enough speech', SpokenLanguageListener::verdict(['fr'], 7)->why);
    }

    /** sherpa-onnx prints its usage, its timing, and the language alone on the last line. */
    public function testTheLanguageIsTheCodeAloneOnTheLastLine(): void
    {
        $output = "Done!\n\n/tmp/x.wav\nDetected language: num threads: 2\nElapsed seconds: 0.206 s\nReal time factor (RTF): 0.206 / 30.000 = 0.007\nja\n";

        self::assertSame('ja', SpokenLanguageListener::languageIn($output));
        self::assertNull(SpokenLanguageListener::languageIn("Errors in config!\n"));
    }

    /** The seconds of a WAV come from its format and the size of its data. */
    public function testTheSecondsOfAWavComeFromItsDataChunk(): void
    {
        $path = $this->createTemporaryDirectory('wav-seconds') . '/speech.wav';
        try {
            $samples = 16000 * 7;
            $format = pack('vvVVvv', 1, 1, 16000, 32000, 2, 16);
            $data = str_repeat("\0\0", $samples);
            file_put_contents($path, 'RIFF' . pack('V', 4 + 8 + strlen($format) + 8 + strlen($data)) . 'WAVE'
                . 'fmt ' . pack('V', strlen($format)) . $format . 'data' . pack('V', strlen($data)) . $data);

            self::assertEqualsWithDelta(7.0, SpokenLanguageListener::wavSeconds($path), 0.001);
            self::assertSame(0.0, SpokenLanguageListener::wavSeconds($path . '-missing'));
        } finally {
            @unlink($path);
        }
    }
}
