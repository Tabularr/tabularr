<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * How {@see WholeWordShortener} may cut a name, which Shorten Long Paths for Windows sets from its
 * options: the fewest characters the episode or movie title keeps, whether the show's title may
 * be cut too once the episode title is at its fewest, and the fewest characters the show's title
 * keeps. A cut still ends after a whole word, so a title keeps the first whole words that reach
 * its floor, and a title no longer than its floor is never cut.
 */
final readonly class TitleCutRules
{
    /** The fewest characters a person can ask a title to keep, and the most. */
    public const int FEWEST_CHARACTERS_MIN = 1;
    public const int FEWEST_CHARACTERS_MAX = 200;

    public int $fewestTitleCharacters;

    public int $fewestShowTitleCharacters;

    public function __construct(
        int $fewestTitleCharacters,
        public bool $shortenShowTitle,
        int $fewestShowTitleCharacters,
    ) {
        $this->fewestTitleCharacters = self::clamp($fewestTitleCharacters);
        $this->fewestShowTitleCharacters = self::clamp($fewestShowTitleCharacters);
    }

    /** The same rules with the show's title allowed to be cut, to learn whether that would let a name fit. */
    public function withShowTitleCut(): self
    {
        return new self($this->fewestTitleCharacters, true, $this->fewestShowTitleCharacters);
    }

    private static function clamp(int $characters): int
    {
        return max(self::FEWEST_CHARACTERS_MIN, min(self::FEWEST_CHARACTERS_MAX, $characters));
    }
}
