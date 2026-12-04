<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The one way a view gives an element a native `title`, which is for a value a reader sees
 * clipped, such as a long file name in a narrow cell or a path cut off at the edge of a panel.
 *
 * Help, meaning the prose that says what a control does, never goes in a native `title`,
 * because the browser shows one late, in its own font, on one unstyled line. Help is a
 * `data-tooltip` or a help icon from `HelpIcon`. Every `title` written here carries
 * `data-title-value` beside it, which is how the checks tell a value from help:
 * NativeTitleGuardTest refuses every other way of writing a `title` in the views and the
 * presenters, the view tests' renderer refuses a rendered one without the mark, and
 * app/tooltip reports an unmarked one in development mode. docs/STYLE_GUIDELINES.md
 * "Help tooltip" has the rule, and app/value-title is the script's twin of this class.
 */
final readonly class ValueTitle
{
    /** The attribute that marks a `title` as a clipped value rather than help. */
    public const string MARK = 'data-title-value';

    /**
     * The attributes that show a value as a native `title`, with a leading space, or nothing
     * when the value is empty.
     */
    public static function attribute(string $value): string
    {
        return $value === '' ? '' : ' title="' . ViewEscape::escape($value) . '" ' . self::MARK;
    }

    /**
     * The same attributes as an array, for a presenter that takes its attributes as one,
     * where `true` writes the mark bare.
     *
     * @return array<string, string|true>
     */
    public static function attributes(string $value): array
    {
        return $value === '' ? [] : ['title' => $value, self::MARK => true];
    }
}
