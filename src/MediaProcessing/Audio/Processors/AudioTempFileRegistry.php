<?php

declare(strict_types=1);

namespace App\MediaProcessing\Audio\Processors;

use App\Config\Cli\RunOptions;
use App\Core\Files\ProducedFile;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Audio\Models\AudioTrack;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

class AudioTempFileRegistry
{
    /** @var list<string> */
    private array $tempFiles = [];

    public function __construct(
        private readonly RunOptions      $runOptions,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler   $resultHandler,
    ) {}

    /**
     * Get a temporary file path for an audio file.
     *
     * @param string $originalPath
     * @return string
     */
    public function getTempFile(string $originalPath): string
    {
        $dir = dirname($originalPath);
        $basename = pathinfo($originalPath, PATHINFO_FILENAME);
        $ext = pathinfo($originalPath, PATHINFO_EXTENSION);
        return $dir . '/' . $basename . '_padded.' . $ext;
    }

    /**
     * Add a temporary file to the cleanup list.
     *
     * @param string $tempFile
     */
    public function addTempFile(string $tempFile): void
    {
        $this->tempFiles[] = $tempFile;
    }

    /**
     * Deletes the temp files of the main item. One that stays is logged with the reason, because
     * the file it was made for is already installed or has already failed.
     *
     * @param TaskRunFile $taskRunFile
     * @param array<AudioTrack> $tracks
     */
    public function deleteTempFiles(TaskRunFile $taskRunFile, array $tracks): void
    {
        if (!$this->runOptions->isRemoveTempTracks()) {
            $this->logger->verbose('Skipping deleting temp files. Cleanup is disabled.');
            return;
        }

        /** @var AudioTrack[] $tracks */
        foreach ($tracks as $track) {
            $this->deleteTempFile($track->getAudioFile()->getRealPath());
        }

        foreach ($this->tempFiles as $tempFile) {
            $this->deleteTempFile($tempFile);
        }

        // The temp path is never recomputed here. Rebuilding the media output's temp path
        // from the source name and deleting whatever is there is safe only while that name
        // is a pure function of the source, and an output temp carries a random suffix. The
        // only paths this may delete are the ones it was told about through addTempFile(),
        // which is the list above.
        $this->tempFiles = [];
    }

    private function deleteTempFile(string $path): void
    {
        if (file_exists(WindowsLongPath::forPhp($path))) {
            $this->logger->verbose('Deleting the temporary file: ' . LogText::path($path));
            ProducedFile::delete($path)->log($this->resultHandler, __METHOD__);
        }
    }
}
