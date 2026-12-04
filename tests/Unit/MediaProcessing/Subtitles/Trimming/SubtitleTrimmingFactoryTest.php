<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Trimming;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrector;
use App\MediaProcessing\Subtitles\Formatting\AssFormattingPolicy;
use App\MediaProcessing\Subtitles\Formatting\SrtFormattingPolicy;
use App\MediaProcessing\Subtitles\Parsing\AssParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SrtParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;
use App\MediaProcessing\Subtitles\Parsing\SubtitleLineFactory;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use App\MediaProcessing\Subtitles\Trimming\AssTrimmingPolicy;
use App\MediaProcessing\Subtitles\Trimming\SrtTrimmingPolicy;
use App\MediaProcessing\Subtitles\Trimming\SubtitleTrimmingFactory;
use App\MediaProcessing\Subtitles\Trimming\SubtitleTrimmingPipeline;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class SubtitleTrimmingFactoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SubtitleTrimmingFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new SubtitleTrimmingFactory(
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            self::createStub(SubtitleFileReader::class),
            self::createStub(AssParsingRule::class),
            self::createStub(AssTrimmingPolicy::class),
            self::createStub(AssFormattingPolicy::class),
            self::createStub(SrtParsingRule::class),
            self::createStub(SrtTrimmingPolicy::class),
            self::createStub(SrtFormattingPolicy::class),
            new CueTextCorrector(self::createStub(LoggerInterface::class)),
            \Tests\Support\FileTransferFactory::sameDevice(),
        );
    }

    public function testCreateAssTrimmerReturnsSubtitleTrimmingPipeline(): void
    {
        $result = $this->factory->createAssTrimmer();

        $this->assertInstanceOf(SubtitleTrimmingPipeline::class, $result);
    }

    public function testCreateSrtTrimmerReturnsSubtitleTrimmingPipeline(): void
    {
        $result = $this->factory->createSrtTrimmer();

        $this->assertInstanceOf(SubtitleTrimmingPipeline::class, $result);
    }

    /**
     * A pipeline the factory built is CONFIGURED, and the only way to see that is to run
     * it: `SubtitleTrimmingPipeline` refuses with a logic failure unless parser, trimmer
     * and formatter are all set, so each `set*()` call the factory makes is a
     * `MethodCallRemoval` mutant `assertInstanceOf()` cannot see.
     *
     * Real collaborators, and a real file on disk. Trimming rewrites its input in place,
     * so the file it wrote back is the evidence.
     *
     * @param non-empty-string $extension
     */
    #[DataProvider('trimmerProvider')]
    public function testTheBuiltPipelineTrimsARealFile(string $extension, string $source, string $expected): void
    {
        $factory = $this->realFactory();
        $pipeline = $extension === 'ass' ? $factory->createAssTrimmer() : $factory->createSrtTrimmer();

        $dir = $this->createTemporaryDirectory('temp') . '/temp';
        if (!mkdir($dir) && !is_dir($dir)) {
            $this->fail('Unable to create temporary directory.');
        }
        $path = $dir . DIRECTORY_SEPARATOR . 'Movie.' . $extension;
        file_put_contents($path, $source);

        try {
            $file = new SubtitleFile($path, new SubtitleCleanerFileData());

            $this->assertTrue($pipeline->trimToDuration($file, 5.0)->isSuccess());
            $this->assertSame($expected, (string) file_get_contents($path));
        } finally {
            @unlink($path);
            @rmdir($dir);
        }
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function trimmerProvider(): array
    {
        return [
            'srt' => [
                'srt',
                "1\n00:00:01,000 --> 00:00:02,000\nKept\n\n"
                . "2\n00:00:04,000 --> 00:00:09,000\nClamped\n\n"
                . "3\n00:00:20,000 --> 00:00:22,000\nDropped\n",
                "1\n00:00:01,000 --> 00:00:02,000\nKept\n\n"
                . "2\n00:00:04,000 --> 00:00:05,000\nClamped\n",
            ],
            'srt with a pilcrow, which a trim has always corrected' => [
                'srt',
                "1\n00:00:01,000 --> 00:00:02,000\n¶ Kept ¶\n\n"
                . "2\n00:00:20,000 --> 00:00:22,000\nDropped\n",
                "1\n00:00:01,000 --> 00:00:02,000\n♪ Kept ♪\n",
            ],
            'ass' => [
                'ass',
                "[Script Info]\nTitle: Test\n\n"
                . "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
                . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Kept\n"
                . "Dialogue: 0,0:00:04.00,0:00:09.00,Default,,0,0,0,,Clamped\n"
                . "Dialogue: 0,0:00:20.00,0:00:22.00,Default,,0,0,0,,Dropped\n",
                "[Script Info]\nTitle: Test\n\n[Events]\n"
                . "Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
                . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Kept\n"
                // The ASS footer is an empty section, so the document ends on a blank line.
                . "Dialogue: 0,0:00:04.00,0:00:05.00,Default,,0,0,0,,Clamped\n\n",
            ],
        ];
    }

    private function realFactory(): SubtitleTrimmingFactory
    {
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);
        $stringUtils = new StringUtils($logger);
        $lineFactory = new SubtitleLineFactory();

        return new SubtitleTrimmingFactory(
            $logger,
            $resultHandler,
            new SubtitleFileReader($logger, new SubtitleTextNormalizer($logger)),
            new AssParsingRule($lineFactory, $stringUtils),
            new AssTrimmingPolicy($logger),
            new AssFormattingPolicy($stringUtils),
            new SrtParsingRule($logger, $lineFactory, $stringUtils),
            new SrtTrimmingPolicy($logger),
            new SrtFormattingPolicy($logger, $stringUtils),
            new CueTextCorrector($logger),
            \Tests\Support\FileTransferFactory::sameDevice(),
        );
    }
}
