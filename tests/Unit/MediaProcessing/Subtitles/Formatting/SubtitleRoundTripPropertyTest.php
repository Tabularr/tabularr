<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Formatting;

use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Formatting\AssFormattingPolicy;
use App\MediaProcessing\Subtitles\Formatting\SrtFormattingPolicy;
use App\MediaProcessing\Subtitles\Parsing\AssParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SrtParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;
use App\MediaProcessing\Subtitles\Parsing\SubtitleLineFactory;
use App\MediaProcessing\Subtitles\Parsing\SubtitleParser;
use App\MediaProcessing\Subtitles\Parsing\VttParsingRule;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Subtitles\SubtitleCleanerFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Every format through the reader and the writer, over cue lists made from a seed.
 *
 * A cue list written, read, and written again gives the same bytes, and the cues read are the
 * cues written: each start, end, and text, in order. The same holds for the bytes saved with
 * CRLF endings, a byte order mark, UTF-16, or a code page before UTF-8, and a second clean
 * of a cleaned file changes nothing.
 */
final class SubtitleRoundTripPropertyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int SEEDS = 150;

    /** Rows of dialogue, each written as the reader leaves it: trimmed and never blank. A row with a SubRip tag is no ASS text. */
    private const array ROWS = [
        'Hello there.', '- Hi.', '- Hello.', '<i>Whispering softly</i>', '[DOOR SLAMS]', '(laughs)', '♪ La la la ♪',
        'JOHN: Where are you going?', 'Wait, what? No, no, no.', '1984', '42', '-1', '...', '"Quoted," she said.',
        '<b>Bold</b> and <i>italic</i>', '{\an8}Top of the screen', 'Ça va? Très bien, merci.', 'Ich weiß es nicht.',
        "\u{202B}שלום, מה שלומך?\u{202C}", 'مرحبا، كيف حالك؟', 'Привет, как дела?', '你好，你好吗？', 'こんにちは。',
        '안녕하세요.', 'Zoë and Noël', "e\u{0301}te\u{0301} with combining marks", 'Tab	inside', 'emoji 🎬 here',
        'A line, with, commas', 'C:\path\to\file', '&amp; stays as written', '50% off', '$5 and @me',
    ];

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('subtitle-round-trip');
    }

    /** @return iterable<string, array{int}> */
    public static function seeds(): iterable
    {
        for ($seed = 1; $seed <= self::SEEDS; $seed++) {
            yield 'seed ' . $seed => [$seed];
        }
    }

    #[DataProvider('seeds')]
    public function testSrtWrittenReadAndWrittenAgainIsTheSame(int $seed): void
    {
        $cues = self::cues($seed, 1);
        $written = $this->write('srt', $cues);

        foreach (self::savedForms($written, $seed) as $form => $bytes) {
            $read = $this->readFile('cue.srt', $bytes);
            self::assertSame($cues, self::cuesOf($read), $form);
            self::assertSame($written, $this->writeParsed($read, 'srt'), $form);
        }
    }

    #[DataProvider('seeds')]
    public function testAssWrittenReadAndWrittenAgainIsTheSame(int $seed): void
    {
        $cues = array_map(
            static fn(array $cue): array => [$cue[0], $cue[1], str_replace("\n", '\N', $cue[2])],
            self::cues($seed, 10, ass: true),
        );
        $written = $this->write('ass', $cues);

        foreach (self::savedForms($written, $seed) as $form => $bytes) {
            $read = $this->readFile('cue.ass', $bytes);
            self::assertSame($cues, self::cuesOf($read), $form);
            $rewritten = $this->writeParsed($read, 'ass');
            $again = $this->readFile('again.ass', $rewritten);
            self::assertSame($cues, self::cuesOf($again), $form);
            self::assertSame($rewritten, $this->writeParsed($again, 'ass'), $form);
        }
    }

    #[DataProvider('seeds')]
    public function testWebVttReadsEveryCueAndNothingElse(int $seed): void
    {
        $cues = self::cues($seed, 1);
        $vtt = "WEBVTT - made from seed " . $seed . "\n\nSTYLE\n::cue { color: yellow }\n\n";
        foreach ($cues as $index => [$start, $end, $text]) {
            $vtt .= ($index % 3 === 0 ? 'cue-' . $index . "\n" : '')
                . self::vttTime($start) . ' --> ' . self::vttTime($end) . ($index % 2 === 0 ? ' align:start line:10%' : '') . "\n"
                . $text . "\n\n" . ($index % 4 === 1 ? "NOTE a note\nof two rows\n\n" : '');
        }

        self::assertSame($cues, self::cuesOf($this->readFile('cue.vtt', $vtt)));
    }

    #[DataProvider('seeds')]
    public function testASecondCleanChangesNothing(int $seed): void
    {
        $cues = self::cues($seed, 1);
        array_splice($cues, 1, 0, [[$cues[0][1] + 1, $cues[0][1] + 2, 'Subtitles by www.OpenSubtitles.org']]);
        $path = $this->directory . '/Show.en.srt';
        file_put_contents($path, str_replace("\n", "\r\n", $this->write('srt', $cues)));
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        $options = new SubtitleCleaningOptions(languages: []);

        [, $first] = SubtitleCleanerFactory::pipeline($config, self::createStub(DisplayUtils::class), RunOptionsFactory::with(['formatting' => false]));
        $cleaned = $first->cleanSubtitle(new SubtitleFile($path, new SubtitleCleanerFileData()), $options);
        self::assertTrue(count($cues) <= 3 || !$cleaned->isFailure(), $cleaned->getMessage());
        $once = (string) file_get_contents($path);
        [, $second] = SubtitleCleanerFactory::pipeline($config, self::createStub(DisplayUtils::class), RunOptionsFactory::with(['formatting' => false]));
        $again = $second->cleanSubtitle(new SubtitleFile($path, new SubtitleCleanerFileData()), $options);

        if (count($cues) > 3) {
            self::assertStringNotContainsString('OpenSubtitles', $once);
        }
        self::assertSame($once, file_get_contents($path), $again->getMessage());
    }

    /**
     * A cue list made from a seed: rising starts, some overlaps, and one to three rows each.
     *
     * @return list<array{int, int, string}> start and end in milliseconds, and the text
     */
    private static function cues(int $seed, int $millisecondsPerStep, bool $ass = false): array
    {
        $rows = $ass ? array_values(array_filter(self::ROWS, static fn(string $row): bool => !str_contains($row, '<'))) : self::ROWS;
        mt_srand($seed);
        $cues = [];
        $time = mt_rand(0, 5000);
        for ($count = mt_rand(1, 40); $count > 0; $count--) {
            $time += mt_rand(0, 4000);
            $length = mt_rand(0, 8000);
            $text = [];
            for ($row = mt_rand(1, 3); $row > 0; $row--) {
                $text[] = $rows[mt_rand(0, count($rows) - 1)];
            }
            $start = intdiv($time, $millisecondsPerStep) * $millisecondsPerStep;
            $cues[] = [$start, $start + intdiv($length, $millisecondsPerStep) * $millisecondsPerStep, implode("\n", $text)];
        }
        if (mt_rand(0, 4) === 0) {
            $cues[] = [36_000_000 + mt_rand(0, 999) * $millisecondsPerStep, 36_005_000, 'Past ten hours'];
        }

        return $cues;
    }

    /**
     * The written bytes as a user may have them saved, keyed by how.
     *
     * @return array<string, string>
     */
    private static function savedForms(string $written, int $seed): array
    {
        $forms = [
            'as written' => $written,
            'CRLF' => str_replace("\n", "\r\n", $written),
            'byte order mark' => "\xEF\xBB\xBF" . $written,
            'UTF-16LE' => "\xFF\xFE" . mb_convert_encoding($written, 'UTF-16LE', 'UTF-8'),
            'no line ending at the end' => rtrim($written, "\n"),
        ];
        $latin = @iconv('UTF-8', 'CP1252', $written);
        if (is_string($latin) && $latin !== $written && preg_match('/[^\x00-\x7F]/', $written) === 1 && $seed % 2 === 0) {
            $forms['Windows-1252'] = $latin;
        }

        return $forms;
    }

    /** @param list<array{int, int, string}> $cues */
    private function write(string $format, array $cues): string
    {
        $file = new SubtitleFile($this->directory . '/out.' . $format, new SubtitleCleanerFileData());
        $file->setLines(array_map(static function (array $cue): SubtitleLine {
            $line = new SubtitleLine(new SubtitleCleanerLineData());
            $line->setStartTime($cue[0] / 1000);
            $line->setEndTime($cue[1] / 1000);
            $line->setText($cue[2]);

            return $line;
        }, $cues));

        return $this->writeParsed($file, $format);
    }

    private function writeParsed(SubtitleFile $file, string $format): string
    {
        $logger = FileTransferFactory::silentLogger();
        $strings = new StringUtils($logger);
        $policy = $format === 'srt' ? new SrtFormattingPolicy($logger, $strings) : new AssFormattingPolicy($strings);
        $written = $policy->formatToTarget($file);
        self::assertTrue($written->isSuccess(), $written->getMessage());

        return $file->getContents();
    }

    private function readFile(string $name, string $bytes): SubtitleFile
    {
        $path = $this->directory . '/' . $name;
        file_put_contents($path, $bytes);
        $logger = FileTransferFactory::silentLogger();
        $handler = new ResultHandler($logger);
        $strings = new StringUtils($logger);
        $lines = new SubtitleLineFactory();
        $srt = new SrtParsingRule($logger, $lines, $strings);
        $parser = new SubtitleParser(
            $handler,
            new SubtitleFileReader($logger, new SubtitleTextNormalizer($logger)),
            $srt,
            new AssParsingRule($lines, $strings),
            new VttParsingRule($srt, $handler),
        );
        $file = new SubtitleFile($path, new SubtitleCleanerFileData());
        $parsed = $parser->parseFile($file);
        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());

        return $file;
    }

    /** @return list<array{int, int, string}> */
    private static function cuesOf(SubtitleFile $file): array
    {
        return array_map(
            static fn(SubtitleLine $line): array => [(int) round($line->getStartTime() * 1000), (int) round($line->getEndTime() * 1000), $line->getText()],
            array_values($file->getLines()),
        );
    }

    private static function vttTime(int $milliseconds): string
    {
        $time = sprintf('%02d:%02d.%03d', intdiv($milliseconds, 60_000) % 60, intdiv($milliseconds, 1000) % 60, $milliseconds % 1000);

        return $milliseconds >= 3_600_000 ? sprintf('%02d:', intdiv($milliseconds, 3_600_000)) . $time : $time;
    }
}
