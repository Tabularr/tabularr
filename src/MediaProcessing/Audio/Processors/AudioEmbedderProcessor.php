<?php

declare(strict_types=1);

namespace App\MediaProcessing\Audio\Processors;

use App\Config\Config;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRedactor;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Audio\Models\AudioTrack;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\ProvidesCommonServices;
use App\MediaProcessing\Pipeline\Services\UnreadSource;

class AudioEmbedderProcessor
{
    use ProvidesCommonServices;

    public function __construct(
        Config           $config,
        LoggerInterface  $logger,
        private readonly ResultHandler    $resultHandler,
        private readonly AudioTempFileRegistry      $audioHelper,
        private readonly OutputTempPathProvider $outputTempPaths,
        private readonly CommandRunner      $execCommand,
        private readonly ToolPathResolver $toolPaths,
        private readonly UnreadSource $unreadSource,
    ) {
        $this->initCommonServices($config, $logger);
    }

    /**
     * Embed all audio tracks into the MKV file, every track at its place in the source.
     *
     * @param AudioTrack[] $tracks every audio track of the source
     * @param list<int> $sourceTrackIds every track id of the source, in its order
     * @param string|null $matroskaPath the file to read in place of the item, which holds what the
     *                                  item's own container does not give mkvmerge
     * @return Result<string> The temp file the embedded output was written to.
     */
    public function embed(TaskRunFile $taskRunFile, array $tracks, array $sourceTrackIds, ?string $matroskaPath = null): Result
    {
        if (empty($tracks)) {
            return Result::invalidArgumentFailure('Audio tracks not found.', LogLevel::Error);
        }

        $this->logger->echo('');
        $this->logger->verbose('Embedding all audio tracks...');
        // mkvmerge writes Matroska whatever the source was, and the output holds the video and
        // every track added to it, so the free space check sizes it by all of them.
        $sizedBy = [$taskRunFile->getRealPath()];
        foreach ($tracks as $track) {
            $sizedBy[] = $track->getAudioFile()->getRealPath();
        }
        $tempResult = $this->outputTempPaths
            ->forSource($taskRunFile->getRealPath(), 'mkv', $sizedBy)
            ->log($this->resultHandler, __METHOD__);
        if ($tempResult->isFailure()) {
            return Result::fileSystemFailure($tempResult->getMessage());
        }
        $tempFile = $tempResult->getValue();
        $command = $this->toolPaths->commandLine(ExternalTool::MkvMerge)
            ->with('-o', $tempFile, '-A', $matroskaPath ?? $taskRunFile->getRealPath());

        foreach ($tracks as $track) {
            $audioFilePath = $track->getAudioFile()->getRealPath();
            if (!file_exists(WindowsLongPath::forPhp($audioFilePath))) {
                $this->discard($tempFile);
                $this->audioHelper->deleteTempFiles($taskRunFile, $tracks);
                return Result::fileNotFoundFailure('Audio file does not exist: ' . LogText::path($audioFilePath));
            }

            $command = $command->withAll($this->buildEmbeddingTrackOptions($track))->with($audioFilePath);
            $this->logger->verbose(['Embedding track ID #' . $track->getId() . ': ' . $audioFilePath . ($track->getAudioFile()->isModified() ? ' (modified)' : ' (unmodified)')]);
        }

        $command = $command->with('--track-order', self::trackOrder(array_values($tracks), $sourceTrackIds));

        $this->logger->verbose(['Executing mkvmerge command: ' . CommandRedactor::redact($command->render())]);
        $execResult = $this->execCommand->run($command)->log($this->resultHandler, __METHOD__);
        $execResult = $execResult->isFailureOrNoOp() ? $execResult : $this->unreadSource->failure($this->execCommand->output(), [$matroskaPath ?? $taskRunFile->getRealPath()], $tempFile) ?? $execResult;
        if ($execResult->isFailureOrNoOp()) {
            $this->discard($tempFile);
            $this->audioHelper->deleteTempFiles($taskRunFile, $tracks);
            return Result::commandFailure('Embedding failed: ' . $execResult->getMessage())->withCause($execResult);
        }
        if (!file_exists(WindowsLongPath::forPhp($tempFile))) {
            $this->discard($tempFile);
            $this->audioHelper->deleteTempFiles($taskRunFile, $tracks);
            return Result::fileSystemFailure('Embedding failed: mkvmerge wrote no output file.');
        }

        return Result::successWithString($tempFile, 'Audio tracks embedded.');
    }

