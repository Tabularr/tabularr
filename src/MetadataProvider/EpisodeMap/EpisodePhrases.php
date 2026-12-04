<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

/**
 * The provider's episode names as phrases of words, indexed by their first word, so a file name
 * finds the names it holds by looking up its own runs of words. Reading every name of the series
 * for each file instead made a long series take time that grew with the square of its size.
 */
final class EpisodePhrases
{
    /** @var array<array-key, list<int>> A phrase to the targets that have it as their name. */
    private readonly array $byPhrase;

    /** @var array<array-key, array<int, int>> A word to the word counts of the phrases it starts. */
    private readonly array $lengths;

    private int $lookups = 0;

    /**
     * @param array<int, string> $phrases Target index to its name, as words of letters and digits joined by single spaces.
     */
    public function __construct(array $phrases)
    {
        $byPhrase = [];
        $lengths = [];
        foreach ($phrases as $t => $phrase) {
            $words = explode(' ', $phrase);
            $byPhrase[$phrase][] = $t;
            $lengths[$words[0]][count($words)] = count($words);
        }
        $this->byPhrase = $byPhrase;
        $this->lengths = $lengths;
    }

    /**
     * The one target whose phrase the words hold as an unbroken run, the one with the longest phrase
     * when several do, or null when none does or two phrases of that longest length do.
     *
     * @param list<string> $words
     */
    public function longestIn(array $words): ?int
    {
        /** @var array<int, int> $found Target index to the length of its phrase. */
        $found = [];
        $count = count($words);
        foreach ($words as $at => $word) {
            foreach ($this->lengths[$word] ?? [] as $length) {
                if ($at + $length > $count) {
                    continue;
                }
                $this->lookups++;
                $phrase = implode(' ', array_slice($words, $at, $length));
                foreach ($this->byPhrase[$phrase] ?? [] as $t) {
                    $found[$t] = strlen($phrase);
                }
            }
        }
        $best = null;
        $longest = 0;
        foreach ($found as $t => $length) {
            if ($length === $longest) {
                $best = null;
            } elseif ($length > $longest) {
                $best = $t;
                $longest = $length;
            }
        }

        return $best;
    }

    /** How many runs of words the index has looked up, which {@see EpisodeMatchRun::comparisons()} counts. */
    public function lookups(): int
    {
        return $this->lookups;
    }
}
