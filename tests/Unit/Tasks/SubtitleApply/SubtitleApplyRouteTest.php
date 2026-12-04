<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleApply;

use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\Tasks\SubtitleApply\SubtitleApplyRoute;
use App\Tasks\User\Manage\MoveToTrash;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

final class SubtitleApplyRouteTest extends TestCase
{
    public function testARouteBecomesLaunchedOrFailedWithoutLosingItsSources(): void
    {
        $route = new SubtitleApplyRoute(SubtitleOrigin::External, TaskKeys::of(CleanSubtitleFiles::class), 'Clean Subtitle Files', ['external:4:/a.srt'], 1, ['version' => 1]);

        $launched = $route->launched(['job_id' => 9]);
        $failed = $route->failed('Refused.');

        self::assertSame(['job_id' => 9], $launched->job);
        self::assertSame('', $launched->error);
        self::assertNull($failed->job);
        self::assertSame('Refused.', $failed->error);
        self::assertSame($route->plan, $failed->plan);
        self::assertSame([
            'kind' => 'external',
            'task_key' => TaskKeys::of(CleanSubtitleFiles::class),
            'task_label' => 'Clean Subtitle Files',
            'sources' => ['external:4:/a.srt'],
            'target_count' => 1,
            'job' => ['job_id' => 9],
            'error' => '',
            'target_paths' => [],
        ], $launched->toArray());
    }

    public function testARouteCountsVideosForEmbeddedTracksUnlessItSaysOtherwise(): void
    {
        $embedded = new SubtitleApplyRoute(SubtitleOrigin::Embedded, TaskKeys::of(ExtractSubtitles::class), 'Extract Subtitles', ['a'], 1, []);
        $embed = new SubtitleApplyRoute(SubtitleOrigin::External, TaskKeys::of(EmbedSubtitles::class), 'Embed Subtitles', ['b'], 1, ['version' => 1], countsVideos: true);
        $trash = new SubtitleApplyRoute(SubtitleOrigin::External, TaskKeys::of(MoveToTrash::class), 'Move To Trash', ['c'], 1, [], targetPaths: ['/tv/c.srt']);

        self::assertTrue($embedded->targetsVideos());
        self::assertTrue($embed->launched(['job_id' => 1])->targetsVideos(), 'A launched route keeps what it counts.');
        self::assertFalse($trash->targetsVideos());
        self::assertSame(['/tv/c.srt'], $trash->failed('Refused.')->targetPaths);
    }
}
