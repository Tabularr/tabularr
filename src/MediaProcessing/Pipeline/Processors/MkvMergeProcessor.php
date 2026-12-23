<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Processors;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\ProducedFile;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Conversion\Mp4VideoEnd;
use App\MediaProcessing\Pipeline\Contracts\RemuxProcessorInterface;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\MkvSourceTracks;
use App\MediaProcessing\Pipeline\Services\UnreadSource;

class MkvMergeProcessor implements RemuxProcessorInterface
{
    private string $tempFile;
    private bool $isDryRun = false;
    private bool $ignoreErrors = false;
    private bool $finalize = true;

    /**
     * Pre-input mkvmerge argument tokens: keep-lists such as `--audio-tracks 0,2` and
     * per-track flags such as `--default-track-flag 1:0` and `--track-name 1:English`.
     * One argv element each, raw, with no shell escaping. An empty list is a plain remux.
     *
     * @var list<string>
     */
    private array $trackEditPreInputArgs = [];

    /**
     * Track selectors for `--track-order`, such as `0:1` and `0:0`, in the desired output
     * order. An empty list keeps the source order.
     *
     * @var list<string>
     */
    private array $trackEditOrder = [];

    /** @var list<string>|null */
    private ?array $subtitleFiles = null;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ResultHandler   $resultHandler,
        private readonly FileInstaller   $fileInstaller,
        private readonly OutputTempPathProvider $outputTempPaths,
        private readonly CommandRunner     $execCommand,
        private readonly ToolPathResolver $toolPaths,
        private readonly MkvSourceTracks $sourceTracks,
        private readonly UnreadSource $unreadSource,
        private readonly Mp4VideoEnd $videoEnd,
    ) {}

    // Public setters for the arguments.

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

    /**
     * Configure a track-editing remux from the keep-list and per-track flag argument
     * tokens, which are placed before the input file, and the desired `--track-order`.
     * Tokens are raw, one argv element each, and not shell-escaped. They are handed to
     * `proc_open()` as an argument vector, where a quote is a character in the value rather
     * than syntax around it, so a pre-escaped `--track-name` would set the track's name to
     * `'0:English'` with the quotes included. Empty arrays, the default, make remux() a
     * plain copy-through remux.
     *
     * @param list<string> $preInputArgs
     * @param list<string> $trackOrder
     */
    public function setTrackEditArgs(array $preInputArgs, array $trackOrder): void
    {
        $this->trackEditPreInputArgs = $preInputArgs;
        $this->trackEditOrder = $trackOrder;
    }

    /**
     * Sets the subtitle files of one track each that the next remux adds after the source's tracks.
     * They are the tracks of a DVD's VOB file, so the source is then read alone, where mkvmerge would
     * otherwise join the VOB files numbered after it, such as `VTS_01_2.VOB` after `VTS_01_1.VOB`,
     * whose subtitles these files do not hold. An empty list is a VOB file of a DVD that holds no
     * subtitle, and null, the default, any other source. No file is a default track, because a DVD
     * shows a subtitle only once a person turns it on.
     *
     * @param list<string>|null $files
     */
    public function setSubtitleFiles(?array $files): void
    {
        $this->subtitleFiles = $files;
    }

    /** @return Result<string> */
    #[\Override]
    public function remux(TaskRunFile $taskRunFile, bool $isRepair = false): Result
    {
        $planned = $this->fileInstaller->planNewVersionPath($taskRunFile, $taskRunFile->getExtension() !== 'mkv' ? 'mkv' : null)
            ->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            return $planned;
        }

        // mkvmerge writes only Matroska, so the output's container is 'mkv' whatever the
        // source was.
        $pathResult = $this->outputTempPaths
            ->forSource($taskRunFile->getRealPath(), 'mkv')
            ->log($this->resultHandler, __METHOD__);
        if ($pathResult->isFailure()) {
            return Result::fileSystemFailure($pathResult->getMessage());
        }
        $this->tempFile = $pathResult->getValue();
        $this->logger->debug('remux: ' . LogText::name($taskRunFile->getBaseName()) . ' (dryRun=' . ($this->isDryRun ? 'yes' : 'no') . ')', LogCategory::forClass(self::class));
        if ($this->isDryRun) {
            return Result::dryRunNoOp('Dry run: would remux the file.');
        }

        // An MKV is copied with every property of its tracks, and its edits name their own.
        $sourceOptions = [];
        if ($taskRunFile->getExtension() !== 'mkv') {
            $read = $this->sourceTracks->options($taskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return Result::commandFailure('Remuxing failed: ' . $read->getMessage())->withCause($read);
            }
            $sourceOptions = $read->getValue();
        }

        $this->logger->verbose('Remuxing...');

        $command = $this->toolPaths->commandLine(ExternalTool::MkvMerge)
            ->with('-o', $this->tempFile)
            ->withAll($sourceOptions)
            ->withAll($this->trackEditPreInputArgs)
            ->with(($this->subtitleFiles === null ? '' : '=') . $taskRunFile->getRealPath())
            ->withAll(array_merge(...array_map(static fn(string $file): array => ['--default-track-flag', '0:no', $file], $this->subtitleFiles ?? [])))
            ->withWhen($this->trackEditOrder !== [], '--track-order', implode(',', $this->trackEditOrder));

        $execResult = $this->execCommand->run($command)->log($this->resultHandler, __METHOD__);
        $interrupted = $this->execCommand->timedOut() || $execResult->isNoOp();
        if ($interrupted || (!$this->ignoreErrors && $execResult->isFailure())) {
            if ($interrupted) {
                $this->cleanup();
            }
            return Result::commandFailure('Remuxing failed: ' . $execResult->getMessage())->withCause($execResult);
        }
        $toolOutput = $this->execCommand->output();
        $problem = ProducedFile::problem($this->tempFile, 'Temporary file was not created or is empty.');
        if ($problem !== null) {
            return Result::commandFailure($problem);
        }
        $unread = $this->ignoreErrors ? null : $this->unreadSource->failure($toolOutput, [$taskRunFile->getRealPath()], $this->tempFile);
        if ($unread !== null && !$isRepair) {
            return $unread;
        }
        if (!$this->ignoreErrors && $unread === null) {
            $kept = $this->videoEnd->kept($taskRunFile->getRealPath(), $this->tempFile, $this->trackEditOrder)->log($this->resultHandler, __METHOD__);
            if ($kept->isFailure()) {
                if (WorkStops::in($kept) !== null) {
                    $this->cleanup();
                }

                return $kept;
            }
            $this->tempFile = $kept->getValue();
        }
        if ($this->finalize) {
            $finalizeResult = $this->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
            if ($finalizeResult->isFailure()) {
                return Result::commandFailure('Remux finalize failed: ' . $finalizeResult->getMessage());
            }
        }
        $this->logger->debug('remux: completed successfully', LogCategory::forClass(self::class));
        return Result::successWithString($unread?->getMessage() ?? '', 'Remuxing is complete.', LogLevel::Verbose);
    }

    public function getTempFile(): string
    {
        return $this->tempFile;
    }

    /** @return Result<string> */

    #[\Override]
    public function finalize(TaskRunFile $taskRunFile): Result
    {
        // No recomputed fallback. The temp name carries a random suffix, so there is no
        // second way to arrive at it. Finalizing without a remux having claimed a path is a
        // caller bug, and a fallback there installs a file that was never written.
        if (!isset($this->tempFile) || $this->tempFile === '') {
            return Result::logicFailure(
                'finalize() was called before remux() claimed an output path for '
                . LogText::path($taskRunFile->getRealPath()) . '.',
            )->withCategory(LogCategory::forClass(self::class));
        }
        $tempFile = $this->tempFile;

        // A non-mkv source is remuxed into an .mkv container, so the installed file
        // takes the .mkv extension.
        $forcedExtension = $taskRunFile->getExtension() !== 'mkv' ? 'mkv' : null;

        // Trash the original, install the remuxed output, rename sidecars and record the
        // transition on the item. All of it goes through the single install choke point.
        $installResult = $this->fileInstaller->installNewVersion($taskRunFile, $tempFile, $forcedExtension)
            ->log($this->resultHandler, __METHOD__);
        if ($installResult->isFailure()) {
            return Result::fileSystemFailure($installResult->getMessage());
        }
        $installedPath = $installResult->getValue()->installedPath;

        $this->logger->verbose('Remuxing is complete.');

        return Result::successWithString($installedPath);
    }

    #[\Override]
    public function cleanup(): void
    {
        if (!isset($this->tempFile) || $this->tempFile === '') {
            return;
        }

        // The row goes with the file, so what remains in the registry is exactly the set
        // of temp files whose owner never came back.
        if (ProducedFile::delete($this->tempFile)->log($this->resultHandler, __METHOD__)->isSuccess()) {
            $this->outputTempPaths->release($this->tempFile);
        }
    }
}
