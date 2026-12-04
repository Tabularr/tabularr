<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Audio\Models;

use App\MediaProcessing\Audio\Models\AudioFile;
use App\MediaProcessing\Audio\Models\AudioTrack;
use PHPUnit\Framework\TestCase;

final class AudioTrackTest extends TestCase
{
    private AudioTrack $track;

    protected function setUp(): void
    {
        $this->track = new AudioTrack();
    }

    // -------------------------------------------------------------------------
    // Defaults
    // -------------------------------------------------------------------------

    public function testDefaultsAreZeroOrEmpty(): void
    {
        $this->assertSame(0, $this->track->getId());
        $this->assertSame('', $this->track->getCodec());
        $this->assertSame('', $this->track->getCodecId());
        $this->assertSame('', $this->track->getBitrate());
        $this->assertSame('', $this->track->getChannels());
        $this->assertSame('', $this->track->getLanguage());
        $this->assertSame('', $this->track->getTitle());
        $this->assertSame('', $this->track->getExtension());
        $this->assertSame('', $this->track->getEncoder());
        $this->assertEqualsWithDelta(0.0, $this->track->getDelay(), 0.001);
    }

    public function testDefaultBoolsAreCorrect(): void
    {
        $this->assertFalse($this->track->isDefault());
        $this->assertFalse($this->track->isForced());
    }

    // -------------------------------------------------------------------------
    // getAudioFile() without set throws. Same uninitialized-property risk as SubtitleTrack
    // -------------------------------------------------------------------------

    public function testGetAudioFileWithoutSetThrows(): void
    {
        $this->expectException(\Error::class);
        $this->track->getAudioFile();
    }

    // -------------------------------------------------------------------------
    // Setter/getter round-trips
    // -------------------------------------------------------------------------

    public function testSetAndGetId(): void
    {
        $this->track->setId(3);
        $this->assertSame(3, $this->track->getId());
    }

    public function testSetAndGetCodec(): void
    {
        $this->track->setCodec('aac');
        $this->assertSame('aac', $this->track->getCodec());
    }

    public function testSetAndGetLanguage(): void
    {
        $this->track->setLanguage('eng');
        $this->assertSame('eng', $this->track->getLanguage());
    }

    public function testSetAndGetDelay(): void
    {
        $this->track->setDelay(-200.5);
        $this->assertEqualsWithDelta(-200.5, $this->track->getDelay(), 0.001);
    }

    public function testSetAndGetAudioFile(): void
    {
        $audioFile = new AudioFile('/tmp/audio.flac');
        $this->track->setAudioFile($audioFile);
        $this->assertSame($audioFile, $this->track->getAudioFile());
    }

    public function testSetAndGetBoolFlags(): void
    {
        $this->track->setDefault(true);
        $this->track->setForced(true);

        $this->assertTrue($this->track->isDefault());
        $this->assertTrue($this->track->isForced());
    }

    // -------------------------------------------------------------------------
    // Instances are independent
    // -------------------------------------------------------------------------

    public function testInstancesAreIndependent(): void
    {
        $a = new AudioTrack();
        $b = new AudioTrack();

        $a->setLanguage('eng');
        $a->setId(1);

        $this->assertSame('', $b->getLanguage());
        $this->assertSame(0, $b->getId());
    }
}
