<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\FileSearch;
use App\Library\Services\LiveFileRegistrar;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Services\MediaInfoService;
use App\Tasks\TrackEdit\TrackEditLaunchPlanner;
use App\Tasks\TrackEdit\TrackEditRepeatGuard;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackSnapshotService;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\TrackRecipes;

/**
 * A real {@see TrackEditLaunchPlanner} over stubbed repositories, for a test of a launch that
 * reaches the planner but plans no file of its own, such as a delayed launch that leaves its plan
 * to the start of the run, or one that plans from the MediaInfo the test's repository answers with.
 */
trait BuildsTrackEditLaunchPlanners
{
    private function trackEditLaunchPlanner(MediaFileRepository $mediaFiles, SpyLogger $logger, ?MediaInfoRepository $mediainfo = null, ?MediaInfoService $mediainfoService = null): TrackEditLaunchPlanner
    {
        $recipes = new TrackRecipes();
        $normalizer = new TrackLanguageNormalizer(new LanguageUtils());
        $snapshots = new TrackSnapshotService($normalizer);
        if ($mediainfoService === null) {
            $mediainfoService = self::createStub(MediaInfoService::class);
            $mediainfoService->method('bringStoredUpToDate')->willReturn(Result::successWithBool(false));
        }
        $compiler = $recipes->compiler();

        return new TrackEditLaunchPlanner(
            $mediaFiles,
            self::createStub(MediaFileScopeRepository::class),
            $mediainfo ?? StoredDetailedReads::on(self::createStub(MediaInfoRepository::class)),
            $mediainfoService,
            self::createStub(LiveFileRegistrar::class),
            self::createStub(TitlePathResolver::class),
            self::createStub(FileSearch::class),
            $snapshots,
            $recipes->parser(),
            $compiler,
            $recipes->languages(),
            new TrackEditRepeatGuard($compiler, $recipes->languages(), new TrackEditLeftStatesFactory()->repository, $snapshots, new ResultHandler($logger)),
            $logger,
            new ResultHandler($logger),
            TrackEditConversionFactory::create(),
        );
    }
}
