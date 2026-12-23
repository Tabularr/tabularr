<?php

declare(strict_types=1);

namespace App\MediaProcessing\Conversion;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\TempPathProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Dvd\DvdFolder;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedSubtitleReader;

/**
 * Writes the VobSub tracks of a DVD's VOB file as `.idx` and `.sub` files for the mkvmerge run that
 * converts the VOB, because mkvmerge reads no subtitle out of a VOB file, and takes each such pair as
 * a track with the colors and the language {@see DvdFolder} found in the DVD's IFO file.
 *
 * The class is not final so a test of the conversion can answer for a VOB it does not make.
 */
class DvdSubtitleInputs
{
    public function __construct(
        private readonly DvdFolder $dvdFolder,
        private readonly EmbeddedSubtitleReader $reader,
        private readonly TempPathProvider $tempPaths,
        private readonly OutputTempPathProvider $outputTemps,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The `.idx` file of each VobSub track, and why the IFO file gives none, a sentence, or ''. Any
     * file but a VOB has neither. The caller hands the files to {@see delete()} once mkvmerge ran.
     *
     * @return Result<array{files: list<string>, gap: string}>
     */
    public function of(TaskRunFile $taskRunFile): Result
    {
        $video = $taskRunFile->getRealPath();
        if (!DvdFolder::isVob($taskRunFile->getExtension())) {
            return Result::successWithArray(['files' => [], 'gap' => ''], '', LogLevel::Debug);
        }
        $dvd = $this->dvdFolder->subtitlesOf($video);
        $tracks = [];
        foreach ($dvd->streams as $number => $stream) {
            $tracks[] = ['stream' => $stream, 'file' => $this->tempPaths->extractedTrackPath($video, '_dvd' . $number . '.idx')];
        }
        $files = array_column($tracks, 'file');
        foreach (self::pairs($files) as $file) {
            $this->outputTemps->recordWritten($file, $video);
        }
        $written = $tracks === [] ? Result::success() : $this->reader->extractDvdTracks($video, $tracks)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            $this->delete($files);

            return Result::fileSystemFailure('Could not read the subtitles of the DVD')->withCause($written);
        }

        return Result::successWithArray(['files' => $files, 'gap' => $dvd->gap], '', LogLevel::Debug);
    }

    /**
     * Deletes the files and forgets their record as temp files of the run.
     *
     * @param list<string> $files the `.idx` files
     */
    public function delete(array $files): void
    {
        foreach (self::pairs($files) as $file) {
            if (is_file(WindowsLongPath::forPhp($file))) {
                @unlink(WindowsLongPath::forPhp($file));
            }
            $this->outputTemps->release($file);
        }
    }

    /**
     * @param list<string> $files
     * @return list<string> each `.idx` file and its `.sub` file
     */
    private static function pairs(array $files): array
    {
        $pairs = [];
        foreach ($files as $file) {
            array_push($pairs, $file, substr($file, 0, -4) . '.sub');
        }

        return $pairs;
    }
}
