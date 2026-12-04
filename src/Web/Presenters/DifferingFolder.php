<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The part of a folder's path that tells it from others, such as "Movies 4K" of one movie kept
 * under two libraries.
 */
final readonly class DifferingFolder
{
    /**
     * The path without what it shares with every other one at its start and its end, or '' with no
     * other path. Where nothing of it is left, as where another lies in it, its own folder stands.
     *
     * @param list<string> $others
     */
    public static function of(string $path, array $others): string
    {
        $own = self::parts($path);
        $others = array_values(array_filter(array_map(self::parts(...), $others), static fn(array $parts): bool => $parts !== $own));
        if ($others === [] || $own === []) {
            return '';
        }
        $start = count($own);
        $end = count($own);
        foreach ($others as $other) {
            $start = min($start, self::shared($own, $other));
            $end = min($end, self::shared(array_reverse($own), array_reverse($other)));
        }
        $differs = array_slice($own, $start, max(0, count($own) - $start - $end));

        return $differs === [] ? $own[count($own) - 1] : implode('/', $differs);
    }

    /**
     * How many parts two paths start with alike.
     *
     * @param list<string> $one
     * @param list<string> $other
     */
    private static function shared(array $one, array $other): int
    {
        $shared = 0;
        while (isset($one[$shared], $other[$shared]) && $one[$shared] === $other[$shared]) {
            $shared++;
        }

        return $shared;
    }

    /** @return list<string> */
    private static function parts(string $path): array
    {
        return array_values(array_filter(preg_split('~[\\\\/]+~', $path) ?: [], static fn(string $part): bool => $part !== ''));
    }
}
