<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Restore\TrashSourceResolver;
use App\MediaProcessing\Subtitles\Cues\CueFactory;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCache;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionLauncher;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\PgsTimingReader;
use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;
use App\MediaProcessing\Subtitles\Inventory\ExternalSubtitleReader;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryFactory;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\ConvertAssToSrt;
use App\Tasks\User\Subtitles\ConvertSubtitles;
use App\Tasks\User\Subtitles\ConvertVttToSrt;
use App\Tasks\User\Subtitles\CoverBurnedInSubtitles;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use App\Tasks\User\Subtitles\FixEmbeddedSubtitles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use App\Tasks\User\Subtitles\SyncEmbeddedSubtitles;
use App\Tasks\User\Subtitles\SyncSubtitleFiles;
use App\Web\Services\Files\PlayableFileLocator;
use App\Web\Services\SubtitleManager\SubtitleCleanPanelPresenter;
use App\Web\Services\SubtitleManager\SubtitleCleanPreviewer;
use App\Web\Services\SubtitleManager\SubtitleCleanStep;
use App\Web\Services\SubtitleManager\SubtitleStepOptions;
use App\Web\Services\SubtitleManager\SubtitleStepTextReader;
use App\Web\Services\Subtitles\SubtitlePreviewReader;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\FileTransferFactory;
use Tests\Support\Tasks\TaskKeys;

/**
 * Step 2's Clean panel as the container builds it, over the real cleaner, the real task
 * definitions and the preview reader the test gives, with the presets the test lists.
 */
trait BuildsSubtitleCleanStep
{
    /** The subtitle task definitions the panel reads, from the real registry. */
    private function subtitleTaskRegistry(): TaskRegistry
    {
        $real = new TaskRegistry();
        $definitions = [];
        foreach ([TaskKeys::of(CleanSubtitleFiles::class), TaskKeys::of(CleanEmbeddedSubtitles::class), TaskKeys::of(FixSubtitleFiles::class), TaskKeys::of(FixEmbeddedSubtitles::class), TaskKeys::of(SyncSubtitleFiles::class), TaskKeys::of(SyncEmbeddedSubtitles::class), TaskKeys::of(ConvertSubtitles::class), TaskKeys::of(ConvertAssToSrt::class), TaskKeys::of(ConvertVttToSrt::class), TaskKeys::of(ExtractSubtitles::class), TaskKeys::of(EmbedSubtitles::class), TaskKeys::of(CoverBurnedInSubtitles::class)] as $taskKey) {
            $definitions[$taskKey] = $real->get($taskKey);
        }
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturnCallback(static fn(string $key): ?TaskDefinition => $definitions[$key] ?? null);
        $registry->method('forClass')->willReturnCallback(
            static fn(string $class): ?TaskDefinition => $definitions[$real->keyFor($class)] ?? null,
        );
        $registry->method('keyFor')->willReturnCallback(
            static fn(string $class): string => isset($definitions[$real->keyFor($class)]) ? $real->keyFor($class) : '',
        );

        return $registry;
    }

    /** @param list<TaskPreset> $presets */
    private function subtitleStepOptions(array $presets = []): SubtitleStepOptions
    {
        $logger = FileTransferFactory::silentLogger();
        $repository = self::createStub(TaskPresetRepository::class);
        $repository->method('listAll')->willReturn(Result::successWithArray($presets));

        return new SubtitleStepOptions($this->subtitleTaskRegistry(), $repository, new ResultHandler($logger), $logger);
    }

    private function cleanPreviewer(SubtitlePreviewReader $reader, string $libraryRoot): SubtitleCleanPreviewer
    {
        $logger = FileTransferFactory::silentLogger();
        $resultHandler = new ResultHandler($logger);
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 3));
        [$preview] = SubtitleCleanerFactory::pipeline($config, self::createStub(DisplayUtils::class));

        return new SubtitleCleanPreviewer(
            $this->stepTextReader($reader, $libraryRoot),
            $preview,
            $this->subtitleTaskRegistry(),
            $resultHandler,
            $logger,
        );
    }

    /** The step text reader over the given preview reader, reading external files under one library root. */
    private function stepTextReader(SubtitlePreviewReader $reader, string $libraryRoot, ?\App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText $trackText = null): SubtitleStepTextReader
    {
        $logger = FileTransferFactory::silentLogger();
        $resultHandler = new ResultHandler($logger);

        return new SubtitleStepTextReader(
            $reader,
            new ExternalSubtitleReader(ProbeGuardFactory::probesEverything(), CueListLoaderFactory::real(), new SubtitleInventoryFactory(), $resultHandler),
            new \App\Web\Services\Subtitles\SubtitleFileLocator($this->sidecarLocator($libraryRoot), new WaitingFiles(), self::createStub(\App\Tasks\Staging\StagedOutputLocator::class)),
            $trackText ?? self::createStub(\App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText::class),
            $resultHandler,
            $logger,
        );
    }

    /** A locator with one library root and no media file rows, for files found beside a video. */
    private function sidecarLocator(string $libraryRoot): PlayableFileLocator
    {
        $logger = FileTransferFactory::silentLogger();
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findFileById')->willReturn(FileLookup::found(null));
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray([$libraryRoot]));

        return new PlayableFileLocator($files, new \App\Library\Access\LinkedFileRule($libraries, new \App\Core\Utils\ResultHandler($logger)), new TrashSourceResolver($logger, \Tests\Support\TrashLocationsFactory::forConfig(self::createStub(Config::class))), $logger, ProbeGuardFactory::probesEverything(), \Tests\Support\Files\InMemoryMountPointRecord::noSharesAnywhere(), new \App\Core\Utils\ResultHandler($logger));
    }

    private function cleanPanelPresenter(): SubtitleCleanPanelPresenter
    {
        return new SubtitleCleanPanelPresenter(
            new LanguageUtils(),
            new MercureSettings('http://hub.test/.well-known/mercure', null, null, false, 'http://hub.test/.well-known/mercure'),
            self::createStub(Config::class),
        );
    }

    /**
     * A preview reader that reads external files under the cache's parent folder, the one
     * library, and finds no video on disk, so an embedded track previews as unreadable.
     */
    private function externalOnlyPreviewReader(string $cacheDirectory): SubtitlePreviewReader
    {
        $logger = FileTransferFactory::silentLogger();
        $resultHandler = new ResultHandler($logger);

        return new SubtitlePreviewReader(
            new ExternalSubtitleReader(ProbeGuardFactory::probesEverything(), CueListLoaderFactory::real(), new SubtitleInventoryFactory(), $resultHandler),
            CueListLoaderFactory::real(),
            new SubtitleTextNormalizer($logger),
            new PgsTimingReader(),
            new CueFactory(new CueAnalyzer()),
            new \App\Web\Services\Subtitles\SubtitleFileLocator($this->sidecarLocator(dirname($cacheDirectory)), new WaitingFiles(), self::createStub(\App\Tasks\Staging\StagedOutputLocator::class)),
            new EmbeddedTextCache(new EmbeddedTextStore($cacheDirectory), self::createStub(EmbeddedTextExtractionLauncher::class), $resultHandler, $logger),
            EmbeddedTextCueReaderFactory::real(),
            self::createStub(\App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText::class),
            $resultHandler,
            $logger,
        );
    }

    /** @param list<TaskPreset> $presets */
    private function cleanStep(SubtitlePreviewReader $reader, string $libraryRoot, array $presets = []): SubtitleCleanStep
    {
        return new SubtitleCleanStep($this->subtitleStepOptions($presets), $this->cleanPreviewer($reader, $libraryRoot), $this->cleanPanelPresenter());
    }
}
