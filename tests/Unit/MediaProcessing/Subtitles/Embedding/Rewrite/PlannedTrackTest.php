<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Embedding\Rewrite;

use App\Core\Models\ResultSubtype;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\PlannedTrack;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackProperties;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackRewrite;
use PHPUnit\Framework\TestCase;
use Tests\Support\TrackRewriteFixtures;

final class PlannedTrackTest extends TestCase
{
    public function testThePlanHoldsEveryTrackInFileOrderWithTheChangesApplied(): void
    {
        $layout = TrackRewriteFixtures::layout('mkv-interleaved.before');

        $result = PlannedTrack::forLayout($layout, [
            TrackRewrite::atStreamIndex(5, '2805634150003268186')->withContent('/tmp/new.srt'),
            TrackRewrite::atStreamIndex(1)->withProperties(new TrackProperties(language: 'fr')),
        ]);

        $this->assertTrue($result->isSuccess());
        $plan = $result->getValue();
        $this->assertSame([0, 1, 2, 3, 4, 5], array_map(static fn(PlannedTrack $track): int => $track->source->index, $plan));
        $this->assertSame([false, true, false, false, false, true], array_map(static fn(PlannedTrack $track): bool => $track->isChanged(), $plan));
        $this->assertSame('/tmp/new.srt', $plan[5]->contentPath);
        $this->assertFalse($plan[5]->changesProperties());
        $this->assertSame('English', $plan[5]->properties->name);
        $this->assertFalse($plan[1]->replacesContent());
        $this->assertTrue($plan[1]->changesProperties());
        $this->assertSame('fr', $plan[1]->properties->language);
        $this->assertFalse($plan[1]->properties->default);
    }

    public function testAChangeThatRestatesTheSourcePropertiesChangesNothing(): void
    {
        $layout = TrackRewriteFixtures::layout('mkv-interleaved.before');

        $plan = PlannedTrack::forLayout($layout, [
            TrackRewrite::atStreamIndex(5)->withProperties(new TrackProperties(language: 'en', default: true)),
        ]);

        $this->assertTrue($plan->isSuccess());
        $this->assertFalse($plan->getValue()[5]->isChanged());
    }

    public function testAChangeForATrackTheFileDoesNotHaveFailsThePlan(): void
    {
        $result = PlannedTrack::forLayout(TrackRewriteFixtures::layout('mkv-interleaved.before'), [TrackRewrite::atStreamIndex(8)]);

        $this->assertTrue($result->isFailure());
        $this->assertSame(ResultSubtype::InvalidArgumentFailure, $result->getSubtype());
        $this->assertStringContainsString('no track 8', $result->getMessage());
    }

    public function testAChangeForAnAudioTrackFailsThePlan(): void
    {
        $result = PlannedTrack::forLayout(TrackRewriteFixtures::layout('mkv-interleaved.before'), [TrackRewrite::atStreamIndex(3)]);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('not a subtitle track', $result->getMessage());
    }

    public function testAChangeMadeForAnotherUidFailsThePlan(): void
    {
        $result = PlannedTrack::forLayout(
            TrackRewriteFixtures::layout('mkv-interleaved.before'),
            [TrackRewrite::atStreamIndex(5, '902266528083021726')->withContent('/tmp/new.srt')],
        );

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('UID 2805634150003268186', $result->getMessage());
    }

    public function testATrackNamedTwiceFailsThePlanEvenThroughBothAddresses(): void
    {
        $result = PlannedTrack::forLayout(TrackRewriteFixtures::layout('mkv-interleaved.before'), [
            TrackRewrite::atStreamIndex(5)->withContent('/tmp/a.srt'),
            TrackRewrite::atSubtitleOrdinal(2)->withContent('/tmp/b.srt'),
        ]);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('changed twice', $result->getMessage());
    }

    public function testAnUnchangedTrackKeepsTheSourceProperties(): void
    {
        $source = TrackRewriteFixtures::layout('mkv-interleaved.before')->tracks[0];

        $planned = PlannedTrack::unchanged($source);

        $this->assertSame($source->properties, $planned->properties);
        $this->assertFalse($planned->isChanged());
    }
}
