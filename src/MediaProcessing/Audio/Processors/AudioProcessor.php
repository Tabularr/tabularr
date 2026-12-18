<?php

declare(strict_types=1);

namespace App\MediaProcessing\Audio\Processors;

use App\Core\Files\FileTransfer;
use App\Core\Files\OutputRoom;
use App\Core\Files\ProducedFile;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRedactor;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\UnreadInput;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\MediaProcessing\Audio\Models\AudioTrack;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\FileInstaller;

class AudioProcessor
{
    public function __construct(
        private readonly LoggerInterface         $logger,
        private readonly ResultHandler           $resultHandler,
        private readonly AudioExtractorProcessor $audioExtractor,
        private readonly AudioEmbedderProcessor  $audioEmbedder,
        private readonly AudioTempFileRegistry             $audioHelper,
        private readonly FileInstaller           $fileInstaller,
        private readonly CommandRunner             $execCommand,
        private readonly FfprobeClient           $ffprobeClient,
        private readonly ToolPathResolver $toolPaths,
        private readonly TrashPathProvider $trashPathProvider,
        private readonly FileTransfer      $fileTransfer,
    ) {}

    /** The rate a re-encoded track uses when it reports no bitrate of its own. */
    public const string DEFAULT_FALLBACK_BITRATE = '128k';

    /**
     * Extract all audio tracks, fix delays, and embed all tracks back at their places.
     *
     * A delayed track that cannot be padded fails the file. Embedding it as extracted
     * would drop its delay and leave it playing early.
     *
     * @param AudioTrack[] $tracks
     * @param list<int> $sourceTrackIds every track id of the source, in its order
     * @param string|null $matroskaPath a Matroska copy of the item to read in its place
     * @return Result<mixed>
     */
    public function extractFixDelayEmbed(TaskRunFile $taskRunFile, array $tracks, array $sourceTrackIds, string $fallbackBitrate = self::DEFAULT_FALLBACK_BITRATE, ?string $matroskaPath = null): Result
    {
        if (empty($tracks)) {
            return Result::noOp('No audio tracks to process.', LogLevel::Verbose);
        }

        $planned = $this->fileInstaller->planNewVersionPath($taskRunFile, strtolower($taskRunFile->getExtension()) !== 'mkv' ? 'mkv' : null)
            ->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            return $planned;
        }

        $extractResult = $this->audioExtractor->extractAudio($taskRunFile, $tracks, $matroskaPath)->log($this->resultHandler, __METHOD__);
        if ($extractResult->isFailure()) {
            return $extractResult;
        }

        foreach ($tracks as $track) {
            $audioFile = $track->getAudioFile();
            if ($track->getDelay() <= 0) {
                $this->logger->verbose('Skipping track ID #' . $track->getId() . ' (no delay).');
                continue;
            }

            $fixResult = $this->fixAudioDelay($track, $fallbackBitrate)->log($this->resultHandler, __METHOD__);
            if ($fixResult->isFailureOrNoOp()) {
                return Result::commandFailure('Could not pad audio track ' . $track->getId())->withCause($fixResult);
            }

            $audioFile->setModified(true);

            // Standard trash layout, not a flat name at the trash root. A failure here,
            // which means the trash is unavailable, skips the copy without failing the delay fix.
            //
            // The task-run file anchors the folder: $audioFile is the track this run extracted
            // into the temp directory, so its own path belongs to no title.
            $fixedTrashResult = $this->trashPathProvider
                ->getTrashVariantFile($taskRunFile->getRealPath(), $audioFile->getRealPath(), 'FIXED', TrashFolder::ofTheRun());
            if ($fixedTrashResult->isFailure()) {
                $fixedTrashResult->log($this->resultHandler, __METHOD__);
            } else {
                $fixedTrashFile = $fixedTrashResult->getValue();
                // A trash disk without the room an output needs keeps no copy, and the fix goes on.
                $kept = $this->fileTransfer->roomToCopy($audioFile->getRealPath(), $fixedTrashFile, OutputRoom::trashCopyOfTrack('audio', $taskRunFile->getRealPath()))
                    ->log($this->resultHandler, __METHOD__);
                $kept = $kept->isFailure() ? $kept : $this->fileTransfer
                    ->copy($audioFile->getRealPath(), $fixedTrashFile, TransferOptions::labeled('trash-fixed-audio'))
                    ->log($this->resultHandler, __METHOD__);
                // Recorded so trash retention can reach it. A copy in no ledger is one
                // TrashRetentionSweeper cannot name, so it never expires.
                if ($kept->isSuccess()) {
                    $taskRunFile->addTrashFile(
                        'fixed_audio',
                        $this->trashPathProvider->toTrashRelative($fixedTrashFile),
                        $track->getId(),
                    );
                }
            }

            $this->logger->info('Audio delay added successfully for track ' . $track->getId());
        }

