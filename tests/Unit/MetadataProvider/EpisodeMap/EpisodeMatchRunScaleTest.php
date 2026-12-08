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
 * episodes up by their names, dates, runtimes, and neighbors, and these tests hold both that its
 * answers stay what the digests below record, and that the work it does grows with the size of
 * the series.
 *
 * Each answer is a digest of every match of the series, its entry, state, episodes, and proofs,
 * with the count of each state beside it so a failure shows which states moved. The digests are
 * what the matcher answers once a file's own episode title decides its match, and a change to
 * what the matcher decides updates them in the same commit.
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
                'aired' => ['6c70d8a5ad2fd0df', ['none' => 12, 'person' => 1, 'review' => 10, 'sure' => 931]],
                'absolute' => ['a6e2b06cdc0c08cb', ['none' => 13, 'person' => 1, 'review' => 8, 'sure' => 932]],
                'bare' => ['02f46362dbd49305', ['none' => 8, 'person' => 1, 'review' => 172, 'sure' => 773]],
                'unlike' => ['0fbe7b5fc1d75621', ['none' => 20, 'person' => 1, 'review' => 276, 'sure' => 657]],
                'daily' => ['d35ab34b48f3dd86', ['none' => 2, 'review' => 199, 'sure' => 709]],
                'repeated' => ['43f7dcd926971ca3', ['none' => 2, 'review' => 2, 'sure' => 906]],
            ],
            8000 => [
                'aired' => ['1315316fa73dea2e', ['none' => 39, 'person' => 15, 'review' => 76, 'sure' => 7337]],
                'absolute' => ['bcb43c34f9ddff2d', ['none' => 70, 'person' => 15, 'review' => 42, 'sure' => 7340]],
                'bare' => ['e1837c9d94b8f10b', ['none' => 33, 'person' => 15, 'review' => 1368, 'sure' => 6051]],
                'unlike' => ['2f1e1c0aa040d178', ['none' => 149, 'person' => 15, 'review' => 2503, 'sure' => 4800]],
                'daily' => ['779f7ce12fbd6bc4', ['none' => 6, 'review' => 1588, 'sure' => 5679]],
                'repeated' => ['d16601f9c802a36f', ['none' => 6, 'review' => 11, 'sure' => 7256]],
            ],
            20000 => [
                'aired' => ['9be088f449029782', ['none' => 94, 'person' => 37, 'review' => 173, 'sure' => 18485]],
                'absolute' => ['3bbbe8e2991dc210', ['none' => 171, 'person' => 37, 'review' => 94, 'sure' => 18487]],
                'bare' => ['4d221fd3bcda7d9a', ['none' => 60, 'person' => 37, 'review' => 3446, 'sure' => 15246]],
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
