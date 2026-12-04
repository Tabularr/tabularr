<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\MediaTable\Presets\UiPreset;

/**
 * The style presets a Media page has on, from the ids its Styles menu chose, in the order the
 * page applies them. The Media page and the Preview of a column or filter preset both read them
 * here, so the Preview draws a preset as that person's table would.
 */
final class ActiveStylePresets
{
    /** The id that means every style preset the Styles menu lists. */
    public const string ALL = '__all__';

    /**
     * The presets the ids name, in the order of the ids. `__all__` alone means every preset the
     * Styles menu lists, which leaves out the hidden ones, and a hidden preset named by its id
     * still applies. An id of a preset that is gone names nothing.
     *
     * @param list<UiPreset> $presets every style preset, as the Styles menu reads them
     * @param list<string> $ids
     * @return list<UiPreset>
     */
    public static function of(array $presets, array $ids): array
    {
        if ($ids === [self::ALL]) {
            return array_values(array_filter($presets, static fn(UiPreset $preset): bool => !$preset->isHidden));
        }
        $byId = [];
        foreach ($presets as $preset) {
            $byId[(string) $preset->id] = $preset;
        }
        $active = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $active[] = $byId[$id];
                unset($byId[$id]);
            }
        }

        return $active;
    }

    /**
     * The ids a request names, as the Styles menu sends them: `__all__`, or ids joined by commas.
     *
     * @return list<string>
     */
    public static function idsOf(string $raw): array
    {
        $raw = strtolower(trim($raw));
        if ($raw === self::ALL) {
            return [self::ALL];
        }
        if ($raw === '' || $raw === '__none__') {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(trim(...), explode(',', $raw)), static fn(string $id): bool => $id !== '')));
    }
}
