<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\Model\MediaKind;

/**
 * Reads the part a split video is from its siblings' names, by Plex's stacking rule.
 *
 * A name alone never states a part. Plex stacks a film's or an episode's files only when two
 * names in one folder differ by the part index and nothing else, which {@see stackPart()}
 * mirrors, so a lone `Townhall S07E22 - The Garage Deposit Part 2.mkv` is part 1. See
 * docs/MEDIA_IDENTITY.md "Split files".
 */
final class MediaPartParser
{
    /**
     * The letters Plex stacks as a part index, `a` for part 1. It stacked every letter from `a`
     * to `h` it was given and refused `x` and `y`, so the letters it was not shown stay out.
     */
    private const string STACK_LETTERS = 'abcdefgh';

    /** Whether a file's name holds a part index a sibling of its kind could stack with. */
    public function mayStack(string $basename, MediaKind $kind): bool
    {
        return self::indexOffsets($basename, $kind) !== [];
    }

    /**
     * The last part index a name holds, 2 for `Dune (1984) - cd2.mkv`, or null where it holds none. It
     * compares two names of one line alone, because a name by itself never makes a file a part. An index
     * inside a `{edition-Part 2}` tag names an edition and gives none.
     */
    public function namedPart(string $basename, MediaKind $kind): ?int
    {
        $indexes = self::stackIndexes($basename, $kind);

        return $indexes === [] ? null : self::indexValue($basename[array_last($indexes)[1]]);
    }

    /**
     * The part a video is among the other videos of its folder, by Plex's stacking rule.
     *
     * A part index is one of the kind's {@see MediaKind::partTokens()}, any spaces, an optional
     * `0`, then one digit from 1 to 9 or one of {@see STACK_LETTERS}, with no digit after it.
     * The word needs no boundary before it, so `Depart1` holds one. The file is that part when a sibling's name equals its
     * own, case and extension included, except for another index in the same place. Otherwise
     * it is part 1, which is how a lone `Harry Potter Part 2 (2011).mkv` stays one whole film.
     * A kind with no part words, music, is always part 1.
     *
     * @param list<string> $siblingBasenames The folder's other videos, never the file itself.
     */
    public function stackPart(string $basename, array $siblingBasenames, MediaKind $kind): int
    {
        foreach (self::indexOffsets($basename, $kind) as $offset) {
            foreach ($siblingBasenames as $sibling) {
                if (self::stacksAt($basename, $sibling, $offset)) {
                    return self::indexValue($basename[$offset]);
                }
            }
        }

        return 1;
    }

    /**
     * Every stack the video is in among the other videos of its folder, by the rule
     * {@see stackPart()} reads. A name with two part indexes can be in two. An index inside a
     * `{edition-Part 1}` tag names an edition, so it is in none.
     *
     * @param list<string> $siblingBasenames The folder's other videos, never the file itself.
     * @return list<PartStack>
     */
    public function stacks(string $basename, array $siblingBasenames, MediaKind $kind): array
    {
        $stacks = [];
        foreach (self::stackIndexes($basename, $kind) as [$markerOffset, $indexOffset]) {
            $siblings = array_filter($siblingBasenames, static fn(string $sibling): bool => self::stacksAt($basename, $sibling, $indexOffset));
            if ($siblings === []) {
                continue;
            }
            $part = self::indexValue($basename[$indexOffset]);
            $namesByPart = [$part => [$basename]];
            foreach ($siblings as $sibling) {
                $namesByPart[self::indexValue($sibling[$indexOffset])][] = $sibling;
            }
            ksort($namesByPart);
            $stacks[] = new PartStack($part, $namesByPart, $basename, $markerOffset, $indexOffset);
        }

        return $stacks;
    }

    /**
     * What a name holds before each part index it may stack at, `Dune (1984) - cd` for
     * `Dune (1984) - cd2.mkv`, so a caller reads the names of the other parts of its stack by that
     * prefix. An index inside a `{edition-Part 2}` tag names an edition and gives none.
     *
     * @return list<string>
     */
    public function stackPrefixes(string $basename, MediaKind $kind): array
    {
        return array_map(static fn(array $index): string => substr($basename, 0, $index[1]), self::stackIndexes($basename, $kind));
    }

    /**
     * The stem the name shares with the other parts of the first stack it is in among
     * `$siblingBasenames`, `Dune (1984)` for `Dune (1984) - cd1.mkv` beside `Dune (1984) - cd2.mkv`,
     * or null when it stacks with none of them.
     *
     * @param list<string> $siblingBasenames
     */
    public function joinedStemAmong(string $basename, array $siblingBasenames, MediaKind $kind): ?string
    {
        foreach ($this->stacks($basename, $siblingBasenames, $kind) as $stack) {
            $stem = $stack->joinedStem();
            if ($stem !== '') {
                return $stem;
            }
        }

        return null;
    }

