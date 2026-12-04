<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Config\SettingsRegistry;
use App\Library\TitleTags\Models\TitleTag;

/**
 * Picks a theme color and a displayed Font Awesome icon for a new tag.
 *
 * With a seed the pick is a hash of it, so a sync's preview and its apply give one remote
 * tag the same color and icon.
 */
final readonly class TagAppearancePicker
{
    /** Returns no color when random colors are off. */
    public function color(bool $enabled, ?string $seed = null): ?string
    {
        return $enabled ? self::pick(TitleTag::COLOR_TOKENS, $seed) : null;
    }

    /** Returns no icon when random icons are off. */
    public function icon(bool $enabled, ?string $seed = null): ?string
    {
        return $enabled ? self::pick(SettingsRegistry::TITLE_TAG_RANDOM_ICONS, $seed) : null;
    }

    /**
     * @param non-empty-list<string> $choices
     */
    private static function pick(array $choices, ?string $seed): string
    {
        $index = $seed === null
            ? random_int(0, count($choices) - 1)
            : crc32($seed) % count($choices);

        return $choices[$index];
    }
}
