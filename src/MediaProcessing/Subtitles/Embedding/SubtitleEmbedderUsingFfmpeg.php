<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\UnreadInput;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\Mp4StreamCopy;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\RewriteCommandBuilder;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;

class SubtitleEmbedderUsingFfmpeg
{
    private readonly CommandRunner $execCommand;

    public function __construct(
        private readonly LoggerInterface  $logger,
        private readonly ResultHandler    $resultHandler,
        private readonly SubtitleHelper   $subtitleHelper,
        private readonly OutputTempPathProvider $outputTempPaths,
        CommandRunner      $execCommand,
        private readonly ToolPathResolver $toolPaths,
        private readonly Mp4StreamCopy $streamCopy,
        private readonly LanguageUtils $languages,
    ) {
        $this->execCommand = $execCommand;
    }

    /**
     * Embeds processed subtitle tracks back into the media file using ffmpeg. It copies
     * every video and audio stream from the original, strips the old subtitles, then adds
     * the processed subtitle files in their original order, preserving the title, language,
     * default and forced metadata.
     *
     * @param TaskRunFile $taskRunFile
     * @param SubtitleTrackCollection $tracks
     * @return Result<string> The temp file the embedded output was written to.
     */
    public function embed(
        TaskRunFile $taskRunFile,
        SubtitleTrackCollection $tracks,
        bool $keepExistingSubtitles = false,
        bool $preserveOtherStreams = false,
    ): Result {
        if ($tracks->isEmpty()) {
            return Result::invalidArgumentFailure('Subtitle tracks not found.', LogLevel::Error);
        }

        foreach ($tracks as $track) {
            if (!file_exists(WindowsLongPath::forPhp($track->getSubtitleFile()->getRealPath()))) {
                return Result::fileNotFoundFailure('Subtitle file does not exist: ' . LogText::path($track->getSubtitleFile()->getRealPath()));
            }
        }

        $this->logger->verbose('Embedding subtitles (FFmpeg)...');

        // The output holds the video and every subtitle added to it, so the free space check sizes it by all of them.
        $sizedBy = [$taskRunFile->getRealPath()];
        foreach ($tracks as $track) {
            $sizedBy[] = $track->getSubtitleFile()->getRealPath();
        }
        $tempResult = $this->outputTempPaths
            ->forSource($taskRunFile->getRealPath(), null, $sizedBy)
            ->log($this->resultHandler, __METHOD__);
        if ($tempResult->isFailure()) {
            return Result::fileSystemFailure($tempResult->getMessage());
        }
        $tempFile = $tempResult->getValue();
        // Register the temp with the helper, so deleteTempFiles() cleans up what this
        // method created and nothing else, on any failure path. The tracks are the caller's
        // files, often sidecars in the library, so a failure leaves them in place.
        $this->subtitleHelper->addTempFile($tempFile);
        $ext = strtolower($taskRunFile->getExtension());

        if ($this->isMovTextContainer($ext)) {
            $unsupported = $this->findImageBasedTrackForMovText($tracks);
            if ($unsupported !== null) {
                return Result::invalidArgumentFailure(
                    'Image-based subtitles are not supported for ' . strtoupper($ext)
                    . ' embedding with FFmpeg (track ID ' . $unsupported->getId()
                    . ', codec ' . ($unsupported->getCodecId() ?: 'unknown')
                    . ', ext ' . ($unsupported->getExtension() ?: 'unknown') . ').',
                    LogLevel::Error,
                );
            }
        }

        // Input: the original file.
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-y', '-i', $taskRunFile->getRealPath());

        // Input: one subtitle file per track.
        foreach ($tracks as $track) {
            $command = $command->with('-i', $track->getSubtitleFile()->getRealPath());
        }

        // Sidecar embedding preserves all source streams except subtitles. The workflow
        // that replaces extracted tracks keeps its existing video and audio mapping.
        $command = $preserveOtherStreams
            ? $command->with('-map', '0', '-map', '-0:s')
            : $command->with('-map', '0:v', '-map', '0:a');

        // Map each processed subtitle file, which are inputs 1, 2 and on.
        for ($i = 1; $i <= $tracks->count(); $i++) {
            $command = $command->with('-map', $i . ':0');
        }
        if ($preserveOtherStreams && $keepExistingSubtitles) {
            $command = $command->with('-map', '0:s?');
        }

        if ($preserveOtherStreams) {
            $command = $command->with('-c', 'copy');
            for ($i = 0; $i < $tracks->count(); $i++) {
                $command = $command->with('-c:s:' . $i, $this->resolveSubtitleCodec($ext))
                    ->withWhen($this->resolveSubtitleCodec($ext) === 'mov_text', '-time_base:s:' . $i, RewriteCommandBuilder::TEXT_CLOCK);
            }
        } else {
            $subtitleCodec = $this->resolveSubtitleCodec($ext);
            $command = $command->with('-c:v', 'copy', '-c:a', 'copy', '-c:s', $subtitleCodec);
        }

        // Per-track metadata uses s:s:N. Disposition uses the stream specifier s:N.
        $subIndex = 0;
        foreach ($tracks as $track) {
            $language = in_array($ext, ['mp4', 'm4v'], true) ? (string) $this->languages->mp4Code($track->getLanguage()) : $track->getLanguage();
            $command = $command->withWhen($language !== '', '-metadata:s:s:' . $subIndex, 'language=' . $language);
            if ($track->getTitle() !== '') {
                $command = $command->with('-metadata:s:s:' . $subIndex, 'title=' . $track->getTitle());
            }
            $dispositionValue = $this->buildDispositionFlags($track);
            $command = $command->with('-disposition:s:' . $subIndex, $dispositionValue);
            $subIndex++;
        }

        // The output format is set explicitly, so ffmpeg muxes correctly despite the _tmp
        // suffix.
        $outputFormat = $this->resolveOutputFormat($ext);
        $command = $command
            ->withWhen($outputFormat !== null, '-f', (string) $outputFormat)
            ->with($tempFile);


        $prepared = $this->streamCopy->prepare($command, $taskRunFile->getRealPath(), $ext)
            ->log($this->resultHandler, __METHOD__);
        if ($prepared->isFailure()) {
            $this->subtitleHelper->deleteTempFiles($taskRunFile, null);
            return $prepared;
        }
        $execResult = $this->execCommand->run($prepared->getValue())->log($this->resultHandler, __METHOD__);
        $execResult = $execResult->isFailure() ? $execResult : UnreadInput::failure($this->execCommand->output()) ?? $execResult;
        if ($execResult->isFailure() || !file_exists(WindowsLongPath::forPhp($tempFile))) {
            $this->subtitleHelper->deleteTempFiles($taskRunFile, null);
            return Result::commandFailure('FFmpeg embedding failed: ' . $execResult->getMessage())->withCause($execResult);
        }
        $finished = $this->streamCopy->finish($prepared->getValue(), $taskRunFile->getRealPath(), $tempFile, $ext)->log($this->resultHandler, __METHOD__);
        if ($finished->isFailure()) {
            $this->subtitleHelper->deleteTempFiles($taskRunFile, null);
            return Result::commandFailure('FFmpeg embedding failed: ' . $finished->getMessage())->withCause($finished);
        }

        return Result::successWithString($tempFile, 'Subtitles embedded.');
    }

