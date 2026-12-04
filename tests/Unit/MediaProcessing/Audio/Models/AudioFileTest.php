<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Audio\Models;

use App\MediaProcessing\Audio\Models\AudioFile;
use PHPUnit\Framework\TestCase;

final class AudioFileTest extends TestCase
{
    private AudioFile $file;

    protected function setUp(): void
    {
        $this->file = new AudioFile('/media/audio/track.flac');
    }

    public function testGetRealPath(): void
    {
        $this->assertSame('/media/audio/track.flac', $this->file->getRealPath());
    }

    public function testGetBaseName(): void
    {
        $this->assertSame('track.flac', $this->file->getBaseName());
    }

    public function testGetExtension(): void
    {
        $this->assertSame('flac', $this->file->getExtension());
    }

    public function testDefaultModifiedIsFalse(): void
    {
        $this->assertFalse($this->file->isModified());
    }

    public function testSetModified(): void
    {
        $this->file->setModified(true);
        $this->assertTrue($this->file->isModified());
    }

    public function testUpdateFilePath(): void
    {
        $this->file->updateFilePath('/new/path/audio.mp3');
        $this->assertSame('/new/path/audio.mp3', $this->file->getRealPath());
        $this->assertSame('mp3', $this->file->getExtension());
        $this->assertSame('audio.mp3', $this->file->getBaseName());
    }

    public function testFileWithNoExtension(): void
    {
        $file = new AudioFile('/tmp/noext');
        $this->assertSame('', $file->getExtension());
        $this->assertSame('noext', $file->getBaseName());
    }

    public function testGetExtensionIsCaseSensitive(): void
    {
        // pathinfo() returns extension as-is; it's not lowercased unlike TaskRunFile/SubtitleFile
        $file = new AudioFile('/tmp/track.FLAC');
        $this->assertSame('FLAC', $file->getExtension());
    }
}
