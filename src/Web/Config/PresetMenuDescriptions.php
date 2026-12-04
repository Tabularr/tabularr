<?php

declare(strict_types=1);

namespace App\Web\Config;

use App\Core\Utils\Cast;

/**
 * Whether a preset menu draws a preset's description under its name, the stored value of
 * `ui.preset_menu_descriptions` on the Media Table settings page.
 *
 * Automatic, the default, hides the descriptions in the Style, Columns, and Filters menus of the
 * Media page and in the Preset menus of the column, filter, and style builders, whose presets explain
 * themselves and whose menus the lines make long, and shows them in every other preset menu, such as
 * Task Presets, whose presets are harder to tell apart. Show and
 * Hide apply to every preset menu. A hidden description is the option's hover text, so a person
 * can still read it. `app/preset-description` applies the choice in the browser.
 */
enum PresetMenuDescriptions: string
{
    /** The setting this enum is the value of. */
    public const string SETTING = 'ui.preset_menu_descriptions';

    /** Hidden in the Media page's three menus and the builders' menus, shown in every other preset menu. The default. */
    case Automatic = 'automatic';

    /** Shown in every preset menu. */
    case Show = 'show';

    /** Hidden in every preset menu, and shown on hover. */
    case Hide = 'hide';

    /** The choice a stored value names, Automatic for a value it does not know. */
    public static function fromSetting(mixed $raw): self
    {
        return self::tryFrom(strtolower(trim(Cast::toString($raw ?? '')))) ?? self::Automatic;
    }

    /**
     * The settings page's menu, every choice by its name.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(static fn(self $choice): array => ['value' => $choice->value, 'label' => $choice->name], self::cases());
    }
}
