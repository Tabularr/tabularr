<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\FixingPlugins;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\MediaProcessing\Subtitles\Fixing\FixReason;
use App\MediaProcessing\Subtitles\Fixing\FixStep;
use App\MediaProcessing\Subtitles\Fixing\SubFixerFileOutcome;
use App\MediaProcessing\Subtitles\Fixing\SubFixerRunner;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTaskOptionsMapper;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\FixPreviewFactory;
use Tests\Unit\MediaProcessing\Subtitles\Fixing\SubFixerGoldenTest;

/**
 * RemoveOverlaps through the real SubFixer pipeline, with every other fix off so each case
 * shows this step alone. A cue that overlaps the next one ends before it when it keeps the
 * minimum duration, and otherwise the two become one cue with the top-positioned text first.
 */
final class RemoveOverlapsTest extends TestCase
{
    private SubFixerRunner $runner;

    protected function setUp(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        $config->method('runOptions')->willReturn(new RunOptions([]));
        $this->runner = (new FixPreviewFactory($config, self::createStub(DisplayUtils::class)))->runner;
    }

    /** A sound description at the top beside its dialogue becomes one cue, the description first. */
    public function testSimultaneousCuesBecomeOneWithTheTopTextFirst(): void
    {
        $outcome = $this->fix(self::srt([
            [1000, 3000, 'In nine years of miking you.'],
            [1000, 3000, '{\an8}[Phone rings]'],
            [5000, 7000, 'Hello.'],
        ]));

        self::assertSame(self::srt([
            [1000, 3000, "[Phone rings]\nIn nine years of miking you."],
            [5000, 7000, 'Hello.'],
        ]), $outcome->srtText);
    }

    /** A cue that keeps the minimum duration is shortened to end before the next, as the gap requires. */
    public function testAnOverlapWithRoomShortensTheEarlierCue(): void
    {
        $outcome = $this->fix(self::srt([
            [1000, 4000, 'First line.'],
            [3000, 5000, 'Second line.'],
        ]));

        self::assertSame(self::srt([
            [1000, 2975, 'First line.'],
            [3000, 5000, 'Second line.'],
        ]), $outcome->srtText);
    }

    /** A merged cue that reaches the one after is checked again, and shortened there. */
    public function testAMergedCueIsCheckedAgainstTheNextOne(): void
    {
        $outcome = $this->fix(self::srt([
            [1000, 6000, 'A long line.'],
            [1500, 3000, 'Inside it.'],
            [4000, 5000, 'Later.'],
        ]));

        self::assertSame(self::srt([
            [1000, 3975, "A long line.\nInside it."],
            [4000, 5000, 'Later.'],
        ]), $outcome->srtText);
    }

    /** Two top-positioned cues stay at the top together. */
    public function testTwoTopCuesKeepOneTopTag(): void
    {
        $outcome = $this->fix(self::srt([
            [1000, 2000, '{\an8}[Door opens]'],
            [1200, 2500, '{\an8}[Footsteps]'],
        ]));

        self::assertSame(self::srt([[1000, 2500, "{\\an8}[Door opens]\n[Footsteps]"]]), $outcome->srtText);
    }

    /** Each cue records the step, so the Fix preview names it, and a merge records its sources. */
    public function testTheStepIsRecordedAsTheReasonForEachChangedCue(): void
    {
        $outcome = $this->fix(self::srt([
            [1000, 3000, 'Dialogue.'],
            [1000, 3000, '{\an8}[Phone rings]'],
            [4000, 8000, 'Next.'],
            [6000, 9000, 'After.'],
        ]));

        $cues = $outcome->provenance->outputCues;
        self::assertCount(3, $cues);
        self::assertSame([1, 2], $cues[0]->sourceIndexes);
        $merge = self::step($cues[0]->steps, FixReason::OverlapsRemoved);
        self::assertNotNull($merge);
        self::assertTrue($merge->touches(FixStep::STRUCTURE));
        $shorten = self::step($cues[1]->steps, FixReason::OverlapsRemoved);
        self::assertNotNull($shorten);
        self::assertTrue($shorten->touches(FixStep::TIMING));
        self::assertFalse($shorten->touches(FixStep::STRUCTURE));
        self::assertNull(self::step($cues[2]->steps, FixReason::OverlapsRemoved));
    }

    /** The step runs only when the caller asks, so Fix Subtitle Files keeps overlapping cues. */
    public function testWithoutTheFlagOverlapsStay(): void
    {
        $text = self::srt([[1000, 3000, 'Dialogue.'], [1000, 3000, '{\an8}[Phone rings]']]);

        self::assertSame($text, $this->fix($text, false)->srtText);
    }

    /** On a real fixture with every default fix on, nothing overlaps once the step has run. */
    public function testTheDefaultFixOfARealSubtitleLeavesNoOverlap(): void
    {
        foreach (SubFixerGoldenTest::fixtures() as $fixture) {
            $source = (string) file_get_contents(SubFixerGoldenTest::inputPath($fixture));
            $flags = (new SubFixerTaskOptionsMapper())->map(['clean_first' => false]);
            $flags->NO_OVERLAPS_ENABLED = true;
            $outcome = $this->runner->fixText($source, $fixture, $flags)->getValue();

            $end = 0;
            foreach ($outcome->provenance->outputCues as $cue) {
                self::assertGreaterThanOrEqual($end, $cue->startMs, $fixture . ' cue ' . $cue->index . ' overlaps the one before.');
                $end = max($end, $cue->endMs);
            }
        }
    }

    private function fix(string $text, bool $noOverlaps = true): SubFixerFileOutcome
    {
        $options = array_map(static fn(): bool => false, SubFixerTaskOptionsMapper::TASK_DEFAULTS);
        $flags = (new SubFixerTaskOptionsMapper())->map($options);
        $flags->NO_OVERLAPS_ENABLED = $noOverlaps;
        $result = $this->runner->fixText($text, 'Show - S01E04.en.srt', $flags);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /**
     * @param list<\App\MediaProcessing\Subtitles\Fixing\FixStep> $steps
     */
    private static function step(array $steps, FixReason $reason): ?FixStep
    {
        foreach ($steps as $step) {
            if ($step->reason === $reason) {
                return $step;
            }
        }

        return null;
    }

    /** @param list<array{int, int, string}> $cues */
    private static function srt(array $cues): string
    {
        $out = '';
        foreach ($cues as $i => [$start, $end, $text]) {
            $out .= ($i + 1) . "\n" . self::time($start) . ' --> ' . self::time($end) . "\n" . $text . "\n\n";
        }

        return $out;
    }

    private static function time(int $ms): string
    {
        return sprintf('%02d:%02d:%02d,%03d', intdiv($ms, 3_600_000), intdiv($ms, 60_000) % 60, intdiv($ms, 1000) % 60, $ms % 1000);
    }
}
