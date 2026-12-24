<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Config\SettingsRegistry;
use App\Core\Files\FileExtension;
use App\Core\Files\PageReadEnd;
use App\Core\Files\PageReads;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\UnreadInput;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedSubtitleReader;
use App\MediaProcessing\Subtitles\Extraction\PictureSubtitleExtractor;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\Ocr\CueImageMap;
use App\MediaProcessing\Subtitles\Ocr\CueImages;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;

/**
 * Copies one image-based track of a video into its entry of the embedded text cache and maps its images,
 * so the Spelling step can draw the image of any cue without reading the video again.
 *
 * {@see copyByIndex()} reads an MKV by its index, which takes about as long as the track is large, so a page
 * waits for it. {@see copy()} reads any video by the choices the tasks make, which may read the whole file,
 * so it runs in the worker that extracts subtitle text, and gives way to a task that moves the video.
 *
 * It is non-final so a test of the runner can replace the tools.
 */
class ImageTrackCopier
{
    /** The name of the copy without its ending, which says how the track is read. */
    private const string COPY = 'images';

    public function __construct(
        private readonly EmbeddedSubtitleReader $reader,
        private readonly PictureSubtitleExtractor $extractor,
        private readonly MkvMergeProvider $mkvMergeProvider,
        private readonly SubtitleTrackProvider $trackProvider,
        private readonly ContainerSubtitleTracks $containerTracks,
        private readonly TaskRunFileFactory $files,
        private readonly CueImages $images,
        private readonly CommandRunner $runner,
        private readonly PageReads $pageReads,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Copies track `$id` of an MKV, as mkvmerge numbers it, by the video's index alone. A failure says that
     * the index does not hold the track, that the track is of a kind only FFmpeg copies, or that it is larger
     * than a page reads.
     *
     * @return Result<CueImageMap>
     */
    public function copyByIndex(string $videoPath, int $id, SubtitleFormat $format, string $directory): Result
    {
        $ending = match ($format) {
            SubtitleFormat::Pgs => '.sup',
            SubtitleFormat::VobSub => '.idx',
            default => null,
        };
        if ($ending === null || strtolower(FileExtension::of($videoPath)) !== 'mkv') {
            return Result::commandFailure('Only a PGS or a VobSub track of an MKV is read by its index.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $file = $directory . DIRECTORY_SEPARATOR . self::COPY . $ending;
        $copied = $this->reader->extractMatroskaTracks($videoPath, [$id => $file], maxBytes: SettingsRegistry::CUE_IMAGES_PAGE_TRACK_MAX_BYTES, onlyByIndex: true);

        return $copied->isFailure() ? $copied : $this->images->map($file);
    }

    /**
     * Copies the subtitle track at place `$ordinal` among the video's subtitle tracks, counted from 0.
     *
     * @return Result<CueImageMap>
     */
    public function copy(string $videoPath, int $ordinal, string $directory): Result
    {
        $tracks = $this->tracks($videoPath);
        if ($tracks->isFailure()) {
            return $tracks;
        }
        $track = array_values(iterator_to_array($tracks->getValue(), false))[$ordinal] ?? null;
        if (!$track instanceof SubtitleTrack) {
            return Result::commandFailure('The video has no subtitle track ' . ($ordinal + 1) . '.')->withCategory(LogCategory::forClass(self::class));
        }
        $moved = false;
        $copied = $this->pageReads->during($videoPath, function (\Closure $moves) use ($videoPath, $track, $directory, &$moved): Result {
            return $this->extractor->copyTrack($videoPath, $track, $directory . DIRECTORY_SEPARATOR . self::COPY, function (CommandLine $command) use ($moves, &$moved): Result {
                $ran = $this->runner->runWatched(
                    $command,
                    SettingsRegistry::EMBEDDED_TEXT_EXTRACTION_TIMEOUT_SECONDS,
                    static function (string $stdout, string $stderr): void {},
                    static function () use ($moves, &$moved): bool {
                        return $moved = $moves();
                    },
                )->log($this->resultHandler, __METHOD__);

                return $ran->isFailureOrNoOp() ? $ran : UnreadInput::failure($this->runner->output()) ?? $ran;
            });
        });
        if ($moved) {
            return Result::fileSystemFailure('a task moved the video while its subtitles were read.', LogLevel::Notice)->withFailureReason(PageReadEnd::FileMoves)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $copied->isFailure() ? $copied : $this->images->map($copied->getValue());
    }

    /**
     * The subtitle tracks of the video, as the tasks that read image-based tracks list them.
     *
     * @return Result<SubtitleTrackCollection>
     */
    private function tracks(string $videoPath): Result
    {
        $file = $this->files->createTaskRunFile($videoPath);
        if (strtolower(FileExtension::of($videoPath)) !== 'mkv') {
            return $this->containerTracks->read($file, withDvb: true)->log($this->resultHandler, __METHOD__);
        }
        $metadata = $this->mkvMergeProvider->getMetadataResult($file)->log($this->resultHandler, __METHOD__);
        if ($metadata->isFailure()) {
            return Result::commandFailure(MkvMergeProvider::READ_FAILED)->withCause($metadata);
        }
        /** @var array{tracks: array<int, array{type: string, id: int, properties: array<string, bool|int|string>}>} $data */
        $data = $metadata->getValue();

        return $this->trackProvider->getTrackCollection($videoPath, $data)->log($this->resultHandler, __METHOD__);
    }
}
