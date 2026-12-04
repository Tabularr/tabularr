<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles;

use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use PHPUnit\Framework\TestCase;

final class SubtitleCleanerLineDataTest extends TestCase
{
    private SubtitleCleanerLineData $data;

    protected function setUp(): void
    {
        $this->data = new SubtitleCleanerLineData();
    }

    public function testDefaultsAreZero(): void
    {
        $this->assertSame(0, $this->data->getRegexMatches());
        $this->assertSame(0, $this->data->getAlwaysWarnRegexMatches());
        $this->assertSame(0, $this->data->getWhitelistRegexMatches());
    }

    public function testSetAndGetRegexMatches(): void
    {
        $this->data->setRegexMatches(5);
        $this->assertSame(5, $this->data->getRegexMatches());
    }

    public function testSetAndGetAlwaysWarnRegexMatches(): void
    {
        $this->data->setAlwaysWarnRegexMatches(3);
        $this->assertSame(3, $this->data->getAlwaysWarnRegexMatches());
    }

    public function testSetAndGetWhitelistRegexMatches(): void
    {
        $this->data->setWhitelistRegexMatches(7);
        $this->assertSame(7, $this->data->getWhitelistRegexMatches());
    }

    public function testFieldsAreIndependent(): void
    {
        $this->data->setRegexMatches(10);
        $this->assertSame(0, $this->data->getAlwaysWarnRegexMatches());
        $this->assertSame(0, $this->data->getWhitelistRegexMatches());
    }

    public function testInstancesAreIndependent(): void
    {
        $a = new SubtitleCleanerLineData();
        $b = new SubtitleCleanerLineData();

        $a->setRegexMatches(99);

        $this->assertSame(0, $b->getRegexMatches());
    }
}
