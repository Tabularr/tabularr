<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Fixing\SubFixerFileOutcome;
use App\MediaProcessing\Subtitles\Fixing\SubFixerRunner;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTaskOptionsMapper;
use App\Tasks\User\Subtitles\FixBuiltInPresets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SubFixerPipelines;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Characterization tests for the SubFixer pipeline. They pin output, not correctness.
 *
 * The files under tests/Fixtures/SubFixer/expected/ are whatever the untouched code
 * produced on 2026-07-16. Wrong-looking output was still committed verbatim. Later
 * restructures prove they changed nothing by keeping these goldens green.
 *
 * To regenerate after an approved behavior change:
 *
 *     SUBFIXER_GOLDEN_REGEN=1 vendor/bin/phpunit tests/Unit/MediaProcessing/Subtitles/Fixing/SubFixerGoldenTest.php
 *
 * Review the resulting diff cue by cue before committing it.
 *
 * Each case runs through the entry point Fix Subtitle Files uses. The profile's task options
 * go through {@see SubFixerTaskOptionsMapper}, and {@see SubFixerRunner::fixFile()} returns the
 * text and the console. FixSubtitleFilesTest compares the file the task writes with the same
 * goldens.
 *
 * Known coverage gaps:
 *  - `remove_chinese_characters` has no fixture. Han characters are forbidden in this
 *    repo. Its \p{Han} strip is not frozen here.
 *  - `remove_translator_notes` runs only in "everything-on", beside `parenthesis_to_sdh`.
 *    {@see TranslatorNoteRemovalTest} covers each alone and pins that removal runs first.
 */
