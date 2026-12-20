<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Fixing\CueLossGuard;
use App\MediaProcessing\Subtitles\Fixing\FixReason;
use App\MediaProcessing\Subtitles\Fixing\FixStep;
use App\MediaProcessing\Subtitles\Fixing\SubFixerFileOutcome;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerRunner;
use App\MediaProcessing\Subtitles\LegacyEncoding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SubFixerPipelines;
use Tests\Support\Subtitles\SrtReaderEdgeCases;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * SubFixerRunner over one file: what it returns, what it says about an encoding or a file with
 * no cues, and that it writes nothing.
 *
 * The pipeline's transformation output is frozen by SubFixerGoldenTest.
 */
final class SubFixerRunnerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir = '';
    private SubFixerRunner $runner;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('subfixer-runner');
        $this->runner = new SubFixerRunner(
            SubFixerPipelines::factory(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );
    }

    private function copyFixture(string $fixture): string
    {
        $path = $this->tempDir . '/' . $fixture;
        copy(SubFixerGoldenTest::inputPath($fixture), $path);

        return $path;
    }

    /** The file holds the same bytes afterward, whatever the fix made of it. */
    private function fix(string $path, ?SubFixerOptions $options = null): SubFixerFileOutcome
    {
        $before = file_get_contents($path);

        $result = $this->runner->fixFile($path, $options ?? new SubFixerOptions());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($before, file_get_contents($path), 'The runner wrote the file it was given.');

        return $result->getValue();
    }

    /**
     * Fix Subtitle Files fixes a staged copy whose name holds a unique segment where the language
     * was, so the English OCR repairs follow the name of the subtitle the copy stands for: a German
     * sidecar keeps its l', and a Middle English one, which some releases tag English subtitles
     * with, takes them, whatever the text reads as.
     */
    public function testAStagedCopyTakesTheLanguageOfTheSubtitleItStandsFor(): void
    {
        $text = "1\n00:00:01,000 --> 00:00:04,000\nl'm going home now.\n\n2\n00:00:05,000 --> 00:00:08,000\nWhere is the station?\n";
        $copy = $this->tempDir . '/Movie (2020).a1b2c3d4.srt';
        file_put_contents($copy, $text);

        $german = $this->runner->fixFile($copy, new SubFixerOptions(), null, $this->tempDir . '/Movie (2020).de.srt');
        $middleEnglish = $this->runner->fixFile($copy, new SubFixerOptions(), null, $this->tempDir . '/Movie (2020).enm.srt');

        self::assertTrue($german->isSuccess(), $german->getMessage());
        self::assertTrue($middleEnglish->isSuccess(), $middleEnglish->getMessage());
        self::assertStringContainsString("l'm going home", $german->getValue()->srtText);
        self::assertStringContainsString("I'm going home", $middleEnglish->getValue()->srtText);
    }

    /** The preview's front door fixes the same bytes the task's does, without the file. */
    public function testFixTextMatchesFixFileOnEveryFixture(): void
    {
        foreach (SubFixerGoldenTest::fixtures() as $fixture) {
            $path = $this->copyFixture($fixture);
            $source = (string) file_get_contents($path);

            $fromFile = $this->runner->fixFile($path, new SubFixerOptions());
            $fromText = $this->runner->fixText($source, $this->tempDir . '/elsewhere/' . $fixture, new SubFixerOptions());

            self::assertTrue($fromFile->isSuccess(), $fromFile->getMessage());
            self::assertTrue($fromText->isSuccess(), $fromText->getMessage());
            self::assertSame($fromFile->getValue()->srtText, $fromText->getValue()->srtText, $fixture);
            self::assertEquals($fromFile->getValue()->provenance, $fromText->getValue()->provenance, $fixture);
            self::assertSame($source, file_get_contents($path));
            // Nobody reads the report of a preview, and that of a long subtitle takes more memory than its cues.
            self::assertSame(['', []], [$fromText->getValue()->console, $fromText->getValue()->reportSections], $fixture);
        }
    }

    /**
     * Every source cue lands in an output cue or a dropped one, because a merge hands its
     * sources on and only the finalizer drops a cue.
     */
    public function testEverySourceCueIsAccountedForAndEveryOutputCueIsTraced(): void
    {
        foreach (SubFixerGoldenTest::fixtures() as $fixture) {
            $source = (string) file_get_contents(SubFixerGoldenTest::inputPath($fixture));

            $provenance = $this->runner->fixText($source, $fixture, new SubFixerOptions())->getValue()->provenance;

            $named = [];
            foreach ([...$provenance->outputCues, ...$provenance->droppedCues] as $cue) {
                self::assertNotSame([], $cue->sourceIndexes, $fixture);
                $named = [...$named, ...$cue->sourceIndexes];
            }
            $parsed = array_map(static fn($cue): int => $cue->index, $provenance->sourceCues);
            self::assertSame([], array_diff($named, $parsed), $fixture . ' names a cue it never parsed.');
            self::assertSame([], array_diff($parsed, $named), $fixture . ' lost a source cue.');
            self::assertSame(range(1, count($provenance->outputCues)), array_map(static fn($cue): int => $cue->index, $provenance->outputCues));
        }
    }

    public function testAMergedCueNamesBothSourcesAndTheMergeStep(): void
    {
        $source = (string) file_get_contents(SubFixerGoldenTest::inputPath('05-too-fast.srt'));

        $outputs = $this->runner->fixText($source, '05-too-fast.srt', new SubFixerOptions())->getValue()->provenance->outputCues;

        $merged = array_values(array_filter($outputs, static fn($cue): bool => $cue->sourceIndexes === [5, 6, 7]));
        self::assertCount(1, $merged);
        self::assertSame(FixReason::DuplicatesMerged, $merged[0]->steps[0]->reason);
        self::assertTrue($merged[0]->steps[0]->touches(FixStep::STRUCTURE));
    }

    public function testAMissingFileIsAFailure(): void
    {
        $result = $this->runner->fixFile($this->tempDir . '/does-not-exist.srt', new SubFixerOptions());

        self::assertTrue($result->isFailure());
    }

    public function testThePilcrowStaysWhenOtherLyricMarkersAreOff(): void
    {
        $path = $this->tempDir . '/markers.srt';
        file_put_contents($path, "1\n00:00:01,000 --> 00:00:03,000\n¶ Sing along ¶\n\n"
            . "2\n00:00:04,000 --> 00:00:06,000\nHello there.\n");

        $outcome = $this->fix($path, new SubFixerOptions(['other-lyric-markers' => false]));

        self::assertStringContainsString('¶ Sing along ¶', $outcome->srtText);
    }

    // Files that hold no SubRip cues

    /** An ASS script with a .srt extension, and a file with no cues at all. */
    #[DataProvider('cuelessTexts')]
    public function testAFileWithNoCuesLeavesNothingTheGuardWouldInstall(string $contents): void
    {
        $path = $this->tempDir . '/mislabeled.srt';
        file_put_contents($path, $contents);

        $outcome = $this->fix($path);

        self::assertSame(0, $outcome->newTotalLines);
        self::assertNotNull(CueLossGuard::refusal(0, $outcome->newTotalLines));
        self::assertStringNotContainsString('could not scan', $outcome->console);
    }

    /** @return iterable<string, array{string}> */
    public static function cuelessTexts(): iterable
    {
        yield 'an ASS script' => ["\xEF\xBB\xBF[Script Info]\nTitle: Default\nScriptType: v4.00+\n\n"
            . "[Events]\nFormat: Layer, Start, End, Text\nDialogue: 0,0:00:01.00,0:00:04.00,Hello there.\n"];
        yield 'no cues' => ["this file has a .srt name\nbut contains no cues at all\n"];
    }

    /** A cue with no terminator blows PCRE's backtrack limit, which is not a file with no cues. */
    public function testATenMegabyteCueIsReportedAsAScanFailure(): void
    {
        $path = $this->tempDir . '/enormous-cue.srt';
        file_put_contents($path, "1\n00:00:01,000 --> 00:00:02,000\n" . str_repeat('a', 10 * 1024 * 1024) . "\n");

        $outcome = $this->fix($path);

        self::assertSame(0, $outcome->newTotalLines);
        self::assertStringContainsString('could not scan enormous-cue.srt', $outcome->console);
        self::assertStringContainsString('Backtrack limit exhausted', $outcome->console);
    }

    /**
     * The container memoizes the runner, so one process calls it many times with different
     * options. A run with other options changes nothing in the run after it.
     */
    public function testAnInterleavedRunWithOtherOptionsDoesNotDisturbItsNeighbors(): void
    {
        $path = $this->copyFixture('05-too-fast.srt');

        $baseline = $this->fix($path);
        $divergent = $this->fix($path, new SubFixerOptions(['only-merge-duplicate' => true]));
        $repeat = $this->fix($path);

        self::assertNotSame($baseline->srtText, $divergent->srtText);
        self::assertSame($baseline->srtText, $repeat->srtText);
        self::assertSame($baseline->reportSections, $repeat->reportSections);
        self::assertSame($baseline->console, $repeat->console);
    }

    // A subtitle that is not valid UTF-8

    // Scene .srt files are still routinely CP1252. PCRE refuses a /u pattern on invalid UTF-8
    // and answers null, which reads as a cue that cleaned away to nothing. The reader
    // therefore converts first, through SrtFile::toUtf8().

    /** A cue file whose non-ASCII bytes are CP1252, not UTF-8. */
    private function writeCp1252File(string $name = 'legacy.srt'): string
    {
        $path = $this->tempDir . '/' . $name;
        // "Café" and "déjà vu" in CP1252: 0xE9 = é, 0xE0 = à.
        $contents = "1\n00:00:01,000 --> 00:00:03,000\nCaf\xE9 ouvert toute la nuit\n\n"
            . "2\n00:00:04,000 --> 00:00:06,000\nPlain ascii line\n\n"
            . "3\n00:00:07,000 --> 00:00:09,000\nD\xE9j\xE0 vu\n\n";
        file_put_contents($path, $contents);
        self::assertFalse(mb_check_encoding($contents, 'UTF-8'));

        return $path;
    }

    public function testACp1252SubtitleKeepsEveryCueAndBecomesValidUtf8(): void
    {
        $outcome = $this->fix($this->writeCp1252File());

        self::assertSame(3, substr_count($outcome->srtText, ' --> '));
        self::assertTrue(mb_check_encoding($outcome->srtText, 'UTF-8'));
        self::assertStringContainsString('Plain ascii line', $outcome->srtText);
        self::assertStringContainsString('Café ouvert toute la nuit', $outcome->srtText);
        self::assertStringContainsString('Déjà vu', $outcome->srtText);
        self::assertStringContainsString('not valid UTF-8', $outcome->console);
    }

    public function testAWindows1251SubtitleIsFixedInCyrillic(): void
    {
        $path = $this->tempDir . '/Movie.srt';
        file_put_contents($path, "1\n00:00:01,000 --> 00:00:03,000\n" . iconv('UTF-8', 'CP1251', "Привет, как дела?\nЯ не знаю, где он.") . "\n");

        $outcome = $this->fix($path);

        self::assertStringContainsString("Привет, как дела?", $outcome->srtText);
        self::assertStringContainsString('read as Windows-1251', $outcome->console);
    }

    public function testASubtitleWhoseCodePageIsAGuessIsNotFixed(): void
    {
        $path = $this->tempDir . '/Movie.srt';
        file_put_contents($path, "1\n00:00:01,000 --> 00:00:03,000\n" . iconv('UTF-8', 'CP1253', "Γεια σου, τι κάνεις;\nΔεν ξέρω πού είναι.\nΑυτό έγινε πριν πολύ καιρό.") . "\n");

        $result = $this->runner->fixFile($path, new SubFixerOptions([]));

        self::assertTrue($result->isFailure());
        self::assertSame(LegacyEncoding::UNSURE, $result->getMessage());
    }

    public function testAValidUtf8SubtitleIsNotAnnouncedAsConverted(): void
    {
        $outcome = $this->fix($this->copyFixture('01-sdh.srt'));

        self::assertStringNotContainsString('not valid UTF-8', $outcome->console);
    }

    // The reader edge cases

    /** @return array<string, array{string, list<array{int, int, string}>}> */
    public static function readerEdgeCases(): array
    {
        return SrtReaderEdgeCases::cases();
    }

    /** @param list<array{int, int, string}> $expected */
    #[DataProvider('readerEdgeCases')]
    public function testFixTextMatchesFixFileOnAReaderEdgeCase(string $source, array $expected): void
    {
        $path = $this->tempDir . '/edge.srt';
        file_put_contents($path, $source);

        $fromFile = $this->runner->fixFile($path, new SubFixerOptions());
        $fromText = $this->runner->fixText($source, $path, new SubFixerOptions());

        self::assertTrue($fromFile->isSuccess(), $fromFile->getMessage());
        self::assertTrue($fromText->isSuccess(), $fromText->getMessage());
        self::assertSame($fromFile->getValue()->srtText, $fromText->getValue()->srtText);
        self::assertSame(count(array_filter(array_column($expected, 2))), $fromFile->getValue()->newTotalLines);
    }

    public function testAUtf16SubtitleIsAnnouncedAsConverted(): void
    {
        $path = $this->tempDir . '/wide.srt';
        file_put_contents($path, SrtReaderEdgeCases::cases()['UTF-16LE with a byte order mark'][0]);

        $outcome = $this->fix($path);

        self::assertStringContainsString('Converted a UTF-16LE subtitle to UTF-8.', $outcome->console);
        self::assertStringNotContainsString('not valid UTF-8', $outcome->console);
    }
}
