<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * How {@see WholeWordShortener} may cut a name, which Shorten Long Paths for Windows sets from its
 * options: the fewest characters the episode or movie title keeps, whether the show's title may
 * be cut too once the episode title is at its fewest, and the fewest characters the show's title
 * keeps. A cut still ends after a whole word, so a title keeps the first whole words that reach
 * its floor, and a title no longer than its floor is never cut.
 *
 * The rules of one episode can also carry the show's title, cut with its three dots, that every
 * episode in its folder gets because each of them needs its show's title cut and another needs it
 * cut further, which the run decides once for the folder. A name whose show's title is a longer
 * form of the same words then gets that show's title, so the episodes line up and sort in order.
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
        public ?string $seriesShowTitle = null,
    ) {
        $this->fewestTitleCharacters = self::clamp($fewestTitleCharacters);
        $this->fewestShowTitleCharacters = self::clamp($fewestShowTitleCharacters);
    }

    /** The same rules with the show's title allowed to be cut, to learn whether that would let a name fit. */
    public function withShowTitleCut(): self
    {
        return new self($this->fewestTitleCharacters, true, $this->fewestShowTitleCharacters, $this->seriesShowTitle);
    }

    /** The same rules with the show's title kept whole, for an episode whose show's title would no longer match its folder's other episodes. */
    public function withoutShowTitleCut(): self
    {
        return new self($this->fewestTitleCharacters, false, $this->fewestShowTitleCharacters);
    }

    /** The same rules for an episode whose folder's episodes all get the show's title `$showTitle`, or for one with no such title when it is null. */
    public function forSeries(?string $showTitle): self
    {
        return new self($this->fewestTitleCharacters, $this->shortenShowTitle, $this->fewestShowTitleCharacters, $showTitle);
    }

    private static function clamp(int $characters): int
    {
        return max(self::FEWEST_CHARACTERS_MIN, min(self::FEWEST_CHARACTERS_MAX, $characters));
    }
}
