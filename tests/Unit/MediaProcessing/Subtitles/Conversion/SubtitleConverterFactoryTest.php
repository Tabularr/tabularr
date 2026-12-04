<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Conversion;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrector;
use App\MediaProcessing\Subtitles\Conversion\AssToSrtPolicy;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConversionPipeline;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConverterFactory;
use App\MediaProcessing\Subtitles\Conversion\VttToSrtPolicy;
use App\MediaProcessing\Subtitles\Formatting\SrtFormattingPolicy;
use App\MediaProcessing\Subtitles\Parsing\AssParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SrtParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;
use App\MediaProcessing\Subtitles\Parsing\SubtitleLineFactory;
use App\MediaProcessing\Subtitles\Parsing\VttParsingRule;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class SubtitleConverterFactoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SubtitleConverterFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new SubtitleConverterFactory(
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            self::createStub(SubtitleFileReader::class),
            self::createStub(AssParsingRule::class),
            self::createStub(AssToSrtPolicy::class),
            self::createStub(SrtFormattingPolicy::class),
            self::createStub(VttParsingRule::class),
            self::createStub(VttToSrtPolicy::class),
            new CueTextCorrector(self::createStub(LoggerInterface::class)),
            \Tests\Support\FileTransferFactory::sameDevice(),
        );
    }

    public function testCreateAssToSrtConverterReturnsSubtitleConversionPipeline(): void
    {
        $result = $this->factory->createAssToSrtConverter();

        $this->assertInstanceOf(SubtitleConversionPipeline::class, $result);
    }

    public function testCreateVttToSrtConverterReturnsSubtitleConversionPipeline(): void
    {
        $result = $this->factory->createVttToSrtConverter();

        $this->assertInstanceOf(SubtitleConversionPipeline::class, $result);
    }

    /**
     * A pipeline the factory built is CONFIGURED, and the only way to see that is to run
     * it: `SubtitleConversionPipeline` refuses with a dependency failure unless all three
     * of parser, converter and formatter are set, so each `set*()` call the factory makes
     * is a `MethodCallRemoval` mutant that `assertInstanceOf()` cannot see.
     *
     * Real collaborators throughout. These are the classes production wires together, and
     * a stubbed one answers `null` where the pipeline expects a `Result`.
     */
    public function testTheAssToSrtPipelineConvertsARealFile(): void
    {
        $srt = $this->convertThrough(
            $this->realFactory()->createAssToSrtConverter(),
            'ass',
            "[Script Info]\nTitle: Test\n\n"
            . "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.50,Default,,0,0,0,,{\\i1}Hello{\\i0} there\n",
        );

        $this->assertSame(
            "1\n00:00:01,000 --> 00:00:02,500\n<i>Hello</i> there\n",
            $srt,
        );
    }

    /** The same for the VTT pipeline, which shares the formatter and nothing else. */
    public function testTheVttToSrtPipelineConvertsARealFile(): void
    {
        $srt = $this->convertThrough(
            $this->realFactory()->createVttToSrtConverter(),
            'vtt',
            "WEBVTT\n\n00:00:01.000 --> 00:00:02.500\nHello there\n\n",
        );

        $this->assertSame(
            "1\n00:00:01,000 --> 00:00:02,500\nHello there\n",
            $srt,
        );
    }

    /** A WebVTT source is converted with every text correction, which it always was. */
    public function testTheVttToSrtPipelineWritesTheCorrectedText(): void
    {
        $srt = $this->convertThrough(
            $this->realFactory()->createVttToSrtConverter(),
            'vtt',
            "WEBVTT\n\n00:00:01.000 --> 00:00:02.500\n¶ Sing along ¶\n\n",
        );

        $this->assertSame("1\n00:00:01,000 --> 00:00:02,500\n♪ Sing along ♪\n", $srt);
    }

    /** An ASS source was never corrected, so its conversion keeps its text. */
    public function testTheAssToSrtPipelineWritesItsTextUncorrected(): void
    {
        $srt = $this->convertThrough(
            $this->realFactory()->createAssToSrtConverter(),
            'ass',
            "[Script Info]\nTitle: Test\n\n"
            . "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.50,Default,,0,0,0,,¶ Sing along ¶\n",
        );

        $this->assertSame("1\n00:00:01,000 --> 00:00:02,500\n¶ Sing along ¶\n", $srt);
    }

    /**
     * Runs $source through $pipeline and returns what landed on disk.
     *
     * @return string the converted file's contents
     */
    private function convertThrough(SubtitleConversionPipeline $pipeline, string $extension, string $source): string
    {
        $dir = $this->createTemporaryDirectory('temp') . '/temp';
        if (!mkdir($dir) && !is_dir($dir)) {
            $this->fail('Unable to create temporary directory.');
        }

        $input = $dir . DIRECTORY_SEPARATOR . 'Movie.' . $extension;
        $output = $dir . DIRECTORY_SEPARATOR . 'Movie.srt';
        file_put_contents($input, $source);

        try {
            $file = new SubtitleFile($input, new SubtitleCleanerFileData());
            $this->assertTrue($pipeline->convertSubtitle($file)->isSuccess());
            $this->assertFileExists($output);

            return (string) file_get_contents($output);
        } finally {
            @unlink($input);
            @unlink($output);
            @rmdir($dir);
        }
    }

    private function realFactory(): SubtitleConverterFactory
    {
        $logger = self::createStub(LoggerInterface::class);
        $stringUtils = new StringUtils($logger);
        $lineFactory = new SubtitleLineFactory();
        $srtParsing = new SrtParsingRule($logger, $lineFactory, $stringUtils);

        return new SubtitleConverterFactory(
            $logger,
            new ResultHandler($logger),
            new SubtitleFileReader($logger, new SubtitleTextNormalizer($logger)),
            new AssParsingRule($lineFactory, $stringUtils),
            new AssToSrtPolicy(),
            new SrtFormattingPolicy($logger, $stringUtils),
            new VttParsingRule($srtParsing, new ResultHandler($logger)),
            new VttToSrtPolicy(),
            new CueTextCorrector($logger),
            \Tests\Support\FileTransferFactory::sameDevice(),
        );
    }
}
