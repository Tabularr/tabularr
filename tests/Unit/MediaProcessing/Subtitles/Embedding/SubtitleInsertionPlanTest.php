<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Embedding;

use App\MediaProcessing\Subtitles\Embedding\Rewrite\RewriteCommandBuilder;
use App\MediaProcessing\Subtitles\Embedding\SubtitleInsertionPlanFactory;
use PHPUnit\Framework\TestCase;
use Tests\Support\ToolPaths;
use Tests\Support\TrackRewriteFixtures;

/** Pins insertion order and mux metadata without changing existing tracks. */
final class SubtitleInsertionPlanTest extends TestCase
{
    public function testInsertionPreservesInterleavedSourceOrderAndProperties(): void
    {
        $layout = TrackRewriteFixtures::layout('mkv-interleaved.before');
        $plan = (new SubtitleInsertionPlanFactory())->blankForced($layout, '/temp/blank.srt', 'Forced', 'eng');
        self::assertSame([0, -1, 1, 2, 3, 4, 5], array_map(static fn($track): int => $track->source->index, $plan->tracks));
        self::assertTrue($plan->addition->properties->forced);
        self::assertFalse($plan->addition->properties->default);
        foreach ($plan->tracks as $track) {
            if ($track !== $plan->addition) {
                self::assertSame($layout->track($track->source->index), $track->source);
                self::assertFalse($track->isChanged());
            }
        }
        $command = (new RewriteCommandBuilder(ToolPaths::offPath()))->matroskaInsertSubtitle('/media/in.mkv', $layout, $plan, '/out.mkv')->argv();
        self::assertSame(['--track-order', '0:0,1:0,0:1,0:2,0:3,0:4,0:5'], array_slice($command, -2));
        self::assertContains('--forced-display-flag', $command);
        self::assertNotContains('--subtitle-tracks', $command);
        self::assertContains('0:Forced', $command);
    }

    public function testMp4MapsTheNewTrackFirstAndEncodesOnlyTheAddition(): void
    {
        $layout = TrackRewriteFixtures::layout('mp4-mov-text.before');
        $plan = (new SubtitleInsertionPlanFactory())->blankForced($layout, '/temp/blank.ass', 'Custom', 'fra');
        $command = (new RewriteCommandBuilder(ToolPaths::offPath()))->mp4Remux('/media/in.mp4', $plan->tracks, '/out.mp4', 'mp4')->argv();
        $ordinal = array_search($plan->addition, $plan->tracks, true);
        self::assertContains('mov_text', $command);
        self::assertContains('language=fra', $command);
        self::assertContains('title=Custom', $command);
        self::assertContains('-disposition:' . $ordinal, $command);
        self::assertContains('forced', $command);
        self::assertContains('-map_chapters', $command);
    }
}