    private function resolveSubtitleCodec(string $ext): string
    {
        return match ($ext) {
            'mp4', 'm4v', 'mov' => 'mov_text',
            default => 'copy',
        };
    }

    private function resolveOutputFormat(string $ext): ?string
    {
        return match ($ext) {
            'mp4', 'm4v' => 'mp4',
            'mov' => 'mov',
            'avi' => 'avi',
            'ts', 'mts', 'm2ts' => 'mpegts',
            'webm' => 'webm',
            'flv' => 'flv',
            default => null,
        };
    }

    private function buildDispositionFlags(SubtitleTrack $track): string
    {
        $flags = [];
        if ($track->isDefault()) {
            $flags[] = 'default';
        }
        if ($track->isForced()) {
            $flags[] = 'forced';
        }
        return empty($flags) ? '0' : implode('+', $flags);
    }

    private function isMovTextContainer(string $ext): bool
    {
        return in_array($ext, ['mp4', 'm4v', 'mov'], true);
    }

    private function findImageBasedTrackForMovText(SubtitleTrackCollection $tracks): ?SubtitleTrack
    {
        foreach ($tracks as $track) {
            if ($this->isImageBasedTrack($track)) {
                return $track;
            }
        }

        return null;
    }

    private function isImageBasedTrack(SubtitleTrack $track): bool
    {
        $codecId = strtoupper($track->getCodecId());
        if (in_array($codecId, ['S_HDMV/PGS', 'S_VOBSUB', 'S_HDMV/TEXTST'], true)) {
            return true;
        }

        return in_array(strtolower($track->getExtension()), ['sup', 'idx', 'sub', 'textst'], true);
    }
}