    /** Deletes what a failed run wrote and drops its ledger row. */
    private function discard(string $tempFile): void
    {
        if (is_file(WindowsLongPath::forPhp($tempFile)) && !@unlink(WindowsLongPath::forPhp($tempFile))) {
            $this->logger->warning('Could not remove a temporary file: ' . LogText::path($tempFile));
        }
        $this->outputTempPaths->release($tempFile);
    }

    /**
     * The `--track-order` value that puts each track back at its place in the source.
     *
     * The source is file 0 with its audio stripped, and the n-th audio track is file n,
     * so a source audio id maps to `n:0` and every other id stays `0:id`. Without it
     * mkvmerge writes the source's video and subtitles first and the audio after them.
     *
     * @param list<AudioTrack> $tracks
     * @param list<int> $sourceTrackIds
     */
    private static function trackOrder(array $tracks, array $sourceTrackIds): string
    {
        $audioFiles = [];
        foreach ($tracks as $position => $track) {
            $audioFiles[$track->getId()] = $position + 1;
        }
        $order = [];
        foreach ($sourceTrackIds as $id) {
            $order[] = isset($audioFiles[$id]) ? $audioFiles[$id] . ':0' : '0:' . $id;
        }
        return implode(',', $order);
    }

    /**
     * Build the argv fragment for embedding an audio track.
     *
     * The language and title come from the source file's own track metadata and are as
     * arbitrary as a filename. One has carried `$(…)`, and they can carry `%`, `!` and
     * quotes. As argv elements handed straight to `proc_open()` none of that is syntax:
     * there is no shell to interpret it and no quoting to get right. A hand-written `"0:…"`
     * pair breaks on a quote in the title and turns a `$(…)` into a subshell, and
     * `escapeshellarg()` over the whole `0:value` token mangles `%` and `!` on Windows.
     *
     * @param AudioTrack $track
     * @return list<string>
     */
    private function buildEmbeddingTrackOptions(AudioTrack $track): array
    {
        // Every flag the source track had is written back, so a commentary or an audio
        // description keeps its role.
        $options = ['--default-track-flag', $track->isDefault() ? '0:1' : '0:0'];
        $options[] = '--forced-display-flag';
        $options[] = $track->isForced() ? '0:1' : '0:0';
        $options[] = '--track-enabled-flag';
        $options[] = $track->isEnabled() ? '0:1' : '0:0';
        $options[] = '--commentary-flag';
        $options[] = $track->isCommentary() ? '0:1' : '0:0';
        $options[] = '--hearing-impaired-flag';
        $options[] = $track->isHearingImpaired() ? '0:1' : '0:0';
        $options[] = '--visual-impaired-flag';
        $options[] = $track->isVisualImpaired() ? '0:1' : '0:0';
        $options[] = '--text-descriptions-flag';
        $options[] = $track->hasTextDescriptions() ? '0:1' : '0:0';
        // A track that does not say whether it is original must not become a dub, which a 0 says.
        if ($track->isOriginal() !== null) {
            $options[] = '--original-flag';
            $options[] = $track->isOriginal() ? '0:1' : '0:0';
        }

        if ($track->getLanguage() !== '') {
            $options[] = '--language';
            $options[] = '0:' . $track->getLanguage();
        }
        if ($track->getTitle() !== '') {
            $options[] = '--track-name';
            $options[] = '0:' . $track->getTitle();
        }
        // The extracted file starts at 0, so a delay that is not fixed is given back.
        $keptMilliseconds = (int) round($track->getKeptDelay() * 1000);
        if ($keptMilliseconds > 0) {
            $options[] = '--sync';
            $options[] = '0:' . $keptMilliseconds;
        }

        return $options;
    }


}
