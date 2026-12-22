<?php

declare(strict_types=1);

namespace App\MediaProcessing\Audio\Processors;

use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRedactor;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\UnreadInput;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Audio\Models\AudioTrack;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;

class AudioExtractorProcessor
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ResultHandler   $resultHandler,
        private readonly AudioTempFileRegistry     $audioHelper,
        private readonly CommandRunner     $execCommand,
        private readonly FfprobeClient   $ffprobeClient,
        private readonly ToolPathResolver $toolPaths,
    ) {}

    /**
     * Extract all audio tracks from the MKV file.
     *
     * @param TaskRunFile $taskRunFile
     * @param AudioTrack[] $tracks
     * @param string|null $matroskaPath the file to read in place of the item, which mkvextract cannot
     * @return Result<mixed>
     */
    public function extractAudio(TaskRunFile $taskRunFile, array $tracks, ?string $matroskaPath = null): Result
    {
        if (empty($tracks)) {
            return Result::invalidArgumentFailure('Audio tracks not found.', LogLevel::Error);
        }

        $useFfmpeg = false;
        foreach ($tracks as $track) {
            if (in_array(strtoupper($track->getCodec()), ['UNKNOWN, FORMAT TAG 0X0161'], true)) {
                $useFfmpeg = true;
            }
        }

        $source = $matroskaPath ?? $taskRunFile->getRealPath();
        if ($useFfmpeg) {
            return $this->extractUsingFfmpeg($taskRunFile, $tracks, $source);
        }
        return $this->extractUsingMkvExtract($taskRunFile, $tracks, $source);
    }

    /**
     * Extract audio tracks using mkvextract.
     *
     * @param TaskRunFile $taskRunFile
     * @param AudioTrack[] $tracks
     * @return Result<mixed>
     */
    private function extractUsingMkvExtract(TaskRunFile $taskRunFile, array $tracks, string $source): Result
    {
        $command = $this->toolPaths->commandLine(ExternalTool::MkvExtract)
            ->with('tracks', $source);

        foreach ($tracks as $track) {
            // The mkvmerge track id, numbered from 0, is used directly.
            $mkvTrackId = $track->getId();
            $command = $command->with($mkvTrackId . ':' . $track->getAudioFile()->getRealPath());
            $this->audioHelper->addTempFile($track->getAudioFile()->getRealPath());
            $this->logger->verbose(['Extracting mkvmerge track ID #' . $mkvTrackId . ' to ' . $track->getAudioFile()->getRealPath()]);
        }

        $this->logger->verbose(['Executing mkvextract command: ' . CommandRedactor::redact($command->render())]);

        $execResult = $this->execCommand->run($command)->log($this->resultHandler, __METHOD__);
        $execResult = $execResult->isFailure() ? $execResult : UnreadInput::failure($this->execCommand->output()) ?? $execResult;
        if ($execResult->isFailure()) {
            $this->audioHelper->deleteTempFiles($taskRunFile, $tracks);
            return Result::commandFailure('MKVExtract failed: ' . $execResult->getMessage())->withCause($execResult);
        }

        foreach ($tracks as $track) {
            $audioFilePath = $track->getAudioFile()->getRealPath();
            if (!file_exists(WindowsLongPath::forPhp($audioFilePath))) {
                return Result::commandFailure('Failed to extract audio track: ' . LogText::path($audioFilePath));
            }

            // The extracted file has to be audio.
            $probeResult = $this->ffprobeClient->showStreams($audioFilePath)->log($this->resultHandler, __METHOD__);
            if ($probeResult->isFailure()) {
                return $probeResult;
            }
            $probeOutput = $probeResult->getValue();
            if (!preg_match('/codec_type=audio/', $probeOutput)) {
                $this->logger->error(['Extracted file is not audio: ' . $audioFilePath . '. Probe output: ' . $probeOutput]);
                return Result::commandFailure('Extracted file is not an audio stream.');
            }

            $this->logger->verbose(['Extracted audio track: ' . $audioFilePath]);
        }

        return Result::success();
    }

    /**
     * Extract audio tracks using FFmpeg.
     *
     * @param TaskRunFile $taskRunFile
     * @param AudioTrack[] $tracks
     * @return Result<mixed>
     */
    private function extractUsingFfmpeg(TaskRunFile $taskRunFile, array $tracks, string $source): Result
    {
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-y', '-i', $source);

        foreach ($tracks as $index => $track) {
            // Map the mkvmerge track id to an ffmpeg audio stream index.
            $getIndexResult = $this->getFfmpegAudioIndex($source, $track->getId())
                ->log($this->resultHandler, __METHOD__);
            if ($getIndexResult->isFailure()) {
                return $getIndexResult;
            }
            $audioIndex = $getIndexResult->getValue();

            $command = $command->with('-map', '0:a:' . $audioIndex, '-c:a', 'copy', $track->getAudioFile()->getRealPath());
            $this->audioHelper->addTempFile($track->getAudioFile()->getRealPath());
            $this->logger->verbose(['Extracting audio stream 0:a:' . $audioIndex . ' (mkvmerge ID ' . $track->getId() . ') to ' . $track->getAudioFile()->getRealPath()]);
        }

        $this->logger->verbose(['Executing FFmpeg command: ' . CommandRedactor::redact($command->render())]);
        $execResult = $this->execCommand->run($command)->log($this->resultHandler, __METHOD__);
        $execResult = $execResult->isFailure() ? $execResult : UnreadInput::failure($this->execCommand->output()) ?? $execResult;
        if ($execResult->isFailure()) {
            $this->audioHelper->deleteTempFiles($taskRunFile, $tracks);
            return Result::commandFailure('FFmpeg failed: ' . $execResult->getMessage())->withCause($execResult);
        }

        foreach ($tracks as $track) {
            $audioFilePath = $track->getAudioFile()->getRealPath();
            if (!file_exists(WindowsLongPath::forPhp($audioFilePath))) {
                return Result::commandFailure('Failed to extract audio track: ' . LogText::path($audioFilePath));
            }

            // The extracted file has to be audio.
            $probeResult = $this->ffprobeClient->showStreams($audioFilePath)->log($this->resultHandler, __METHOD__);
            if ($probeResult->isFailure()) {
                return $probeResult;
            }
            $probeOutput = $probeResult->getValue();
            if (!preg_match('/codec_type=audio/', $probeOutput)) {
                $this->logger->error(['Extracted file is not audio: ' . $audioFilePath . '. Probe output: ' . $probeOutput]);
                return Result::commandFailure('Extracted file is not an audio stream.');
            }

            $this->logger->verbose(['Extracted audio track: ' . $audioFilePath]);
        }

        return Result::success();
    }

    /**
     * Map an mkvmerge track id to an ffmpeg audio stream index.
     *
     * @return Result<int>
     */
    private function getFfmpegAudioIndex(string $source, int $mkvTrackId): Result
    {
        $probeResult = $this->ffprobeClient->audioStreams($source)->log($this->resultHandler, __METHOD__);
        if ($probeResult->isFailure()) {
            return Result::commandFailure('Could not retrieve audio streams for FFmpeg mapping: ' . $probeResult->getMessage())->withCause($probeResult);
        }
        $streams = $probeResult->getValue();

        $audioIndex = 0;
        foreach ($streams as $stream) {
            /** @var array{tags?: array{mkv_track_id?: int|string}} $stream */
            // Match the mkvmerge track id to the ffmpeg stream index.
            if (isset($stream['tags']['mkv_track_id']) && Cast::toInt($stream['tags']['mkv_track_id']) === $mkvTrackId) {
                return Result::successWithInt($audioIndex);
            }
            $audioIndex++;
        }

        return Result::commandFailure("Could not map mkvmerge track ID #$mkvTrackId to FFmpeg audio stream index.");
    }
}
