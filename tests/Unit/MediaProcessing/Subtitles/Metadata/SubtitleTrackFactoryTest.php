<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Metadata;

use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackFactory;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use PHPUnit\Framework\TestCase;

final class SubtitleTrackFactoryTest extends TestCase
{
    private SubtitleTrackFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new SubtitleTrackFactory();
    }

    public function testCreateReturnsSubtitleTrack(): void
    {
        $result = $this->factory->create();

        $this->assertInstanceOf(SubtitleTrack::class, $result);
    }

    public function testCreateReturnsDistinctInstances(): void
    {
        $a = $this->factory->create();
        $b = $this->factory->create();

        $this->assertNotSame($a, $b);
    }
}
