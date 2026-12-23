<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\TempPathProvider;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\Mp4StreamCopy;
use App\MediaProcessing\Pipeline\Services\UnreadSource;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayout;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayoutReader;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\MatroskaCovers;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\RewriteCommandBuilder;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\RewriteVerifier;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts;

/**
 * Muxes a blank forced track and verifies the complete output before installation, and records
 * the track on the video once the output is proved, as {@see WrittenSubtitleTrack}. A Matroska
 * file mkvmerge cannot read whole is written with ffmpeg, as {@see EmbeddedTrackRewriter} writes it.
 */
class BlankForcedSubtitleInserter
{
    /** MOV output from ffmpeg does not retain the forced subtitle disposition. */
    public const array SUPPORTED_EXTENSIONS = VideoContainers::BLANK_FORCED_INTO;

    public function __construct(
        private readonly TempPathProvider $tempPaths,
        private readonly OutputTempPathProvider $outputPaths,
        private readonly RewriteCommandBuilder $commands,
        private readonly CommandRunner $runner,
        private readonly ContainerLayoutReader $layouts,
        private readonly RewriteVerifier $verifier,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly SubtitleInsertionPlanFactory $plans,
        private readonly UnreadSource $unreadSource,
        private readonly MatroskaCovers $covers,
        private readonly Mp4StreamCopy $streamCopy,
    ) {}

    /** @return Result<string> The verified output path beside the source video. */
    public function insert(TaskRunFile $video, ContainerLayout $layout, BlankSubtitleFormat $format, string $title, string $language): Result
    {
        $container = ContainerFormat::fromExtension($video->getExtension());
        if (!in_array(strtolower($video->getExtension()), self::SUPPORTED_EXTENSIONS, true) || $container === null || $layout->format !== $container) {
            return Result::invalidArgumentFailure('Blank forced subtitle tracks require an MKV, MP4, or M4V video.', LogLevel::Error);
        }
        $subtitlePath = $this->tempPaths->getProcessTempDir() . '/blank-forced-' . bin2hex(random_bytes(8)) . '.' . $format->value;
        if (@file_put_contents(WindowsLongPath::forPhp($subtitlePath), $format->contents()) === false) {
            return Result::fileSystemFailure('Could not write the blank subtitle: ' . LogText::path($subtitlePath));
        }
        $outputPath = null;
        $verified = false;
        try {
            $temp = $this->outputPaths->forSource($video->getRealPath())->log($this->resultHandler, __METHOD__);
            if ($temp->isFailure()) {
                return $temp;
            }
            $outputPath = $temp->getValue();
            $plan = $this->plans->blankForced($layout, $subtitlePath, $title, $language);
            $this->logger->info('Adding a blank forced subtitle track in ' . $language . '.', LogCategory::forClass(self::class));
            $extracted = $layout->readWithFfprobe ? $this->covers->extract($video->getRealPath(), $layout, $outputPath)->log($this->resultHandler, __METHOD__) : Result::successWithArray([]);
            if ($extracted->isFailure()) {
                return $extracted;
            }
            $covers = $extracted->getValue();
            $command = match (true) {
                $layout->readWithFfprobe => $this->commands->ffmpegMatroskaRemux($video->getRealPath(), $layout, $plan->tracks, $outputPath, $covers),
                $container === ContainerFormat::Matroska => $this->commands->matroskaInsertSubtitles($video->getRealPath(), $layout, $plan, $outputPath),
                default => $this->commands->mp4Remux($video->getRealPath(), $plan->tracks, $outputPath, (string) $container->ffmpegMuxer($video->getExtension())),
            };
            $kept = $this->streamCopy->keepDolbyVision($command, $video->getRealPath(), $video->getExtension())->log($this->resultHandler, __METHOD__);
            if ($kept->isFailure()) {
                return $kept;
            }
            $run = $this->runner->run($kept->getValue())
                ->log($this->resultHandler, __METHOD__);
            $this->covers->remove($covers);
            if ($run->isFailure()) {
                return Result::commandFailure('Adding the blank track failed: ' . $run->getMessage())->withCause($run);
            }
            $unread = $this->unreadSource->failure($this->runner->output(), [$video->getRealPath()], $outputPath);
            if ($unread !== null) {
                return $unread;
            }
            $finished = $this->streamCopy->finish($kept->getValue(), $video->getRealPath(), $outputPath, $video->getExtension())->log($this->resultHandler, __METHOD__);
            if ($finished->isFailure()) {
                return $finished;
            }
            $written = ($layout->readWithFfprobe ? $this->layouts->readWithFfprobe($outputPath) : $this->layouts->read($outputPath, $container))
                ->log($this->resultHandler, __METHOD__);
            if ($written->isFailure()) {
                return $written;
            }
            $proof = $this->verifier->verify($layout, $plan->tracks, $written->getValue())->log($this->resultHandler, __METHOD__);
            if ($proof->isFailure()) {
                return $proof;
            }
            $verified = true;
            // The blank track is made from no text, so it has none to compare with.
            $video->addWrittenSubtitleTracks(WrittenSubtitleTrack::added($plan, madeFromSource: false));
            EmbeddedTrackFacts::of($video)->withAdded(array_column($plan->placements(), 'ordinal'))->recordOn($video);

            return Result::successWithString($outputPath);
        } finally {
            $this->removeTemp($subtitlePath);
            if (!$verified && $outputPath !== null) {
                $this->removeTemp($outputPath);
                $this->outputPaths->release($outputPath);
            }
        }
    }

    /** Removes a generated file after its contents have been consumed or refused. */
    private function removeTemp(string $path): void
    {
        if (is_file(WindowsLongPath::forPhp($path)) && !@unlink(WindowsLongPath::forPhp($path))) {
            $this->logger->warning('Could not remove the subtitle task temp file: ' . LogText::path($path), LogCategory::forClass(self::class));
        }
    }
}
