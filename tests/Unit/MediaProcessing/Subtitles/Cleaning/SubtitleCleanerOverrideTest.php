<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cleaning;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\Core\Utils\SubtitleLanguageFromName;
use App\MediaProcessing\Subtitles\Cleaning\CleanCueIdentity;
use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrector;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleAdDetector;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaner;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleRegexCleaner;
use App\MediaProcessing\Subtitles\Formatting\AssFormattingPolicy;
use App\MediaProcessing\Subtitles\Formatting\SrtFormattingPolicy;
use App\MediaProcessing\Subtitles\Formatting\SubtitleFormatter;
use App\MediaProcessing\Subtitles\Parsing\AssParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SrtParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;
use App\MediaProcessing\Subtitles\Parsing\SubtitleLineFactory;
use App\MediaProcessing\Subtitles\Parsing\SubtitleParser;
use App\MediaProcessing\Subtitles\Parsing\VttParsingRule;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class SubtitleCleanerOverrideTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SOURCE = "1\n00:00:10,000 --> 00:00:11,000\nwww.opensubtitles.org\n\n"
        . "2\n00:00:30,000 --> 00:00:31,000\nwww.example.com\n\n"
        . "3\n00:00:50,000 --> 00:00:51,000\nA normal dialogue line.\n\n";

    public function testParsedAndFileCleaningWriteTheSameBytesWithAndWithoutOverrides(): void
    {
        [$cleaner, $parser] = $this->pipeline();
        $ad = $this->identity(10.0, 'www.opensubtitles.org');
        $warning = $this->identity(30.0, 'www.example.com');

        foreach ([[], [$ad => 'keep', $warning => 'remove']] as $overrides) {
            $parsed = new SubtitleFile('Fixture.en.srt', new SubtitleCleanerFileData());
            $parsed->setContents(self::SOURCE);
            self::assertTrue($parser->parseFile($parsed)->isSuccess());
            self::assertTrue($cleaner->cleanParsedSubtitle($parsed, null, $overrides)->isSuccess());
            $expected = $parsed->getContents();

            $path = $this->createTemporaryDirectory('clean-override') . '/Fixture.en.srt';
            file_put_contents($path, self::SOURCE);
            $source = new SubtitleFile($path, new SubtitleCleanerFileData());
            $result = $cleaner->cleanSubtitle($source, lineOverrides: $overrides);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame($expected, file_get_contents($path));
            self::assertSame($overrides === [], !str_contains($expected, 'www.opensubtitles.org'));
            self::assertSame($overrides !== [], !str_contains($expected, 'www.example.com'));
        }
    }

    public function testStaleIdentityFailsWithoutWriting(): void
    {
        [$cleaner] = $this->pipeline();
        $path = $this->createTemporaryDirectory('clean-stale') . '/Fixture.en.srt';
        file_put_contents($path, self::SOURCE);

        $result = $cleaner->cleanSubtitle(
            new SubtitleFile($path, new SubtitleCleanerFileData()),
            null,
            null,
            lineOverrides: [$this->identity(10.0, 'Changed text') => 'keep'],
        );

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('no longer matches', $result->getMessage());
        self::assertSame(self::SOURCE, file_get_contents($path));
    }

    public function testDuplicateIdentityFailsClosed(): void
    {
        [$cleaner] = $this->pipeline();
        $duplicate = "1\n00:00:10,000 --> 00:00:11,000\nwww.opensubtitles.org\n\n"
            . "2\n00:00:10,000 --> 00:00:11,000\nwww.opensubtitles.org\n\n"
            . "3\n00:00:50,000 --> 00:00:51,000\nA normal dialogue line.\n\n";
        $path = $this->createTemporaryDirectory('clean-duplicate') . '/Fixture.en.srt';
        file_put_contents($path, $duplicate);

        $result = $cleaner->cleanSubtitle(
            new SubtitleFile($path, new SubtitleCleanerFileData()),
            null,
            null,
            lineOverrides: [$this->identity(10.0, 'www.opensubtitles.org') => 'keep'],
        );

        self::assertTrue($result->isFailure());
        self::assertSame($duplicate, file_get_contents($path));
    }

    public function testProtectedCueCannotBeRemoved(): void
    {
        [$cleaner] = $this->pipeline();
        $source = "1\n00:00:10,000 --> 00:00:11,000\ncaptionmax.com\n\n"
            . "2\n00:00:50,000 --> 00:00:51,000\nA normal dialogue line.\n\n";
        $path = $this->createTemporaryDirectory('clean-protected') . '/Fixture.en.srt';
        file_put_contents($path, $source);

        $result = $cleaner->cleanSubtitle(
            new SubtitleFile($path, new SubtitleCleanerFileData()),
            null,
            null,
            lineOverrides: [$this->identity(10.0, 'captionmax.com') => 'remove'],
        );

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('protected', $result->getMessage());
        self::assertSame($source, file_get_contents($path));
    }

    public function testOverrideCannotRemoveEveryCue(): void
    {
        [$cleaner] = $this->pipeline();
        $source = "1\n00:00:30,000 --> 00:00:31,000\nwww.example.com\n\n";
        $path = $this->createTemporaryDirectory('clean-last-cue') . '/Fixture.en.srt';
        file_put_contents($path, $source);

        $result = $cleaner->cleanSubtitle(
            new SubtitleFile($path, new SubtitleCleanerFileData()),
            null,
            null,
            lineOverrides: [$this->identity(30.0, 'www.example.com') => 'remove'],
        );

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Cleaning stops, because it would remove every line of the subtitle. Check the cleaning options.', $result->getMessage());
        self::assertStringNotContainsString('regex', $result->getMessage(), 'A person never set a regex, so the reason does not name one.');
        self::assertSame($source, file_get_contents($path));
    }

    private function identity(float $start, string $text): string
    {
        $line = (new SubtitleLineFactory())->create();
        $line->setStartTime($start);
        $line->setText($text);

        return CleanCueIdentity::forLine($line);
    }

    /** @return array{SubtitleCleaner, SubtitleParser} */
    private function pipeline(): array
    {
        $logger = self::createStub(LoggerInterface::class);
        $handler = self::createStub(ResultHandler::class);
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        $strings = new StringUtils($logger);
        $normalizer = new SubtitleTextNormalizer($logger);
        $reader = new SubtitleFileReader($logger, $normalizer);
        $lineFactory = new SubtitleLineFactory();
        $srt = new SrtParsingRule($logger, $lineFactory, $strings);
        $parser = new SubtitleParser(
            $handler,
            $reader,
            $srt,
            new AssParsingRule($lineFactory, $strings),
            new VttParsingRule($srt, $handler),
        );
        $formatter = new SubtitleFormatter(
            $handler,
            new SrtFormattingPolicy($logger, $strings),
            new AssFormattingPolicy($strings),
        );
        $cleaner = new SubtitleCleaner(
            $config,
            RunOptionsFactory::with(['formatting' => false]),
            $logger,
            $handler,
            $parser,
            $formatter,
            new SubtitleRegexCleaner(),
            new SubtitleAdDetector(),
            self::createStub(DisplayUtils::class),
            $reader,
            new SubtitleLanguageFromName(new LanguageUtils(), new LanguageMatcher(new LanguageUtils())),
            new CueTextCorrector($logger),
            FileTransferFactory::sameDevice(),
        );

        return [$cleaner, $parser];
    }
}
