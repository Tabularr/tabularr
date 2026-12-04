<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Conversion;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConversionPipeline;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConverter;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConverterFactory;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

#[AllowMockObjectsWithoutExpectations]
final class SubtitleConverterTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private LoggerInterface $logger;
    private ResultHandler $resultHandler;
    /** @var SubtitleConverterFactory&MockObject */
    private SubtitleConverterFactory $factory;
    private SubtitleConverter $converter;

    /** @var string[] */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->logger = self::createStub(LoggerInterface::class);
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->factory = $this->createMock(SubtitleConverterFactory::class);
        $this->converter = new SubtitleConverter($this->logger, $this->resultHandler, $this->factory);
    }

    // Conversion routing

    public function testConvertAssToSrtDelegatesToAssToSrtConverter(): void
    {
        $file = $this->createFile('.ass', 'test content here');
        $policy = $this->createMock(SubtitleConversionPipeline::class);

        $this->factory->expects($this->once())->method('createAssToSrtConverter')->willReturn($policy);
        $policy->expects($this->once())->method('convertSubtitle')->with($file)->willReturn(Result::success());

        $result = $this->converter->convertSubtitle($file, 'ass', 'srt');
        $this->assertTrue($result->isSuccess());
    }

    public function testConvertVttToSrtDelegatesToVttToSrtConverter(): void
    {
        $file = $this->createFile('.vtt', 'WEBVTT content');
        $policy = $this->createMock(SubtitleConversionPipeline::class);

        $this->factory->expects($this->once())->method('createVttToSrtConverter')->willReturn($policy);
        $policy->expects($this->once())->method('convertSubtitle')->with($file)->willReturn(Result::success());

        $result = $this->converter->convertSubtitle($file, 'vtt', 'srt');
        $this->assertTrue($result->isSuccess());
    }

    // Unsupported conversion

    public function testConvertUnsupportedCombinationReturnsFailure(): void
    {
        $file = $this->createFile('.srt', "1\n00:00:01,000 --> 00:00:02,000\nTest\n");

        $result = $this->converter->convertSubtitle($file, 'srt', 'ass');
        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isLogicFailure());
    }

    // File too small

    public function testConvertReturnsFailureForSmallFile(): void
    {
        $file = $this->createFile('.ass', ''); // empty

        $result = $this->converter->convertSubtitle($file, 'ass', 'srt');
        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isFileSizeFailure());
    }

    // Failure propagation

    public function testConvertPropagatesPolicyFailure(): void
    {
        $file = $this->createFile('.ass', 'test content');
        $policy = $this->createMock(SubtitleConversionPipeline::class);

        $this->factory->expects($this->once())->method('createAssToSrtConverter')->willReturn($policy);
        $policy->expects($this->once())->method('convertSubtitle')->with($file)->willReturn(Result::parsingFailure('bad format'));

        $result = $this->converter->convertSubtitle($file, 'ass', 'srt');
        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isCommandFailure());
    }

    // Helpers

    private function createFile(string $extension, string $content): SubtitleFile
    {
        // Written directly under a unique name, never tempnam()+rename(): on Windows a
        // rename of a just-created temp file races the antivirus scan holding it open
        // and loses with "rename(): Access is denied". A PHPUnit warning that came and
        // went with scanner load and made the suite's warning count drift (21↔28).
        $path = $this->createTemporaryDirectory('sc') . '/subtitle' . $extension;
        if (file_put_contents($path, $content) === false) {
            $this->fail('Unable to create temp file.');
        }
        $this->tempFiles[] = $path;
        return new SubtitleFile($path, new SubtitleCleanerFileData());
    }

    /**
     * The "too small" bound is the BOM's four bytes, and it is inclusive: a file of exactly
     * four bytes is a BOM and nothing else, five bytes is a byte of content.
     */
    public function testAFileOfExactlyTheBomLengthIsTooSmallAndOneByteMoreIsNot(): void
    {
        $tooSmall = $this->createFile('ass', "\xEF\xBB\xBFx");   // 4 bytes
        $this->assertSame(4, filesize($tooSmall->getRealPath()));
        $this->assertTrue($this->converter->convertSubtitle($tooSmall, 'ass', 'srt')->isFileSizeFailure());

        $justBigEnough = $this->createFile('ass', "\xEF\xBB\xBFxy"); // 5 bytes
        $this->assertSame(5, filesize($justBigEnough->getRealPath()));

        $pipeline = $this->createMock(SubtitleConversionPipeline::class);
        $pipeline->method('convertSubtitle')->willReturn(Result::success());
        $this->factory->method('createAssToSrtConverter')->willReturn($pipeline);

        $this->assertTrue($this->converter->convertSubtitle($justBigEnough, 'ass', 'srt')->isSuccess());
    }

    /**
     * Both halves of each pair have to match. `&&` mutated to `||` makes any conversion
     * whose SOURCE is vtt, or whose TARGET is srt, take the vtt pipeline, so `ass`. `srt`
     * would silently be parsed as WebVTT.
     */
    public function testAHalfMatchingPairIsNotSupported(): void
    {
        $file = $this->createFile('ass', str_repeat('x', 40));

        $this->factory->expects($this->never())->method('createAssToSrtConverter');
        $this->factory->expects($this->never())->method('createVttToSrtConverter');

        $this->assertTrue($this->converter->convertSubtitle($file, 'ass', 'vtt')->isLogicFailure());
        $this->assertTrue($this->converter->convertSubtitle($file, 'vtt', 'ass')->isLogicFailure());
        $this->assertTrue($this->converter->convertSubtitle($file, 'srt', 'srt')->isLogicFailure());
    }

    /** The failure names both formats, upper-cased, in the direction they were asked for. */
    public function testThePolicyFailureNamesBothFormatsInOrder(): void
    {
        $file = $this->createFile('vtt', str_repeat('x', 40));

        $pipeline = $this->createMock(SubtitleConversionPipeline::class);
        $pipeline->method('convertSubtitle')->willReturn(Result::parsingFailure('nope'));
        $this->factory->method('createVttToSrtConverter')->willReturn($pipeline);

        $result = $this->converter->convertSubtitle($file, 'vtt', 'srt');

        $this->assertTrue($result->isCommandFailure());
        $this->assertSame('Failed to convert VTT to SRT.', $result->getMessage());
    }
}
