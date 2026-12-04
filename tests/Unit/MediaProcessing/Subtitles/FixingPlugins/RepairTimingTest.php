<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\FixingPlugins;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\MediaProcessing\Subtitles\Fixing\FixPreview;
use App\Tasks\User\Subtitles\FixBuiltInPresets;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\FixPreviewFactory;

/**
 * Repair Timing Mistakes moves only what is plainly a mistake: cues out of order, an end not
 * after its start, and a cue that runs into the next one at the same place. An overlap that
 * shows two cues at once on purpose stays, and Safe Text Normalization moves nothing.
 */
#[AllowMockObjectsWithoutExpectations]
final class RepairTimingTest extends TestCase
{
    private ?FixPreview $preview = null;

    /** @return iterable<string, array{list<array{int, int, string}>, list<array{int, int, string}>}> */
    public static function mistakes(): iterable
    {
        yield 'cues out of order are put in order' => [
            [[5000, 7000, 'Second.'], [1000, 3000, 'First.']],
            [[1000, 3000, 'First.'], [5000, 7000, 'Second.']],
        ];
        yield 'an end before the start ends at the next cue' => [
            [[1000, 500, 'Hello there.'], [2000, 4000, 'Next.']],
            [[1000, 2000, 'Hello there.'], [2000, 4000, 'Next.']],
        ];
        yield 'an end before the start of the last cue ends after its reading time' => [
            [[1000, 1000, 'Hello there.']],
            [[1000, 2000, 'Hello there.']],
        ];
        yield 'a cue that runs into the next ends where the next starts' => [
            [[1000, 4000, 'First.'], [3500, 6000, 'Second.']],
            [[1000, 3500, 'First.'], [3500, 6000, 'Second.']],
        ];
    }

    /**
     * @param list<array{int, int, string}> $cues
     * @param list<array{int, int, string}> $expected
     */
    #[DataProvider('mistakes')]
    public function testStandardFixRepairsAPlainMistake(array $cues, array $expected): void
    {
        self::assertSame($expected, $this->fixed($cues, FixBuiltInPresets::STANDARD));
    }

    /** @return iterable<string, array{list<array{int, int, string}>}> */
    public static function meantOverlaps(): iterable
    {
        yield 'a sign at the top during dialogue at the bottom' => [[[1000, 6000, 'Hello.'], [2000, 7000, '{\an8}EXIT']]];
        yield 'a cue the one before holds entirely' => [[[1000, 6000, 'A long line of dialogue.'], [2000, 3000, '[door slams]']]];
        yield 'two speakers shown at once' => [[[1000, 5000, 'First speaker.'], [1500, 6000, 'Second speaker.']]];
    }

    /** @param list<array{int, int, string}> $cues */
    #[DataProvider('meantOverlaps')]
    public function testAnOverlapMeantToShowTwoCuesStays(array $cues): void
    {
        self::assertSame($cues, $this->fixed($cues, FixBuiltInPresets::STANDARD));
    }

    /**
     * @param list<array{int, int, string}> $cues
     * @param list<array{int, int, string}> $repaired What Standard Fix gives, which differs.
     */
    #[DataProvider('mistakes')]
    public function testSafeTextNormalizationMovesNothing(array $cues, array $repaired): void
    {
        self::assertNotSame($repaired, $cues);
        $sorted = $cues;
        usort($sorted, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $fixed = $this->fixed($cues, FixBuiltInPresets::SAFE_TEXT);
        usort($fixed, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        self::assertSame($sorted, $fixed);
    }

    /**
     * @param list<array{int, int, string}> $cues
     * @param array<string, mixed> $options
     * @return list<array{int, int, string}>
     */
    private function fixed(array $cues, array $options): array
    {
        $text = '';
        foreach ($cues as $i => [$start, $end, $words]) {
            $text .= ($i + 1) . "\n" . self::time($start) . ' --> ' . self::time($end) . "\n" . $words . "\n\n";
        }
        $result = $this->preview()->fromText($text, 'film.en.srt', $options);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return array_map(
            static fn($cue): array => [$cue->startMs, $cue->endMs, $cue->markup],
            array_values($result->getValue()['after']->cues),
        );
    }

    private static function time(int $ms): string
    {
        return sprintf('00:00:%02d,%03d', intdiv($ms, 1000), $ms % 1000);
    }

    private function preview(): FixPreview
    {
        if ($this->preview === null) {
            $config = self::createStub(Config::class);
            $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
            $config->method('runOptions')->willReturn(new RunOptions([]));
            $this->preview = (new FixPreviewFactory($config, self::createStub(DisplayUtils::class)))->preview;
        }

        return $this->preview;
    }
}
