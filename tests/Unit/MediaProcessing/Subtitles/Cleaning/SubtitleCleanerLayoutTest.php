<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cleaning;

use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\MediaProcessing\Subtitles\Cleaning\CleanPreview;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaner;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Subtitles\SubtitleCleanerFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Clean Subtitle Files removes the ads of a subtitle and keeps the byte order mark and the line
 * endings the file had, because those are not what it cleans.
 */
final class SubtitleCleanerLayoutTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SOURCE = "\xEF\xBB\xBF1\r\n00:00:00,500 --> 00:00:02,000\r\nSubtitles by www.OpenSubtitles.org\r\n\r\n"
        . "2\r\n00:00:03,000 --> 00:00:05,000\r\nWe have to go.\r\n\r\n"
        . "3\r\n00:00:06,000 --> 00:00:08,000\r\nWhere are you going?\r\n\r\n";

    public function testACleanedSubtitleKeepsItsByteOrderMarkAndLineEndings(): void
    {
        $path = $this->createTemporaryDirectory('clean-layout') . '/Movie.en.srt';
        file_put_contents($path, self::SOURCE);

        $result = $this->cleaner()->cleanSubtitle(new SubtitleFile($path, new SubtitleCleanerFileData()), new SubtitleCleaningOptions(languages: []));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            "\xEF\xBB\xBF1\r\n00:00:03,000 --> 00:00:05,000\r\nWe have to go.\r\n\r\n2\r\n00:00:06,000 --> 00:00:08,000\r\nWhere are you going?\r\n",
            file_get_contents($path),
        );
    }

    public function testThePreviewShowsTheBytesTheCleanerWrites(): void
    {
        $path = $this->createTemporaryDirectory('clean-layout') . '/Movie.en.srt';
        file_put_contents($path, self::SOURCE);

        $preview = $this->preview()->fromText(self::SOURCE, 'Movie.en.srt', new SubtitleCleaningOptions(languages: []));
        $cleaned = $this->cleaner()->cleanSubtitle(new SubtitleFile($path, new SubtitleCleanerFileData()), new SubtitleCleaningOptions(languages: []));

        self::assertTrue($cleaned->isSuccess(), $cleaned->getMessage());
        self::assertTrue($preview->isSuccess(), $preview->getMessage());
        self::assertSame(file_get_contents($path), $preview->getValue()['afterText']);
    }

    private function cleaner(): SubtitleCleaner
    {
        return $this->pipeline()[1];
    }

    private function preview(): CleanPreview
    {
        return $this->pipeline()[0];
    }

    /** @return array{CleanPreview, SubtitleCleaner} */
    private function pipeline(): array
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));

        return SubtitleCleanerFactory::pipeline($config, self::createStub(DisplayUtils::class), RunOptionsFactory::with(['formatting' => false]));
    }
}
