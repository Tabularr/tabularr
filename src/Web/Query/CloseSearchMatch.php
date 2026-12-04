<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Utils\TitleNormalizer;

/**
 * Scores a candidate name against a query with at most two changed letters.
 */
final class CloseSearchMatch
{
    /**
     * Splits normalized text into words for indexed candidate comparison.
     *
     * @return list<string>
     */
    public function words(string $value): array
    {
        $normalized = TitleNormalizer::normalize($value);
        $words = preg_split('/[^a-z0-9]+/', $normalized, -1, PREG_SPLIT_NO_EMPTY);

        return $words === false ? [] : $words;
    }

    /**
     * Matches a complete normalized title, allowing one leading article.
     *
     * @param list<string> $queryWords
     */
    public function matchesTitle(array $queryWords, string $name): bool
    {
        $parsed = (new SearchQueryParser())->parse($name);
        $nameWords = $this->words(implode(' ', $parsed->terms));
        if ($queryWords === [] || $nameWords === []) {
            return false;
        }
        if ($queryWords[0] !== $nameWords[0] && in_array($nameWords[0], ['the', 'a', 'an'], true)) {
            array_shift($nameWords);
        }

        return $queryWords === $nameWords;
    }

    /**
     * Returns the edit count when every query word matches within the allowed distance.
     * A swapped pair of letters counts as one edit.
     *
     * @param list<string> $queryWords
     */
    public function distance(array $queryWords, string $name): ?int
    {
        $nameWords = $this->words($name);
        if ($queryWords === [] || $nameWords === []) {
            return null;
        }

        $maxEdits = max(array_map('strlen', $queryWords)) >= 8 ? 2 : 1;
        $edits = 0;
        foreach ($queryWords as $queryWord) {
            $best = $maxEdits + 1;
            foreach ($nameWords as $nameWord) {
                if ($queryWord === $nameWord || str_starts_with($nameWord, $queryWord)) {
                    $best = 0;
                    break;
                }
                if (abs(strlen($queryWord) - strlen($nameWord)) > $maxEdits) {
                    continue;
                }
                $distance = levenshtein($queryWord, $nameWord);
                if ($distance === 1 || $this->isAdjacentSwap($queryWord, $nameWord)) {
                    $best = 1;
                } elseif ($distance <= $maxEdits) {
                    $best = min($best, $distance);
                }
            }
            $edits += $best;
            if ($edits > $maxEdits) {
                return null;
            }
        }

        return $edits;
    }

    /** Returns whether two words differ by one adjacent letter swap. */
    private function isAdjacentSwap(string $left, string $right): bool
    {
        if (strlen($left) !== strlen($right)) {
            return false;
        }

        for ($index = 0, $length = strlen($left) - 1; $index < $length; $index++) {
            if ($left[$index] === $right[$index]) {
                continue;
            }

            return $left[$index] === $right[$index + 1]
                && $left[$index + 1] === $right[$index]
                && substr($left, $index + 2) === substr($right, $index + 2);
        }

        return false;
    }
}
