<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\Utils\VisibleText;

/**
 * The icons a style can store, and the parts of one.
 *
 * An icon is one character after `utf:`, an automatic icon after `auto:`, or a catalog name
 * after its catalog's prefix. `app/icon-picker-validation` accepts the same specs.
 */
final class StyleIcon
{
    /**
     * The automatic icons, one for each case of `App\Web\Services\AutomaticIcon`.
     *
     * @var list<string>
     */
    public const array AUTOMATIC = ['auto:language-flag', 'auto:country-flag', 'auto:file-type'];

    /**
     * The prefixes of the Iconify catalogs, each with Iconify's own collection name.
     *
     * @var array<string, string>
     */
    public const array ICONIFY_PREFIXES = [
        'md-' => 'mdi', 'mdi-' => 'mdi',
        'si-' => 'simple-icons', 'simple-icons-' => 'simple-icons',
        'so-' => 'solar', 'solar-' => 'solar',
        'ti-' => 'tabler', 'tabler-' => 'tabler',
        'ph-' => 'phosphor', 'phosphor-' => 'phosphor',
    ];

    /** A catalog name. Both catalogs write theirs as a lowercase slug. */
    private const string NAME = '[a-z0-9][a-z0-9._-]{0,63}';

    /** The color a name can end in, as hex digits. */
    private const string COLOR = '(?:-#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8}))?';

    private function __construct() {}

    /** The trimmed icon, or '' for text that is no icon. */
    public static function usable(string $icon): string
    {
        $icon = trim($icon);

        return self::isIcon($icon) ? $icon : '';
    }

    /**
     * The class and the color of a Font Awesome icon, or null for any other text. The color is
     * '' for a name that ends in none.
     *
     * @return array{class: string, color: string}|null
     */
    public static function fontAwesome(string $icon): ?array
    {
        if (preg_match('/^fa-(?:solid-)?([a-z0-9]+(?:-[a-z0-9]+)*)' . self::COLOR . '$/D', $icon, $match) !== 1) {
            return null;
        }
        $hash = strpos($icon, '#');

        return ['class' => 'fa-' . $match[1], 'color' => $hash === false ? '' : substr($icon, $hash)];
    }

    private static function isIcon(string $icon): bool
    {
        if (str_starts_with($icon, 'utf:')) {
            return VisibleText::isOneCharacter(substr($icon, 4));
        }
        if (str_starts_with($icon, 'auto:')) {
            return in_array($icon, self::AUTOMATIC, true);
        }
        if (str_starts_with($icon, 'fa-')) {
            return strlen($icon) <= 100 && self::fontAwesome($icon) !== null;
        }
        if (str_contains($icon, '..')) {
            return false;
        }
        if (str_starts_with($icon, 'sh-')) {
            return preg_match('/^sh-' . self::NAME . '$/D', $icon) === 1;
        }

        return array_any(
            array_keys(self::ICONIFY_PREFIXES),
            static fn(string $prefix): bool => preg_match('/^' . $prefix . self::NAME . self::COLOR . '$/D', $icon) === 1,
        );
    }
}
