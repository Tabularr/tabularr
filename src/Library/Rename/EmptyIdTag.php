<?php

declare(strict_types=1);

namespace App\Library\Rename;

/**
 * Leaves out an ID tag that holds no ID, such as `{tmdb-}`, which a folder format writes for a title
 * whose ID at that site nobody knows, together with what separated it from the rest of the name.
 *
 * Every spelling counts: braces, brackets, or parentheses, with or without `id` after the site, and
 * either separator, and a second pair around the tag goes with it. Between two parts of the name one
 * separator stays, the one that holds a sign, such as ` - `, rather than a plain space, and at either
 * end of the name none does. A sign that belongs to a title, such as the dash of `Dusk Sky- {tmdb-}`
 * or the three dots of a title that was cut, stays, because a space or another sign stands between it
 * and the tag.
 *
 * A tag that holds an ID never changes, and the name gets the whole tag once its format has the ID.
 * The folder names Sonarr and Radarr suggest and the folder names the Naming Formats give pass
 * through here before {@see RepeatedYear}.
 */
final class EmptyIdTag
{
    /** What stands between the opening and the closing sign of an empty tag. */
    private const string INSIDE = '(?:tvdb|tmdb|imdb|tvmaze|anidb|anilist|mal)(?:id)?[-=]\s*';

    private const string BARE = '(?:\{' . self::INSIDE . '\}|\[' . self::INSIDE . '\]|\(' . self::INSIDE . '\))';

    private const string TAG = '(?:\{\s*' . self::BARE . '\s*\}|\[\s*' . self::BARE . '\s*\]|\(\s*' . self::BARE . '\s*\)|' . self::BARE . ')';

    /** A sign with spaces around it, a sign alone that is not the end of `...`, or spaces. */
    private const string BEFORE = '(?:\s+[-–—._,+]\s+|\s*,\s*|(?<!\.)\.|(?<!\s)[-_]|\s+)';

    private const string AFTER = '(?:\s+[-–—._,+]\s+|\s*,\s*|\.(?!\.)|[-_](?!\s)|\s+)';

    /** One empty tag or several in a row, with the separators around them. */
    private const string TAGS = '/(' . self::BEFORE . ')?' . self::TAG . '(?:' . self::BEFORE . '?' . self::TAG . ')*(' . self::AFTER . ')?/iu';

    public static function leftOut(string $name): string
    {
        $left = preg_replace_callback(
            self::TAGS,
            static fn(array $match): string => self::separator(
                $match[1][0] ?? '',
                $match[2][0] ?? '',
                $match[0][1] === 0 || $match[0][1] + strlen($match[0][0]) === strlen($name),
            ),
            $name,
            flags: PREG_OFFSET_CAPTURE,
        ) ?? $name;
        if ($left === $name) {
            return $name;
        }
        // Windows keeps no folder name that ends in a dot or a space.
        $left = rtrim(ltrim($left), ' .');

        return $left === '' ? $name : $left;
    }

    /** The one separator that stays where the tags stood, or none at an end of the name. */
    private static function separator(string $before, string $after, bool $atAnEnd): string
    {
        $kept = trim($before) === '' && $after !== '' ? $after : $before;

        return match (true) {
            $atAnEnd           => '',
            trim($kept) === '' => $kept === '' ? '' : ' ',
            default            => $kept,
        };
    }
}
