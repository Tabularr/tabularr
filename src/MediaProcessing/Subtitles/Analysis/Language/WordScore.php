<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis\Language;

/**
 * The common-word tally of one script's lines, built by `TextLanguageDetector`.
 *
 * `scores` weighs a word shared by several languages as a fraction for each, and `hits`
 * counts it whole for each. `words` counts every word, listed or not. `lineWins` counts the
 * lines each language leads on its own.
 */
final class WordScore
{
    /** @var array<string, float> */
    public array $scores = [];

    /** @var array<string, int> */
    public array $hits = [];

    public int $words = 0;

    /** @var array<array-key, int> How often each word occurred, listed or not. */
    public array $wordCounts = [];

    /** @var array<string, int> */
    public array $lineWins = [];

    /**
     * Credits a line to the language that leads it by the margin.
     *
     * @param array<string, float> $lineScores
     */
    public function addLine(array $lineScores, float $margin): void
    {
        if ($lineScores === []) {
            return;
        }
        arsort($lineScores);
        $scores = array_values($lineScores);
        if ($scores[0] - ($scores[1] ?? 0.0) < $margin) {
            return;
        }
        $leader = (string) array_key_first($lineScores);
        $this->lineWins[$leader] = ($this->lineWins[$leader] ?? 0) + 1;
    }

    /**
     * The share of won lines taken by the strongest language other than the leader, and other than
     * the neighbors it shares most of its lines with, by {@see NeighborSpellings::sharingLinesWith()}.
     *
     * A tally with fewer won lines than the minimum answers 0, because a few short lines say
     * nothing about a mix.
     */
    public function secondLineShare(string $leader, int $minimumLines): float
    {
        $won = array_sum($this->lineWins);
        if ($won < $minimumLines) {
            return 0.0;
        }
        $others = array_diff_key($this->lineWins, array_flip(NeighborSpellings::sharingLinesWith($leader)));

        return $others === [] ? 0.0 : max($others) / $won;
    }
}
