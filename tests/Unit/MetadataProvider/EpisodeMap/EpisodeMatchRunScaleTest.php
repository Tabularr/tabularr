<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeMap;

use App\MetadataProvider\EpisodeMap\EpisodeMatchRun;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The episode matcher over made-up series of up to 20,000 episodes, the size a daily game show or
 * soap opera reaches. The matcher once read every episode of the series for each file, so its time
 * grew with the square of the series and took 85 seconds at 20,000 episodes. It now looks the
 * episodes up by their names, dates, runtimes, and neighbors, and these tests hold both that it
 * answers exactly what the matcher that read every episode answered, and that the work it does
 * grows with the size of the series.
 *
 * Each answer is a digest of every match of the series, its entry, state, episodes, and proofs,
 * which the matcher of master `f4769fdaf` gave before the lookups replaced the readings, with the
 * count of each state beside it so a failure shows which states moved.
 */
final class EpisodeMatchRunScaleTest extends TestCase
{
    /** The most episodes and entries one run may read for each episode of the series, beside the similar names below. */
    private const int READS_PER_EPISODE = 10;

    /** The most pairs of names the matcher compares for a similar name, which it never exceeds at any size. */
    private const int SIMILAR_PAIRS = 250_000;

    /**
     * @return iterable<string, array{0: int, 1: string, 2: string, 3: array<string, int>}>
     */
    public static function series(): iterable
    {
        $answers = [
            100 => [
                'aired' => ['27ce42d69602dc74', ['none' => 3, 'review' => 2, 'sure' => 95]],
                'absolute' => ['1fa71fcfdd25ecff', ['none' => 5, 'sure' => 95]],
                'bare' => ['cceb07e372e5a22d', ['none' => 3, 'review' => 21, 'sure' => 76]],
                'unlike' => ['7c8869d3878e510c', ['none' => 4, 'review' => 5, 'sure' => 91]],
                'daily' => ['d32fe5f4075cae66', ['sure' => 91]],
                'repeated' => ['e5468ec9ef861481', ['review' => 1, 'sure' => 90]],
            ],
            1000 => [
                'aired' => ['c37c90879b0cfd00', ['none' => 15, 'person' => 1, 'review' => 17, 'sure' => 921]],
                'absolute' => ['046dcdaa1527c5da', ['none' => 17, 'person' => 1, 'review' => 17, 'sure' => 919]],
                'bare' => ['29760f422dc4220c', ['none' => 8, 'person' => 1, 'review' => 178, 'sure' => 767]],
                'unlike' => ['0fbe7b5fc1d75621', ['none' => 20, 'person' => 1, 'review' => 276, 'sure' => 657]],
                'daily' => ['d35ab34b48f3dd86', ['none' => 2, 'review' => 199, 'sure' => 709]],
                'repeated' => ['43f7dcd926971ca3', ['none' => 2, 'review' => 2, 'sure' => 906]],
            ],
            8000 => [
                'aired' => ['57a9d47401a7bcf6', ['none' => 40, 'person' => 15, 'review' => 78, 'sure' => 7334]],
                'absolute' => ['43dc19b7ae1000f5', ['none' => 71, 'person' => 15, 'review' => 44, 'sure' => 7337]],
                'bare' => ['e570e1d9ddaddbf7', ['none' => 33, 'person' => 15, 'review' => 1430, 'sure' => 5989]],
                'unlike' => ['2f1e1c0aa040d178', ['none' => 149, 'person' => 15, 'review' => 2503, 'sure' => 4800]],
                'daily' => ['779f7ce12fbd6bc4', ['none' => 6, 'review' => 1588, 'sure' => 5679]],
                'repeated' => ['d16601f9c802a36f', ['none' => 6, 'review' => 11, 'sure' => 7256]],
            ],
            20000 => [
                'aired' => ['5d3546cbec65b405', ['none' => 95, 'person' => 37, 'review' => 175, 'sure' => 18482]],
                'absolute' => ['2af8b3ed9d7ba4f6', ['none' => 172, 'person' => 37, 'review' => 94, 'sure' => 18486]],
                'bare' => ['7ec10f51daf48b1d', ['none' => 60, 'person' => 37, 'review' => 3560, 'sure' => 15132]],
                'unlike' => ['086e504f8e7b4975', ['none' => 372, 'person' => 37, 'review' => 6591, 'sure' => 11789]],
                'daily' => ['25abbf8721fef099', ['none' => 16, 'review' => 3970, 'sure' => 14196]],
                'repeated' => ['970d28558e205fc4', ['none' => 16, 'review' => 28, 'sure' => 18138]],
            ],
        ];
        foreach ($answers as $size => $shapes) {
            foreach ($shapes as $shape => [$digest, $states]) {
                yield $size . ' ' . $shape => [$size, $shape, $digest, $states];
            }
        }
    }

    /**
     * @param array<string, int> $states
     */
    #[DataProvider('series')]
    public function testTheMatcherAnswersWhatTheMatcherThatReadEveryEpisodeAnswered(int $size, string $shape, string $digest, array $states): void
    {
        $series = MadeUpSeries::build($size, $shape);

        $matches = (new EpisodeMatchRun($series['files'], $series['targets'], ['Some Show'], $series['absolute'], $series['answers']))->run();

        $lines = [];
        $counted = [];
        foreach ($matches as $entryId => $match) {
            $lines[] = $entryId . "\t" . $match->state->value . "\t" . implode(',', $match->providerIds) . "\t" . $match->proofs;
            $counted[$match->state->value] = ($counted[$match->state->value] ?? 0) + 1;
        }
        ksort($counted);
        self::assertSame($states, $counted);
        self::assertSame($digest, substr(hash('sha256', implode("\n", $lines)), 0, 16));
    }

    /**
     * A series of 8,000 episodes in every shape: the matcher reads a few episodes and entries for
     * each one, besides the similar names, whose pairs it caps. The matcher that read every episode
     * for each file read tens of millions.
     */
    public function testTheMatcherReadsInProportionToTheSizeOfTheSeries(): void
    {
        foreach (MadeUpSeries::SHAPES as $shape) {
            $series = MadeUpSeries::build(8000, $shape);
            $run = new EpisodeMatchRun($series['files'], $series['targets'], ['Some Show'], $series['absolute'], $series['answers']);
            $run->run();

            $episodes = count($series['targets']) + count($series['files']);
            self::assertLessThanOrEqual(self::SIMILAR_PAIRS + self::READS_PER_EPISODE * $episodes, $run->comparisons(), $shape);
        }
    }
}
