<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles;

use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use PHPUnit\Framework\TestCase;

final class SubtitleTrackTest extends TestCase
{
    private SubtitleTrack $track;

    protected function setUp(): void
    {
        $this->track = new SubtitleTrack();
    }

    // -------------------------------------------------------------------------
    // Default values. Fresh instance must not throw
    // -------------------------------------------------------------------------

    public function testDefaultsAreZeroOrEmpty(): void
    {
        $this->assertSame(0, $this->track->getId());
        $this->assertSame('', $this->track->getEncoding());
        $this->assertSame('', $this->track->getCodecId());
        $this->assertSame('', $this->track->getLanguage());
        $this->assertSame('', $this->track->getTitle());
        $this->assertSame('', $this->track->getExtension());
        $this->assertSame('', $this->track->getUid());
        $this->assertSame('', $this->track->getDuration());
        $this->assertSame('0', $this->track->getBps());
        $this->assertSame('0', $this->track->getNumberOfBytes());
        $this->assertSame('0', $this->track->getNumberOfFrames());
    }

    public function testDefaultBoolsAreCorrect(): void
    {
        $this->assertFalse($this->track->isDefault());
        $this->assertTrue($this->track->isEnabled());   // enabled=true by default
        $this->assertFalse($this->track->isCommentary());
        $this->assertFalse($this->track->isHearingImpaired());
        $this->assertFalse($this->track->isOriginal());
        $this->assertFalse($this->track->hasTextDescriptions());
        $this->assertFalse($this->track->isVisualImpaired());
        $this->assertFalse($this->track->isForced());
        $this->assertFalse($this->track->isTextSubtitles());
    }

    // -------------------------------------------------------------------------
    // getSubtitleFile() without set throws. Document expected behavior
    // -------------------------------------------------------------------------

    public function testGetSubtitleFileWithoutSetThrows(): void
    {
        $this->expectException(\Error::class);
        $this->track->getSubtitleFile();
    }

    // -------------------------------------------------------------------------
    // Setter/getter round-trips
    // -------------------------------------------------------------------------

    public function testSetAndGetId(): void
    {
        $this->track->setId(5);
        $this->assertSame(5, $this->track->getId());
    }

    public function testSetAndGetLanguage(): void
    {
        $this->track->setLanguage('eng');
        $this->assertSame('eng', $this->track->getLanguage());
    }

    public function testSetAndGetExtension(): void
    {
        $this->track->setExtension('ass');
        $this->assertSame('ass', $this->track->getExtension());
    }

    public function testSetAndGetSubtitleFile(): void
    {
        $file = new SubtitleFile('/tmp/sub.srt', new SubtitleCleanerFileData());
        $this->track->setSubtitleFile($file);
        $this->assertSame($file, $this->track->getSubtitleFile());
    }

    public function testSetAndGetAllBoolFlags(): void
    {
        $this->track->setDefault(true);
        $this->track->setEnabled(false);
        $this->track->setCommentary(true);
        $this->track->setHearingImpaired(true);
        $this->track->setOriginal(true);
        $this->track->setTextDescriptions(true);
        $this->track->setVisualImpaired(true);
        $this->track->setForced(true);
        $this->track->setTextSubtitles(true);

        $this->assertTrue($this->track->isDefault());
        $this->assertFalse($this->track->isEnabled());
        $this->assertTrue($this->track->isCommentary());
        $this->assertTrue($this->track->isHearingImpaired());
        $this->assertTrue($this->track->isOriginal());
        $this->assertTrue($this->track->hasTextDescriptions());
        $this->assertTrue($this->track->isVisualImpaired());
        $this->assertTrue($this->track->isForced());
        $this->assertTrue($this->track->isTextSubtitles());
    }

    // -------------------------------------------------------------------------
    // Instances are independent
    // -------------------------------------------------------------------------

    public function testTheStreamOrderIsUnknownUntilSet(): void
    {
        $this->assertNull($this->track->getStreamOrder());

        $this->track->setStreamOrder(7);
        $this->assertSame(7, $this->track->getStreamOrder());

        $this->track->setStreamOrder(null);
        $this->assertNull($this->track->getStreamOrder());
    }

    public function testInstancesAreIndependent(): void
    {
        $a = new SubtitleTrack();
        $b = new SubtitleTrack();

        $a->setLanguage('eng');
        $a->setId(1);

        $this->assertSame('', $b->getLanguage());
        $this->assertSame(0, $b->getId());
    }
}
