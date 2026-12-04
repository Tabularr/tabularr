<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles;

use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleLine;
use PHPUnit\Framework\TestCase;

final class SubtitleCleanerFileDataTest extends TestCase
{
    private SubtitleCleanerFileData $data;

    protected function setUp(): void
    {
        $this->data = new SubtitleCleanerFileData();
    }

    private function makeLine(): SubtitleLine
    {
        return new SubtitleLine(new SubtitleCleanerLineData());
    }

    // -------------------------------------------------------------------------
    // Defaults
    // -------------------------------------------------------------------------

    public function testDefaultsAreEmptyArrays(): void
    {
        $this->assertEmpty($this->data->getPurgeLines());
        $this->assertEmpty($this->data->getWarnLines());
        $this->assertEmpty($this->data->getAlwaysWarnLines());
        $this->assertEmpty($this->data->getWhitelistLines());
    }

    // -------------------------------------------------------------------------
    // addPurgeBlock accumulation
    // -------------------------------------------------------------------------

    public function testAddPurgeBlockAccumulates(): void
    {
        $this->data->addPurgeBlock($this->makeLine());
        $this->data->addPurgeBlock($this->makeLine());
        $this->assertCount(2, $this->data->getPurgeLines());
    }

    public function testAddWarnLineAccumulates(): void
    {
        $this->data->addWarnLine($this->makeLine());
        $this->assertCount(1, $this->data->getWarnLines());
    }

    public function testAddAlwaysWarnLineAccumulates(): void
    {
        $this->data->addAlwaysWarnLine($this->makeLine());
        $this->data->addAlwaysWarnLine($this->makeLine());
        $this->assertCount(2, $this->data->getAlwaysWarnLines());
    }

    public function testAddWhitelistLineAccumulates(): void
    {
        $this->data->addWhitelistLine($this->makeLine());
        $this->assertCount(1, $this->data->getWhitelistLines());
    }

    // -------------------------------------------------------------------------
    // Lists are independent of each other
    // -------------------------------------------------------------------------

    public function testAddingToPurgeDoesNotAffectWarn(): void
    {
        $this->data->addPurgeBlock($this->makeLine());
        $this->assertEmpty($this->data->getWarnLines());
        $this->assertEmpty($this->data->getAlwaysWarnLines());
        $this->assertEmpty($this->data->getWhitelistLines());
    }
}
