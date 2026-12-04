<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles;

use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleLine;
use PHPUnit\Framework\TestCase;

final class SubtitleLineTest extends TestCase
{
    private SubtitleLine $line;

    protected function setUp(): void
    {
        $this->line = new SubtitleLine(new SubtitleCleanerLineData());
    }

    // -------------------------------------------------------------------------
    // Defaults. Fresh instance must not throw
    // -------------------------------------------------------------------------

    public function testDefaultTextIsEmpty(): void
    {
        $this->assertSame('', $this->line->getText());
    }

    public function testDefaultStyleIsEmpty(): void
    {
        $this->assertSame('', $this->line->getStyle());
    }

    public function testDefaultFullLineIsEmpty(): void
    {
        $this->assertSame('', $this->line->getFullLine());
    }

    public function testDefaultIndexIsZero(): void
    {
        $this->assertSame(0, $this->line->getIndex());
    }

    public function testDefaultStartTimeIsNull(): void
    {
        $this->assertNull($this->line->getStartTime());
    }

    public function testDefaultEndTimeIsNull(): void
    {
        $this->assertNull($this->line->getEndTime());
    }

    public function testDefaultOriginalIndexIsZero(): void
    {
        $this->assertSame(0, $this->line->getOriginalIndex());
    }

    public function testDefaultOriginalStartTimeIsNull(): void
    {
        $this->assertNull($this->line->getOriginalStartTime());
    }

    public function testDefaultOriginalEndTimeIsNull(): void
    {
        $this->assertNull($this->line->getOriginalEndTime());
    }

    // -------------------------------------------------------------------------
    // Setter/getter round-trips
    // -------------------------------------------------------------------------

    public function testSetAndGetText(): void
    {
        $this->line->setText('Hello world');
        $this->assertSame('Hello world', $this->line->getText());
    }

    public function testSetAndGetIndex(): void
    {
        $this->line->setIndex(3);
        $this->assertSame(3, $this->line->getIndex());
    }

    public function testSetAndGetStartTime(): void
    {
        $this->line->setStartTime(1.5);
        $this->assertEqualsWithDelta(1.5, $this->line->getStartTime(), 0.001);
    }

    public function testSetAndGetEndTime(): void
    {
        $this->line->setEndTime(3.75);
        $this->assertEqualsWithDelta(3.75, $this->line->getEndTime(), 0.001);
    }

    public function testSetStartTimeToNull(): void
    {
        $this->line->setStartTime(1.0);
        $this->line->setStartTime(null);
        $this->assertNull($this->line->getStartTime());
    }

    public function testSetAndGetStyle(): void
    {
        $this->line->setStyle('Default');
        $this->assertSame('Default', $this->line->getStyle());
    }

    public function testSetAndGetFullLine(): void
    {
        $this->line->setFullLine('Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hello');
        $this->assertStringContainsString('Hello', $this->line->getFullLine());
    }

    public function testSetAndGetOriginalIndex(): void
    {
        $this->line->setOriginalIndex(7);
        $this->assertSame(7, $this->line->getOriginalIndex());
    }

    public function testSetAndGetOriginalStartTime(): void
    {
        $this->line->setOriginalStartTime('0:00:01.00');
        $this->assertSame('0:00:01.00', $this->line->getOriginalStartTime());
    }

    public function testSetAndGetOriginalEndTime(): void
    {
        $this->line->setOriginalEndTime('0:00:02.00');
        $this->assertSame('0:00:02.00', $this->line->getOriginalEndTime());
    }

    // -------------------------------------------------------------------------
    // CleanerData is accessible
    // -------------------------------------------------------------------------

    public function testGetCleanerDataReturnsProvidedInstance(): void
    {
        $cleanerData = new SubtitleCleanerLineData();
        $line = new SubtitleLine($cleanerData);
        $this->assertSame($cleanerData, $line->getCleanerData());
    }

    // -------------------------------------------------------------------------
    // Instances are independent
    // -------------------------------------------------------------------------

    public function testInstancesAreIndependent(): void
    {
        $a = new SubtitleLine(new SubtitleCleanerLineData());
        $b = new SubtitleLine(new SubtitleCleanerLineData());

        $a->setText('line A');
        $a->setIndex(1);

        $this->assertSame('', $b->getText());
    }
}
