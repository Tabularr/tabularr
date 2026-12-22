<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding\Rewrite;

use App\Core\Files\FileExtension;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;

/**
 * Takes each picture a Matroska file has attached as its cover out of the file, for ffmpeg to
 * attach again when it writes the file.
 *
 * ffmpeg reads an attached picture as a video stream marked as a cover, and writes such a
 * stream back as a video track, which would turn the cover into a track. A picture attached
 * from a file stays an attachment, with the file name and MIME type it had. Each file is recorded
 * as an output while it is there, so a run stopped during the mux leaves none behind.
 */
class MatroskaCovers
{
    public function __construct(
        private readonly CommandRunner $commandRunner,
        private readonly ToolPathResolver $toolPaths,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly OutputTempPathProvider $outputTempPaths,
    ) {}

    /**
     * Writes each cover of the layout beside `$besidePath`, in the order the file attaches them.
     *
     * @return Result<list<MatroskaCover>>
     */
    public function extract(string $sourcePath, ContainerLayout $layout, string $besidePath): Result
    {
        $covers = [];
        foreach ($layout->covers as $position => $cover) {
            $extension = strtolower(FileExtension::of($cover['name']));
            $path = TempDirectoryNames::besideWaiting($besidePath, '.cover' . $position . '.' . ($extension !== '' ? $extension : 'jpg'));
            $this->outputTempPaths->recordWritten($path, $sourcePath);
            $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
                ->with('-y', '-i', $sourcePath, '-map', '0:' . $cover['index'], '-c', 'copy', '-frames:v', '1', '-f', 'image2', $path);
            $run = $this->commandRunner->run($command)->log($this->resultHandler, __METHOD__);
            if ($run->isFailure() || !is_file(WindowsLongPath::forPhp($path))) {
                $this->remove([...$covers, new MatroskaCover($path, $cover['name'], $cover['mimetype'])]);

                return Result::commandFailure("Could not take the attached picture out of the MKV, so nothing was changed\n"
                    . LogText::name($cover['name']) . ': ' . LogText::path($sourcePath))
                    ->withCategory(LogCategory::forClass(self::class))->withCause($run);
            }
            $covers[] = new MatroskaCover($path, $cover['name'], $cover['mimetype']);
        }

        return Result::successWithArray($covers);
    }

    /** @param list<MatroskaCover> $covers */
    public function remove(array $covers): void
    {
        foreach ($covers as $cover) {
            if (is_file(WindowsLongPath::forPhp($cover->path)) && !@unlink(WindowsLongPath::forPhp($cover->path))) {
                $this->logger->warning('Could not remove a picture taken out of an MKV: ' . LogText::path($cover->path), LogCategory::forClass(self::class));
                continue;
            }
            $this->outputTempPaths->release($cover->path);
        }
    }
}
