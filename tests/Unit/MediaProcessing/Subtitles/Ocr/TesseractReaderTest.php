<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Ocr;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\OutputRoom;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ConcurrentCommands;
use App\Core\Process\PhpCliCommand;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Ocr\PictureCue;
use App\MediaProcessing\Subtitles\Ocr\TesseractCue;
use App\MediaProcessing\Subtitles\Ocr\TesseractReader;
use Override;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Process\NoCommandDeadline;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolPaths;

/**
 * Holds the reader to giving each cue its own text, whichever cues of a batch Tesseract reads as
 * empty, and its own words with their confidence and place.
 */
final class TesseractReaderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testACueThatReadsAsEmptyAtEitherEndOfABatchKeepsEveryOtherCueItsText(): void
    {
        $texts = ['', 'First line', '', "Two\nlines", ''];

        $read = $this->reader($texts)->read(array_map(static fn(int $i): PictureCue => self::cue($i), array_keys($texts)), 'eng', '/models', '/tmp/Movie.sup');

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame($texts, $read->getValue());
    }

    /**
     * Batches read side by side, as many as the task concurrency setting allows, by a stand-in for
     * Tesseract that writes a fingerprint of each picture and ends after a random pause, so the
     * processes end in any order. Every cue gets its own picture's text, in its place, whether the
     * batches run in one wave or in several, and each process runs with one thread.
     */
    public function testBatchesReadSideBySideGiveEveryCueItsOwnTextInItsPlace(): void
    {
        $cues = array_map(static fn(int $i): PictureCue => new PictureCue($i * 1000, $i * 1000 + 900, 4, 2, pack('N', $i) . pack('N', $i * 7919)), range(0, 249));
        $expected = array_map(static fn(PictureCue $cue): string => 'picture ' . md5($cue->pgm()) . ' threads 1', $cues);

        foreach ([3, 2] as $atOnce) {
            $read = $this->sideBySide($atOnce)->read($cues, 'eng', '/models', '/tmp/Movie.sup');

            self::assertTrue($read->isSuccess(), $read->getMessage());
            self::assertSame($expected, $read->getValue(), $atOnce . ' at once');
        }
    }

    /**
     * With the task concurrency setting at 1 the one Tesseract process reads with one thread too, as
     * each process side by side does, because Tesseract's OpenMP threads over every core read 400 cues
     * in 35.70 s where one thread read them in 10.88 s, on two cores with the same peak memory.
     */
    public function testOneProcessAtATimeReadsWithOneThread(): void
    {
        $environments = [];
        $reader = $this->reader(['One', 'Two'], onRun: static function (?array $environment) use (&$environments): void {
            $environments[] = $environment;
        });

        $read = $reader->read([self::cue(0), self::cue(1)], 'eng', '/models', '/tmp/Movie.sup');

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertCount(1, $environments);
        self::assertSame('1', $environments[0]['OMP_THREAD_LIMIT'] ?? null);
        self::assertSame(getenv('PATH'), $environments[0]['PATH'] ?? null, 'the rest of the environment is this process\'s own');
    }

    public function testEachCueKeepsItsTextWhenNoneIsEmpty(): void
    {
        $texts = ['One', 'Two', 'Three'];

        $read = $this->reader($texts)->read(array_map(static fn(int $i): PictureCue => self::cue($i), array_keys($texts)), 'eng', '/models', '/tmp/Movie.sup');

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame($texts, $read->getValue());
    }

    /**
     * The table of words stands beside the text, and gives each cue its own words: how sure Tesseract was
     * of each, its place in the cue's picture without the margin, and the line it stands on.
     */
    public function testEachCueGetsItsWordsWithTheirConfidenceAndPlace(): void
    {
        $texts = ['', "Two words\nMore", 'Last'];

        $read = $this->reader($texts)->readCues([self::cue(0), self::cue(1), self::cue(2)], 'eng', '/models', '/tmp/Movie.sup');

        self::assertTrue($read->isSuccess(), $read->getMessage());
        $cues = $read->getValue();
        self::assertSame($texts, array_map(static fn(TesseractCue $cue): string => $cue->text, $cues));
        self::assertSame([], $cues[0]->words);
        self::assertSame([
            ['Two', 91, 10, 5, 9, 30, 0],
            ['words', 91, 20, 5, 9, 30, 0],
            ['More', 91, 10, 45, 9, 30, 1],
        ], $cues[1]->words);
        self::assertSame([['Last', 91, 10, 5, 9, 30, 0]], $cues[2]->words);
    }

    /**
     * With 5 MB free in the temp folder, a track copy of 1 MB passed its check, and the pictures of
     * the cues then filled the disk part way through a batch. The pictures of the largest batch ask
     * for their room first, by the rule every output keeps, so nothing is written and Tesseract does
     * not run.
     */
    public function testAFullTempDiskRefusesThePicturesBeforeAnyIsWritten(): void
    {
        // 150 cues of 600 by 80 pixels: a batch of 100 pictures of 640 by 120 is about 7.3 MB.
        $cues = array_map(static fn(int $i): PictureCue => new PictureCue($i * 1000, $i * 1000 + 900, 600, 80, str_repeat("\x80", 600 * 80)), range(0, 149));
        $temp = $this->createTemporaryDirectory('tesseract-full');
        $ran = false;
        $reader = $this->reader([], $temp, static fn(): float => 5.0 * 1024 * 1024, static function () use (&$ran): void {
            $ran = true;
        });

        $read = $reader->read($cues, 'eng', '/models', '/media/Movie (2020)/Movie (2020).mkv');

        self::assertTrue($read->isFailure());
        $why = $read->getCause()?->getMessage() ?? '';
        self::assertStringContainsString('has 5 MB free, less than the 7 MB the folder of pictures that Tesseract reads for', $why);
        self::assertStringContainsString('Movie (2020).mkv needs, so it was not written.', $why);
        self::assertFalse($ran, 'Tesseract ran although its pictures had no room.');
        self::assertSame([], glob($temp . '/*/ocr-*') ?: []);
    }

    /** A batch of pictures needs only its own size, as every picture Tabularr writes does. */
    public function testSmallPicturesNeedOnlyTheirOwnSize(): void
    {
        $texts = ['One', 'Two'];
        $needed = 0;
        foreach ([0, 1] as $i) {
            $needed += strlen(self::cue($i)->pgm());
        }
        self::assertLessThan(SettingsRegistry::TEMP_FREE_SPACE_MARGIN_BYTES / 100, $needed);
        // The pictures, their list, and a few kilobytes, far below the 256 MB a large output keeps free.
        $reader = $this->reader($texts, null, static fn(): float => (float) ($needed + 4096));

        $read = $reader->read([self::cue(0), self::cue(1)], 'eng', '/models', '/tmp/Movie.sup');

        self::assertTrue($read->isSuccess(), $read->getMessage());
    }

    /**
     * A stopped run is ended by a signal before it cleans up, so the folder of pictures is recorded
     * as an output of the file being read while Tesseract reads, which lets the stop delete it at
     * once, and the record is given back when the read deletes the folder itself.
     */
    public function testTheFolderOfPicturesIsRecordedWhileTesseractReadsAndGivenBackAfter(): void
    {
        $recorded = [];
        $temps = $this->createMock(OutputTempPathProvider::class);
        $temps->expects(self::once())->method('recordWritten')->willReturnCallback(static function (string $path, string $source) use (&$recorded): void {
            self::assertDirectoryExists($path);
            self::assertStringStartsWith('ocr-', basename($path));
            $recorded = [$path, $source];
        });
        $temps->expects(self::once())->method('release')->willReturnCallback(static function (string $path) use (&$recorded): void {
            self::assertSame($recorded[0] ?? null, $path);
            self::assertDirectoryDoesNotExist($path);
        });

        $read = $this->reader(['One'], null, null, null, $temps)->read([self::cue(0)], 'eng', '/models', '/media/Movie.mkv');

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame('/media/Movie.mkv', $recorded[1] ?? null);
    }

    /**
     * A reader whose Tesseract reads the given texts, one for each picture of its list, and writes
     * them as Tesseract 5 does: the page separator between pages, and a line end after each line.
     * Beside them it writes the table of words, each word with a confidence of 91 and a place 10 pixels
     * past the one before it.
     *
     * @param list<string> $texts
     * @param null|callable(string): float $freeSpace The temp disk's free bytes, plenty when null.
     * @param null|\Closure(?array<string, string>): void $onRun Called with the environment each time Tesseract runs, so a test sees whether and how it ran.
     */
    private function reader(array $texts, ?string $temp = null, ?callable $freeSpace = null, ?\Closure $onRun = null, ?OutputTempPathProvider $temps = null): TesseractReader
    {
        $runner = new class ($texts, $onRun) extends CommandRunner {
            /** @param list<string> $texts */
            public function __construct(private readonly array $texts, private readonly ?\Closure $onRun) {}

            #[Override]
            public function run(CommandLine $command, ?array $environment = null, bool $logDebug = true, ?int $timeoutSeconds = null, int $maxOutputBytes = 0): Result
            {
                if ($this->onRun !== null) {
                    ($this->onRun)($environment);
                }
                TesseractReaderTest::writeAsTesseract($command->argv(), $this->texts);

                return Result::success('ran');
            }
        };

        return new TesseractReader(
            ToolPaths::offPath(),
            $runner,
            TempPathProviderFactory::under($temp ?? $this->createTemporaryDirectory('tesseract-reader')),
            new ResultHandler(FileTransferFactory::silentLogger()),
            new OutputRoom($freeSpace ?? static fn(): float => 1e12),
            $temps ?? self::createStub(OutputTempPathProvider::class),
            self::concurrency(1),
            new ConcurrentCommands(new NoCommandDeadline()),
        );
    }

    /**
     * Writes the `.txt` and the `.tsv` file beside each other at the output base Tesseract is given, each
     * only when the command asks for it.
     *
     * @param list<string> $argv
     * @param list<string> $texts
     */
    public static function writeAsTesseract(array $argv, array $texts): void
    {
        $set = [];
        foreach ($argv as $index => $argument) {
            if ($argument === '-c') {
                [$name, $value] = explode('=', $argv[$index + 1], 2);
                $set[$name] = $value;
            }
        }
        $base = $argv[(int) array_search('--tessdata-dir', $argv, true) - 1];
        if (($set['tessedit_create_txt'] ?? '') === '1') {
            file_put_contents($base . '.txt', implode($set['page_separator'] ?? "\f", array_map(static fn(string $text): string => $text === '' ? '' : $text . "\n", $texts)));
        }
        if (($set['tessedit_create_tsv'] ?? '') === '1') {
            $rows = ["level\tpage_num\tblock_num\tpar_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext"];
            foreach ($texts as $page => $text) {
                $rows[] = '1\t' . ($page + 1) . "\t0\t0\t0\t0\t0\t0\t640\t120\t-1\t";
                foreach ($text === '' ? [] : explode("\n", $text) as $line => $words) {
                    $rows[] = "4\t" . ($page + 1) . "\t1\t1\t" . ($line + 1) . "\t0\t20\t20\t600\t30\t-1\t";
                    foreach (explode(' ', $words) as $place => $word) {
                        $rows[] = implode("\t", ['5', $page + 1, '1', '1', $line + 1, $place + 1, 30 + 10 * $place, 25 + 40 * $line, 9, 30, '91.437500', $word]);
                    }
                }
            }
            file_put_contents($base . '.tsv', implode("\n", $rows) . "\n");
        }
    }

    /** A reader whose Tesseract is a stand-in program, with `$atOnce` as the task concurrency setting. */
    private function sideBySide(int $atOnce): TesseractReader
    {
        $folder = $this->createTemporaryDirectory('tesseract-stand-in');
        $script = $folder . '/tesseract.php';
        file_put_contents($script, <<<'PHP'
            <?php
            // Writes a fingerprint of each picture the list names, the page separator between them, and no table of words.
            usleep(random_int(0, 200000));
            $separator = '';
            foreach ($argv as $i => $argument) {
                if ($argument === '-c' && str_starts_with($argv[$i + 1] ?? '', 'page_separator=')) {
                    $separator = substr($argv[$i + 1], strlen('page_separator='));
                }
            }
            $pages = [];
            foreach (file($argv[1], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $picture) {
                $pages[] = 'picture ' . md5((string) file_get_contents($picture)) . ' threads ' . getenv('OMP_THREAD_LIMIT') . "\n";
            }
            file_put_contents($argv[2] . '.txt', implode($separator, $pages));
            PHP);
        $command = CommandLine::fromPrefix(PhpCliCommand::prefix())->with($script)->render();
        if (DIRECTORY_SEPARATOR === '\\') {
            $program = $folder . '/tesseract.cmd';
            file_put_contents($program, '@' . $command . " %*\r\n");
        } else {
            $program = $folder . '/tesseract.sh';
            file_put_contents($program, "#!/bin/sh\nexec " . $command . " \"$@\"\n");
            chmod($program, 0o755);
        }

        return new TesseractReader(
            ToolPaths::configured(['tesseract' => $program]),
            self::createStub(CommandRunner::class),
            TempPathProviderFactory::under($this->createTemporaryDirectory('tesseract-reader')),
            new ResultHandler(FileTransferFactory::silentLogger()),
            new OutputRoom(static fn(): float => 1e12),
            self::createStub(OutputTempPathProvider::class),
            self::concurrency($atOnce),
            new ConcurrentCommands(new NoCommandDeadline()),
        );
    }

    private static function concurrency(int $atOnce): Config
    {
        $config = self::createStub(Config::class);
        $config->method('maxParallelTasks')->willReturn($atOnce);

        return $config;
    }

    private static function cue(int $index): PictureCue
    {
        return new PictureCue($index * 1000, $index * 1000 + 900, 4, 2, str_repeat("\xFF", 8));
    }
}
