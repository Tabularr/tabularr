<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;

/**
 * A tab's unsaved change to the columns of its column preset.
 *
 * A request carries it as `column_draft`, the tab's columns in order as comma-separated keys.
 * A key is led by `^` when the column is pinned, `-` when it is hidden, and `*` when it is
 * highlighted. The draft names those three facts for every column, and a column's label,
 * format, width, wrap, and sort come from the preset. A key the preset does not hold takes the
 * catalog's defaults. `app/column-draft` writes the same form in the browser.
 *
 * A tab can hold a draft of each of two presets, because the Posters view has one of its own. The
 * drafts are joined by `;`, each led by its preset's id and a `:`.
 *
 * The form is compact because every block of rows the table fetches sends it in the URL, and a
 * reverse proxy refuses a request line much over 8 KB.
 */
final class ColumnDraft
{
    private const string FLAG_PINNED = '^';
    private const string FLAG_HIDDEN = '-';
    private const string FLAG_HIGHLIGHT = '*';

    /** The draft of a preset among the drafts a request carries, or "". */
    public static function ofPreset(string $drafts, string $presetId): string
    {
        foreach (explode(';', $drafts) as $draft) {
            if (str_starts_with($draft, $presetId . ':')) {
                return substr($draft, strlen($presetId) + 1);
            }
        }

        return '';
    }

    /**
     * The preset's columns with the tab's changes. A draft that names no shown column of the
     * catalog changes nothing.
     *
     * @param array<int, array<string, bool|string>> $columns the preset's normalized columns
     * @return array<int, array<string, bool|string>>
     */
    public static function apply(array $columns, string $draft): array
    {
        $saved = [];
        foreach ($columns as $column) {
            $saved[Cast::toString($column['key'] ?? '')] = $column;
        }

        $changed = [];
        foreach (explode(',', $draft) as $token) {
            $token = trim($token);
            $key = ltrim($token, self::FLAG_PINNED . self::FLAG_HIDDEN . self::FLAG_HIGHLIGHT);
            if ($key === '') {
                continue;
            }
            $flags = substr($token, 0, strlen($token) - strlen($key));
            $changed[] = [
                ...$saved[$key] ?? ['key' => $key],
                'pinned'    => str_contains($flags, self::FLAG_PINNED),
                'enabled'   => !str_contains($flags, self::FLAG_HIDDEN),
                'highlight' => str_contains($flags, self::FLAG_HIGHLIGHT),
            ];
        }
        $normalized = MediaColumnReferenceCatalog::normalizePresetColumns($changed, fallbackToDefault: false);
        $shown = array_any($normalized, static fn(array $column): bool => ($column['enabled'] ?? true) === true);

        return $shown ? $normalized : $columns;
    }
}
