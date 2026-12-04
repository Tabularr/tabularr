<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Trimming;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\Trimming\SubtitleTrimmer;
use App\MediaProcessing\Subtitles\Trimming\SubtitleTrimmingFactory;
use App\MediaProcessing\Subtitles\Trimming\SubtitleTrimmingPipeline;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

#[AllowMockObjectsWithoutExpectations]
final class SubtitleTrimmerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var LoggerInterface&Stub */
    private LoggerInterface $logger;

    /** @var ResultHandler&Stub */
    private ResultHandler $resultHandler;

    /** @var SubtitleTrimmingFactory&MockObject */
    private SubtitleTrimmingFactory $factory;

    private SubtitleTrimmer $trimmer;

    /** @var string[] */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->logger = self::createStub(LoggerInterface::class);
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->factory = $this->createMock(SubtitleTrimmingFactory::class);
        $this->trimmer = new SubtitleTrimmer($this->logger, $this->resultHandler, $this->factory);
    }

    // File too small

    public function testTrimReturnsFailureForSmallFile(): void
    {
        $file = $this->createFile('.srt', '');

        $result = $this->trimmer->trimToDuration($file, 60.0);

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isFileSizeFailure());
    }

    // Extension routing

    public function testTrimRoutesAssToAssTrimmer(): void
    {
        $file = $this->createFile('.ass', 'test content here');
        $pipeline = $this->createMock(SubtitleTrimmingPipeline::class);

        $this->factory->expects($this->once())->method('createAssTrimmer')->willReturn($pipeline);
        $pipeline->expects($this->once())->method('trimToDuration')->with($file, 30.0)
            ->willReturn(Result::success());

        $result = $this->trimmer->trimToDuration($file, 30.0);
        $this->assertTrue($result->isSuccess());
    }

    public function testTrimRoutesSrtToSrtTrimmer(): void
    {
        $file = $this->createFile('.srt', 'test content');
        $pipeline = $this->createMock(SubtitleTrimmingPipeline::class);

        $this->factory->expects($this->once())->method('createSrtTrimmer')->willReturn($pipeline);
        $pipeline->expects($this->once())->method('trimToDuration')->with($file, 45.0)
            ->willReturn(Result::success());

        $result = $this->trimmer->trimToDuration($file, 45.0);
        $this->assertTrue($result->isSuccess());
    }

    // Unknown extension

    public function testTrimReturnsFailureForUnknownExtension(): void
    {
        $file = $this->createFile('.vtt', 'WEBVTT content');

        $result = $this->trimmer->trimToDuration($file, 30.0);

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isInvalidFileExtensionFailure());
    }

    // Failure / NoOp propagation

    public function testTrimPropagatesPipelineFailure(): void
    {
        $file = $this->createFile('.srt', 'content');
        $pipeline = $this->createMock(SubtitleTrimmingPipeline::class);

        $this->factory->expects($this->once())->method('createSrtTrimmer')->willReturn($pipeline);
        $pipeline->expects($this->once())->method('trimToDuration')
            ->willReturn(Result::parsingFailure('bad data'));

        $result = $this->trimmer->trimToDuration($file, 30.0);

        $this->assertTrue($result->isCommandFailure());
        // The translated message names the format it failed on (SRT here), so a wiring
        // slip that reported the wrong extension is visible, not just "a command failure".
        $this->assertStringContainsString('SRT', $result->getMessage());
    }

    public function testTrimReturnsNoOpWhenPipelineReturnsNoOp(): void
    {
        $file = $this->createFile('.srt', 'content');
        $pipeline = $this->createMock(SubtitleTrimmingPipeline::class);

        $this->factory->expects($this->once())->method('createSrtTrimmer')->willReturn($pipeline);
        $pipeline->expects($this->once())->method('trimToDuration')
            ->willReturn(Result::noOp('nothing to trim', LogLevel::Verbose));

        $result = $this->trimmer->trimToDuration($file, 30.0);

        $this->assertTrue($result->isNoOp());
    }

    // Helpers

    private function createFile(string $extension, string $content): SubtitleFile
    {
        // Write the file with its real extension in one step. The previous helper
        // created a tempnam() file and rename()d it to add the extension, but that
        // rename is denied (error 5) in C:\Windows\Temp on the development host. It failed on
        // every run and only file_put_contents() recreating the target masked it,
        // leaving 6 stray PHP warnings in the suite. SubtitleFile derives its
        // extension from the path, so the name is all that matters here.
        $path = $this->createTemporaryDirectory('trim') . '/subtitle' . $extension;
        if (file_put_contents($path, $content) === false) {
            $this->fail('Unable to create temp file: ' . $path);
        }
        $this->tempFiles[] = $path;
        return new SubtitleFile($path, new SubtitleCleanerFileData());
    }

    /**
     * The "too small" bound is the BOM's four bytes, and it is inclusive: four bytes is a
     * BOM and nothing else, five is a byte of content.
     */
    public function testAFileOfExactlyTheBomLengthIsTooSmallAndOneByteMoreIsNot(): void
    {
        $tooSmall = $this->createFile('.srt', "\xEF\xBB\xBFx");
        $this->assertSame(4, filesize($tooSmall->getRealPath()));
        $this->assertTrue($this->trimmer->trimToDuration($tooSmall, 5.0)->isFileSizeFailure());

        $justBigEnough = $this->createFile('.srt', "\xEF\xBB\xBFxy");
        $this->assertSame(5, filesize($justBigEnough->getRealPath()));

        $pipeline = $this->createMock(SubtitleTrimmingPipeline::class);
        $pipeline->method('trimToDuration')->willReturn(Result::success());
        $this->factory->method('createSrtTrimmer')->willReturn($pipeline);

        $this->assertTrue($this->trimmer->trimToDuration($justBigEnough, 5.0)->isSuccess());
    }

    /** The failure names the format it was trimming, upper-cased. */
    public function testTheFailureNamesTheFormat(): void
    {
        $file = $this->createFile('.ass', str_repeat('x', 40));

        $pipeline = $this->createMock(SubtitleTrimmingPipeline::class);
        $pipeline->method('trimToDuration')->willReturn(Result::commandFailure('nope'));
        $this->factory->method('createAssTrimmer')->willReturn($pipeline);

        $this->assertSame('Failed to trim ASS file.', $this->trimmer->trimToDuration($file, 5.0)->getMessage());
    }
}
