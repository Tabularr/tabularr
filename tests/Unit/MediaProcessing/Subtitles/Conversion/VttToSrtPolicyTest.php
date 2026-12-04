<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Conversion;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Conversion\VttToSrtPolicy;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;
use PHPUnit\Framework\TestCase;

final class VttToSrtPolicyTest extends TestCase
{
    private VttToSrtPolicy $policy;
    private ResultHandler $resultHandler;

    protected function setUp(): void
    {
        $this->policy = new VttToSrtPolicy();
        $this->resultHandler = new ResultHandler(self::createStub(LoggerInterface::class));
    }

    private function getResultHandler(): ResultHandler
    {
        return $this->resultHandler;
    }

    private function makeFile(): SubtitleFile
    {
        return new SubtitleFile('/tmp/sub.vtt', new SubtitleCleanerFileData());
    }

    private function makeLine(string $text): SubtitleLine
    {
        $line = new SubtitleLine(new SubtitleCleanerLineData());
        $line->setText($text);
        $line->setStartTime(0.0);
        $line->setEndTime(1.0);
        return $line;
    }

    public function testEmptyLinesReturnsParsingFailure(): void
    {
        $result = $this->policy->convertTextLines($this->makeFile());
        $this->assertTrue($result->isParsingFailure());
    }

    public function testSuccessWithNonEmptyLines(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine('Hello')]);

        $result = $this->policy->convertTextLines($file);

        $this->assertTrue($result->isSuccess());
    }

    public function testMultipleBlankLinesCollapsedToOne(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine("Line one\n\n\nLine two")]);

        $this->policy->convertTextLines($file)->log($this->getResultHandler(), __METHOD__);

        $this->assertSame("Line one\nLine two", $file->getLines()[0]->getText());
        $this->assertTrue($file->isModified());
    }

    public function testLeadingAndTrailingWhitespaceStripped(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine("  Hello  ")]);

        $this->policy->convertTextLines($file)->log($this->getResultHandler(), __METHOD__);

        $this->assertSame('Hello', $file->getLines()[0]->getText());
        $this->assertTrue($file->isModified());
    }

    public function testUnchangedTextDoesNotSetModifiedFlag(): void
    {
        $file = $this->makeFile();
        $file->setLines([$this->makeLine("Hello\nWorld")]);

        $this->policy->convertTextLines($file)->log($this->getResultHandler(), __METHOD__);

        // Single newline is preserved unchanged
        $this->assertSame("Hello\nWorld", $file->getLines()[0]->getText());
        $this->assertFalse($file->isModified());
    }

    public function testMultipleLinesAreEachProcessed(): void
    {
        $file = $this->makeFile();
        $file->setLines([
            $this->makeLine("Clean"),
            $this->makeLine("Has\n\nExtra\n\n\nNewlines"),
        ]);

        $this->policy->convertTextLines($file)->log($this->getResultHandler(), __METHOD__);

        $lines = $file->getLines();
        $this->assertSame('Clean', $lines[0]->getText());
        $this->assertSame("Has\nExtra\nNewlines", $lines[1]->getText());
    }
}
