<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Ocr;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Ocr\PictureCue;
use App\MediaProcessing\Subtitles\Ocr\TesseractReader;
use Override;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolPaths;

/**
 * Holds the reader to giving each cue its own text, whichever cues of a batch Tesseract reads as
 * empty, because the runner trims Tesseract's output, and the PHP that Tabularr ships trims a form
 * feed at either end of it as well as spaces and line ends.
 */
final class TesseractReaderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testACueThatReadsAsEmptyAtEitherEndOfABatchKeepsEveryOtherCueItsText(): void
    {
        $texts = ['', 'First line', '', "Two\nlines", ''];

        $read = $this->reader($texts)->read(array_map(static fn(int $i): PictureCue => self::cue($i), array_keys($texts)), 'eng', '/models');

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame($texts, $read->getValue());
    }

    public function testEachCueKeepsItsTextWhenNoneIsEmpty(): void
    {
        $texts = ['One', 'Two', 'Three'];

        $read = $this->reader($texts)->read(array_map(static fn(int $i): PictureCue => self::cue($i), array_keys($texts)), 'eng', '/models');

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame($texts, $read->getValue());
    }

    /**
     * A reader whose Tesseract reads the given texts, one for each picture of its list, and writes
     * them as Tesseract 5 does: the page separator between pages, and a line end after each line.
     * The runner hands back the output trimmed of the characters PHP 8.6 trims, a form feed included.
     *
     * @param list<string> $texts
     */
    private function reader(array $texts): TesseractReader
    {
        $runner = new class ($texts) extends CommandRunner {
            private string $answer = '';

            /** @param list<string> $texts */
            public function __construct(private readonly array $texts) {}

            #[Override]
            public function run(CommandLine $command, ?array $environment = null, bool $logDebug = true, ?int $timeoutSeconds = null, int $maxOutputBytes = 0): Result
            {
                $argv = $command->argv();
                $separator = "\f";
                foreach ($argv as $index => $argument) {
                    if ($argument === '-c' && str_starts_with($argv[$index + 1] ?? '', 'page_separator=')) {
                        $separator = substr($argv[$index + 1], strlen('page_separator='));
                    }
                }
                $pages = array_map(static fn(string $text): string => $text === '' ? '' : $text . "\n", $this->texts);
                $this->answer = trim(implode($separator, $pages), " \n\r\t\v\0\f");

                return Result::success('ran');
            }

            #[Override]
            public function stdout(): string
            {
                return $this->answer;
            }

            #[Override]
            public function clearOutput(): void {}
        };

        return new TesseractReader(
            ToolPaths::offPath(),
            $runner,
            TempPathProviderFactory::under($this->createTemporaryDirectory('tesseract-reader')),
            new ResultHandler(FileTransferFactory::silentLogger()),
        );
    }

    private static function cue(int $index): PictureCue
    {
        return new PictureCue($index * 1000, $index * 1000 + 900, 4, 2, str_repeat("\xFF", 8));
    }
}
