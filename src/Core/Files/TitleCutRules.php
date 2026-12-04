<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * How {@see WholeWordShortener} may cut a name, which Shorten Long Filenames sets from its
 * options: the fewest words the episode or movie title keeps, whether the show's title may be
 * cut too once the episode title is at its fewest, and the fewest words the show's title keeps.
 */
final readonly class TitleCutRules
{
    /** The fewest words a person can ask a title to keep, and the most. */
    public const int FEWEST_WORDS_MIN = 1;
    public const int FEWEST_WORDS_MAX = 20;

    public int $fewestTitleWords;

    public int $fewestShowTitleWords;

    public function __construct(
        int $fewestTitleWords,
        public bool $shortenShowTitle,
        int $fewestShowTitleWords,
    ) {
        $this->fewestTitleWords = self::clamp($fewestTitleWords);
        $this->fewestShowTitleWords = self::clamp($fewestShowTitleWords);
    }

    /** The same rules with the show's title allowed to be cut, to learn whether that would let a name fit. */
    public function withShowTitleCut(): self
    {
        return new self($this->fewestTitleWords, true, $this->fewestShowTitleWords);
    }

    private static function clamp(int $words): int
    {
        return max(self::FEWEST_WORDS_MIN, min(self::FEWEST_WORDS_MAX, $words));
    }
}
