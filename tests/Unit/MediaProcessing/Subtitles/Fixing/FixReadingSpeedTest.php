<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use PHPUnit\Framework\TestCase;
use Tests\Support\SubFixerPipelines;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Fix Subtitle Files measures a cue in characters, whatever the script.
 *
 * A Cyrillic, Greek, Arabic, or Hebrew letter is two bytes of UTF-8, and a CJK one three, so
 * a count in bytes read such a subtitle two or three times as fast as it is.
 */
final class FixReadingSpeedTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testTwoCyrillicCuesReadAtAnEasySpeedStayApart(): void
    {
        // 32 and 33 characters in 2.5 s, about 13 a second, under Merge Fast Cues' 20.
        $source = "1\n00:00:01,000 --> 00:00:03,500\nПривет, как у тебя дела сегодня?\n\n"
            . "2\n00:00:03,600 --> 00:00:06,100\nХорошо, спасибо, а как твои дела?\n\n";

        $fixed = $this->fix($source);

        self::assertStringContainsString("1\n00:00:01,000 --> 00:00:03,500\nПривет, как у тебя дела сегодня?\n", $fixed);
        self::assertStringContainsString("2\n00:00:03,600 --> 00:00:06,100\nХорошо, спасибо, а как твои дела?\n", $fixed);
    }

    public function testAHebrewLineShorterThanTheWrapLengthStaysOnOneRow(): void
    {
        // 45 characters, under the wrap length of 50, and 79 bytes.
        $text = 'שלום, מה שלומך היום? הכול בסדר אצלי, תודה רבה';
        $source = "1\n00:00:01,000 --> 00:00:05,000\n" . $text . "\n\n";

        self::assertStringContainsString("\n" . $text . "\n", $this->fix($source));
    }

    private function fix(string $source): string
    {
        $factory = SubFixerPipelines::factory();
        $path = $this->createTemporaryDirectory('fix-speed') . '/cue.srt';
        file_put_contents($path, $source);
        $pipeline = $factory->create(new SubFixerOptions([]));
        self::assertTrue($pipeline->isSuccess());
        $srtFile = $factory->createSrtFile($pipeline->getValue(), $path);

        ob_start();
        try {
            $srtFile->process();
        } finally {
            ob_end_clean();
        }

        return $srtFile->srtText;
    }
}
