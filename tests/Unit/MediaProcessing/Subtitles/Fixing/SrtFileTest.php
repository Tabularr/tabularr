<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\SrtFile;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerPipeline;
use App\MediaProcessing\Subtitles\Fixing\SubFixerPipelineFactory;
use App\MediaProcessing\Subtitles\Fixing\TracedCue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SubFixerPipelines;
use Tests\Support\Subtitles\SrtReaderEdgeCases;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * SrtFile is the per-file SubFixer model: it parses a .srt off disk into cues,
 * exposes them for the plugins to mutate, and serializes the survivors back to
 * SRT text. These tests pin that round-trip INTENT (not the exact bytes. The
 * golden tests already freeze those): a real 3-cue file parses to 3 accessible
 * cues, and the serialized output carries each cue's text and SRT timing arrows.
 *
 * A real pipeline is built via {@see SubFixerPipelineFactory}; every transform
 * toggle is switched off so the run stays close to a pass-through and the pinned
 * facts are structural (cue count, text content, "-->" arrows) rather than the
 * output of any one plugin.
 */
final class SrtFileTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SubFixerPipelineFactory $factory;
    private SubFixerPipeline $pipeline;

    protected function setUp(): void
    {
        // Everything that would reshape cues is off, so process() is a parse.
        // Access. Serialize round-trip.
        $options = new SubFixerOptions([
            'modify-lines'         => 0,
            'split-long-lines'     => 0,
            'break-long-lines'     => 0,
            'merge-too-fast'       => 0,
            'merge-overlapping'    => 0,
            'move-sdh-up'          => 0,
            'move-lyrics-up'       => 0,
            'bring-uncrowded-down' => 0,
        ]);

        $this->factory = SubFixerPipelines::factory();
        $result = $this->factory->create($options);
        self::assertTrue($result->isSuccess(), 'pipeline failed to build');
        /** @var SubFixerPipeline $pipeline */
        $pipeline = $result->getValue();
        $this->pipeline = $pipeline;
    }

    /** @return iterable<string, array{string}> */
    public static function textsThatOnceTookTheSquareOfTheirLength(): iterable
    {
        $time = '00:00:01,000';
        yield 'a line of arrows that never ends' => [str_repeat($time . '-->', 70_000)];
        yield 'cues with a long run of spaces each' => [str_repeat($time . '-->' . $time . "\nHi" . str_repeat(' ', 250) . "x\n\n", 30_000)];
    }

    #[DataProvider('textsThatOnceTookTheSquareOfTheirLength')]
    public function testTheCuePatternTakesTimeInProportionToTheText(string $text): void
    {
        $started = hrtime(true);
        $matched = preg_match_all(SrtFile::CUE_PATTERN, $text);

        self::assertNotFalse($matched);
        self::assertLessThan(5.0, (hrtime(true) - $started) / 1e9);
    }

    // Parse. Access. Serialize

    public function testProcessParsesCuesAndSerializesThemBack(): void
    {
        $path = $this->writeSrt(
            "1\n00:00:01,000 --> 00:00:03,000\nHello world.\n\n"
            . "2\n00:00:05,000 --> 00:00:07,000\nSecond cue here.\n\n"
            . "3\n00:00:09,000 --> 00:00:11,000\nThird and final line.\n",
        );

        $srtFile = $this->factory->createSrtFile($this->pipeline, $path);

        // process() prints a full report; swallow it.
        ob_start();
        try {
            $srtFile->process();
        } finally {
            ob_get_clean();
        }

        // Line access: the three cues were parsed and are reachable.
        $lines = $srtFile->getLines();
        $this->assertCount(3, $lines);
        $lines = array_values($lines);
        $this->assertStringContainsString('Hello', $lines[0]->getText());
        $this->assertStringContainsString('Second', $lines[1]->getText());
        $this->assertStringContainsString('Third', $lines[2]->getText());

        // Serialize: the written SRT text round-trips content and timing arrows.
        $this->assertStringContainsString('-->', $srtFile->srtText);
        $this->assertStringContainsString('Hello world.', $srtFile->srtText);
        $this->assertStringContainsString('Third and final line.', $srtFile->srtText);
        $this->assertSame(3, substr_count($srtFile->srtText, '-->'));
    }

    public function testOtherLyricMarkersCanBeDisabledIndependentlyOfEqualsSigns(): void
    {
        foreach (['#', '*', '¶', '~'] as $marker) {
            $source = $marker . ' Sing along ' . $marker;
            self::assertStringContainsString('♪', $this->fixMarker($source, []), $marker . ' should convert by default.');
            self::assertStringContainsString($source, $this->fixMarker($source, ['other-lyric-markers' => false]), $marker . ' should remain when disabled.');
        }

        self::assertStringContainsString('= Sing along =', $this->fixMarker('= Sing along =', ['other-lyric-markers' => false]));
        self::assertStringContainsString('♪', $this->fixMarker('= Sing along =', ['other-lyric-markers' => false, 'equals-to-notes' => true]));
    }

    public function testDuplicateMergingCanBeDisabledInNormalAndDuplicateOnlyModes(): void
    {
        $source = "1\n00:00:01,000 --> 00:00:02,000\nRepeat this line.\n\n"
            . "2\n00:00:02,100 --> 00:00:03,100\nRepeat this line.\n\n"
            . "3\n00:00:05,000 --> 00:00:06,000\nSomething else.\n";

        foreach ([false, true] as $duplicateOnly) {
            $enabled = $this->fixWithOptions($source, ['only-merge-duplicate' => $duplicateOnly]);
            $disabled = $this->fixWithOptions($source, [
                'only-merge-duplicate' => $duplicateOnly,
                'merge-repeating-lines' => false,
            ]);

            self::assertCount(2, $enabled->getLines());
            self::assertCount(3, $disabled->getLines());
        }
    }

    public function testShortCueExtensionRunsIndependentlyOfMergingAndSplitting(): void
    {
        $source = "1\n00:00:01,000 --> 00:00:02,000\nThis sentence needs more time to read.\n\n"
            . "2\n00:00:10,000 --> 00:00:12,000\nThe next line.\n";
        $enabled = $this->fixWithOptions($source, ['modify-lines' => false]);
        $disabled = $this->fixWithOptions($source, [
            'modify-lines' => false,
            'extend-short-lines' => false,
        ]);

        self::assertGreaterThan(2000, array_values($enabled->getLines())[0]->getEnd());
        self::assertSame(2000, array_values($disabled->getLines())[0]->getEnd());
    }

    public function testShortLineUnwrappingCanBeDisabledIndependently(): void
    {
        $source = "1\n00:00:01,000 --> 00:00:03,000\nHello there\nmy friend.\n\n"
            . "2\n00:00:05,000 --> 00:00:07,000\nThe next line.\n";
        $enabled = $this->fixWithOptions($source, ['break-long-lines' => false]);
        $disabled = $this->fixWithOptions($source, [
            'break-long-lines' => false,
            'join-short-lines' => false,
        ]);

        self::assertStringContainsString("Hello there my friend.", $enabled->srtText);
        self::assertStringContainsString("Hello there\nmy friend.", $disabled->srtText);
    }

    /** The steps {@see fixWithOptions()} turns off, back on, as a default run has them. */
    private const array EVERY_STEP = [
        'split-long-lines' => true,
        'break-long-lines' => true,
        'merge-too-fast' => true,
        'merge-overlapping' => true,
        'bring-uncrowded-down' => true,
    ];

    public function testADialogueKeepsOneSpeakerPerRowUnlessOneRowDialogueIsOn(): void
    {
        $source = "1\n00:00:01,000 --> 00:00:03,000\n- Hi.\n- Hello.\n\n"
            . "2\n00:00:05,000 --> 00:00:07,000\nThe next line.\n";

        self::assertStringContainsString("- Hi.\n- Hello.", $this->fixWithOptions($source, [])->srtText);
        self::assertStringContainsString('- Hi. - Hello.', $this->fixWithOptions($source, ['join-dialogue' => true])->srtText);
    }

    public function testASecondFixOfAFixedSubtitleChangesNothing(): void
    {
        // The split leaves "Really?" short, and the first fix extends it after the split.
        $source = "1\n00:00:36,340 --> 00:00:40,736\n- If you be a good kid, you'll turn into a real human\n- Really?\n\n"
            . "2\n00:00:41,000 --> 00:00:44,076\nThe adventure is starting now\n";

        $once = $this->fixWithOptions($source, self::EVERY_STEP)->srtText;
        $twice = $this->fixWithOptions($once, self::EVERY_STEP)->srtText;

        self::assertStringContainsString("00:00:40,975\n", $once);
        self::assertSame($once, $twice);
    }

    /** Fix Music writes a lyric in italics, and Italics to SDH leaves it a lyric on the next fix. */
    public function testALyricStaysALyricWithItalicsToSdhOn(): void
    {
        $source = "1\n00:00:01,000 --> 00:00:04,000\nShe left.\n\n"
            . "2\n00:00:05,000 --> 00:00:08,000\n♪ Even the lyric lines ♪\n\n"
            . "3\n00:00:09,000 --> 00:00:12,000\n<i>(door creaks)</i>\n";

        $once = $this->fixWithOptions($source, ['italics-to-sdh' => true])->srtText;
        $twice = $this->fixWithOptions($once, ['italics-to-sdh' => true])->srtText;

        self::assertStringContainsString('♪ <i>Even the lyric lines</i> ♪', $once);
        self::assertSame($once, $twice);
    }

    // Reading the edge cases

    /** @return array<string, array{string, list<array{int, int, string}>}> */
    public static function readerEdgeCases(): array
    {
        return SrtReaderEdgeCases::cases();
    }

    /** @param list<array{int, int, string}> $expected */
    #[DataProvider('readerEdgeCases')]
    public function testTheReaderReadsEveryCueWithItsTimesAndText(string $source, array $expected): void
    {
        $srtFile = $this->fixWithOptions($source, []);

        self::assertSame($expected, array_map(
            static fn(TracedCue $cue): array => [$cue->startMs, $cue->endMs, $cue->text],
            $srtFile->takeProvenance()->sourceCues,
        ));
    }

    /**
     * The fix writes each cue's own text and nothing from its timing line or the next cue.
     *
     * @param list<array{int, int, string}> $expected
     */
    #[DataProvider('readerEdgeCases')]
    public function testTheFixWritesEachCueTextAndNothingElse(string $source, array $expected): void
    {
        $srtFile = $this->fixWithOptions($source, []);

        preg_match_all('/^\d+\n\d{2}:\d{2}:\d{2},\d{3} --> \d{2}:\d{2}:\d{2},\d{3}\n(.+?)\n(?:\n|\z)/sm', $srtFile->srtText, $cues);
        self::assertSame(array_values(array_filter(array_column($expected, 2))), $cues[1]);
    }

    // getLines()/setLines() round-trip

    public function testSetLinesThenGetLinesRoundTrips(): void
    {
        $srtFile = $this->factory->createSrtFile($this->pipeline, '/tmp/none.srt');

        $line = $this->pipeline->srtLineFactory->createFromCue(
            srtFile: $srtFile,
            key: 0,
            index: 1,
            txtStart: '00:00:01,000',
            txtEnd: '00:00:03,000',
            start: 1000,
            end: 3000,
            text: 'A single cue.',
        );

        $srtFile->setLines([$line]);

        $out = $srtFile->getLines();
        $this->assertCount(1, $out);
        $this->assertSame($line, array_values($out)[0]);
    }

    // Helpers

    private function writeSrt(string $contents): string
    {
        $path = $this->createTemporaryDirectory('gaps1-srtfile') . '/gaps1-srtfile.srt';
        file_put_contents($path, $contents);
        return $path;
    }

    /** @param array<string, bool> $flags */
    private function fixMarker(string $cue, array $flags): string
    {
        $path = $this->writeSrt("1\n00:00:01,000 --> 00:00:03,000\n" . $cue . "\n");
        $options = new SubFixerOptions([
            'modify-lines' => false,
            'split-music-lines' => false,
            ...$flags,
        ]);
        $pipelineResult = $this->factory->create($options);
        self::assertTrue($pipelineResult->isSuccess());
        $srtFile = $this->factory->createSrtFile($pipelineResult->getValue(), $path);

        ob_start();
        try {
            $srtFile->process();
        } finally {
            ob_get_clean();
        }

        return $srtFile->srtText;
    }

    /** @param array<string, bool> $flags */
    private function fixWithOptions(string $source, array $flags): SrtFile
    {
        $path = $this->writeSrt($source);
        $options = new SubFixerOptions([
            'split-long-lines' => false,
            'break-long-lines' => false,
            'merge-too-fast' => false,
            'merge-overlapping' => false,
            'bring-uncrowded-down' => false,
            ...$flags,
        ]);
        $pipelineResult = $this->factory->create($options);
        self::assertTrue($pipelineResult->isSuccess());
        $srtFile = $this->factory->createSrtFile($pipelineResult->getValue(), $path);

        ob_start();
        try {
            $srtFile->process();
        } finally {
            ob_end_clean();
        }

        return $srtFile;
    }
}
