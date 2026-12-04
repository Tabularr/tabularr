<?php

declare(strict_types=1);

namespace App\Web\PresetBrowser;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\TrackPosition;

/**
 * The filter rules that find the files a style preset marks in at least one column.
 *
 * Each column of each style that is on becomes a group: the column's condition and the style's Only
 * When. An Only When with OR is a group for each of its parts, because AND binds before OR. The
 * groups join with OR, so the filter finds what the table would mark.
 */
final class StyleMatchRules
{
    private function __construct() {}

    /**
     * @param array<array-key, mixed> $config A style preset's config, as a save stores it.
     * @return list<array<string, mixed>>
     */
    public static function of(array $config): array
    {
        $groups = [];
        foreach (Cast::toList($config['styles'] ?? null) as $style) {
            $style = Cast::toStringKeyedArray($style);
            if (!Cast::toBool($style['enabled'] ?? true)) {
                continue;
            }
            $track = $style[TrackPosition::KEY] ?? null;
            foreach (Cast::toList($style['columns'] ?? null) as $column) {
                $column = Cast::toStringKeyedArray($column);
                $condition = ['source' => $column['source'] ?? '', 'field' => $column['field'] ?? '', 'operator' => $style['operator'] ?? '', 'values' => $style['values'] ?? [], 'enabled' => true]
                    + ($track === null ? [] : [TrackPosition::KEY => $track]);
                foreach (self::whenParts($style) as $part) {
                    $groups[] = [$condition, ...$part];
                }
            }
        }
        $rules = [];
        foreach ($groups as $index => $group) {
            foreach ($group as $position => $rule) {
                $last = $position === count($group) - 1;
                $rules[] = ['connector' => $last && $index < count($groups) - 1 ? 'or' : 'and'] + $rule;
            }
        }

        return $rules;
    }

    /**
     * The parts of a style's Only When that are on, split where a rule ORs the next, or one empty part.
     *
     * @param array<string, mixed> $style
     * @return list<list<array<string, mixed>>>
     */
    private static function whenParts(array $style): array
    {
        $parts = [[]];
        foreach (Cast::toList($style['when'] ?? null) as $rule) {
            $rule = Cast::toStringKeyedArray($rule);
            if (!Cast::toBool($rule['enabled'] ?? true)) {
                continue;
            }
            $parts[count($parts) - 1][] = $rule;
            if (strtolower(Cast::toString($rule['connector'] ?? 'and')) === 'or') {
                $parts[] = [];
            }
        }

        return array_values(array_filter($parts, static fn(array $part): bool => $part !== [])) ?: [[]];
    }
}
