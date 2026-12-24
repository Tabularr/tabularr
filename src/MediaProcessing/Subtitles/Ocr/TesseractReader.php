<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

use App\Config\Config;
use App\Core\Files\OutputRoom;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ConcurrentCommands;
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
 * cues, {@see self::PAGE_SEPARATOR}, which is how each text finds its cue.
 *
 * Tesseract writes its text and, beside it, its table of words, with how sure it was of each word and
 * where the word stands, into two files of the folder of pictures. Both are asked for by their
 * settings, because the names `txt` and `tsv` stand for files of Tesseract's own model folder, which
 * Tabularr's model folder does not have. The table costs no time that could be measured and leaves the
 * text the same byte for byte. A table that is missing or cannot be read costs the words alone.
 *
 * Batches run side by side, as many at once as the task concurrency setting,
 * `tasks.max_parallel_workers`, allows, rather than one per core: on lab guest 1677 one Tesseract
 * process took 62 seconds for the 2,399 cues of a PGS track, 93% of the run. Each process that runs
 * beside another uses one thread, because a Tesseract built with OpenMP otherwise spreads every
 * process over every core. With a setting of 1 the batches run one after another, as one process,
 * as before. Each batch's texts go back to its own cues, so every cue keeps its place.
 *
 * Before it writes a picture, it asks the temp folder's disk for the room of the pictures of the
 * largest batches that run at once, as every output asks for its room, so a full temp disk is refused
 * with a sentence that names its folder rather than filled part way. The folder of pictures is
 * recorded as a temp file of the file being read while Tesseract reads, so a run that is stopped has
 * it deleted at once.
 */
final class TesseractReader
{
    /**
     * The environment every Tesseract process reads with: one thread, because Tesseract's OpenMP
     * threads over every core read slower than one thread does. One process read 400 cues on two
     * cores in 35.70 s with its threads and in 10.88 s with one, at the same peak memory, and the
     * processes read side by side each take a core of their own.
     */
    private const array ONE_THREAD = ['OMP_THREAD_LIMIT' => '1'];

    /** How many cues one Tesseract process reads. */
    public const int BATCH = 100;

    /** How many bytes the text and the table of words of one cue take at most, for the room they need. */
    private const int BYTES_READ_PER_CUE = 1024;

    /** What Tesseract writes between the texts of two cues, which no text of a subtitle holds. */
    public const string PAGE_SEPARATOR = 'TABULARR-CUE-END';

