<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Processors;

use App\Config\SettingsRegistry;
use App\Core\Files\FileExtension;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\ProducedFile;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRedactor;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\UnreadInput;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\TempPathProvider;
use App\MediaInfo\Worker\MediaFileReferences;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Metadata\Analyzers\SubtitleContainerAnalyzer;
use App\MediaProcessing\Pipeline\Contracts\RemuxProcessorInterface;
use App\MediaProcessing\Pipeline\Models\AddedAudioTrack;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FfmpegStreamMap;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\Mp4StreamCopy;
use App\MediaProcessing\Pipeline\Services\Mp4TrackTitles;
use App\MediaProcessing\Pipeline\Services\TrackEditOutputVerifier;

class FfmpegProcessor implements RemuxProcessorInterface
{
    /** The MediaInfo layout of a 5.1 AAC track that many players map to the wrong speakers. */
    public const string AAC_INCOMPATIBLE_LAYOUT = 'L R C Cb Lb Rb';

    /** The statistics tags mkvmerge writes on each track of an MKV, which describe that track alone. */
    private const array MKVMERGE_STATISTICS_TAGS = [
        'BPS', 'DURATION', 'NUMBER_OF_FRAMES', 'NUMBER_OF_BYTES', '_STATISTICS_TAGS', '_STATISTICS_WRITING_APP', '_STATISTICS_WRITING_DATE_UTC',
    ];

    private string $tempFile;
    private bool $isDryRun = false;
    private bool $ignoreErrors = false;
    private bool $finalize = true;
    private bool $preserveContainer = true;
    private ?string $forcedOutputContainer = null;
    private bool $dropIncompatibleSubtitles = false;

    /** Whether the last copy ran out of its time. */
    private bool $timedOut = false;

    /** @var Result<never>|null what the last copy did not read of its source, or null */
    private ?Result $unread = null;

    public function __construct(
        private readonly LoggerInterface           $logger,
        private readonly ResultHandler             $resultHandler,
        private readonly FileInstaller             $fileInstaller,
        private readonly OutputTempPathProvider    $outputTempPaths,
        private readonly TempPathProvider $tempPaths,
        private readonly CommandRunner               $execCommand,
        private readonly SubtitleContainerAnalyzer $subtitleContainerAnalyzer,
        private readonly ToolPathResolver $toolPaths,
        private readonly TrackEditOutputVerifier $trackEditOutputVerifier,
        private readonly Mp4StreamCopy $streamCopy,
    ) {}

    /**
     * @param bool $isDryRun
     * @return void
     *
     */
    #[\Override]
    public function setIsDryRun(bool $isDryRun): void
    {
        $this->isDryRun = $isDryRun;
    }

    /**
     * @param bool $ignoreErrors
     * @return void
     */
    #[\Override]
    public function setIsIgnoreErrors(bool $ignoreErrors): void
    {
        $this->ignoreErrors = $ignoreErrors;
    }


    #[\Override]
    public function setFinalize(bool $finalize): void
    {
        $this->finalize = $finalize;
    }

    public function setPreserveContainer(bool $preserveContainer): void
    {
        $this->preserveContainer = $preserveContainer;
    }

    public function setForcedOutputContainer(?string $container): void
    {
        if ($container === null || trim($container) === '') {
            $this->forcedOutputContainer = null;
            return;
        }

        $this->forcedOutputContainer = strtolower(trim($container));
    }

    /**
     * Whether an MP4 remux drops the subtitle streams MP4 cannot hold rather than refusing
     * the file. It is per-job state on a shared processor, so the caller resets it in cleanup.
     */
    public function setDropIncompatibleSubtitles(bool $drop): void
    {
        $this->dropIncompatibleSubtitles = $drop;
    }

    /** A duration in seconds as ffmpeg reads it, with no trailing zeros. */
    private static function seconds(float $seconds): string
    {
        return rtrim(rtrim(number_format($seconds, 3, '.', ''), '0'), '.');
    }

