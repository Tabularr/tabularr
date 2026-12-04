<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleApply;

use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\Tasks\SubtitleApply\SubtitleApplyRoute;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

final class SubtitleApplyRoutingTest extends TestCase
{
    public function testLaunchedAnyIsTrueOnlyWhenARouteHasAJob(): void
    {
        $external = new SubtitleApplyRoute(SubtitleOrigin::External, TaskKeys::of(CleanSubtitleFiles::class), 'Clean Subtitle Files', ['a'], 1, []);
        $embedded = new SubtitleApplyRoute(SubtitleOrigin::Embedded, TaskKeys::of(CleanEmbeddedSubtitles::class), 'Clean Embedded Subtitles', ['b'], 1, []);

        self::assertFalse((new SubtitleApplyRouting([], []))->launchedAny());
        self::assertFalse((new SubtitleApplyRouting([$external, $embedded->failed('No.')], []))->launchedAny());
        self::assertTrue((new SubtitleApplyRouting([$external->failed('No.'), $embedded->launched(['job_id' => 3])], []))->launchedAny());
    }

    public function testTheArrayListsRoutesAndRefusals(): void
    {
        $route = new SubtitleApplyRoute(SubtitleOrigin::External, TaskKeys::of(FixSubtitleFiles::class), 'Fix Subtitle Files', ['a'], 1, []);
        $refused = [['key' => 'b', 'reason' => 'Image-based subtitles have no text.']];

        $array = (new SubtitleApplyRouting([$route], $refused))->toArray();

        self::assertSame([$route->toArray()], $array['routes']);
        self::assertSame($refused, $array['refused']);
    }
}
