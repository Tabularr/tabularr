<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cleaning;

use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaner;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\LegacyEncoding;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Subtitles\SubtitleCleanerFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Clean Subtitle Files over a sidecar saved in a code page before UTF-8. */
final class SubtitleCleanerLegacyEncodingTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('legacy-clean');
    }

    public function testARussianWindows1251SidecarIsWrittenAsCyrillicUtf8(): void
    {
        $dialogue = "Привет, как дела?\nЧто ты здесь делаешь?\nЯ не знаю, где он.";
        $path = $this->write('Movie.ru.srt', "1\r\n00:00:01,000 --> 00:00:03,000\r\n" . iconv('UTF-8', 'CP1251', $dialogue) . "\r\n");

        $result = $this->cleaner()->cleanSubtitle(new SubtitleFile($path, new SubtitleCleanerFileData()), new SubtitleCleaningOptions(languages: ['ru']));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        // Most of the file's lines end in Windows endings, so every line is written with them.
        self::assertSame("1\r\n00:00:01,000 --> 00:00:03,000\r\n" . str_replace("\n", "\r\n", $dialogue) . "\r\n", file_get_contents($path));
    }

    public function testASidecarWhoseCodePageIsAGuessIsLeftAsItIs(): void
    {
        $bytes = "1\r\n00:00:01,000 --> 00:00:03,000\r\n" . iconv('UTF-8', 'CP1253', "Γεια σου, τι κάνεις;\nΔεν ξέρω πού είναι.\nΑυτό έγινε πριν πολύ καιρό.") . "\r\n";
        $path = $this->write('Movie.srt', $bytes);

        $result = $this->cleaner()->cleanSubtitle(new SubtitleFile($path, new SubtitleCleanerFileData()), new SubtitleCleaningOptions(languages: []));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString(LegacyEncoding::UNSURE, $result->getMessage());
        self::assertSame($bytes, file_get_contents($path));
    }

    /**
     * A UTF-16 or UTF-32 sidecar is written back in its own encoding, so reading it in UTF-8 is
     * no change the clean makes, and a clean sidecar in one of them is left as it is.
     *
     * @return iterable<string, array{string}>
     */
    public static function unicodeEncodings(): iterable
    {
        yield 'UTF-16LE with its mark' => ["\xFF\xFE" . mb_convert_encoding(self::CLEAN_SIDECAR, 'UTF-16LE', 'UTF-8')];
        yield 'UTF-16BE with its mark' => ["\xFE\xFF" . mb_convert_encoding(self::CLEAN_SIDECAR, 'UTF-16BE', 'UTF-8')];
        yield 'UTF-16LE with no mark' => [mb_convert_encoding(self::CLEAN_SIDECAR, 'UTF-16LE', 'UTF-8')];
        yield 'UTF-32LE with its mark' => ["\xFF\xFE\x00\x00" . mb_convert_encoding(self::CLEAN_SIDECAR, 'UTF-32LE', 'UTF-8')];
    }

    private const string CLEAN_SIDECAR = "1\r\n00:00:01,000 --> 00:00:03,000\r\nWhere did he go?\r\n\r\n2\r\n00:00:04,000 --> 00:00:06,000\r\nI do not know.\r\n";

    #[\PHPUnit\Framework\Attributes\DataProvider('unicodeEncodings')]
    public function testACleanUnicodeSidecarIsLeftAsItIs(string $bytes): void
    {
        $path = $this->write('Movie.en.srt', $bytes);

        $result = $this->cleaner()->cleanSubtitle(new SubtitleFile($path, new SubtitleCleanerFileData()), new SubtitleCleaningOptions(languages: ['en']));

        self::assertTrue($result->isNoOp(), $result->getMessage());
        self::assertStringNotContainsString('encoding converted', $result->getMessage());
        self::assertSame($bytes, file_get_contents($path));
    }

    private function write(string $name, string $bytes): string
    {
        $path = $this->directory . '/' . $name;
        file_put_contents($path, $bytes);

        return $path;
    }

    private function cleaner(): SubtitleCleaner
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        [, $cleaner] = SubtitleCleanerFactory::pipeline($config, self::createStub(DisplayUtils::class), RunOptionsFactory::with(['formatting' => false]));

        return $cleaner;
    }
}
