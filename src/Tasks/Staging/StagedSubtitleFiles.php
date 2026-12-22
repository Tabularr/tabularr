<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Inventory\WaitingSubtitleFile;
use App\MediaProcessing\Subtitles\Inventory\WaitingSubtitleFiles;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Subtitles\AddSrtFilesFromImageBasedSubtitles;
use App\Tasks\User\Subtitles\ConvertImageBasedSubtitlesToSrtFiles;

/**
 * The SRT files Add SRT Files from Image-Based Subtitles and Convert Image-Based Subtitles to SRT
 * Files hold in Staged Files beside their videos, which Edit Subtitles lists so a person corrects
 * what Tesseract misread before accepting.
 *
 * Only those tasks' outputs are listed, because they are new files beside a video that nobody has
 * seen yet, and every other task's waiting subtitle is a new version of a file the editor lists
 * already. A file is listed while its bytes are still at the temp path the row names.
 */
final readonly class StagedSubtitleFiles implements WaitingSubtitleFiles
{
    public function __construct(
        private StagedOutputRepository $repository,
        private TaskRegistry $taskRegistry,
        private ResultHandler $resultHandler,
    ) {}

    #[\Override]
    public function forVideos(array $videoIds): array
    {
        $files = [];
        foreach ($this->taskKeys() as $taskKey) {
            foreach ($videoIds as $videoId) {
                $row = $this->repository->findWaitingFor($taskKey, $videoId)->log($this->resultHandler, __METHOD__);
                $output = $row->isSuccess() ? $row->getValue() : null;
                if (!$output instanceof StagedOutput) {
                    continue;
                }
                foreach ($output->files as $file) {
                    if ($file->role === StagedFileRole::Beside && is_file(WindowsLongPath::forPhp($file->tempPath))) {
                        $files[$videoId][] = new WaitingSubtitleFile($output->id, $videoId, $file->tempPath, $file->finalPath);
                    }
                }
            }
        }

        return $files;
    }

    #[\Override]
    public function at(string $path): ?WaitingSubtitleFile
    {
        // A waiting file is in the .tmp folder beside its video, so only such a path is asked about.
        if (basename(dirname($path)) !== '.tmp') {
            return null;
        }
        // Only those tasks' rows, as forVideos() lists them, because the reads and Save of Edit
        // Subtitles trust a path outside every library for such a file alone.
        $taskKeys = $this->taskKeys();
        $rows = $this->repository->listWaiting()->log($this->resultHandler, __METHOD__);
        foreach ($rows->isSuccess() ? $rows->getValue() : [] as $output) {
            if (!$output instanceof StagedOutput || !in_array($output->taskKey, $taskKeys, true)) {
                continue;
            }
            foreach ($output->files as $file) {
                if ($file->role === StagedFileRole::Beside && PathNormalizer::equalsOnDisk($file->tempPath, $path)) {
                    return new WaitingSubtitleFile($output->id, $output->mediaFileId, $file->tempPath, $file->finalPath);
                }
            }
        }

        return null;
    }

    /**
     * The keys of the tasks whose waiting SRT files are listed.
     *
     * @return list<string>
     */
    private function taskKeys(): array
    {
        return [
            $this->taskRegistry->keyFor(AddSrtFilesFromImageBasedSubtitles::class),
            $this->taskRegistry->keyFor(ConvertImageBasedSubtitlesToSrtFiles::class),
        ];
    }
}