    public function __construct(
        private readonly ToolPathResolver $toolPaths,
        private readonly CommandRunner $commandRunner,
        private readonly TempPathProvider $tempPaths,
        private readonly ResultHandler $resultHandler,
        private readonly OutputRoom $room,
        private readonly OutputTempPathProvider $temps,
        private readonly Config $config,
        private readonly ConcurrentCommands $concurrent,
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
        $read = $this->readCues($cues, $language, $modelFolder, $source, $onRead);
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray(array_map(static fn(TesseractCue $cue): string => $cue->text, $read->getValue()), $read->getMessage(), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What {@see read()} gives, with the words of each cue beside its text.
     *
     * @param list<PictureCue> $cues
     * @param null|callable(int): void $onRead
     * @return Result<list<TesseractCue>>
     */
    public function readCues(array $cues, string $language, string $modelFolder, string $source, ?callable $onRead = null): Result
    {
        $scratch = $this->tempPaths->getProcessTempDir();
        $folder = $scratch . DIRECTORY_SEPARATOR . TempDirectoryNames::ocrPicturesDirectoryName();
        $batches = array_chunk($cues, self::BATCH);
        $atOnce = max(1, min($this->config->maxParallelTasks(), count($batches)));
        $room = $this->room->check($scratch, self::largestBatchesBytes($batches, $folder, $atOnce), OutputRoom::picturesTesseractReadsFor($source))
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
            foreach (array_chunk($batches, $atOnce) as $wave) {
                $read = ($atOnce === 1
                    ? $this->readBatch($wave[0], $language, $modelFolder, $folder)
                    : $this->readSideBySide($wave, $language, $modelFolder, $folder))->log($this->resultHandler, __METHOD__);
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
     * The bytes the pictures of the largest batches that run at once take in `$folder`, with the
     * lists of their paths and what Tesseract writes of them, which is what the folder holds at most,
     * because a wave's pictures are deleted before the next.
     *
     * @param list<list<PictureCue>> $batches
     */
    private static function largestBatchesBytes(array $batches, string $folder, int $atOnce): int
    {
        $sizes = array_map(static fn(array $batch): int => self::largestBatchBytes($batch, $folder) + self::BYTES_READ_PER_CUE * count($batch), $batches);
        rsort($sizes);

        return array_sum(array_slice($sizes, 0, $atOnce));
    }

    /**
     * Reads each batch with its own Tesseract process, all at once, each process with one thread.
     * The texts come back in the order of the batches, whichever process ends first.
     *
     * @param list<list<PictureCue>> $wave
     * @return Result<list<TesseractCue>>
     */
    private function readSideBySide(array $wave, string $language, string $modelFolder, string $folder): Result
    {
        $runs = [];
        $written = [];
        foreach ($wave as $number => $batch) {
            $pictures = $this->writePictures($batch, $folder, $number);
            if ($pictures->isFailure()) {
                return $pictures;
            }
            $written = [...$written, ...$pictures->getValue()];
            // A file for what the process prints, which is only what it says of itself.
            $runs[] = ['command' => $this->command(self::listOf($folder, $number), self::outputOf($folder, $number), $language, $modelFolder), 'output' => self::outputOf($folder, $number) . '.out'];
        }
        $ran = $this->concurrent->run($runs, count($runs), self::ONE_THREAD)->log($this->resultHandler, __METHOD__);
        $texts = [];
        $failure = $ran->isFailure() ? Result::commandFailure('Tesseract could not read the cues')->withCause($ran) : null;
        foreach ($wave as $number => $batch) {
            $cues = self::takeOutput($folder, $number, count($batch));
            if ($failure === null && ($ran->getValue()[$number] ?? 1) !== 0) {
                $failure = Result::commandFailure('Tesseract could not read the cues')
                    ->withCause(Result::commandFailure('Tesseract ended with exit code ' . ($ran->getValue()[$number] ?? 1) . '.'));
            }
            if ($failure === null) {
                if ($cues->isFailure()) {
                    $failure = $cues;
                } else {
                    array_push($texts, ...$cues->getValue());
                }
            }
            @unlink(WindowsLongPath::forPhp($runs[$number]['output']));
        }
        foreach ($written as $path) {
            @unlink(WindowsLongPath::forPhp($path));
        }
        if ($failure !== null && $failure->isFailure()) {
            return $failure->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray($texts, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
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
     * Writes the pictures of a batch and the list Tesseract reads them from, named for the batch's
     * place in its wave, and answers the files written.
     *
     * @param list<PictureCue> $batch
     * @return Result<list<string>>
     */
    private function writePictures(array $batch, string $folder, int $number): Result
    {
        $pictures = [];
        foreach ($batch as $index => $cue) {
            $path = $folder . DIRECTORY_SEPARATOR . self::prefix($number) . sprintf('%03d.pgm', $index);
            if (@file_put_contents(WindowsLongPath::forPhp($path), $cue->pgm()) === false) {
                return Result::fileSystemFailure('Could not write the picture of a cue for Tesseract.')->withCategory(LogCategory::forClass(self::class));
            }
            $pictures[] = $path;
        }
        $list = self::listOf($folder, $number);
        if (@file_put_contents(WindowsLongPath::forPhp($list), implode("\n", $pictures) . "\n") === false) {
            return Result::fileSystemFailure('Could not write the list of pictures for Tesseract.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray([...$pictures, $list], '', LogLevel::Debug);
    }

    /** What the names of a batch's files start with: nothing for the first batch of a wave, its place for another. */
    private static function prefix(int $number): string
    {
        return $number === 0 ? '' : sprintf('%02d-', $number);
    }

    /** The list of the pictures of a batch. */
    private static function listOf(string $folder, int $number): string
    {
        return $folder . DIRECTORY_SEPARATOR . self::prefix($number) . 'cues.txt';
    }

    /** The path of what Tesseract writes of a batch, without the ending it adds to each of its two files. */
    private static function outputOf(string $folder, int $number): string
    {
        return $folder . DIRECTORY_SEPARATOR . self::prefix($number) . 'texts';
    }

    /** Tesseract writing the texts and the table of words of the pictures a list names beside each other. */
    private function command(string $list, string $output, string $language, string $modelFolder): CommandLine
    {
        return $this->toolPaths->commandLine(ExternalTool::Tesseract)
            ->with($list, $output, '--tessdata-dir', $modelFolder, '-l', $language, '--psm', '6', '-c', 'page_separator=' . self::PAGE_SEPARATOR)
            ->with('-c', 'tessedit_create_txt=1', '-c', 'tessedit_create_tsv=1');
    }

    /**
     * What Tesseract wrote of a batch, whose two files are deleted.
     *
     * @return Result<list<TesseractCue>>
     */
    private static function takeOutput(string $folder, int $number, int $count): Result
    {
        [$text, $table] = array_map(static function (string $ending) use ($folder, $number): string {
            $file = self::outputOf($folder, $number) . $ending;
            $written = (string) @file_get_contents(WindowsLongPath::forPhp($file));
            @unlink(WindowsLongPath::forPhp($file));

            return $written;
        }, ['.txt', '.tsv']);
        $texts = self::texts($text, $count);
        if ($texts->isFailure()) {
            return $texts;
        }
        $words = TesseractCue::wordsByPicture($table);
        $cues = [];
        foreach ($texts->getValue() as $index => $cue) {
            $cues[] = new TesseractCue($cue, $words[$index] ?? []);
        }

        return Result::successWithArray($cues, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The text of each cue of a batch, its lines joined by a line feed, from what Tesseract wrote.
     *
     * @return Result<list<string>>
     */
    private static function texts(string $output, int $count): Result
    {
        $pages = explode(self::PAGE_SEPARATOR, $output);
        if (count($pages) < $count) {
            return Result::unexpectedValueFailure(sprintf('Tesseract gave back %d texts for %d cues.', count($pages), $count))
                ->withCategory(LogCategory::forClass(self::class));
        }
        $texts = [];
        foreach (array_slice($pages, 0, $count) as $page) {
            $lines = array_filter(array_map('rtrim', preg_split('/\r\n|\r|\n/', $page) ?: []), static fn(string $line): bool => trim($line) !== '');
            $texts[] = implode("\n", array_map('trim', $lines));
        }

        return Result::successWithArray($texts, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param list<PictureCue> $batch
     * @return Result<list<TesseractCue>>
     */
    private function readBatch(array $batch, string $language, string $modelFolder, string $folder): Result
    {
        $written = $this->writePictures($batch, $folder, 0);
        if ($written->isFailure()) {
            return $written;
        }
        $ran = $this->commandRunner->run(
            $this->command(self::listOf($folder, 0), self::outputOf($folder, 0), $language, $modelFolder),
            [...(CommandRunner::inheritedEnvironment() ?? getenv()), ...self::ONE_THREAD],
            logDebug: false,
        );
        $this->commandRunner->clearOutput();
        $cues = self::takeOutput($folder, 0, count($batch));
        foreach ($written->getValue() as $path) {
            @unlink(WindowsLongPath::forPhp($path));
        }
        if ($ran->isFailure()) {
            return Result::commandFailure('Tesseract could not read the cues')->withCause($ran)->withCategory(LogCategory::forClass(self::class));
        }

        return $cues;
    }
}
