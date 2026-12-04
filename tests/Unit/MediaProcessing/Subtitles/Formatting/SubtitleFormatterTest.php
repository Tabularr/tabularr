<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Formatting;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Formatting\AssFormattingPolicy;
use App\MediaProcessing\Subtitles\Formatting\SrtFormattingPolicy;
use App\MediaProcessing\Subtitles\Formatting\SubtitleFormatter;
use App\MediaProcessing\Subtitles\SubtitleFile;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class SubtitleFormatterTest extends TestCase
{
    /** @var ResultHandler&Stub */
    private ResultHandler $resultHandler;

    /** @var SrtFormattingPolicy&MockObject */
    private SrtFormattingPolicy $srtFormatter;

    /** @var AssFormattingPolicy&MockObject */
    private AssFormattingPolicy $assFormatter;

    private SubtitleFormatter $formatter;

    protected function setUp(): void
    {
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->srtFormatter = $this->createMock(SrtFormattingPolicy::class);
        $this->assFormatter = $this->createMock(AssFormattingPolicy::class);

        $this->formatter = new SubtitleFormatter(
            $this->resultHandler,
            $this->srtFormatter,
            $this->assFormatter,
        );
    }

    // formatToTarget extension routing

    public function testFormatToTargetRoutesSrtToSrtFormatter(): void
    {
        $file = $this->createFileMock('srt');
        $this->srtFormatter->expects($this->once())->method('formatToTarget')->with($file)
            ->willReturn(Result::success());
        // never() on the other policy: a routing table that fanned out to BOTH, or
        // sent .srt to the ASS policy, must not slip through on a bare isSuccess().
        $this->assFormatter->expects($this->never())->method('formatToTarget');

        $result = $this->formatter->formatToTarget($file);

        $this->assertTrue($result->isSuccess());
    }

    public function testFormatToTargetRoutesAssToAssFormatter(): void
    {
        $file = $this->createFileMock('ass');
        $this->assFormatter->expects($this->once())->method('formatToTarget')->with($file)
            ->willReturn(Result::success());
        $this->srtFormatter->expects($this->never())->method('formatToTarget');

        $result = $this->formatter->formatToTarget($file);

        $this->assertTrue($result->isSuccess());
    }

    public function testFormatToTargetReturnsFailureForUnsupportedExtension(): void
    {
        $file = $this->createFileMock('vtt');

        $result = $this->formatter->formatToTarget($file);

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isInvalidFileExtensionFailure());
    }

    public function testFormatToTargetPropagatesFormatterFailure(): void
    {
        $file = $this->createFileMock('srt');
        $expected = Result::parsingFailure('format error');
        $this->srtFormatter->expects($this->once())->method('formatToTarget')->with($file)
            ->willReturn($expected);

        $result = $this->formatter->formatToTarget($file);

        $this->assertSame($expected, $result);
    }

    // getOutputFileName

    public function testGetOutputFileNameRoutesSrtToSrtFormatter(): void
    {
        $expected = Result::successWithString('/path/to/file.srt');
        $this->srtFormatter->expects($this->once())->method('getOutputFileName')
            ->with('/path/to/file.srt')
            ->willReturn($expected);
        $this->assFormatter->expects($this->never())->method('getOutputFileName');

        $result = $this->formatter->getOutputFileName('/path/to/file.srt');

        // assertSame the policy's own Result: getOutputFileName returns the chosen
        // policy's output verbatim, so a mutation that returned a fresh success (losing
        // the resolved name) must be caught. IsSuccess() alone would not.
        $this->assertSame($expected, $result);
        $this->assertTrue($result->isSuccess());
        $this->assertSame('/path/to/file.srt', $result->getValue());
    }

    public function testGetOutputFileNameRoutesAssToAssFormatter(): void
    {
        $expected = Result::successWithString('/path/to/file.srt');
        $this->assFormatter->expects($this->once())->method('getOutputFileName')
            ->with('/path/to/file.ass')
            ->willReturn($expected);
        $this->srtFormatter->expects($this->never())->method('getOutputFileName');

        $result = $this->formatter->getOutputFileName('/path/to/file.ass');

        $this->assertSame($expected, $result);
        $this->assertTrue($result->isSuccess());
        $this->assertSame('/path/to/file.srt', $result->getValue());
    }

    public function testGetOutputFileNameReturnsFailureForUnsupportedExtension(): void
    {
        $result = $this->formatter->getOutputFileName('/path/to/file.vtt');

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isInvalidFileExtensionFailure());
    }

    // Helpers

    /**
     * @return SubtitleFile&MockObject
     */
    private function createFileMock(string $extension): SubtitleFile
    {
        /** @var SubtitleFile&MockObject $file */
        $file = self::createStub(SubtitleFile::class);
        $file->method('getExtension')->willReturn($extension);
        return $file;
    }
}
