<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Resources;

use App\MediaTable\Presets\UiPreset;

/**
 * The v1 shape of a filter preset: its id, its name, its flags, and its conditions in the shape a search
 * body sends, so a script can read a preset, add a condition and search with the result. `default` is
 * whether Settings, Media Table names it as the filter the page opens with.
 */
final class FilterPresetResource
{
    /**
     * @param list<array{allOf: list<array<string, mixed>>}> $anyOf
     * @return array<string, mixed>
     */
    public static function toArray(UiPreset $preset, array $anyOf, bool $isDefault): array
    {
        return [
            'uid'       => $preset->uid,
            'name'      => $preset->name,
            'default'   => $isDefault,
            'hidden'    => $preset->isHidden,
            'anyOf'     => $anyOf,
        ];
    }
}
