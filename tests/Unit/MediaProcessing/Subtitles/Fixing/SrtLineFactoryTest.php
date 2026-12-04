<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\ConsoleReportPrinter;
use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;
use App\MediaProcessing\Subtitles\Fixing\CueTextTransformer;
use App\MediaProcessing\Subtitles\Fixing\FixReportCollector;
use App\MediaProcessing\Subtitles\Fixing\SrtFile;
use App\MediaProcessing\Subtitles\Fixing\SrtLine;
use App\MediaProcessing\Subtitles\Fixing\SrtLineFactory;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTextTools;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

final class SrtLineFactoryTest extends TestCase
{
    /** @var SubFixerOptions&Stub */
    private SubFixerOptions $config;

    /** @var ConsoleReportPrinter&Stub */
    private ConsoleReportPrinter $printer;

    /** @var SubFixerTextTools&Stub */
    private SubFixerTextTools $utils;

    private SrtLineFactory $factory;

    protected function setUp(): void
    {
        $this->config = self::createStub(SubFixerOptions::class);
        $this->printer = self::createStub(ConsoleReportPrinter::class);
        $this->utils = self::createStub(SubFixerTextTools::class);
        $this->factory = new SrtLineFactory(
            $this->config,
            $this->printer,
            $this->utils,
            new CueAnalyzer(),
            new CueTextTransformer($this->utils, $this->printer, new FixReportCollector()),
        );
    }

    public function testCreateFromCueReturnsSrtLineInstance(): void
    {
        /** @var SrtFile&MockObject $srtFile */
        $srtFile = self::createStub(SrtFile::class);

        $line = $this->createLine($srtFile);

        $this->assertInstanceOf(SrtLine::class, $line);
    }

    public function testCreateFromCueWithDifferentSrtFilesReturnsDistinctInstances(): void
    {
        /** @var SrtFile&MockObject $srtFile1 */
        $srtFile1 = self::createStub(SrtFile::class);
        /** @var SrtFile&MockObject $srtFile2 */
        $srtFile2 = self::createStub(SrtFile::class);

        $line1 = $this->createLine($srtFile1);
        $line2 = $this->createLine($srtFile2);

        $this->assertNotSame($line1, $line2);
    }

    /**
     * A line is born fully initialized. Reading any cue accessor straight after
     * construction must not hit an uninitialized typed property.
     */
    public function testCreateFromCueReturnsFullyInitializedLine(): void
    {
        /** @var SrtFile&MockObject $srtFile */
        $srtFile = self::createStub(SrtFile::class);

        $line = $this->createLine($srtFile);

        $this->assertSame(3, $line->getKey());
        $this->assertSame(4, $line->getIndex());
        $this->assertSame('00:00:01,000', $line->getTxtStart());
        $this->assertSame('00:00:02,500', $line->getTxtEnd());
        $this->assertSame(1000, $line->getStart());
        $this->assertSame(2500, $line->getEnd());
        $this->assertSame('Hello there.', $line->getText());
    }

    /**
     * `origText` is seeded from the same text the line is born with and has no setter,
     * so it keeps the birth value while `text` is mutated by the plugins.
     */
    public function testCreateFromCueSeedsOrigTextFromTheSameText(): void
    {
        /** @var SrtFile&MockObject $srtFile */
        $srtFile = self::createStub(SrtFile::class);

        $line = $this->createLine($srtFile);

        $this->assertSame('Hello there.', $line->getOrigText());
        $this->assertSame($line->getOrigText(), $line->getText());
    }

    /**
     * Cloning is how the plugins duplicate a line; it must yield a distinct object that
     * carries every value across (the drift-proof replacement for the old copiers).
     */
    public function testCloningALineCopiesEveryValueOntoADistinctObject(): void
    {
        /** @var SrtFile&MockObject $srtFile */
        $srtFile = self::createStub(SrtFile::class);

        $line = $this->createLine($srtFile);
        $copy = clone $line;

        $this->assertNotSame($line, $copy);
        $this->assertEquals($line, $copy);
    }

    private function createLine(SrtFile $srtFile): SrtLine
    {
        return $this->factory->createFromCue(
            srtFile: $srtFile,
            key: 3,
            index: 4,
            txtStart: '00:00:01,000',
            txtEnd: '00:00:02,500',
            start: 1000,
            end: 2500,
            text: 'Hello there.',
        );
    }
}
