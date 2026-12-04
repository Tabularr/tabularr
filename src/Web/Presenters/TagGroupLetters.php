<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The letters beside a tag group's color where its name has no room, unlike those of every other
 * group, so two groups of one color are told apart.
 */
final class TagGroupLetters
{
    private const int SHORTEST = 2;

    private const int LONGEST = 4;

    /**
     * The shortest start of each name that no other name shares. Names that share all of it take
     * a number instead.
     *
     * @param array<int, string> $names by group id
     * @return array<int, string> by group id
     */
    public static function of(array $names): array
    {
        $letters = [];
        foreach ($names as $id => $name) {
            for ($length = self::SHORTEST; $length <= self::LONGEST; $length++) {
                $start = mb_strtolower(mb_substr($name, 0, $length));
                $others = array_filter(
                    $names,
                    static fn(string $other, int $otherId): bool => $otherId !== $id && mb_strtolower(mb_substr($other, 0, $length)) === $start,
                    ARRAY_FILTER_USE_BOTH,
                );
                if ($others === []) {
                    $letters[$id] = rtrim(mb_substr($name, 0, $length));
                    break;
                }
            }
        }

        $taken = array_map(mb_strtolower(...), array_values($letters));
        foreach (array_diff_key($names, $letters) as $id => $name) {
            $number = 1;
            do {
                $candidate = mb_substr($name, 0, self::SHORTEST) . $number++;
            } while (in_array(mb_strtolower($candidate), $taken, true));
            $taken[] = mb_strtolower($candidate);
            $letters[$id] = $candidate;
        }

        return $letters;
    }
}
