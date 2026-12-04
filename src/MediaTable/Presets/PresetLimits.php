<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\Utils\VisibleText;

/**
 * How large a preset can be when it is saved or imported.
 *
 * Each limit is above what any shipped template holds and below what the Media Table stops
 * drawing. A stored preset above one keeps working, and cannot be saved again above it.
 */
final class PresetLimits
{
    /** Bytes of a preset's stored config. 500 styles of the shipped templates take 190 KB. */
    public const int BYTES = 512 * 1024;

    public const int NAME_LENGTH = 100;

    /**
     * Characters of a preset's description, which a preset menu shows under its name. It is what a
     * preset's source keeps of the description it came with, so the longest description of a template
     * that comes with Tabularr fits, and Share asks for a shorter one when the presets website takes less.
     */
    public const int DESCRIPTION_LENGTH = 400;

    /**
     * The placeholder of every Description field of a preset, which is short so it shows whole
     * in a builder's header beside the Name field.
     */
    public const string DESCRIPTION_PLACEHOLDER = 'Shown under the name';
    public const int LABEL_LENGTH = 80;

    /** Characters of one value, and of one end of a range. */
    public const int VALUE_LENGTH = 500;
    public const int RANGE_LENGTH = 40;

    /** Columns of a column preset, which is above what the catalog offers. */
    public const int COLUMNS = 1000;

    /** Rules of a filter. SQLite refuses a statement 1,000 expressions deep. */
    public const int FILTER_RULES = 60;

    /** Rules of one style's Only When. Original Language Audio holds 202. */
    public const int WHEN_RULES = 300;

    /** Values of one rule or style, and of a whole list of rules. SQLite binds 32,766 in a statement. */
    public const int RULE_VALUES = 200;
    public const int LIST_VALUES = 12000;

    /** Styles of a preset. Yes and No Dots holds 72, and a merge adds up several presets. */
    public const int STYLES = 500;

    /** Columns of one style. Essentials holds 22 on one. */
    public const int STYLE_COLUMNS = 200;

    private function __construct() {}

    /** Why a preset's description is too long to store, or null when it is not. */
    public static function descriptionTooLong(string $description): ?string
    {
        return mb_strlen($description) > self::DESCRIPTION_LENGTH
            ? 'A preset description takes at most ' . self::DESCRIPTION_LENGTH . ' characters.'
            : null;
    }

    /**
     * A description that came from outside, such as a preset file or a settings file, without
     * characters that do not show and cut to {@see DESCRIPTION_LENGTH}. The cut text is cleaned
     * again, because a cut can end after the joiner of an emoji or on a wide space, which the next
     * read of the text would drop, so the same text then reads back the same each time.
     */
    public static function fitDescription(string $description): string
    {
        return VisibleText::clean(mb_substr(VisibleText::clean($description), 0, self::DESCRIPTION_LENGTH));
    }

    /** What makes a preset too large to store, from its name and its config as JSON, or null. */
    public static function tooLarge(string $name, string $configJson): ?string
    {
        if (mb_strlen($name) > self::NAME_LENGTH) {
            return 'A preset name takes at most ' . self::NAME_LENGTH . ' characters.';
        }

        return strlen($configJson) > self::BYTES ? 'A preset takes at most ' . intdiv(self::BYTES, 1024) . ' KB. This one is larger.' : null;
    }
}