    /** @return Result<string> */
    #[\Override]
    public function remux(TaskRunFile $taskRunFile, bool $isRepair = false): Result
    {
        $targetContainer = $this->resolveTargetContainer();
        $tempResult = $this->claimTempFile($taskRunFile, $targetContainer);
        if ($tempResult->isFailure()) {
            return $tempResult;
        }
        if ($this->isDryRun) {
            return $this->dryRunOfTheCopy($taskRunFile->getRealPath(), 'Dry run: would remux the file.', fn(): Result => $this->buildRemuxCommand($taskRunFile, $targetContainer));
        }

        $this->logger->verbose('Remuxing...');

        $buildCommandResult = $this->buildRemuxCommand($taskRunFile, $targetContainer)->log($this->resultHandler, __METHOD__);
        if ($buildCommandResult->isFailure()) {
            return Result::commandFailure('Failed to build remux command: ' . $buildCommandResult->getMessage())->withCause($buildCommandResult);
        }

        $command = $buildCommandResult->getValue();
        $this->logger->verbose(['FFmpeg Remux Command' => CommandRedactor::redact($command->render())]);

        $execResult = $this->runStreamCopy($command, $taskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
        $interrupted = $this->timedOut || $execResult->isNoOp();
        if ($interrupted || (!$this->ignoreErrors && $execResult->isFailure())) {
            if ($interrupted) {
                $this->cleanup();
            }
            return Result::commandFailure('Remuxing failed: ' . $execResult->getMessage())->withCause($execResult);
        }
        $unread = $this->unreadSource();
        if ($unread !== null && !$isRepair) {
            return $unread;
        }

        $problem = ProducedFile::problem($this->tempFile, 'Temporary file was not created or is empty.');
        if ($problem !== null) {
            return Result::commandFailure($problem);
        }

        if ($this->finalize) {
            $finalizeResult = $this->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
            if ($finalizeResult->isFailure()) {
                return Result::commandFailure($finalizeResult->getMessage());
            }
        }
        return Result::successWithString($unread?->getMessage() ?? '', 'Remuxing is complete.', LogLevel::Verbose);
    }

    /**
     * @param array<int, array{streamType:string,streamIndex?:int,newTitle:string}> $streamTitleUpdates
     *        `streamIndex` is MediaInfo's stream order.
     *
     * @return Result<null>
     */
    public function updateTrackTitles(TaskRunFile $taskRunFile, array $streamTitleUpdates): Result
    {
        if (empty($streamTitleUpdates)) {
            return Result::noOp('No track title updates requested.', LogLevel::Debug);
        }

        $tempResult = $this->claimTempFile($taskRunFile, null);
        if ($tempResult->isFailure()) {
            return $tempResult;
        }
        $built = $this->trackTitleCommand($taskRunFile, $streamTitleUpdates);
        if ($built->isFailure()) {
            return $built;
        }
        [$command, $newTitles] = $built->getValue();
        if ($this->isDryRun) {
            return $this->dryRunOfTheCopy($taskRunFile->getRealPath(), 'Dry run: would update the track titles.', static fn(): Result => Result::successWithObject($command));
        }
        $this->logger->verbose(['FFmpeg Track Title Command' => CommandRedactor::redact($command->render())]);

        $execResult = $this->runStreamCopy($command, $taskRunFile->getRealPath(), $newTitles)->log($this->resultHandler, __METHOD__);
        $interrupted = $this->timedOut || $execResult->isNoOp();
        if ($interrupted || (!$this->ignoreErrors && $execResult->isFailure())) {
            if ($interrupted) {
                $this->cleanup();
            }
            return Result::commandFailure('Track title update failed: ' . $execResult->getMessage())->withCause($execResult);
        }
        $unread = $this->unreadSource();
        if ($unread !== null) {
            return $unread;
        }

        $problem = ProducedFile::problem($this->tempFile, 'Track title update output file was not created or is empty.');
        if ($problem !== null) {
            return Result::fileSystemFailure($problem);
        }

        if ($this->finalize) {
            $finalizeResult = $this->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
            if ($finalizeResult->isFailure()) {
                return Result::commandFailure($finalizeResult->getMessage());
            }
        }

        return Result::success('Track title update complete.');
    }

    /**
     * The command that writes the track titles, and each new title by MediaInfo's stream order.
     *
     * @param array<int, array{streamType:string,streamIndex?:int,newTitle:string}> $streamTitleUpdates
     * @return Result<array{CommandLine, array<int, string>}>
     */
    private function trackTitleCommand(TaskRunFile $taskRunFile, array $streamTitleUpdates): Result
    {
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-i', $taskRunFile->getRealPath(), '-c', 'copy', '-map', '0');

        $newTitles = [];
        foreach ($streamTitleUpdates as $update) {
            $streamType = (string) ($update['streamType'] ?? '');
            $newTitle = (string) ($update['newTitle'] ?? '');

            if ($streamType === 'g') {
                // General/container metadata title
                $command = $command->with('-metadata', 'title=' . $newTitle);
                continue;
            }

            $streamIndex = (int) ($update['streamIndex'] ?? -1);

            if (!in_array($streamType, ['v', 'a', 's'], true) || $streamIndex < 0) {
                return Result::invalidMetadataFailure('Invalid stream selector for track title update.');
            }

            $newTitles[$streamIndex] = $newTitle;
            $command = $command->withWhen(!Mp4TrackTitles::concerns($taskRunFile->getRealPath()), '-metadata:s:' . $streamIndex, 'title=' . $newTitle);
        }

        $command = $command
            ->withWhen(!$this->preserveContainer, '-f', 'matroska')
            ->with($this->tempFile);

        return Result::successWithArray([$command, $newTitles]);
    }

    /**
     * Writes the language of some tracks in one stream-copy pass, for the containers
     * mkvpropedit cannot edit. Every other track keeps its language and its title.
     *
     * @param array<int, string> $languages the three-letter code each track takes, such as
     *        `eng`, by MediaInfo's stream order, because an MP4 keeps a language only as three
     *        letters
     * @return Result<null>
     */
    public function updateTrackLanguages(TaskRunFile $taskRunFile, array $languages): Result
    {
        if ($languages === []) {
            return Result::noOp('No track languages to write.', LogLevel::Debug);
        }

        $tempResult = $this->claimTempFile($taskRunFile, null);
        if ($tempResult->isFailure()) {
            return $tempResult;
        }
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-i', $taskRunFile->getRealPath(), '-c', 'copy', '-map', '0');
        foreach ($languages as $streamIndex => $language) {
            $command = $command->with('-metadata:s:' . $streamIndex, 'language=' . $language);
        }
        $command = $command
            ->withWhen(!$this->preserveContainer, '-f', 'matroska')
            ->with($this->tempFile);
        if ($this->isDryRun) {
            return $this->dryRunOfTheCopy($taskRunFile->getRealPath(), 'Dry run: would write the track languages.', static fn(): Result => Result::successWithObject($command));
        }
        $this->logger->verbose(['FFmpeg Track Language Command' => CommandRedactor::redact($command->render())]);

        $execResult = $this->runStreamCopy($command, $taskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
        $interrupted = $this->timedOut || $execResult->isNoOp();
        if ($interrupted || (!$this->ignoreErrors && $execResult->isFailure())) {
            if ($interrupted) {
                $this->cleanup();
            }
            return Result::commandFailure('Track language update failed: ' . $execResult->getMessage())->withCause($execResult);
        }
        $unread = $this->unreadSource();
        if ($unread !== null) {
            return $unread;
        }

        $problem = ProducedFile::problem($this->tempFile, 'Track language update output file was not created or is empty.');
        if ($problem !== null) {
            return Result::fileSystemFailure($problem);
        }

        if ($this->finalize) {
            $finalizeResult = $this->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
            if ($finalizeResult->isFailure()) {
                return Result::commandFailure($finalizeResult->getMessage());
            }
        }

        return Result::success('Track language update complete.');
    }

    /**
     * Apply a track edit to an mp4 file in one stream-copy pass. The edit covers track
     * selection and order, dispositions and metadata. The caller builds the ffmpeg
     * argument tokens (maps, `-disposition:*`, `-metadata:s:*`) as raw argv elements, and
     * this wraps them in the input, output and finalize flow. The container is preserved,
     * so an mp4 goes in and an mp4 comes out.
     *
     * A caller that names its retained streams maps the tracks alone, so the file's cover art
     * is mapped after them. A map names a track by MediaInfo's stream order, and a cover stored
     * before the tracks of an MP4 moves FFmpeg's index of each.
     *
     * @param list<string> $args raw ffmpeg argument tokens between input and output,
     *        one argv element each, not shell-escaped
     * @param list<array{kind:string,default:?bool}> $expectedStreams Retained streams in output order, when default verification is required.
     * @param bool $mapsIndexes Whether the maps name FFmpeg's own stream indexes, covers included.
     * @return Result<null>
     */
    public function applyTrackEdits(TaskRunFile $taskRunFile, array $args, array $expectedStreams = [], bool $mapsIndexes = false): Result
    {
        if ($args === []) {
            return Result::noOp('No track edits requested.', LogLevel::Debug);
        }

        // The command below carries no `-f`, so the muxer is the one the output's own extension
        // names, which ToolOutputFormats states, because the temp name ends in the waiting ending.
        $tempResult = $this->claimTempFile($taskRunFile, null);
        if ($tempResult->isFailure()) {
            return $tempResult;
        }
        if ($this->isDryRun) {
            return $this->dryRunOfTheCopy($taskRunFile->getRealPath(), 'Dry run: would edit the tracks.', fn(array $streams): Result => Result::successWithObject(
                $this->trackEditCommand($taskRunFile, $args, $expectedStreams !== [], $mapsIndexes, FfmpegStreamMap::coverIndexes($streams)),
            ));
        }
        $pictures = $this->trackEditOutputVerifier->attachedPictures($taskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
        if ($pictures->isFailure()) {
            return $pictures;
        }
        $command = $this->trackEditCommand($taskRunFile, $args, $expectedStreams !== [], $mapsIndexes, $pictures->getValue());
        $this->logger->verbose(['FFmpeg Track Edit Command' => CommandRedactor::redact($command->render())]);

        $execResult = $this->runStreamCopy($command, $taskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
        $interrupted = $this->timedOut || $execResult->isNoOp();
        if ($interrupted || (!$this->ignoreErrors && $execResult->isFailure())) {
            if ($interrupted) {
                $this->cleanup();
            }
            return Result::commandFailure('Track edit failed: ' . $execResult->getMessage())->withCause($execResult);
        }
        $unread = $this->unreadSource();
        if ($unread !== null) {
            return $unread;
        }

        $problem = ProducedFile::problem($this->tempFile, 'Track edit output file was not created or is empty.');
        if ($problem !== null) {
            return Result::fileSystemFailure($problem);
        }

        if ($expectedStreams !== []) {
            $verified = $this->trackEditOutputVerifier->verify($this->tempFile, $expectedStreams)->log($this->resultHandler, __METHOD__);
            if ($verified->isFailure()) {
                return $verified;
            }
        }

        if ($this->finalize) {
            $finalizeResult = $this->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
            if ($finalizeResult->isFailure()) {
                return Result::commandFailure($finalizeResult->getMessage());
            }
        }

        return Result::success('Track edit complete.');
    }

    /**
     * The command of a track edit, its maps naming FFmpeg's stream indexes past the cover art, and
     * the cover art mapped after the tracks when the caller names the streams it keeps. A MOV's other
     * tracks, such as the sensors of a phone and a timecode, follow them, because MediaInfo lists them as
     * no video, sound, or text, so no caller names them.
     *
     * @param list<string> $args
     * @param list<int> $pictures the stream indexes of the cover art
     */
    private function trackEditCommand(TaskRunFile $taskRunFile, array $args, bool $namesStreams, bool $mapsIndexes, array $pictures): CommandLine
    {
        $args = $mapsIndexes ? $args : self::mapsPastPictures($args, $pictures);
        foreach ($namesStreams ? $pictures : [] as $index) {
            array_push($args, '-map', '0:' . $index);
        }

        return $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-y', '-i', $taskRunFile->getRealPath(), '-c', 'copy')
            ->withAll($args)
            ->withWhen($namesStreams && $this->tempExtension() === 'mov', '-map', '0:d?')
            ->with('-movflags', '+faststart', '-max_muxing_queue_size', '9999', $this->tempFile);
    }

    /**
     * What a dry run of a stream copy answers: the refusal the copy meets when it writes a MOV that
     * would keep a track whose language QuickTime's table lacks, asked as the real run asks it, or
     * that the run would write the copy. The command is built only for a MOV, from one read of the
     * source's tracks.
     *
     * @param \Closure(list<array<string, mixed>>): Result<CommandLine> $command
     * @return Result<never>
     */
    private function dryRunOfTheCopy(string $inputPath, string $message, \Closure $command): Result
    {
        $checked = $this->streamCopy->checkBeforeTheCopy($inputPath, $this->tempExtension(), $command)->log($this->resultHandler, __METHOD__);
        if ($checked->isFailure()) {
            // The refusal stays the cause, where the batch and the tasks find it as they do in a real
            // run, and a refusal keeps the failure at Info, as it does every failure that wraps it.
            return Result::commandFailure($checked->getMessage())->withCause($checked);
        }

        return Result::dryRunNoOp($message);
    }

    /**
     * The arguments with each `-map` of one track naming FFmpeg's stream index in place of
     * MediaInfo's stream order.
     *
     * @param list<string> $args
     * @param list<int> $pictures the stream indexes of the cover art
     * @return list<string>
     */
    private static function mapsPastPictures(array $args, array $pictures): array
    {
        sort($pictures);
        $mapped = $args;
        foreach ($args as $position => $value) {
            if (($args[$position - 1] ?? '') !== '-map' || preg_match('/^(-?)0:(\d+)$/', $value, $match) !== 1) {
                continue;
            }
            $index = (int) $match[2];
            foreach ($pictures as $picture) {
                $index += $picture <= $index ? 1 : 0;
            }
            $mapped[$position] = $match[1] . '0:' . $index;
        }

        return array_values($mapped);
    }

    /**
     * Re-encodes each 6-channel AAC track whose layout is in $layouts to $codec with 6
     * channels, and copies every other stream.
     *
     * @param array<int, array<string, string>> $audioTracks As built by FixIncompatibleAac:
     *                                                       track_id / format / codec_id /
     *                                                       bitrate / channels / channel_layout.
     * @param string $fallbackBitrate Used when the source track reports no bitrate of its own.
     * @param list<string> $layouts MediaInfo channel layouts to re-encode, compared exactly.
     * @param string $codec The ffmpeg audio encoder.
     * @param int $bitrateKbps Every re-encoded track uses this rate, and 0 matches the source.
     * @return Result<null>
     */
    public function fixAac6ChannelLayout(
        TaskRunFile $taskRunFile,
        array     $audioTracks,
        string    $fallbackBitrate = '384k',
        array     $layouts = [self::AAC_INCOMPATIBLE_LAYOUT],
        string    $codec = 'aac',
        int       $bitrateKbps = 0,
    ): Result {
        $tempResult = $this->claimTempFile($taskRunFile, null);
        if ($tempResult->isFailure()) {
            return $tempResult;
        }
        $this->logger->verbose('Fixing AAC 6-channel layout...');

        if ($this->isDryRun) {
            return Result::dryRunNoOp('Dry run: would fix the AAC 6-channel layout.');
        }

        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-y', '-i', $taskRunFile->getRealPath())
            // The video map is optional, so an audio file such as an .m4a is fixed too.
            ->with('-c', 'copy', '-map', '0:v?');

        // Process audio tracks
        foreach ($audioTracks as $trackId => $track) {
            if (
                isset($track['format'], $track['channels'], $track['channel_layout'])
                && $track['format'] === 'AAC'
                && $track['channels'] === '6'
                && in_array($track['channel_layout'], $layouts, true)
            ) {
                $trackBitrate = $bitrateKbps > 0 ? $bitrateKbps . 'k' : (!empty($track['bitrate']) ? $track['bitrate'] : $fallbackBitrate);
                $command = $command->with(
                    '-map',
                    '0:a:' . $trackId,
                    '-c:a:' . $trackId,
                    $codec,
                    '-b:a:' . $trackId,
                    $trackBitrate,
                    '-ac:a:' . $trackId,
                    '6',
                );
            } else {
                $command = $command->with('-map', '0:a:' . $trackId);
            }
        }

        // No `-f`: the temp name ends in the source's extension, so the output keeps the
        // source's container.
        $command = $command
            // The attachments too, so an MKV keeps the fonts its ASS subtitles draw with.
            ->with('-map', '0:s?', '-map', '0:d?', '-map', '0:t?', '-max_muxing_queue_size', '9999')
            ->withWhen(self::hasMovableIndex($this->tempExtension()), '-movflags', '+faststart')
            ->with($this->tempFile);

        $this->logger->verbose(['FFmpeg Command' => CommandRedactor::redact($command->render())]);

        $execResult = $this->runStreamCopy($command, $taskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
        $interrupted = $this->timedOut || $execResult->isNoOp();
        if ($interrupted || (!$this->ignoreErrors && $execResult->isFailure())) {
            if ($interrupted) {
                $this->cleanup();
            }
            return Result::commandFailure('AAC 6-channel layout fix failed: ' . $execResult->getMessage())->withCause($execResult);
        }
        $unread = $this->unreadSource();
        if ($unread !== null) {
            return $unread;
        }

        $problem = ProducedFile::problem($this->tempFile, 'Output file was not created or is empty.');
        if ($problem !== null) {
            return Result::fileSystemFailure($problem);
        }

        // Finalize only when the caller asked for it.
        if ($this->finalize) {
            $finalizeResult = $this->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
            if ($finalizeResult->isFailure()) {
                return Result::commandFailure($finalizeResult->getMessage());
            }
        }

        return Result::success('AAC 6-channel layout fix is complete.');
    }

    /**
     * Writes the file again with `$added` after its own audio tracks, each encoded from one of
     * them, and every other stream copied as it is, in the file's own container. The output
     * waits at the temp path {@see getTempFile()} names, and the caller installs it with
     * {@see finalize()} once it has checked it.
     *
     * @param int $audioCount how many audio tracks the file holds
     * @param list<AddedAudioTrack> $added
     * @return Result<null>
     */
    public function addAudioTracks(TaskRunFile $taskRunFile, int $audioCount, array $added): Result
    {
        if ($added === []) {
            return Result::noOp('No audio track to add.', LogLevel::Debug);
        }
        $tempResult = $this->claimTempFile($taskRunFile, null);
        if ($tempResult->isFailure()) {
            return $tempResult;
        }
        if ($this->isDryRun) {
            return Result::dryRunNoOp('Dry run: would add the audio tracks.');
        }

        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-y', '-i', $taskRunFile->getRealPath())
            ->withAll(self::addedAudioArguments($audioCount, $added))
            ->withWhen(self::hasMovableIndex($this->tempExtension()), '-movflags', '+faststart')
            ->with($this->tempFile);
        // An MP4 keeps each copied track's title through Mp4StreamCopy, which reads the maps and
        // would give a new track its source's title, so the new tracks' titles are said again after it.
        $prepared = $this->streamCopy->prepare($command, $taskRunFile->getRealPath(), $this->tempExtension())->log($this->resultHandler, __METHOD__);
        if ($prepared->isFailure()) {
            return $prepared;
        }
        $titles = [];
        foreach (array_values($added) as $offset => $track) {
            array_push($titles, '-metadata:s:a:' . ($audioCount + $offset), 'title=' . $track->title);
        }
        $command = FfmpegStreamMap::withOutputOptions($prepared->getValue(), $titles);
        $this->logger->verbose(['FFmpeg Add Audio Command' => CommandRedactor::redact($command->render())]);

        $execResult = $this->runAndFinish($command, $taskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
        $interrupted = $this->timedOut || $execResult->isNoOp();
        if ($interrupted || (!$this->ignoreErrors && $execResult->isFailure())) {
            if ($interrupted) {
                $this->cleanup();
            }
            return Result::commandFailure('Adding the audio tracks failed: ' . $execResult->getMessage())->withCause($execResult);
        }
        $unread = $this->unreadSource();
        if ($unread !== null) {
            return $unread;
        }
        $problem = ProducedFile::problem($this->tempFile, 'Output file was not created or is empty.');
        if ($problem !== null) {
            return Result::fileSystemFailure($problem);
        }

        return Result::success('The audio tracks are added.');
    }

    /**
     * The FFmpeg arguments between the input and the output that copy every stream and add
     * `$added` after the file's own audio tracks. It is pure.
     *
     * FFmpeg copies a source's tags onto a stream made from it, so each new track has the title
     * given here, its source's language, or `und` for a source with none, and none of the
     * statistics mkvmerge wrote for its source, which would give it the source's bit rate and
     * size. Each is said on its own, because a stream metadata map, even one for the new track
     * alone, stops FFmpeg copying the tags of every other stream. It is not a Default track unless
     * it is asked to be, and then no other audio track stays one.
     *
     * @param list<AddedAudioTrack> $added
     * @return list<string>
     */
    public static function addedAudioArguments(int $audioCount, array $added): array
    {
        $arguments = ['-map', '0:v?', '-map', '0:a?'];
        foreach ($added as $track) {
            array_push($arguments, '-map', '0:a:' . $track->sourceAudioIndex);
        }
        // The attachments too, so an MKV keeps the fonts its ASS subtitles draw with.
        array_push($arguments, '-map', '0:s?', '-map', '0:d?', '-map', '0:t?', '-c', 'copy');
        $makesDefault = array_any($added, static fn(AddedAudioTrack $track): bool => $track->isDefault);
        for ($index = 0; $makesDefault && $index < $audioCount; $index++) {
            array_push($arguments, '-disposition:a:' . $index, '-default');
        }
        foreach (array_values($added) as $offset => $track) {
            $output = $audioCount + $offset;
            array_push(
                $arguments,
                '-c:a:' . $output,
                $track->encoder,
                '-b:a:' . $output,
                $track->bitrateKbps . 'k',
                '-ac:a:' . $output,
                (string) $track->channels,
            );
            if ($track->filter !== '') {
                array_push($arguments, '-filter:a:' . $output, $track->filter);
            }
            if ($track->sampleRate > 0) {
                array_push($arguments, '-ar:a:' . $output, (string) $track->sampleRate);
            }
            array_push(
                $arguments,
                '-metadata:s:a:' . $output,
                'language=' . ($track->language === '' ? 'und' : $track->language),
                '-metadata:s:a:' . $output,
                'title=' . $track->title,
            );
            foreach (self::MKVMERGE_STATISTICS_TAGS as $tag) {
                array_push($arguments, '-metadata:s:a:' . $output, $tag . '=');
            }
            array_push($arguments, '-disposition:a:' . $output, $track->isDefault ? 'default' : '0');
        }
        array_push($arguments, '-max_muxing_queue_size', '9999');

        return $arguments;
    }

    /** @return Result<string> */

    #[\Override]
    public function finalize(TaskRunFile $taskRunFile): Result
    {
        $forcedExtension = $this->installExtension($taskRunFile);

        // Trash the original, install the transcoded output, rename sidecars and record
        // the transition on the item. All of it goes through the single install choke
        // point, so the reconciler can follow the rename.
        $installResult = $this->fileInstaller->installNewVersion($taskRunFile, $this->tempFile, $forcedExtension)
            ->log($this->resultHandler, __METHOD__);
        if ($installResult->isFailure()) {
            return Result::fileSystemFailure($installResult->getMessage());
        }
        $installedPath = $installResult->getValue()->installedPath;

        $this->logger->verbose('FFmpeg processing is complete.');
        $this->logger->echo('');

        return Result::successWithString($installedPath);
    }

    #[\Override]
    public function cleanup(): void
    {
        if (!isset($this->tempFile)) {
            return;
        }

        // The row goes with the file: what is left in the registry is exactly the set of
        // temp files whose owner never came back, which is what the sweeper acts on.
        if (ProducedFile::delete($this->tempFile)->log($this->resultHandler, __METHOD__)->isSuccess()) {
            $this->outputTempPaths->release($this->tempFile);
        }
    }

    /**
     * Checks whether the video is truncated by decoding from $secondsFromEnd before the
     * claimed end. Returns true when FFmpeg ran and wrote no frame from there.
     *
     * The frame alone decides, because FFmpeg complains about complete files too: a complete
     * TS prints decoder lines on the probe. A run that FFmpeg did not finish on its own terms
     * is a failed check rather than a verdict.
     *
     * The probe frame goes to the app's own scratch directory under a name nothing else
     * holds, and a finally removes it on every exit. `tempnam()` is the wrong source for
     * this path, because it creates the file it names, so `tempnam(...) . '.jpg'` leaves the
     * unsuffixed original behind on every call. The `.jpg` is load-bearing in the other
     * direction: the command carries no `-f`, so ffmpeg reads the muxer off the filename.
     *
     * A frame this check writes is the app's own scratch rather than media, which is what
     * puts it under {@see TempPathProvider} instead of beside the file, and it is also what
     * lets {@see \App\Tasks\Housekeeping\TempDirectorySweeper} reach a stray one.
     *
     * @param TaskRunFile $taskRunFile
     * @return Result<bool>
     */
    public function isTruncated(TaskRunFile $taskRunFile, float $secondsFromEnd = 5.0): Result
    {
        // Suppressed and caught for the reason CommandRunner gives: the scratch directory
        // failing is reported as a Result, and mkdir() announcing the same fault as a PHP
        // diagnostic kills a CLI worker outright.
        try {
            $tempDir = @$this->tempPaths->getProcessTempDir();
        } catch (\Throwable $error) {
            return Result::fileSystemFailure(
                'Truncation check has nowhere to write its probe frame: ' . $error->getMessage(),
            );
        }

        $tmpImage = $tempDir . '/vid-trunc-' . bin2hex(random_bytes(8)) . '.jpg';

        try {
            $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
                ->with('-v', 'error', '-sseof', '-' . self::seconds(max(0.1, $secondsFromEnd)), '-i', $taskRunFile->getRealPath())
                ->with('-frames:v', '1', '-y', $tmpImage);

            $this->logger->verbose(['Truncation check command' => CommandRedactor::redact($command->render())]);

            $execResult = $this->execCommand->run($command)->log($this->resultHandler, __METHOD__);

            if ($this->execCommand->timedOut() || $execResult->isNoOp()) {
                return Result::commandFailure('The truncation check did not finish: ' . $execResult->getMessage())->withCause($execResult);
            }
            if (!$this->execCommand->programRan()) {
                return Result::commandFailure('FFmpeg could not run the truncation check: ' . $execResult->getMessage())->withCause($execResult);
            }

            // CommandRunner merges stderr into its output, so these are FFmpeg's own lines.
            $logContent = $this->execCommand->output();
            if (trim($logContent) !== '') {
                $this->logger->debug("Truncation check log:\n" . $logContent);
            }

            $truncated = 'The file is likely truncated: no probe frame was extracted near the claimed end.';
            $problem = ProducedFile::problem($tmpImage, $truncated);
            if ($problem !== null) {
                return $problem === $truncated
                    ? Result::successWithBool(true, $truncated, LogLevel::Warning)
                    : Result::fileSystemFailure($problem);
            }

            return Result::successWithBool(
                false,
                'Truncation check passed (frame extracted near end)',
                LogLevel::Debug,
            );
        } finally {
            if (file_exists(WindowsLongPath::forPhp($tmpImage))) {
                @unlink(WindowsLongPath::forPhp($tmpImage));
            }
        }
    }

    /**
     * Cuts every stream at `$trimDuration` seconds with a stream copy, which drops each audio
     * packet and subtitle cue that starts after it. The output is planned and installed as a
     * new version of `$taskRunFile`. `$inputPath` reads an earlier staged rewrite of it instead,
     * such as Repair Duration Mismatch's trimmed subtitles. The trim is a repair, so it keeps what
     * could be read, and the value says what is missing as {@see remux()} does.
     *
     * @return Result<string>
     */
    public function trimToVideoDuration(TaskRunFile $taskRunFile, float $trimDuration, ?string $tempFile, ?string $inputPath = null): Result
    {
        $inputPath ??= $taskRunFile->getRealPath();
        if ($tempFile === null) {
            $claimed = $this->claimTempFile($taskRunFile, null);
            if ($claimed->isFailure()) {
                return $claimed;
            }
        } else {
            $planned = $this->fileInstaller->planNewVersionPath($taskRunFile, $this->installExtension($taskRunFile))
                ->log($this->resultHandler, __METHOD__);
            if ($planned->isFailure()) {
                return $planned;
            }

            $this->tempFile = $tempFile;
        }
        $this->logger->verbose('Trimming to video duration...');

        if ($this->isDryRun) {
            return Result::dryRunNoOp('Dry run: would trim to the video duration.');
        }

        // No `-f`: ffmpeg reads the muxer off the temp name, so the trim keeps the source's
        // container when the caller's temp name carries the source's extension.
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-i', $inputPath)
            ->with('-c', 'copy', '-map', '0', '-t', (string) $trimDuration)
            ->withWhen(self::hasMovableIndex($this->tempExtension()), '-movflags', '+faststart')
            ->with($this->tempFile);

        $this->logger->verbose(['FFmpeg Trim Command' => CommandRedactor::redact($command->render())]);


        $execResult = $this->runStreamCopy($command, $inputPath, original: $taskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
        $interrupted = $this->timedOut || $execResult->isNoOp();
        if ($interrupted || (!$this->ignoreErrors && $execResult->isFailure())) {
            if ($interrupted) {
                $this->cleanup();
            }
            return Result::commandFailure('Trimming failed: ' . $execResult->getMessage())->withCause($execResult);
        }
        $unread = $this->unreadSource();

        $problem = ProducedFile::problem($this->tempFile, 'Trimmed temporary file was not created or is empty.');
        if ($problem !== null) {
            return Result::fileSystemFailure($problem);
        }

        if ($this->finalize) {
            $finalizeResult = $this->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
            if ($finalizeResult->isFailure()) {
                return Result::commandFailure($finalizeResult->getMessage());
            }
        }
        return Result::successWithString($unread?->getMessage() ?? '', 'Trimming complete.');
    }

    public function getTempFile(): string
    {
        return $this->tempFile;
    }

    /**
     * Copies media streams, with an MP4's chapters written again and its track titles kept.
     *
     * @param array<int, string> $newTitles titles that replace the input's own, by MediaInfo's stream order
     * @param ?string $original the file the run works on, when the input is another
     * @return Result<null>
     */
    private function runStreamCopy(CommandLine $command, string $inputPath, array $newTitles = [], ?string $original = null): Result
    {
        $prepared = $this->streamCopy->prepare($command, $inputPath, $this->tempExtension(), $newTitles)
            ->log($this->resultHandler, __METHOD__);
        if ($prepared->isFailure()) {
            return $prepared;
        }
        $command = $prepared->getValue();
        $this->logger->debug(CommandRedactor::redact($command->render()), LogCategory::forClass(self::class));

        return $this->runAndFinish($command, $inputPath, $original);
    }

    /**
     * Runs a prepared copy, and then puts into a MOV what FFmpeg left out of it. What the run says of
     * itself is kept first, because the finish runs programs of its own.
     *
     * @return Result<null>
     */
    private function runAndFinish(CommandLine $command, string $inputPath, ?string $original = null): Result
    {
        $run = $this->execCommand->run($command);
        $this->timedOut = $this->execCommand->timedOut();
        $this->unread = UnreadInput::failure($this->execCommand->output());
        if ($this->timedOut || $run->isNoOp() || ($run->isFailure() && !$this->ignoreErrors)) {
            return $run;
        }
        $finished = $this->streamCopy->finish($command, $inputPath, $this->tempFile, $this->tempExtension(), original: $original)->log($this->resultHandler, __METHOD__);

        return $finished->isFailure() ? Result::commandFailure($finished->getMessage())->withCause($finished) : $run;
    }

    /**
     * The failure of the last copy when it did not read its source to the end, or null.
     *
     * @return Result<never>|null
     */
    private function unreadSource(): ?Result
    {
        return $this->ignoreErrors ? null : $this->unread;
    }

    /** The container extension used by both name preflight and installation. */
    private function installExtension(TaskRunFile $taskRunFile): ?string
    {
        $forcedExtension = null;
        if (!$this->preserveContainer && $taskRunFile->getExtension() !== 'mkv') {
            $forcedExtension = 'mkv';
        }
        if ($this->forcedOutputContainer !== null && $taskRunFile->getExtension() !== $this->forcedOutputContainer) {
            $forcedExtension = $this->forcedOutputContainer;
        }

        return $forcedExtension;
    }

    private function resolveTargetContainer(): ?string
    {
        if ($this->forcedOutputContainer !== null) {
            return $this->forcedOutputContainer;
        }

        if ($this->preserveContainer) {
            return null;
        }

        return 'mkv';
    }

    /**
     * Take an output temp path for this run and remember it, or fail before any encoding
     * starts.
     *
     * The provider checks that the chosen root can hold the output before ffmpeg is
     * launched, so a volume that is too small costs a second rather than an hour of
     * encoding followed by a write error.
     *
     * `$targetContainer` null keeps the source's extension, which several commands below
     * depend on: they pass no `-f`, so ffmpeg reads the muxer off the output filename.
     *
     * @return Result<null>
     */
    private function claimTempFile(TaskRunFile $taskRunFile, ?string $targetContainer): Result
    {
        $planned = $this->fileInstaller->planNewVersionPath($taskRunFile, $this->installExtension($taskRunFile))
            ->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            return $planned;
        }

        $pathResult = $this->outputTempPaths
            ->forSource($taskRunFile->getRealPath(), $targetContainer)
            ->log($this->resultHandler, __METHOD__);
        if ($pathResult->isFailure()) {
            return Result::fileSystemFailure($pathResult->getMessage());
        }

        $this->tempFile = $pathResult->getValue();

        return Result::success('Output temp path claimed.', LogLevel::Debug);
    }

    private function resolveFfmpegMuxer(string $container): string
    {
        return match ($container) {
            'mkv' => 'matroska',
            'm4v' => 'mp4',
            default => $container,
        };
    }

    /** @return Result<CommandLine> */

    private function buildRemuxCommand(TaskRunFile $taskRunFile, ?string $targetContainer): Result
    {
        $outputContainer = $this->resolveOutputContainerForCommand($targetContainer);

        if ($targetContainer === 'mp4') {
            $this->logger->debug('Using MP4 remux planning path.', LogCategory::forClass(self::class));
            return $this->buildMp4RemuxCommand($taskRunFile);
        }

        $this->logger->debug('Using generic remux planning path.', LogCategory::forClass(self::class));
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-i', $taskRunFile->getRealPath())
            ->with('-map', '0', '-map_metadata', '0', '-map_chapters', '0', '-c', 'copy')
            ->withWhen($targetContainer !== null, '-f', $this->resolveFfmpegMuxer((string) $targetContainer))
            ->withWhen(self::hasMovableIndex($outputContainer), '-movflags', '+faststart')
            ->with($this->tempFile);

        return Result::successWithObject($command);
    }

    /** @return Result<CommandLine> */

    private function buildMp4RemuxCommand(TaskRunFile $taskRunFile): Result
    {
        $mediainfoResult = $this->loadMediaInfoForCommandPlanning($taskRunFile->getRealPath())
            ->log($this->resultHandler, __METHOD__);
        if ($mediainfoResult->isFailure()) {
            return Result::invalidMetadataFailure('Failed to load MediaInfo for MP4 remux planning: ' . $mediainfoResult->getMessage())->withCause($mediainfoResult);
        }

        /** @var array{media: array{track: array<int, array<string, mixed>>}} $mediaInfoData */
        $mediaInfoData = $mediainfoResult->getValue();
        $plan = $this->subtitleContainerAnalyzer->planMp4SubtitleMapping($mediaInfoData);

        if (!empty($plan['skipped']) && $this->dropIncompatibleSubtitles) {
            $this->logger->verbose(
                'Dropping subtitle streams MP4 cannot hold: ' . implode('; ', array_values($plan['skipped'])),
                LogCategory::forClass(self::class),
            );
        } elseif (!empty($plan['skipped'])) {
            $details = implode('; ', array_values($plan['skipped']));
            return Result::invalidMetadataFailure(
                'MP4 remux aborted: one or more subtitle streams are not MP4-compatible. '
                . 'Convert or remove these subtitle streams first. Details: ' . $details,
            );
        }

        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-i', $taskRunFile->getRealPath())
            ->with('-map', '0:v?', '-map', '0:a?', '-map', '0:d?')
            ->with('-map_metadata', '0', '-map_chapters', '0')
            ->with('-c:v', 'copy', '-c:a', 'copy');

        foreach ($plan['includeIndexes'] as $subtitleIndex) {
            $command = $command->with('-map', '0:s:' . $subtitleIndex);
        }

        $command = $command
            // MP4 subtitle tracks are encoded as mov_text.
            ->withWhen(!empty($plan['includeIndexes']), '-c:s', 'mov_text')
            ->with('-movflags', '+faststart', '-max_muxing_queue_size', '9999', '-f', 'mp4', $this->tempFile);

        return Result::successWithObject($command);
    }

    /** @return Result<array<mixed>> */

    private function loadMediaInfoForCommandPlanning(string $filePath): Result
    {
        $refusal = MediaFileReferences::reasonOn(HostPlatform::current(), $filePath);
        if ($refusal !== null) {
            return Result::invalidMetadataFailure('MediaInfo is not run on the file. ' . $refusal)->withCategory(LogCategory::forClass(self::class));
        }
        $command = $this->toolPaths->commandLine(ExternalTool::MediaInfo)
            ->with('--Output=JSON', $filePath);

        $execResult = $this->execCommand->run(
            $command,
            timeoutSeconds: SettingsRegistry::TOOL_IDENTIFY_TIMEOUT_SECONDS,
            maxOutputBytes: SettingsRegistry::MEDIAINFO_OUTPUT_MAX_BYTES,
        )->log($this->resultHandler, __METHOD__);
        if ($execResult->isFailure()) {
            return Result::invalidMetadataFailure('Unable to load MediaInfo JSON for remux planning: ' . $execResult->getMessage())->withCause($execResult);
        }

        $jsonData = Json::decodeValue($this->execCommand->output(), $jsonError, true, 512, JSON_BIGINT_AS_STRING);
        if ($jsonError !== null) {
            return Result::invalidJsonFailure($jsonError);
        }

        if (!is_array($jsonData) || !isset($jsonData['media']) || !is_array($jsonData['media'])) {
            return Result::invalidMetadataFailure('MediaInfo output missing media section for remux planning: ' . LogText::path($filePath));
        }

        return Result::successWithArray($jsonData);
    }

    private function resolveOutputContainerForCommand(?string $targetContainer): string
    {
        if ($targetContainer !== null) {
            return strtolower($targetContainer);
        }

        return strtolower((string) FileExtension::of($this->tempFile));
    }

    private function tempExtension(): string
    {
        return strtolower((string) FileExtension::of($this->tempFile));
    }

    /** Whether a file of this kind has one index that FFmpeg can put at its start, which a player needs to stream it. */
    private static function hasMovableIndex(string $container): bool
    {
        return in_array(strtolower($container), VideoContainers::MP4_FAMILY, true);
    }
}
