<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Embedding;

use App\MediaProcessing\Subtitles\Embedding\Rewrite\RewriteCommandBuilder;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackRewrite;
use App\MediaProcessing\Subtitles\Embedding\SubtitleInsertionPlanFactory;
use App\MediaProcessing\Subtitles\Embedding\SubtitleTrackAddition;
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
        self::assertTrue($plan->additions[0]->properties->forced);
        self::assertFalse($plan->additions[0]->properties->default);
        foreach ($plan->tracks as $track) {
            if ($track !== $plan->additions[0]) {
                self::assertSame($layout->track($track->source->index), $track->source);
                self::assertFalse($track->isChanged());
            }
        }
        $command = (new RewriteCommandBuilder(ToolPaths::offPath()))->matroskaInsertSubtitles('/media/in.mkv', $layout, $plan, '/out.mkv')->argv();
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
        $ordinal = array_search($plan->additions[0], $plan->tracks, true);
        self::assertContains('mov_text', $command);
        self::assertContains('language=fra', $command);
        self::assertContains('title=Custom', $command);
        self::assertContains('-disposition:' . $ordinal, $command);
        self::assertContains('forced', $command);
        self::assertContains('-map_chapters', $command);
    }

    /**
     * Each new track sits right after the track it was made from, takes that track's language and
     * flags but Default, and every source track is copied as it was.
     */
    public function testATrackAddedBesideItsSourceFollowsItAndKeepsTheSourceAsItWas(): void
    {
        $layout = TrackRewriteFixtures::layout('mkv-interleaved.before');
        $planned = (new SubtitleInsertionPlanFactory())->besideSources($layout, [
            new SubtitleTrackAddition(TrackRewrite::atStreamIndex(1, '902266528083021726'), '/temp/one.srt', 'Converted from PGS'),
            new SubtitleTrackAddition(TrackRewrite::atStreamIndex(5), '/temp/five.srt', 'English (Converted from ASS)'),
        ]);
        self::assertTrue($planned->isSuccess(), $planned->getMessage());
        $plan = $planned->getValue();

        self::assertSame([0, 1, -1, 2, 3, 4, 5, -1], array_map(static fn($track): int => $track->source->index, $plan->tracks));
        self::assertCount(2, $plan->additions);
        self::assertSame($layout->track(5)?->properties->language, $plan->additions[1]->properties->language);
        self::assertSame('English (Converted from ASS)', $plan->additions[1]->properties->name);
        self::assertFalse($plan->additions[1]->properties->default, 'The source is the Default track, and stays the one a player shows.');
        foreach ($plan->tracks as $track) {
            if (!in_array($track, $plan->additions, true)) {
                self::assertFalse($track->isChanged());
            }
        }

        $command = (new RewriteCommandBuilder(ToolPaths::offPath()))->matroskaInsertSubtitles('/media/in.mkv', $layout, $plan, '/out.mkv')->argv();
        self::assertSame(['--track-order', '0:0,0:1,1:0,0:2,0:3,0:4,0:5,2:0'], array_slice($command, -2));
        self::assertContains('/temp/one.srt', $command);
        self::assertContains('/temp/five.srt', $command);
        self::assertContains('0:English (Converted from ASS)', $command);
    }

    /** With Use as Default Track, the new track takes the Default flag its source had, and the source loses it. */
    public function testANewTrackThatTakesTheDefaultTakesItFromItsSource(): void
    {
        $layout = TrackRewriteFixtures::layout('mkv-interleaved.before');
        $plan = (new SubtitleInsertionPlanFactory())->besideSources($layout, [
            new SubtitleTrackAddition(TrackRewrite::atStreamIndex(5), '/temp/five.srt', 'English (Converted from ASS)', takesDefault: true),
            new SubtitleTrackAddition(TrackRewrite::atStreamIndex(2), '/temp/two.srt', 'Converted from PGS', takesDefault: true),
        ])->getValue();

        $byIndex = [];
        foreach ($plan->tracks as $track) {
            $byIndex[] = $track;
        }
        self::assertFalse($byIndex[6]->properties->default, 'The source gives its Default flag away.');
        self::assertTrue($byIndex[6]->changesProperties());
        self::assertTrue($byIndex[7]->properties->default);
        self::assertFalse($byIndex[3]->properties->default, 'A source that was not the Default gives nothing.');
        self::assertFalse($byIndex[2]->isChanged());

        $command = (new RewriteCommandBuilder(ToolPaths::offPath()))->matroskaInsertSubtitles('/media/in.mkv', $layout, $plan, '/out.mkv')->argv();
        $source = array_search('/media/in.mkv', $command, true);
        $flag = array_search('5:0', $command, true);
        self::assertIsInt($flag);
        self::assertLessThan($source, $flag, 'The source track loses its Default flag in the options of the source file.');
    }

    public function testATrackThatIsNoSubtitleOrHasAnotherUidIsRefused(): void
    {
        $layout = TrackRewriteFixtures::layout('mkv-interleaved.before');
        $factory = new SubtitleInsertionPlanFactory();

        self::assertTrue($factory->besideSources($layout, [new SubtitleTrackAddition(TrackRewrite::atStreamIndex(3), '/temp/a.srt', 'x')])->isFailure());
        self::assertTrue($factory->besideSources($layout, [new SubtitleTrackAddition(TrackRewrite::atStreamIndex(5, '1'), '/temp/a.srt', 'x')])->isFailure());
        self::assertTrue($factory->besideSources($layout, [new SubtitleTrackAddition(TrackRewrite::atStreamIndex(9), '/temp/a.srt', 'x')])->isFailure());
    }

    /**
     * ffprobe reads no track UID, so a track of a Matroska file it read for ffmpeg takes a new track
     * beside it by its index alone, as the rewrite plan does, rather than being refused for an empty UID.
     */
    public function testATrackOfAFileFfprobeReadTakesItsAdditionByItsIndexAlone(): void
    {
        $layout = TrackRewriteFixtures::layout('mkv-dvb-ffprobe.before');

        $plan = (new SubtitleInsertionPlanFactory())->besideSources($layout, [new SubtitleTrackAddition(TrackRewrite::atStreamIndex(2, '11929234896988102601'), '/temp/a.srt', 'x')]);

        self::assertTrue($plan->isSuccess(), $plan->getMessage());
    }

    public function testAnMp4AdditionIsEncodedAsMovTextAfterItsSource(): void
    {
        $layout = TrackRewriteFixtures::layout('mp4-mov-text.before');
        $plan = (new SubtitleInsertionPlanFactory())->besideSources($layout, [
            new SubtitleTrackAddition(TrackRewrite::atSubtitleOrdinal(0), '/temp/zero.srt', 'Converted from VTT'),
        ])->getValue();
        $ordinal = array_search($plan->additions[0], $plan->tracks, true);
        self::assertIsInt($ordinal);
        self::assertSame($layout->subtitle(0)?->index, $plan->tracks[$ordinal - 1]->source->index);

        $command = (new RewriteCommandBuilder(ToolPaths::offPath()))->mp4Remux('/media/in.mp4', $plan->tracks, '/out.mp4', 'mp4')->argv();
        self::assertContains('/temp/zero.srt', $command);
        self::assertContains('title=Converted from VTT', $command);
    }
}
