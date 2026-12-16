<?php

declare(strict_types=1);

namespace App\Library\Rename;

/**
 * Leaves out an ID tag that holds no ID, such as `{tmdb-}`, which a folder format writes for a title
 * whose ID at that site nobody knows, together with the space before it.
 *
 * Every spelling counts: braces, brackets, or parentheses, with or without `id` after the site, and
 * either separator. A tag that holds an ID never changes, and the name gets the whole tag once its
 * format has the ID. The folder names Sonarr and Radarr suggest and the folder names the Naming
 * Formats give pass through here before {@see RepeatedYear}.
 */
final class EmptyIdTag
{
    /** What stands between the opening and the closing sign of an empty tag. */
    private const string INSIDE = '(?:tvdb|tmdb|imdb|tvmaze|anidb|anilist|mal)(?:id)?[-=]\s*';

    private const string TAG = '/\s*(?:\{' . self::INSIDE . '\}|\[' . self::INSIDE . '\]|\(' . self::INSIDE . '\))/iu';

    public static function leftOut(string $name): string
    {
        $left = preg_replace(self::TAG, '', $name) ?? $name;
        if ($left === $name) {
            return $name;
        }
        // Windows keeps no folder name that ends in a dot or a space.
        $left = rtrim(ltrim($left), ' .');

        return $left === '' ? $name : $left;
    }
}
