<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Library\Paths\TitlePathResolver;

/**
 * Names a season's folder as a series names its others.
 *
 * A folder the series has for the season keeps its name. A season without one takes the commonest
 * spelling among the others, such as `Season 01` or `S1`, and `Season 01` where no folder says
 * one. `Specials` is season 0, and no other season is named after it.
 */
final readonly class SeasonFolderNames
{
    private const string PATTERN = '/^(?<word>[A-Za-z]+\s*)(?<digits>\d+)$/';

    private const string PLAIN_WORD = 'Season ';

    private const int PLAIN_DIGITS = 2;

    /** @param array<int, string> $bySeason */
    private function __construct(private array $bySeason, private string $word, private int $width) {}

    /** @param list<string> $folders The names of the folders in the series' own folder, the ones with the most files first. */
    public static function of(array $folders): self
    {
        $bySeason = [];
        $words = [];
        $widths = [];
        foreach ($folders as $folder) {
            if (!TitlePathResolver::isSeasonFolder($folder)) {
                continue;
            }
            $numbered = preg_match(self::PATTERN, $folder, $match) === 1;
            $bySeason[$numbered ? (int) $match['digits'] : 0] ??= $folder;
            if (!$numbered) {
                continue;
            }
            $words[$match['word']] = ($words[$match['word']] ?? 0) + 1;
            // Season 12 is as wide padded as not, so it says nothing of the width.
            if (str_starts_with($match['digits'], '0') || strlen($match['digits']) === 1) {
                $widths[strlen($match['digits'])] = ($widths[strlen($match['digits'])] ?? 0) + 1;
            }
        }
        arsort($words);
        arsort($widths);

        return new self($bySeason, (string) (array_key_first($words) ?? self::PLAIN_WORD), array_key_first($widths) ?? self::PLAIN_DIGITS);
    }

    /** The name of the season's folder, which need not exist yet. */
    public function nameFor(int $season): string
    {
        return $this->bySeason[$season] ?? $this->word . str_pad((string) $season, $this->width, '0', STR_PAD_LEFT);
    }
}
