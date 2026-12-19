<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashPathProvider;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagChecker;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageVocabulary;
use App\MediaProcessing\Subtitles\Analysis\Language\SubtitleTextStripper;
use App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector;
use App\MediaProcessing\Subtitles\Embedding\SidecarSubtitleScanner;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingFfmpeg;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingMkvMerge;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Check\CheckSubtitleLanguages;
use Tests\Support\FileTransferFactory;
use Tests\Support\FlatTrashPathProvider;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Builds `CheckSubtitleLanguages` over the real detector, parser and sidecar scanner.
 *
 * Mkvmerge, the container track reader, the extractors, and an optional trash provider use test
 * doubles, and both readers list `$tracks` unless a test gives its own.
 * A track's "extracted" text is written to its temp path by the test, so the task reads it as
 * it would read a real extraction.
 */
trait BuildsMislabeledSubtitleTask
{
    use CreatesTemporaryDirectories;

    private const string SPANISH_FIXTURE = __DIR__ . '/../../Fixtures/LanguageDetection/La Casa del Puerto (2020).fr.srt';
    private const string ENGLISH_FIXTURE = __DIR__ . '/../../Fixtures/LanguageDetection/The Harbor House (2020).en.srt';

    private ?string $workDir = null;

    private static function spanish(): string
    {
        return file_get_contents(self::SPANISH_FIXTURE) ?: '';
    }

    private static function english(): string
    {
        return file_get_contents(self::ENGLISH_FIXTURE) ?: '';
    }

    private function workDir(): string
    {
        return $this->workDir ??= $this->createTemporaryDirectory('mislabeled');
    }

    /** A file in the work folder, created with the given contents. */
    private function file(string $name, string $contents = ''): string
    {
        $path = $this->workDir() . '/' . $name;
        file_put_contents($path, $contents);

        return $path;
    }

    /**
     * An embedded text track whose extracted copy already holds the given text. A track of a video
     * that is no MKV is numbered by its place among the subtitles, with its stream's index as
     * `$streamOrder`.
     */
    private function track(int $id, string $language, string $text, string $extension = 'srt', ?int $streamOrder = null): SubtitleTrack
    {
        $track = new SubtitleTrack();
        $track->setId($id);
        $track->setStreamOrder($streamOrder);
        $track->setLanguage($language);
        $track->setExtension($extension);
        $track->setSubtitleFile(new SubtitleFile($this->file('track' . $id . ($extension !== '' ? '.' . $extension : ''), $text), new SubtitleCleanerFileData()));

        return $track;
    }

    /**
     * @param array<string, mixed> $options
     * @param list<SubtitleTrack> $tracks
     */
    private function task(
        array $options = [],
        array $tracks = [],
        ?SubtitleExtractorUsingMkvMerge $mkvMergeExtractor = null,
        ?SubtitleExtractorUsingFfmpeg $ffmpegExtractor = null,
        ?LoggerInterface $logger = null,
        string $trashDir = '',
        ?SubtitleTrackProvider $trackProvider = null,
        ?TrashPathProvider $trashPathProvider = null,
        ?ContainerSubtitleTracks $containerTracks = null,
        float|false $freeSpace = false,
    ): CheckSubtitleLanguages {
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn($trashDir);

        if ($trackProvider === null) {
            $trackProvider = self::createStub(SubtitleTrackProvider::class);
            $trackProvider->method('getTrackCollection')
                ->willReturn(Result::successWithObject(new SubtitleTrackCollection($tracks), 'ok'));
        }

        if ($containerTracks === null) {
            $containerTracks = self::createStub(ContainerSubtitleTracks::class);
            $containerTracks->method('read')->willReturn(Result::successWithObject(new SubtitleTrackCollection($tracks), 'ok'));
        }

        $mkvMerge = self::createStub(MkvMergeProvider::class);
        $mkvMerge->method('getMetadataResult')->willReturn(\App\Core\Models\Result::successWithArray(['tracks' => []]));

        if ($mkvMergeExtractor === null) {
            $mkvMergeExtractor = self::createStub(SubtitleExtractorUsingMkvMerge::class);
            $mkvMergeExtractor->method('extractSubtitles')->willReturn(Result::success());
        }
        if ($ffmpegExtractor === null) {
            $ffmpegExtractor = self::createStub(SubtitleExtractorUsingFfmpeg::class);
            $ffmpegExtractor->method('extractSubtitles')->willReturn(Result::success());
        }

        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);
        $languageUtils = new LanguageUtils();
        $transfer = $freeSpace === false ? FileTransferFactory::sameDevice() : FileTransferFactory::sameDeviceWithFreeSpace($freeSpace);

        return new CheckSubtitleLanguages(
            $config,
            $logger ?? self::createStub(LoggerInterface::class),
            new ResultHandler(FileTransferFactory::silentLogger()),
            $trackProvider,
            $mkvMerge,
            self::createStub(SubtitleHelper::class),
            $mkvMergeExtractor,
            $ffmpegExtractor,
            CueListLoaderFactory::real(),
            new LanguageTagChecker(new TextLanguageDetector(new SubtitleTextStripper(), new LanguageVocabulary()), $languageUtils),
            new SidecarSubtitleScanner(),
            new SubtitleNameParser($languageUtils),
            $languageUtils,
            $runOptions,
            $trashPathProvider ?? new FlatTrashPathProvider(static fn(): string => $trashDir, $freeSpace === false ? null : $transfer),
            $transfer,
            new LanguageMatcher(new LanguageUtils()),
            $containerTracks,
        );
    }

    /**
     * Runs the task over the items as one batch and returns each item's outcome, by path.
     *
     * @param list<string> $paths
     * @return array<string, ?ProcessOutcome>
     */
    private function runBatch(CheckSubtitleLanguages $task, array $paths): array
    {
        $items = array_map(static fn(string $path): TaskRunFile => new TaskRunFile($path), $paths);
        $batch = new BatchContext($items);
        $task->processBatch($batch);

        $outcomes = [];
        foreach ($items as $item) {
            $outcomes[$item->getRealPath()] = $batch->getOutcome($item);
        }

        return $outcomes;
    }

    /** The one outcome of a single-item run. */
    private function runOne(CheckSubtitleLanguages $task, string $path): ?ProcessOutcome
    {
        return $this->runBatch($task, [$path])[$path];
    }
}
