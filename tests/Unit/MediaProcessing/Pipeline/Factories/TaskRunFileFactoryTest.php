<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Factories;

use App\MediaProcessing\Audio\Models\AudioFile;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\SubtitleFile;
use PHPUnit\Framework\TestCase;

/** Verifies that TaskRunFileFactory creates the expected path-based models. */
final class TaskRunFileFactoryTest extends TestCase
{
    private TaskRunFileFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new TaskRunFileFactory();
    }

    public function testCreateTaskRunFileReturnsTaskRunFile(): void
    {
        $result = $this->factory->createTaskRunFile('/tmp/test.mkv');

        $this->assertInstanceOf(TaskRunFile::class, $result);
    }

    public function testCreateTaskRunFilePreservesRealPath(): void
    {
        $result = $this->factory->createTaskRunFile('/tmp/my-movie.mkv');

        $this->assertSame('/tmp/my-movie.mkv', $result->getRealPath());
    }


    public function testCreateSubtitleFileReturnsSubtitleFile(): void
    {
        $result = $this->factory->createSubtitleFile('/tmp/test.srt');

        $this->assertInstanceOf(SubtitleFile::class, $result);
    }

    public function testCreateSubtitleFilePreservesRealPath(): void
    {
        $result = $this->factory->createSubtitleFile('/tmp/sub.ass');

        $this->assertSame('/tmp/sub.ass', $result->getRealPath());
    }

    public function testCreateAudioFileReturnsAudioFile(): void
    {
        $result = $this->factory->createAudioFile('/tmp/audio.mp3');

        $this->assertInstanceOf(AudioFile::class, $result);
    }

    public function testCreateAudioFilePreservesRealPath(): void
    {
        $result = $this->factory->createAudioFile('/tmp/audio.flac');

        $this->assertSame('/tmp/audio.flac', $result->getRealPath());
    }
}
