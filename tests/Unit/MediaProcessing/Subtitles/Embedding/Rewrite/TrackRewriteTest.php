<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Embedding\Rewrite;

use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackProperties;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackRewrite;
use PHPUnit\Framework\TestCase;
use Tests\Support\TrackRewriteFixtures;

final class TrackRewriteTest extends TestCase
{
    public function testAStreamIndexNamesTheTrackAtThatIndex(): void
    {
        $layout = TrackRewriteFixtures::layout('mkv-interleaved.before');

        $this->assertSame(5, TrackRewrite::atStreamIndex(5)->resolve($layout)?->index);
        $this->assertSame(0, TrackRewrite::atStreamIndex(0)->resolve($layout)?->index);
        $this->assertNull(TrackRewrite::atStreamIndex(9)->resolve($layout));
    }

    public function testASubtitleOrdinalCountsOnlyTheSubtitleTracks(): void
    {
        $layout = TrackRewriteFixtures::layout('mp4-mov-text.before');

        $this->assertSame(1, TrackRewrite::atSubtitleOrdinal(0)->resolve($layout)?->index);
        $this->assertSame(4, TrackRewrite::atSubtitleOrdinal(1)->resolve($layout)?->index);
        $this->assertNull(TrackRewrite::atSubtitleOrdinal(2)->resolve($layout));
    }

    public function testTheWithersKeepTheAddressAndEachOther(): void
    {
        $properties = new TrackProperties(forced: true);

        $rewrite = TrackRewrite::atStreamIndex(5, '42')->withContent('/tmp/new.srt')->withProperties($properties);

        $this->assertSame(5, $rewrite->streamIndex);
        $this->assertNull($rewrite->subtitleOrdinal);
        $this->assertSame('42', $rewrite->expectedUid);
        $this->assertSame('/tmp/new.srt', $rewrite->contentPath);
        $this->assertSame($properties, $rewrite->properties);
        $this->assertSame('/tmp/new.srt', TrackRewrite::atSubtitleOrdinal(1)->withProperties($properties)->withContent('/tmp/new.srt')->contentPath);
    }

    public function testANewChangeKeepsContentAndProperties(): void
    {
        $rewrite = TrackRewrite::atSubtitleOrdinal(1);

        $this->assertNull($rewrite->contentPath);
        $this->assertTrue($rewrite->properties->isEmpty());
        $this->assertSame('', $rewrite->expectedUid);
    }

    public function testTheLabelNamesTheAddress(): void
    {
        $this->assertSame('track 5', TrackRewrite::atStreamIndex(5)->describe());
        $this->assertSame('subtitle stream 1', TrackRewrite::atSubtitleOrdinal(1)->describe());
    }
}