    /**
     * The stems a name has once one of its part indexes is gone, with its word and the separator
     * before it, as {@see PartStack::joinedStem()} reads them: `Dune (1984)` for
     * `Dune (1984) - cd1.mkv`. A side file named after the whole film pairs with its parts by them.
     *
     * @return list<string>
     */
    public function stemsWithoutPart(string $basename, MediaKind $kind): array
    {
        $stems = [];
        foreach (self::stackIndexes($basename, $kind) as [$markerOffset, $indexOffset]) {
            $part = self::indexValue($basename[$indexOffset]);
            $stem = (new PartStack($part, [$part => [$basename]], $basename, $markerOffset, $indexOffset))->joinedStem();
            if ($stem !== '') {
                $stems[] = $stem;
            }
        }

        return $stems;
    }

    /**
     * The part ending of a name without its extension, with the separator before it, such as
     * ` - part1` of `Pilot - part1`, `.cd2` of `Dune.cd2`, or ` Part 2` of `The Garage Deposit Part 2`,
     * or '' when the name does not end in a part index. A part word needs a character that is no
     * letter or digit before it here, because a word such as `Depart1` at the end of a title is no
     * part. Sonarr leaves this ending out of the names it gives, so a rename through Sonarr adds it
     * back, and a title compared with Sonarr's is compared without it.
     */
    public static function partEnding(string $stem, MediaKind $kind = MediaKind::Series): string
    {
        $words = implode('|', $kind->partTokens());
        if ($words === '') {
            return '';
        }
        $match = [];

        return preg_match('/[\s._-]*(?<![\p{L}\p{N}])(?:' . $words . ') *0?[1-9' . self::STACK_LETTERS . ']$/iu', $stem, $match) === 1 ? $match[0] : '';
    }

    /**
     * The ending of part `$part` of an episode, which Plex stacks and {@see partEnding()} reads. It
     * is `$like`, a part ending a file has, with the index of this part, so ` pt1` gives ` pt2` and
     * `.cdb` gives `.cdc`, and ` - part2` where there is no such ending or the part is past what the
     * ending can count. A rename names the files a person chose as the parts of one episode with it,
     * each from the first part's ending, so a name keeps the ending it has.
     */
    public static function endingOfPart(int $part, string $like = ''): string
    {
        $index = substr($like, -1);
        $letters = $index !== '' && ctype_alpha($index);
        if ($like === '' || $part < 1 || $part > ($letters ? strlen(self::STACK_LETTERS) : 9)) {
            return ' - part' . $part;
        }
        $new = $letters ? self::STACK_LETTERS[$part - 1] : (string) $part;

        return substr($like, 0, -1) . (ctype_upper($index) ? strtoupper($new) : $new);
    }

    /** A name without its extension and without the part ending {@see partEnding()} reads, `Pilot` of `Pilot - part1`. */
    public static function withoutPartEnding(string $stem, MediaKind $kind = MediaKind::Series): string
    {
        return substr($stem, 0, strlen($stem) - strlen(self::partEnding($stem, $kind)));
    }

    /**
     * The part words and indexes of a name that may stack, which leaves out an index inside a
     * `{edition-…}` tag.
     *
     * @return list<array{int, int}>
     */
    private static function stackIndexes(string $basename, MediaKind $kind): array
    {
        return array_values(array_filter(
            self::indexes($basename, $kind),
            static fn(array $index): bool => preg_match('/\{[^{}]+$/', substr($basename, 0, $index[0])) !== 1,
        ));
    }

    /**
     * The byte offset of each part index in a name.
     *
     * @return list<int>
     */
    private static function indexOffsets(string $basename, MediaKind $kind): array
    {
        return array_column(self::indexes($basename, $kind), 1);
    }

    /**
     * The byte offsets of each part word and of its index in a name.
     *
     * @return list<array{int, int}>
     */
    private static function indexes(string $basename, MediaKind $kind): array
    {
        $words = implode('|', $kind->partTokens());
        if ($words === '') {
            return [];
        }
        $matches = [];
        if (preg_match_all('/(?:' . $words . ') *0?([1-9' . self::STACK_LETTERS . '])(?!\d)/i', $basename, $matches, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        return array_map(static fn(array $word, array $index): array => [$word[1], $index[1]], $matches[0], $matches[1]);
    }

    private static function stacksAt(string $basename, string $sibling, int $offset): bool
    {
        if (strlen($sibling) !== strlen($basename) || $sibling === $basename) {
            return false;
        }

        return substr($sibling, 0, $offset) === substr($basename, 0, $offset)
            && substr($sibling, $offset + 1) === substr($basename, $offset + 1)
            && stripos('123456789' . self::STACK_LETTERS, $sibling[$offset]) !== false;
    }

    private static function indexValue(string $index): int
    {
        return ctype_digit($index) ? (int) $index : (int) strpos(self::STACK_LETTERS, strtolower($index)) + 1;
    }
}