        $modifiedTracks = array_filter($tracks, fn($track) => $track->getAudioFile()->isModified());
        if (empty($modifiedTracks)) {
            return Result::noOp('No modified audio tracks to embed.', LogLevel::Verbose);
        }

        $embedResult = $this->audioEmbedder->embed($taskRunFile, $tracks, $sourceTrackIds, $matroskaPath)->log($this->resultHandler, __METHOD__);
        if ($embedResult->isFailure()) {
            return $embedResult;
        }

        // The path is carried up, not recomputed. An output temp name ends in a random
        // suffix, so whatever wrote it is the only thing that knows where it is.
        return Result::successWithString(
            Cast::toString($embedResult->getValue()),
            'Audio tracks extracted, fixed, and embedded.',
        );
    }

    /**
     * Fix audio delay by adding low-level noise.
     *
     * @param AudioTrack $track
     * @return Result<null>
     */
    public function fixAudioDelay(AudioTrack $track, string $fallbackBitrate = self::DEFAULT_FALLBACK_BITRATE): Result
    {
        $audioFile = $track->getAudioFile();
        $problem = ProducedFile::problem($audioFile->getRealPath(), 'Audio file not found or empty: ' . $audioFile->getRealPath());
        if ($problem !== null) {
            return Result::fileNotFoundFailure($problem);
        }

        $delaySeconds = $track->getDelay();
        if ($delaySeconds <= 0) {
            return Result::noOp('No delay found. Skipping.', LogLevel::Verbose);
        }

        // Probe the input audio file to get sample rate, channels, and codec
        $probeResult = $this->ffprobeClient->showStreams($audioFile->getRealPath(), withFormat: true)
            ->log($this->resultHandler, __METHOD__);
        $probeOutput = $probeResult->isSuccess() ? $probeResult->getValue() : '';
        $this->logger->debug(['FFprobe output for ' . $audioFile->getRealPath() . ': ' . $probeOutput]);

        $sampleRate = 44100; // Default
        $channels = (int) $track->getChannels() ?: 6; // Default to 6 (5.1)
        //$codec = 'aac'; // Default codec
        if ($probeOutput) {
            if (preg_match('/sample_rate=(\d+)/', $probeOutput, $matches)) {
                $sampleRate = (int) $matches[1];
            }
            if (preg_match('/channels=(\d+)/', $probeOutput, $matches)) {
                $channels = (int) $matches[1];
            }
            //            if (preg_match('/codec_name=(\w+)/', $probeOutput, $matches)) {
            //                $codec = $matches[1];
            //            }
        } else {
            $this->logger->warning('FFprobe failed to retrieve stream info for ' . LogText::path($audioFile->getRealPath()) . '. Using defaults (6 channels).');
        }

        // Validate that the input is an audio stream
        if (!preg_match('/codec_type=audio/', (string) $probeOutput)) {
            $this->logger->error('Input file is not an audio stream: ' . LogText::path($audioFile->getRealPath()));
            return Result::commandFailure('Extracted file is not an audio stream. Possible track ID mismatch.');
        }

        $tempFile = $this->audioHelper->getTempFile($audioFile->getRealPath());
        $this->audioHelper->addTempFile($tempFile);

        $ffmpegCodec = $track->getEncoder();
        if (!$ffmpegCodec) {
            return Result::invalidArgumentFailure('FFmpeg encoder not found for Track ID #' . $track->getId() . '. Codec: ' . $track->getCodec(), LogLevel::Error);
        }
        // removed! not just for aac
        //$extraFlags = $ffmpegCodec === 'aac' ? '-ac ' . escapeshellarg($channels) : '';
        $audioChannels = ['-ac', (string) $channels];

        if (!$track->getBitrate()) {
            $this->logger->warning('Bitrate not detected for Track ID #' . $track->getId() . '. Defaulting to ' . $fallbackBitrate . '.');
            $bitrate = ['-b:a', $fallbackBitrate];
        } else {
            $bitrate = ['-b:a', self::encoderBitrate($ffmpegCodec, $track->getBitrate())];
        }
        $force = $ffmpegCodec === 'dca' ? ['-strict', '-2'] : [];

        // The lavfi source and the filtergraph are one argument each, with no quoting.
        // Double quotes there are shell syntax rather than part of the value, so as argv
        // elements they become literal characters in the filter description and ffmpeg
        // rejects it.
        //
        // Generate noise with the track's channel count, through `-ac`.
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-y', '-f', 'lavfi')
            ->with('-i', 'anoisesrc=a=0.0001:d=' . $delaySeconds . ':c=pink:r=' . $sampleRate)
            ->withAll($audioChannels)
            ->with('-i', $audioFile->getRealPath())
            ->with('-filter_complex', '[0:a][1:a]concat=n=2:v=0:a=1[aout]')
            ->with('-map', '[aout]')
            ->with('-c:a', $ffmpegCodec)
            ->withAll($audioChannels)
            ->withAll($bitrate)
            ->withAll($force)
            ->with($tempFile);

        $this->logger->echo('');
        $this->logger->verbose('Creating padded audio for Track ' . $track->getId());
        $this->logger->verbose(['Executing FFmpeg command: ' . CommandRedactor::redact($command->render())]);

        $execResult = $this->execCommand->run($command)->log($this->resultHandler, __METHOD__);
        $execResult = $execResult->isFailure() ? $execResult : UnreadInput::failure($this->execCommand->output()) ?? $execResult;
        if ($execResult->isFailure()) {
            return Result::commandFailure('FFmpeg failed to process the audio track ' . LogText::path($audioFile->getRealPath()) . ': ' . $execResult->getMessage())->withCause($execResult);
        }
        $problem = ProducedFile::problem($tempFile, 'FFmpeg wrote no output for the audio track ' . $audioFile->getRealPath());
        if ($problem !== null) {
            return Result::commandFailure($problem);
        }

        $audioFile->updateFilePath($tempFile);
        return Result::success();
    }

    /** FFmpeg's MP2 encoder takes the rates of the format alone, and a measured rate is a little off one. */
    private static function encoderBitrate(string $encoder, string $bitrate): string
    {
        return $encoder === 'mp2' && ctype_digit($bitrate) ? (string) ((int) round((int) $bitrate / 8000) * 8000) : $bitrate;
    }

    /**
     * Finalize embedding by moving files and updating paths.
     *
     * @param TaskRunFile    $taskRunFile
     * @param AudioTrack[] $tracks
     * @param string       $tempFile The path {@see extractFixDelayEmbed()} reported.
     * @return Result<string>
     */
    public function finalize(TaskRunFile $taskRunFile, array $tracks, string $tempFile): Result
    {
        // Trash the original, install the embedded output, rename sidecars and record the
        // transition on the item. All of it goes through the single install choke point,
        // so the reconciler can follow any rename. mkvmerge wrote the output, so a non-MKV
        // source is installed as `.mkv`. The task decides whether that conversion is allowed.
        $forcedExtension = strtolower($taskRunFile->getExtension()) !== 'mkv' ? 'mkv' : null;
        $installResult = $this->fileInstaller->installNewVersion($taskRunFile, $tempFile, $forcedExtension)
            ->log($this->resultHandler, __METHOD__);
        if ($installResult->isFailure()) {
            return Result::fileSystemFailure($installResult->getMessage());
        }
        $installedPath = $installResult->getValue()->installedPath;

        $this->logger->verbose('Embedding (' . count($tracks) . ' tracks) completed successfully.');
        $this->logger->echo('');

        $this->audioHelper->deleteTempFiles($taskRunFile, $tracks);

        return Result::successWithString($installedPath);
    }

    /**
     * Clean up temporary files.
     *
     * @param TaskRunFile $taskRunFile
     * @param array<AudioTrack> $tracks
     */
    public function cleanup(TaskRunFile $taskRunFile, array $tracks): void
    {
        $this->audioHelper->deleteTempFiles($taskRunFile, $tracks);
    }
}
