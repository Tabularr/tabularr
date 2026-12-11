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
use App\Web\Services\SubtitleManager\SubtitleLabelCues;
use App\Web\Services\SubtitleManager\SubtitleSyncPreviewer;
use App\Web\Services\SubtitleManager\SubtitleSyncStep;
use App\Web\Services\Subtitles\SubtitlePreviewReader;
use Tests\Support\FileTransferFactory;

/**
 * Step 2's Basic Sync panel and Label's cue list as the container builds them, over the real
 * retimer, cue reader and task definitions, and the preview reader and library root the test gives. The timing
 * comparison answers that there is nothing to compare with unless the test gives another.
 */
trait BuildsSubtitleSyncStep
{
    use BuildsSubtitleCleanStep;

    /** @param list<TaskPreset> $presets */
    private function syncStep(SubtitlePreviewReader $reader, string $libraryRoot, array $presets = [], ?SubtitleComparisonService $comparisons = null): SubtitleSyncStep
    {
        return new SubtitleSyncStep(
            $this->subtitleStepOptions($presets),
            $this->syncPreviewer($reader, $libraryRoot),
            new LanguageUtils(),
            self::hubSettings(),
            $comparisons ?? new FixedSubtitleComparisons(SubtitleComparison::noReference(0)),
        );
    }

    /** The cue list of Label, which reads a subtitle as Basic Sync reads it. */
    private function labelCues(SubtitlePreviewReader $reader, string $libraryRoot): SubtitleLabelCues
    {
        return new SubtitleLabelCues($this->syncPreviewer($reader, $libraryRoot), self::hubSettings());
    }

    private function syncPreviewer(SubtitlePreviewReader $reader, string $libraryRoot): SubtitleSyncPreviewer
    {
        $logger = FileTransferFactory::silentLogger();

        return new SubtitleSyncPreviewer(
            $this->stepTextReader($reader, $libraryRoot),
            new SubtitleTextNormalizer($logger),
            CueListLoaderFactory::real(),
            new SubtitleRetimer(),
            new ResultHandler($logger),
            $logger,
        );
    }

    private static function hubSettings(): MercureSettings
    {
        return new MercureSettings('http://hub.test/.well-known/mercure', null, null, false, 'http://hub.test/.well-known/mercure');
    }
}
