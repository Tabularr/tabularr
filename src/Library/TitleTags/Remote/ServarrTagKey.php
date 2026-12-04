<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

/**
 * The key a Sonarr, Radarr, or Lidarr link stores in `tag_mappings.remote_key`.
 *
 * A link holds the app's tag number, such as `7`, once the tag exists. A link to a tag the app
 * does not have yet holds the tag's name until its first push creates or finds the tag, and the
 * push then stores the number in its place. A name of digits alone, such as `2`, is written
 * `name:2`, because the bare digits would read as tag number 2, which is another tag. A name that
 * holds a letter or a dash is written as it is, as links have always stored it.
 * TITLE_TAG_SYNC.md "Identity and catalog" states the rule.
 */
final class ServarrTagKey
{
    /** The mark before a name of digits alone, which no tag number and no app tag name holds. */
    private const string NAME_MARK = 'name:';

    /** The key of a link that waits for its first push to create or find the tag `$name`. */
    public static function forName(string $name): string
    {
        return self::isNumber($name) ? self::NAME_MARK . $name : $name;
    }

    /** Whether `$key` is the app's tag number, as against the name of a tag still to be found. */
    public static function isNumber(string $key): bool
    {
        return $key !== '' && ctype_digit($key);
    }

    /** The tag name a link waiting for its first push holds, or null when `$key` is a tag number. */
    public static function nameOf(string $key): ?string
    {
        if (self::isNumber($key)) {
            return null;
        }

        return str_starts_with($key, self::NAME_MARK) ? substr($key, strlen(self::NAME_MARK)) : $key;
    }

    /**
     * The SQL expression that reads the name out of the key in `$column`, the same as
     * {@see nameOf()} for a key that is not a number. A caller compares it with a catalog name
     * only where the key is not a number.
     *
     * @param literal-string $column
     * @return literal-string
     */
    public static function nameSql(string $column): string
    {
        return "(CASE WHEN {$column} LIKE 'name:%' THEN substr({$column}, 6) ELSE {$column} END)";
    }

    /**
     * The SQL test that the key in `$column` is a tag number, the same as {@see isNumber()}.
     *
     * @param literal-string $column
     * @return literal-string
     */
    public static function isNumberSql(string $column): string
    {
        return "({$column} <> '' AND {$column} NOT GLOB '*[^0-9]*')";
    }
}
