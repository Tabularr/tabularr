<?php

declare(strict_types=1);

namespace App\Tasks\User\Metadata;

use App\Config\Config;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\ProducedFile;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\MusicTags\MusicTagContents;
use App\MediaProcessing\MusicTags\MusicTagEdit;
use App\MediaProcessing\MusicTags\MusicTagFiles;
use App\MediaProcessing\MusicTags\MusicTagFormat;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;

/**
 * What the tasks that change the tags of music files share: telling a music file Tabularr can write
 * tags in from any other file, reading its tags, and writing a copy with its tags changed that takes
 * the file's place.
 *
 * The copy is written beside the file in the output temp folder, read back, and installed through
 * {@see FileInstaller::installNewVersion()}, which moves the original to the trash, keeps the other
 * names of a hard-linked file on the original's bytes, and holds the copy in Staged Files when the
 * run's Finished Output says so. The audio is copied byte for byte, so only the tags differ.
 */
abstract class AbstractMusicTagTask extends AbstractBatchProcessor
{
    #[SkipReason(when: 'The file is not FLAC, Ogg, Opus, Speex, MP3 or other MPEG audio, MP4, WavPack, Monkey\'s Audio, Musepack, TAK, OptimFROG, WAV, AIFF, or WMA, as its first bytes say.')]
    protected const string NOT_MUSIC = 'The file is not in a music format Tabularr can write tags in';

    #[SkipReason(when: 'The file is a DSF file, whose tags Tabularr cannot write yet.')]
    protected const string FORMAT_NOT_WRITTEN = 'Tabularr cannot write tags in {format} files';

    /** The output temp path of the file being written, which the cleanup removes if it is still there. */
    private ?string $tempFile = null;

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        protected readonly MusicTagFiles $musicTags,
        private readonly OutputTempPathProvider $outputTempPaths,
        private readonly FileInstaller $fileInstaller,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * The file's format and tags, a skip for a file that is not music Tabularr writes tags in, or a
     * failure when its tags cannot be read.
     *
     * @return Result<array{format: MusicTagFormat, contents: MusicTagContents}>|TaskSkip
     */
    protected function musicTagsOf(TaskRunFile $taskRunFile): Result|TaskSkip
    {
        $path = $taskRunFile->getEffectivePath();
        $detected = $this->musicTags->formatOf($path)->log($this->resultHandler, __METHOD__);
        if ($detected->isFailure()) {
            return Result::fileSystemFailure('Could not open the file')->withCause($detected);
        }
        $format = $detected->getValue();
        if ($format === null) {
            return TaskSkip::of(self::NOT_MUSIC);
        }
        if (!$format->writable()) {
            return TaskSkip::of(self::FORMAT_NOT_WRITTEN, format: $format->label());
        }
        $read = $this->musicTags->read($path, $format)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::parsingFailure('Could not read the tags')->withCause($read);
        }

        return Result::successWithArray(['format' => $format, 'contents' => $read->getValue()]);
    }

    /**
     * Writes the copy with the edit made and installs it in the file's place, or holds it in Staged
     * Files, which a run that waits when unsure does when `$unsure` says why. The value is the
     * sentence a held output carries, or null when it was installed. The task claims the file first.
     *
     * @param string|null $unsure What the task is unsure of, as a clause, or null.
     * @param string $waits What waits, such as "the tagged file waits".
     * @return Result<string|null>
     */
    protected function writeInPlaceOf(TaskRunFile $taskRunFile, MusicTagFormat $format, MusicTagEdit $edit, ?string $unsure, string $waits): Result
    {
        $path = $taskRunFile->getEffectivePath();
        $temp = $this->outputTempPaths->forSource($path)->log($this->resultHandler, __METHOD__);
        if ($temp->isFailure()) {
            return Result::fileSystemFailure('Could not make room for the new copy')->withCause($temp);
        }
        $this->tempFile = $temp->getValue();
        $written = $this->musicTags->write($path, $this->tempFile, $format, $edit)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return Result::fileSystemFailure('Could not write the tags')->withCause($written);
        }
        $review = $this->holdWhenUnsure($taskRunFile, $unsure, $waits);
        $installed = $this->fileInstaller->installNewVersion($taskRunFile, $this->tempFile)->log($this->resultHandler, __METHOD__);
        if ($installed->isFailure()) {
            return Result::fileSystemFailure('Could not put the tagged file in place')->withCause($installed);
        }
        // The installer moved the copy into place or into Staged Files and released its path.
        $this->tempFile = null;

        return $review === null ? Result::success() : Result::successWithString($review);
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        if ($this->tempFile === null) {
            return;
        }
        if (ProducedFile::delete($this->tempFile)->log($this->resultHandler, __METHOD__)->isSuccess()) {
            $this->outputTempPaths->release($this->tempFile);
        }
        $this->tempFile = null;
    }
}
