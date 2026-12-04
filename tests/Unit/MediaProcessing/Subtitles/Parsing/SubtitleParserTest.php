<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Parsing;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Parsing\AssParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SrtParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;
use App\MediaProcessing\Subtitles\Parsing\SubtitleParser;
use App\MediaProcessing\Subtitles\Parsing\VttParsingRule;
use App\MediaProcessing\Subtitles\SubtitleFile;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class SubtitleParserTest extends TestCase
{
    /** @var ResultHandler&Stub */
    private ResultHandler $resultHandler;

    /** @var SubtitleFileReader&MockObject */
    private SubtitleFileReader $fileReader;

    /** @var SrtParsingRule&MockObject */
    private SrtParsingRule $srtParser;

    /** @var AssParsingRule&MockObject */
    private AssParsingRule $assParser;

    /** @var VttParsingRule&MockObject */
    private VttParsingRule $vttParser;

    private SubtitleParser $parser;

    protected function setUp(): void
    {
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->fileReader = $this->createMock(SubtitleFileReader::class);
        $this->srtParser = $this->createMock(SrtParsingRule::class);
        $this->assParser = $this->createMock(AssParsingRule::class);
        $this->vttParser = $this->createMock(VttParsingRule::class);

        $this->parser = new SubtitleParser(
            $this->resultHandler,
            $this->fileReader,
            $this->srtParser,
            $this->assParser,
            $this->vttParser,
        );
    }

    // Extension routing

    public function testParseFileRoutesSrtToSrtParser(): void
    {
        $file = $this->createFileMock('srt', "1\n00:00:01,000 --> 00:00:02,000\nHello\n");
        $this->srtParser->expects($this->once())->method('parseFile')->with($file)
            ->willReturn(Result::success());

        $result = $this->parser->parseFile($file);

        $this->assertTrue($result->isSuccess());
    }

    public function testParseFileRoutesAssToAssParser(): void
    {
        $file = $this->createFileMock('ass', 'Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hello');
        $this->assParser->expects($this->once())->method('parseFile')->with($file)
            ->willReturn(Result::success());

        $result = $this->parser->parseFile($file);

        $this->assertTrue($result->isSuccess());
    }

    public function testParseFileRoutesVttToVttParser(): void
    {
        $file = $this->createFileMock('vtt', "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHello\n");
        $this->vttParser->expects($this->once())->method('parseFile')->with($file)
            ->willReturn(Result::success());

        $result = $this->parser->parseFile($file);

        $this->assertTrue($result->isSuccess());
    }

    public function testParseFileReturnsFailureForUnsupportedExtension(): void
    {
        $file = $this->createFileMock('xyz', 'garbage');

        $result = $this->parser->parseFile($file);

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isInvalidFileExtensionFailure());
        $this->assertStringContainsString('Unsupported file extension', $result->getMessage());
    }

    // File reading before parsing

    public function testParseFileReadsFileWhenContentsEmpty(): void
    {
        $file = $this->createFileMock('srt', '');
        $this->fileReader->expects($this->once())->method('readFile')->with($file)
            ->willReturn(Result::success());

        $this->srtParser->expects($this->once())->method('parseFile')->with($file)
            ->willReturn(Result::success());

        $result = $this->parser->parseFile($file);

        $this->assertTrue($result->isSuccess());
    }

    public function testParseFileDoesNotReadFileWhenContentsAlreadyPresent(): void
    {
        $file = $this->createFileMock('srt', "1\n00:00:01,000 --> 00:00:02,000\nHello\n");
        $this->fileReader->expects($this->never())->method('readFile');

        $this->srtParser->expects($this->once())->method('parseFile')->with($file)
            ->willReturn(Result::success());

        $result = $this->parser->parseFile($file);

        $this->assertTrue($result->isSuccess());
    }

    // Error propagation

    public function testParseFilePropagatesFileReaderFailure(): void
    {
        $file = $this->createFileMock('srt', '');
        $expected = Result::fileNotFoundFailure('not found');
        $this->fileReader->expects($this->once())->method('readFile')->with($file)
            ->willReturn($expected);

        $this->srtParser->expects($this->never())->method('parseFile');

        $result = $this->parser->parseFile($file);

        $this->assertSame($expected, $result);
    }

    public function testParseFilePropagatesParserFailure(): void
    {
        $file = $this->createFileMock('srt', "1\n00:00:01,000 --> 00:00:02,000\nHello\n");
        $expected = Result::parsingFailure('parse error');
        $this->srtParser->expects($this->once())->method('parseFile')->with($file)
            ->willReturn($expected);

        $result = $this->parser->parseFile($file);

        $this->assertSame($expected, $result);
    }

    // Helpers

    /**
     * @return SubtitleFile&MockObject
     */
    private function createFileMock(string $extension, string $contents): SubtitleFile
    {
        /** @var SubtitleFile&MockObject $file */
        $file = self::createStub(SubtitleFile::class);
        $file->method('getExtension')->willReturn($extension);
        $file->method('getContents')->willReturn($contents);
        return $file;
    }
}
