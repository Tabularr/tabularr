<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

use App\Core\Files\OutputRoom;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\TempPathProvider;

/**
 * Reads the text of picture cues with Tesseract, using one of the language models Tabularr
 * downloaded.
 *
 * Each cue is drawn on black with a 20-pixel margin and read with `--psm 6`, which reads the
 * picture as one block of lines, as the measurement of 2026-12-17 chose. The cues go to Tesseract
 * a batch at a time through a list file, so one process reads a hundred cues and the pictures
 * of only one batch are on disk at a time. Tesseract writes a separator between the texts of two
 * cues, which is how each text finds its cue. The separator is {@see self::PAGE_SEPARATOR} rather
 * than Tesseract's own form feed, because the runner trims the output, and the PHP that Tabularr
 * ships trims a form feed too, so a first or last cue that reads as empty would lose its place.
 *
 * Before it writes a picture, it asks the temp folder's disk for the room of the largest batch's
 * pictures, as every output asks for its room, so a full temp disk is refused with a sentence that
 * names its folder rather than filled part way. The folder of pictures is recorded as a temp file
 * of the file being read while Tesseract reads, so a run that is stopped has it deleted at once.
 */
final class TesseractReader
{
    /** How many cues one Tesseract process reads. */
    public const int BATCH = 100;

    /** What Tesseract writes between the texts of two cues, which no text of a subtitle holds. */
    public const string PAGE_SEPARATOR = 'TABULARR-CUE-END';

    public function __construct(
        private readonly ToolPathResolver $toolPaths,
        private readonly CommandRunner $commandRunner,
        private readonly TempPathProvider $tempPaths,
        private readonly ResultHandler $resultHandler,
        private readonly OutputRoom $room,
        private readonly OutputTempPathProvider $temps,
    ) {}

    /**
     * The text of each cue, in the order given, its lines joined by a line feed.
     *
     * @param list<PictureCue> $cues
     * @param string $language    Tesseract's code of the model to read with, such as `eng`.
     * @param string $modelFolder The folder that holds the model.
     * @param string $source      The file the cues were read from, which a refusal names and the
     *     record of the folder of pictures is kept for.
     * @param null|callable(int): void $onRead Called with the number of cues read so far.
     * @return Result<list<string>>
     */
    public function read(array $cues, string $language, string $modelFolder, string $source, ?callable $onRead = null): Result
    {
        $scratch = $this->tempPaths->getProcessTempDir();
        $folder = $scratch . DIRECTORY_SEPARATOR . TempDirectoryNames::ocrPicturesDirectoryName();
        $room = $this->room->check($scratch, self::largestBatchBytes($cues, $folder), 'the folder of pictures that Tesseract reads for ' . LogText::path($source))
            ->log($this->resultHandler, __METHOD__);
        if ($room->isFailure()) {
            return Result::fileSystemFailure('Could not write the pictures of the cues for Tesseract')->withCause($room)->withCategory(LogCategory::forClass(self::class));
        }
        if (!@mkdir(WindowsLongPath::forPhp($folder), 0o700, true) && !is_dir(WindowsLongPath::forPhp($folder))) {
            return Result::fileSystemFailure('Could not create a folder for the pictures of the cues.')->withCategory(LogCategory::forClass(self::class));
        }
        $this->temps->recordWritten($folder, $source);
        $texts = [];
        try {
            foreach (array_chunk($cues, self::BATCH) as $batch) {
                $read = $this->readBatch($batch, $language, $modelFolder, $folder)->log($this->resultHandler, __METHOD__);
                if ($read->isFailure()) {
                    return $read;
                }
                array_push($texts, ...$read->getValue());
                if ($onRead !== null) {
                    $onRead(count($texts));
                }
            }
        } finally {
            foreach (glob(WindowsLongPath::forPhp($folder) . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                @unlink(WindowsLongPath::forPhp($file));
            }
            @rmdir(WindowsLongPath::forPhp($folder));
            $this->temps->release($folder);
        }

        return Result::successWithArray($texts, 'Read ' . count($texts) . ' cues with Tesseract.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The bytes the pictures of the largest batch take in `$folder`, with the list of their paths,
     * which is what the folder holds at most, because a batch's pictures are deleted before the next.
     *
     * @param list<PictureCue> $cues
     */
    private static function largestBatchBytes(array $cues, string $folder): int
    {
        $line = strlen($folder . DIRECTORY_SEPARATOR . '000.pgm') + 1;
        $largest = 0;
        foreach (array_chunk($cues, self::BATCH) as $batch) {
            $bytes = 0;
            foreach ($batch as $cue) {
                $bytes += $cue->pgmBytes() + $line;
            }
            $largest = max($largest, $bytes);
        }

        return $largest;
    }

    /**
     * @param list<PictureCue> $batch
     * @return Result<list<string>>
     */
    private function readBatch(array $batch, string $language, string $modelFolder, string $folder): Result
    {
        $pictures = [];
        foreach ($batch as $index => $cue) {
            $path = $folder . DIRECTORY_SEPARATOR . sprintf('%03d.pgm', $index);
            if (@file_put_contents(WindowsLongPath::forPhp($path), $cue->pgm()) === false) {
                return Result::fileSystemFailure('Could not write the picture of a cue for Tesseract.')->withCategory(LogCategory::forClass(self::class));
            }
            $pictures[] = $path;
        }
        $list = $folder . DIRECTORY_SEPARATOR . 'cues.txt';
        if (@file_put_contents(WindowsLongPath::forPhp($list), implode("\n", $pictures) . "\n") === false) {
            return Result::fileSystemFailure('Could not write the list of pictures for Tesseract.')->withCategory(LogCategory::forClass(self::class));
        }
        $command = $this->toolPaths->commandLine(ExternalTool::Tesseract)
            ->with($list, 'stdout', '--tessdata-dir', $modelFolder, '-l', $language, '--psm', '6', '-c', 'page_separator=' . self::PAGE_SEPARATOR);
        $ran = $this->commandRunner->run($command, logDebug: false);
        $output = $this->commandRunner->stdout();
        $this->commandRunner->clearOutput();
        foreach ($pictures as $path) {
            @unlink(WindowsLongPath::forPhp($path));
        }
        if ($ran->isFailure()) {
            return Result::commandFailure('Tesseract could not read the cues')->withCause($ran)->withCategory(LogCategory::forClass(self::class));
        }
        $pages = explode(self::PAGE_SEPARATOR, $output);
        if (count($pages) < count($batch)) {
            return Result::unexpectedValueFailure(sprintf('Tesseract gave back %d texts for %d cues.', count($pages), count($batch)))
                ->withCategory(LogCategory::forClass(self::class));
        }
        $texts = [];
        foreach (array_slice($pages, 0, count($batch)) as $page) {
            $lines = array_filter(array_map('rtrim', preg_split('/\r\n|\r|\n/', $page) ?: []), static fn(string $line): bool => trim($line) !== '');
            $texts[] = implode("\n", array_map('trim', $lines));
        }

        return Result::successWithArray($texts, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
