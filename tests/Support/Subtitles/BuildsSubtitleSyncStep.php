<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparison;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonService;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetimer;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Execution\Models\TaskPreset;
use App\Web\Services\SubtitleManager\SubtitleSyncPreviewer;
use App\Web\Services\SubtitleManager\SubtitleSyncStep;
use App\Web\Services\Subtitles\SubtitlePreviewReader;
use Tests\Support\FileTransferFactory;

/**
 * Step 2's Basic Sync panel as the container builds it, over the real retimer, cue reader and
 * task definitions, and the preview reader and library root the test gives. The timing
 * comparison answers that there is nothing to compare with unless the test gives another.
 */
trait BuildsSubtitleSyncStep
{
    use BuildsSubtitleCleanStep;

    /** @param list<TaskPreset> $presets */
    private function syncStep(SubtitlePreviewReader $reader, string $libraryRoot, array $presets = [], ?SubtitleComparisonService $comparisons = null): SubtitleSyncStep
    {
        $logger = FileTransferFactory::silentLogger();
        $previewer = new SubtitleSyncPreviewer(
            $this->stepTextReader($reader, $libraryRoot),
            new SubtitleTextNormalizer($logger),
            CueListLoaderFactory::real(),
            new SubtitleRetimer(),
            new ResultHandler($logger),
            $logger,
        );

        return new SubtitleSyncStep(
            $this->subtitleStepOptions($presets),
            $previewer,
            new LanguageUtils(),
            new MercureSettings('http://hub.test/.well-known/mercure', null, null, false, 'http://hub.test/.well-known/mercure'),
            $comparisons ?? new FixedSubtitleComparisons(SubtitleComparison::noReference(0)),
        );
    }
}
