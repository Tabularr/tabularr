<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Parsing;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Parsing\SrtParsingRule;
use App\MediaProcessing\Subtitles\Parsing\VttParsingRule;
use App\MediaProcessing\Subtitles\SubtitleFile;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

final class VttParsingRuleTest extends TestCase
{
    /** @var SrtParsingRule&MockObject */
    private SrtParsingRule $srtParsing;

    /** @var ResultHandler&Stub */
    private ResultHandler $resultHandler;

    private VttParsingRule $rule;

    protected function setUp(): void
    {
        $this->srtParsing = $this->createMock(SrtParsingRule::class);
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->rule = new VttParsingRule($this->srtParsing, $this->resultHandler);
    }

    public function testParseFileDelegatesToSrtParsingRule(): void
    {
        /** @var SubtitleFile&MockObject $file */
        $file = self::createStub(SubtitleFile::class);

        $expectedResult = Result::success();
        $this->srtParsing->expects($this->once())
            ->method('parseFile')
            ->with($file)
            ->willReturn($expectedResult);

        $result = $this->rule->parseFile($file);

        $this->assertSame($expectedResult, $result);
    }

    public function testParseFileReturnsFailureFromSrtParsingRule(): void
    {
        /** @var SubtitleFile&MockObject $file */
        $file = self::createStub(SubtitleFile::class);

        $expectedResult = Result::parsingFailure('Bad SRT format');
        $this->srtParsing->expects($this->once())
            ->method('parseFile')
            ->with($file)
            ->willReturn($expectedResult);

        $result = $this->rule->parseFile($file);

        $this->assertTrue($result->isFailure());
        $this->assertSame($expectedResult, $result);
    }
}
