<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Parsing;

use App\MediaProcessing\Subtitles\Parsing\SubtitleLineFactory;
use App\MediaProcessing\Subtitles\SubtitleLine;
use PHPUnit\Framework\TestCase;

/**
 * SubtitleLineFactory::create() builds a SubtitleLine already wired with its own
 * fresh SubtitleCleanerLineData. The per-line mutable state the cleaner writes to.
 * That the cleaner-data is present is guaranteed by SubtitleLine's non-nullable
 * constructor param; the contract worth pinning is that each call gets a *distinct*
 * one (no shared mutable state across lines). See the two distinctness tests below.
 */
final class SubtitleLineFactoryTest extends TestCase
{
    private SubtitleLineFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new SubtitleLineFactory();
    }

    public function testCreateReturnsSubtitleLine(): void
    {
        $result = $this->factory->create();

        $this->assertInstanceOf(SubtitleLine::class, $result);
    }

    public function testCreateReturnsDistinctInstances(): void
    {
        $a = $this->factory->create();
        $b = $this->factory->create();

        $this->assertNotSame($a, $b);
    }

    public function testCreateReturnsDistinctCleanerDataInstances(): void
    {
        $a = $this->factory->create();
        $b = $this->factory->create();

        $this->assertNotSame($a->getCleanerData(), $b->getCleanerData());
    }
}
