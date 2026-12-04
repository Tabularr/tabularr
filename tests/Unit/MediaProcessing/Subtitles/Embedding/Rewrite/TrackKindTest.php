<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Embedding\Rewrite;

use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackKind;
use PHPUnit\Framework\TestCase;

final class TrackKindTest extends TestCase
{
    public function testBothToolsTypeNamesMapToOneKind(): void
    {
        $this->assertSame(TrackKind::Video, TrackKind::fromToolType('video'));
        $this->assertSame(TrackKind::Audio, TrackKind::fromToolType('audio'));
        $this->assertSame(TrackKind::Subtitles, TrackKind::fromToolType('subtitles'));
        $this->assertSame(TrackKind::Subtitles, TrackKind::fromToolType('subtitle'));
        $this->assertSame(TrackKind::Data, TrackKind::fromToolType('data'));
        $this->assertSame(TrackKind::Data, TrackKind::fromToolType('attachment'));
    }
}
