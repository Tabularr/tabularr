<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Audio\Factories;

use App\MediaProcessing\Audio\Factories\AudioTrackFactory;
use App\MediaProcessing\Audio\Models\AudioTrack;
use PHPUnit\Framework\TestCase;

final class AudioTrackFactoryTest extends TestCase
{
    private AudioTrackFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new AudioTrackFactory();
    }

    public function testCreateReturnsAudioTrackInstance(): void
    {
        $track = $this->factory->create();

        $this->assertInstanceOf(AudioTrack::class, $track);
    }

    public function testCreateReturnsDistinctInstances(): void
    {
        $track1 = $this->factory->create();
        $track2 = $this->factory->create();

        $this->assertNotSame($track1, $track2);
    }
}
