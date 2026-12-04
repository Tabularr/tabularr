<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Execution\Models\TaskPreset;
use App\Web\Services\SubtitleManager\SubtitleConvertPanelPresenter;
use App\Web\Services\SubtitleManager\SubtitleConvertPreviewer;
use App\Web\Services\SubtitleManager\SubtitleConvertStep;
use App\Web\Services\Subtitles\SubtitlePreviewReader;
use Tests\Support\FileTransferFactory;

/**
 * Step 2's Convert panel as the container builds it, over the real converter, cleaner and
 * styled ASS check, the real task definitions, and the preview reader and embedded text
 * cache directory the test gives.
 */
trait BuildsSubtitleConvertStep
{
    use BuildsSubtitleCleanStep;

    private function convertPreviewer(SubtitlePreviewReader $reader, string $cacheDirectory): SubtitleConvertPreviewer
    {
        $logger = FileTransferFactory::silentLogger();
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 3));
        [$cleanPreview] = SubtitleCleanerFactory::pipeline($config, self::createStub(DisplayUtils::class));

        return new SubtitleConvertPreviewer(
            $this->stepTextReader($reader, dirname($cacheDirectory)),
            ConvertPreviewFactory::real(),
            $cleanPreview,
            StyledAssCheckFactory::over($cacheDirectory),
            $this->subtitleTaskRegistry(),
            new ResultHandler($logger),
            $logger,
        );
    }

    private function convertPanelPresenter(): SubtitleConvertPanelPresenter
    {
        return new SubtitleConvertPanelPresenter(
            new LanguageUtils(),
            new MercureSettings('http://hub.test/.well-known/mercure', null, null, false, 'http://hub.test/.well-known/mercure'),
        );
    }

    /** @param list<TaskPreset> $presets */
    private function convertStep(SubtitlePreviewReader $reader, string $cacheDirectory, array $presets = []): SubtitleConvertStep
    {
        return new SubtitleConvertStep($this->subtitleStepOptions($presets), $this->convertPreviewer($reader, $cacheDirectory), $this->convertPanelPresenter());
    }
}