final class SubFixerGoldenTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** Every fixture under tests/Fixtures/SubFixer/input/. */
    private const array FIXTURES = [
        '01-sdh.srt',
        '02-music.srt',
        '03-dash-dialog.srt',
        '04-line-breaks.srt',
        '05-too-fast.srt',
        '06-overlap-an8.srt',
        '07-crlf-bom.srt',
        '08-long-duration.srt',
    ];

    /** The fixtures a second fix still changes, with the cause. */
    private const array SECOND_FIX_CHANGES = [
        '05-too-fast.srt' => 'Merge Fast Cues merges two cues Split Long Cues made from one, and splits them again.',
    ];

    private ?string $tempDir = null;

    protected function tearDown(): void
    {
        if ($this->tempDir !== null && is_dir($this->tempDir)) {
            self::removeTree($this->tempDir);
        }
        $this->tempDir = null;

        parent::tearDown();
    }

    private static function removeTree(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $path) {
            is_dir($path) ? self::removeTree($path) : unlink($path);
        }
        rmdir($dir);
    }

    #[DataProvider('goldenProvider')]
    public function testPipelineOutputMatchesGolden(string $profile, string $fixture): void
    {
        $actual = $this->runPipeline($profile, $fixture)['srt'];
        $goldenPath = self::goldenPath($profile, $fixture);

        if (getenv('SUBFIXER_GOLDEN_REGEN') === '1') {
            $dir = dirname($goldenPath);
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }
            file_put_contents($goldenPath, $actual);
            self::fail(
                'goldens regenerated — re-run without SUBFIXER_GOLDEN_REGEN=1. '
                . 'Review the diff cue-by-cue before committing: ' . $goldenPath,
            );
        }

        self::assertFileExists(
            $goldenPath,
            'Missing golden for ' . $profile . '/' . $fixture
            . '. Generate it with SUBFIXER_GOLDEN_REGEN=1.',
        );

        $expected = file_get_contents($goldenPath);
        self::assertIsString($expected);

        self::assertSame(
            $expected,
            $actual,
            'SubFixer output changed for profile "' . $profile . '", fixture "' . $fixture . '". '
            . 'If this change is deliberate and approved, regenerate the goldens; '
            . 'otherwise the restructuring altered behavior.',
        );
    }

    /**
     * Freezes everything the pipeline *prints*, which the SRT goldens do not cover.
     *
     * The SRT goldens stay green through a rewrite that mangles every warning, report and
     * progress line, because none of that reaches the `.srt`.
     *
     * What is frozen is the current behavior, warts and all, including the debug
     * `PREG_REPLACE` traces and their `file (line)` labels. Console cosmetics are
     * allowed to change deliberately; regenerate then, and read the diff.
     */
    /**
     * A second Fix of each golden with the same options changes nothing.
     *
     * A fixture in SECOND_FIX_CHANGES still changes, for the cause it names. Its case fails
     * once the cause is fixed, so the entry goes with it.
     */
    #[DataProvider('goldenProvider')]
    public function testASecondFixOfTheGoldenChangesNothing(string $profile, string $fixture): void
    {
        $this->tempDir = $this->createTemporaryDirectory('subfixer-twice');
        $workFile = $this->tempDir . '/' . $fixture;
        copy(self::goldenPath($profile, $fixture), $workFile);
        $golden = (string) file_get_contents(self::goldenPath($profile, $fixture));

        $twice = self::fix(self::runner(), self::profiles()[$profile], $workFile)->srtText;

        $cause = self::SECOND_FIX_CHANGES[$fixture] ?? null;
        if ($cause !== null && $profile !== 'standard' && $profile !== 'only-merge-duplicate') {
            self::assertNotSame($golden, $twice, 'A second fix no longer changes it, so its entry goes: ' . $cause);

            return;
        }
        self::assertSame($golden, $twice);
    }

    #[DataProvider('goldenProvider')]
    public function testConsoleOutputMatchesGolden(string $profile, string $fixture): void
    {
        $actual = $this->runPipeline($profile, $fixture)['console'];
        $goldenPath = self::consoleGoldenPath($profile, $fixture);

        if (getenv('SUBFIXER_GOLDEN_REGEN') === '1') {
            $dir = dirname($goldenPath);
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }
            file_put_contents($goldenPath, $actual);
            self::fail(
                'console goldens regenerated — re-run without SUBFIXER_GOLDEN_REGEN=1. '
                . 'Review the diff before committing: ' . $goldenPath,
            );
        }

        self::assertFileExists(
            $goldenPath,
            'Missing console golden for ' . $profile . '/' . $fixture
            . '. Generate it with SUBFIXER_GOLDEN_REGEN=1.',
        );

        $expected = file_get_contents($goldenPath);
        self::assertIsString($expected);

        self::assertSame(
            self::normalizeEol($expected),
            self::normalizeEol($actual),
            'SubFixer console output changed for profile "' . $profile . '", fixture "'
            . $fixture . '". The SRT may still be identical — this catches the report, '
            . 'warning and progress text that the SRT goldens cannot see.',
        );
    }

    /**
     * A console golden that captured nothing would compare equal to itself forever,
     * exactly like an empty SRT golden would.
     */
    #[DataProvider('goldenProvider')]
    public function testConsoleGoldenIsPlausibleTranscript(string $profile, string $fixture): void
    {
        if (getenv('SUBFIXER_GOLDEN_REGEN') === '1') {
            self::markTestSkipped('regenerating goldens');
        }

        $goldenPath = self::consoleGoldenPath($profile, $fixture);
        self::assertFileExists($goldenPath);

        $golden = file_get_contents($goldenPath);
        self::assertIsString($golden);
        self::assertNotSame('', trim($golden), 'Console golden is empty — the harness captured nothing.');

        foreach (['Fatal error', 'Stack trace', 'Uncaught'] as $noise) {
            self::assertStringNotContainsString(
                $noise,
                $golden,
                'Console golden contains PHP runtime-error text — the harness is broken.',
            );
        }

        self::assertStringContainsString(
            'SRT retiming',
            $golden,
            'Console golden is missing the banner SrtFile::process() always prints.',
        );

        // The absolute temp path must have been normalized away, or the golden would
        // encode one machine's random directory and fail on the next run.
        self::assertStringContainsString('<FILE>', $golden, 'Path placeholder missing — normalization did not fire.');
        self::assertStringNotContainsString(
            'subfixer-golden-',
            $golden,
            'Console golden leaked the harness temp directory.',
        );
    }

    /**
     * The goldens are only meaningful if they are real SRT. A harness that
     * accidentally captured a PHP warning or an empty string would still
     * compare equal to itself forever, so assert the shape directly.
     */
    #[DataProvider('goldenProvider')]
    public function testGoldenIsPlausibleSrt(string $profile, string $fixture): void
    {
        if (getenv('SUBFIXER_GOLDEN_REGEN') === '1') {
            self::markTestSkipped('regenerating goldens');
        }

        $goldenPath = self::goldenPath($profile, $fixture);
        self::assertFileExists($goldenPath);

        $golden = file_get_contents($goldenPath);
        self::assertIsString($golden);
        self::assertNotSame('', trim($golden), 'Golden is empty — the harness captured nothing.');

        foreach (['Warning:', 'Fatal error', 'Notice:', 'Deprecated:', 'Stack trace'] as $noise) {
            self::assertStringNotContainsString(
                $noise,
                $golden,
                'Golden contains PHP runtime-error text — the harness is broken, not the fixture.',
            );
        }

        // Cues are "<index>\n<start> --> <end>\n<text>\n\n" with 1-based
        // sequential indexes.
        $blocks = preg_split('/\n\n/', rtrim($golden, "\n"));
        self::assertIsArray($blocks);

        foreach ($blocks as $i => $block) {
            $lines = explode("\n", $block);
            self::assertSame(
                (string) ($i + 1),
                $lines[0],
                'Cue indexes must be sequential and 1-based; block ' . $i . ' of ' . $fixture,
            );
            self::assertMatchesRegularExpression(
                '/^\d{2}:\d{2}:\d{2},\d{3} --> \d{2}:\d{2}:\d{2},\d{3}$/',
                $lines[1] ?? '',
                'Cue ' . ($i + 1) . ' of ' . $fixture . ' has a malformed timestamp line',
            );
            self::assertNotSame('', trim(implode('', array_slice($lines, 2))), 'Cue ' . ($i + 1) . ' has no text');
        }
    }

    /**
     * One runner fixes every fixture in turn, as a worker draining a batch does, and each
     * file still matches its isolated golden. A plugin that kept state between files fails here.
     */
    public function testBatchRunMatchesIsolatedGoldens(): void
    {
        if (getenv('SUBFIXER_GOLDEN_REGEN') === '1') {
            self::markTestSkipped('regenerating goldens');
        }

        foreach ($this->fixEveryFixture() as $fixture => $outcome) {
            $golden = file_get_contents(self::goldenPath('defaults', $fixture));
            self::assertIsString($golden);
            self::assertSame(
                $golden,
                $outcome->srtText,
                'Batch run diverged from the isolated golden for ' . $fixture
                . '. A plugin is leaking state across files.',
            );
        }
    }

    /**
     * The findings of every fixture, which the task puts in the job log.
     *
     * The console goldens cannot reach the report buffers. The global-report golden holds each
     * buffer over all the fixtures under a banner, so the sections are laid out as it has them
     * and compared up to its totals, which each file's console golden holds.
     */
    public function testReportSectionsMatchGolden(): void
    {
        $banners = [
            'Duration Too Long'            => '-            Long durations                 -',
            'Overlapping'                  => '-               Overlaps                    -',
            'Too Unbalanced'               => '-             Line imbalance                -',
            'Too Many Characters'          => '-          Long lines                       -',
            'Too Many Characters In Break' => '-      Long line breaks                     -',
            'Too Fast'                     => '-                Fast lines                 -',
            'Moved Lines Up'               => '-            Lines moved up                 -',
            'Unfixable'                    => '-               Unfixable lines             -',
        ];
        $bodies = array_fill_keys(array_keys($banners), '');
        $newLines = 0;
        foreach ($this->fixEveryFixture() as $outcome) {
            $newLines += $outcome->newTotalLines;
            foreach ($outcome->reportSections as $title => $body) {
                self::assertArrayHasKey($title, $banners, 'A report section has no banner in the golden.');
                $bodies[$title] .= $body;
            }
        }

        $rule = str_repeat('-', 45);
        $actual = "\n";
        foreach (array_filter($bodies) as $title => $body) {
            $actual .= "\n\n\e[0;32;40m" . $rule . "\n" . $banners[$title] . "\n" . $rule . "\n\e[0m\n" . trim($body) . "\n";
        }

        $golden = file_get_contents(self::fixtureRoot() . '/expected-console/global-report.txt');
        self::assertIsString($golden);
        $golden = self::normalizeEol($golden);
        $totals = strpos($golden, "\n\n\e[0;32;40m" . $rule . "\n-                                           -\n");
        self::assertIsInt($totals, 'The golden has no totals table.');

        // The sections are written again, and the totals table keeps its rows but the count of
        // new lines, which is the one figure this test reads from it.
        if (getenv('SUBFIXER_GOLDEN_REGEN') === '1') {
            $label = str_pad('New lines', 32);
            $table = (string) preg_replace('/' . preg_quote($label, '/') . '\d+ /', $label . $newLines . ' ', substr($golden, $totals), 1);
            file_put_contents(self::fixtureRoot() . '/expected-console/global-report.txt', self::normalizeEol($actual) . $table);
            self::fail('The report golden was regenerated. Run the test again without SUBFIXER_GOLDEN_REGEN=1, and review the diff.');
        }

        self::assertSame(substr($golden, 0, $totals), self::normalizeEol($actual), 'The report sections changed.');
        self::assertStringContainsString(str_pad('New lines', 32) . $newLines . ' ', substr($golden, $totals));
    }

    /** @return array<string, SubFixerFileOutcome> Each fixture's outcome, from one runner. */
    private function fixEveryFixture(): array
    {
        $this->tempDir = $this->createTemporaryDirectory('subfixer-batch');
        $runner = self::runner();
        $outcomes = [];
        foreach (self::FIXTURES as $fixture) {
            $workFile = $this->tempDir . '/' . $fixture;
            copy(self::inputPath($fixture), $workFile);
            $outcomes[$fixture] = self::fix($runner, self::profiles()['defaults'], $workFile);
        }

        return $outcomes;
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function goldenProvider(): iterable
    {
        foreach (array_keys(self::profiles()) as $profile) {
            foreach (self::FIXTURES as $fixture) {
                yield $profile . ' / ' . $fixture => [$profile, $fixture];
            }
        }
    }

    /**
     * The option profiles, as task options.
     *
     * A run that leaves an option out takes the task default, so every profile but "standard"
     * starts from a full set of toggles. SubFixerTaskOptionsMapperTest holds that "defaults"
     * spells the defaults of SubFixerOptions.
     *
     * @return array<string, array<string, bool|float|int>>
     */
    private static function profiles(): array
    {
        $defaults = FixBuiltInPresets::ONE_LINE_RESHAPE;

        return [
            'defaults'              => $defaults,
            'shorten-long-duration' => [...$defaults, 'shorten_long_duration' => true],
            'only-merge-duplicate'  => [...$defaults, 'only_merge_duplicate' => true],
            // The task's standard defaults, which only repair, with Keep Line Breaks on.
            'standard'              => [],
            'everything-on'         => [
                ...$defaults,
                'equals_to_notes'           => true,
                'remove_chinese_characters' => true,
                'parenthesis_to_sdh'        => true,
                'italics_to_sdh'            => true,
                'remove_translator_notes'   => true,
                'shorten_long_duration'     => true,
                'join_dialogue'             => true,
                'keep_line_breaks'          => true,
            ],
        ];
    }

    /**
     * Run one fixture and return the SRT text and everything printed.
     *
     * @return array{srt: string, console: string}
     */
    private function runPipeline(string $profile, string $fixture): array
    {
        $profiles = self::profiles();
        self::assertArrayHasKey($profile, $profiles);

        // Work on a copy, so a golden run can never change the committed fixtures.
        $this->tempDir = $this->createTemporaryDirectory('subfixer-golden');
        $workFile = $this->tempDir . '/' . $fixture;
        copy(self::inputPath($fixture), $workFile);

        $outcome = self::fix(self::runner(), $profiles[$profile], $workFile);
        self::assertFileEquals(self::inputPath($fixture), $workFile, 'The runner wrote the file it was given.');

        return [
            'srt'     => $outcome->srtText,
            'console' => self::normalizeConsole($outcome->console, $workFile),
        ];
    }

    private static function runner(): SubFixerRunner
    {
        return new SubFixerRunner(
            SubFixerPipelines::factory(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );
    }

    /** @param array<string, bool|float|int> $taskOptions */
    private static function fix(SubFixerRunner $runner, array $taskOptions, string $file): SubFixerFileOutcome
    {
        $result = $runner->fixFile($file, (new SubFixerTaskOptionsMapper())->map($taskOptions));
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /**
     * Two things in the transcript are not behavior, and both are normalized away.
     *
     * 1. The working path. SrtFile::process() prints the absolute path it is
     *    working on, and the harness uses a fresh random temp directory every run.
     *    Both separator spellings are replaced because sys_get_temp_dir() returns a
     *    backslash path that the harness then extends with forward slashes, so the
     *    result is genuinely mixed and platform-dependent.
     *
     * 2. Source line numbers in the debug traces. The PREG_REPLACE traces label
     *    themselves `In Code: (SomeFile.php (123))` via `basename(__FILE__)` and
     *    `__LINE__`. The line number shifts whenever anyone edits the file above that
     *    statement. Adding a constructor argument to a plugin would "fail" 47
     *    assertions here without changing a single byte of behavior. The number is
     *    noise, so it becomes `(N)`.
     *
     *    The file name is deliberately kept. It says which stage of the pipeline
     *    rewrote the cue, which is real information, and it only changes when code
     *    moves between files. Exactly the event worth surfacing for review rather
     *    than absorbing silently.
     */
    /**
     * Line endings, for the CONSOLE goldens only.
     *
     *  The console goldens are on disk with CRLF and the printer writes `PHP_EOL`, so the two
     * agree on Windows and disagree on every byte-terminated line on Linux. 33 of these cases
     * failed on a Debian checkout, which also meant Infection could not mutate
     * `src/MediaProcessing/Subtitles/Fixing` there at all: it needs a green initial run. The
     * files stay exactly as they are (`.gitattributes` marks `tests/Fixtures/**` `-text` because
     * SubRip line endings are content) and `SUBFIXER_GOLDEN_REGEN=1` still writes whatever the
     * host's `PHP_EOL` is; only the comparison stops caring.
     *
     *  The SRT goldens are deliberately NOT put through this. Their line endings ARE the
     * contract. SubRip is a CRLF format and the serializer writes `\n` explicitly, never
     * `PHP_EOL`, so those comparisons are already platform-independent and normalizing them
     * would only blind them to a serializer that started following the host instead.
     *
     *  Every CR is DELETED rather than folded into an LF, and `07-crlf-bom.srt` is why.
     * That fixture's input carries CRLF, so four carriage returns reach the transcript as
     * CONTENT, mid-line, in the middle of the color escapes that quote the cue. On Windows one
     * of them is followed by the `PHP_EOL` terminator and the bytes are `\r` + `\r\n`; on Linux the
     * same content CR is followed by `\n` and the bytes are `\r\n`. A `\r\n`. `\n` rule cannot tell
     * the two apart. It eats the content CR on Linux and leaves one behind on Windows, which is
     * one blank line of difference and the single case still red after the first attempt.
     * Dropping every CR makes both hosts agree, at the price of not seeing a stray CR in console
     * text. Nothing reads those; the SRT goldens, where a CR IS the contract, keep them.
     *
     * What is given up: a change that swapped the printer's `PHP_EOL` for a hardcoded ending
     * no longer fails here. That is the same fact as "these goldens do not pin the host's line
     * ending", which is the point.
     */
    private static function normalizeEol(string $text): string
    {
        return str_replace("\r", '', $text);
    }

    private static function normalizeConsole(string $console, string $workFile): string
    {
        $console = str_replace(
            [str_replace('/', DIRECTORY_SEPARATOR, $workFile), $workFile],
            '<FILE>',
            $console,
        );

        return (string) preg_replace('/(\.php) \(\d+\)/', '$1 (N)', $console);
    }

    public static function inputPath(string $fixture): string
    {
        return self::fixtureRoot() . '/input/' . $fixture;
    }

    /**
     * The fixture list, for other suites that must cover the same inputs.
     *
     * Shared rather than copied so a fixture added here is automatically exercised by
     * FixSubtitleFilesTest's cross-check too.
     *
     * @return list<string>
     */
    public static function fixtures(): array
    {
        return self::FIXTURES;
    }

    /**
     * A golden's path, for the cross-check in FixSubtitleFilesTest.
     *
     * That test compares the file the task writes with the same goldens.
     */
    public static function goldenPathFor(string $profile, string $fixture): string
    {
        return self::goldenPath($profile, $fixture);
    }

    private static function goldenPath(string $profile, string $fixture): string
    {
        return self::fixtureRoot() . '/expected/' . $profile . '/' . $fixture;
    }

    private static function consoleGoldenPath(string $profile, string $fixture): string
    {
        return self::fixtureRoot() . '/expected-console/' . $profile . '/' . $fixture . '.txt';
    }

    /** tests/Unit/MediaProcessing/Subtitles/Fixing -> tests/Fixtures/SubFixer */
    private static function fixtureRoot(): string
    {
        return dirname(__DIR__, 4) . '/Fixtures/SubFixer';
    }
}
