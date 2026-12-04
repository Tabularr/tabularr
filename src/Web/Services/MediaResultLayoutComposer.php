<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\FieldComparisonCatalog;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Tasks\Execution\Models\TaskResultWording;

/**
 * Places live context and stored task values in one view local block.
 * Preset widths and formats follow moved catalog columns into that block.
 * The saved preset is never changed by this composition.
 */
final class MediaResultLayoutComposer
{
    /** The Result column a finder's results view opens with. */
    public const string RESULT_COLUMN_KEY = 'task_result.match';

    /** The Result column's header, which the builders also name its field by. */
    public const string RESULT_COLUMN_LABEL = 'Result';

    /**
     * @param array<int, array<string, mixed>> $preset
     * @param array<int, array<string, mixed>> $stored
     * @param list<array{column?: string, result?: string}> $layout
     * @param TaskResultWording|null $finderWording A Finder task's words, which add the Result
     *                                             column after the filename. Null adds none.
     * @return list<array<string, mixed>>
     */
    public function compose(
        array $preset,
        array $stored,
        array $layout,
        ?TaskResultWording $finderWording,
        bool $showContext = true,
    ): array {
        $presetByKey = [];
        foreach ($preset as $config) {
            $key = Cast::toString($config['key'] ?? '');
            if ($key !== '' && !isset($presetByKey[$key])) {
                $presetByKey[$key] = $config;
            }
        }
        $storedByKey = [];
        foreach ($stored as $config) {
            $key = Cast::toString($config['key'] ?? '');
            if ($key !== '') {
                $config['enabled'] = true;
                $config['pinned'] = false;
                $meta = $config['meta'] ?? null;
                $config['meta'] = is_array($meta) ? $meta : [];
                $config['meta']['task_block'] = true;
                $storedByKey[$key] = $config;
            }
        }

        $filename = $presetByKey['file.filename']
            ?? (MediaColumnReferenceCatalog::normalizePresetColumns(['file.filename'], false)[0] ?? null);
        $result = [];
        if ($filename !== null) {
            $filename['enabled'] = true;
            $result[] = $filename;
        }
        $used = ['file.filename' => true];
        if ($finderWording !== null) {
            $result[] = [
                'key' => self::RESULT_COLUMN_KEY, 'enabled' => true, 'pinned' => false,
                'meta' => [
                    'label' => self::RESULT_COLUMN_LABEL, 'type' => 'text', 'scope' => 'match', 'source' => 'task_result',
                    'task_block' => true, 'words' => $finderWording->resultWords(),
                ],
            ];
            $used[self::RESULT_COLUMN_KEY] = true;
        }

        foreach ($layout as $entry) {
            if (isset($entry['column'])) {
                $key = $entry['column'];
                if (isset($used[$key])) {
                    continue;
                }
                // A hidden context column must also be removed from its original preset
                // position. Marking it used keeps this choice local to the composed view.
                if (!$showContext) {
                    $used[$key] = true;
                    continue;
                }
                $config = $presetByKey[$key]
                    ?? (MediaColumnReferenceCatalog::normalizePresetColumns([$key], false)[0] ?? null);
                if ($config === null) {
                    continue;
                }
                $config['enabled'] = true;
                $config['pinned'] = false;
                $config['task_block'] = true;
                $result[] = $config;
                $used[$key] = true;
            } elseif (isset($entry['result'])) {
                $key = 'task_result.' . $entry['result'];
                if (isset($used[$key]) || !isset($storedByKey[$key])) {
                    continue;
                }
                $result[] = $storedByKey[$key];
                $used[$key] = true;
            }
        }

        foreach ($storedByKey as $key => $config) {
            if (!isset($used[$key])) {
                $result[] = $config;
                $used[$key] = true;
            }
        }
        foreach ($preset as $config) {
            $key = Cast::toString($config['key'] ?? '');
            if ($key !== '' && !isset($used[$key])) {
                $config['pinned'] = false;
                $result[] = $config;
                $used[$key] = true;
            }
        }

        return self::normalizePinnedPrefix($result);
    }

    /**
     * Adds the unique visible operands from active field rules after a task block.
     * Existing preset configs move with their width and format; missing columns use the
     * ordinary catalog defaults. The caller keeps this result in request state only.
     *
     * @param list<array<string, mixed>> $columns
     * @param array<int, array<string, mixed>> $rules
     * @return list<array<string, mixed>>
     */
    public function withComparisonColumns(array $columns, array $rules): array
    {
        $requested = [];
        foreach ($rules as $rule) {
            if (($rule['enabled'] ?? true) === false || !array_key_exists('compare_to', $rule)) {
                continue;
            }
            foreach ([$rule, $rule['compare_to']] as $operand) {
                if (!is_array($operand)) {
                    continue;
                }
                $source = Cast::toString($operand['source'] ?? '');
                $field = Cast::toString($operand['field'] ?? '');
                $key = $source . '.' . $field;
                if ($source !== '' && $field !== '' && !isset($requested[$key])
                    && FieldComparisonCatalog::field($source, $field) !== null) {
                    $requested[$key] = true;
                }
            }
        }
        if ($requested === []) {
            return $columns;
        }

        $byKey = [];
        foreach ($columns as &$config) {
            $key = Cast::toString($config['key'] ?? '');
            if ($key !== '') {
                $byKey[$key] = $config;
                if (isset($requested[$key]) && self::belongsToTaskBlock($key, $config)) {
                    $config['enabled'] = true;
                    unset($requested[$key]);
                }
            }
        }
        unset($config);
        if ($requested === []) {
            return self::normalizePinnedPrefix($columns);
        }
        $overlay = [];
        foreach (array_keys($requested) as $key) {
            $config = $byKey[$key]
                ?? (MediaColumnReferenceCatalog::normalizePresetColumns([$key], false)[0] ?? null);
            if ($config === null) {
                continue;
            }
            $config['enabled'] = true;
            $config['pinned'] = false;
            $config['comparison_block'] = true;
            $overlay[$key] = $config;
        }
        if ($overlay === []) {
            return $columns;
        }

        $remaining = [];
        $insertAfter = -1;
        foreach ($columns as $config) {
            $key = Cast::toString($config['key'] ?? '');
            if (isset($overlay[$key])) {
                continue;
            }
            $remaining[] = $config;
            if ($key === 'file.filename' || self::belongsToTaskBlock($key, $config)) {
                $insertAfter = count($remaining) - 1;
            }
        }

        array_splice($remaining, $insertAfter + 1, 0, array_values($overlay));
        return self::normalizePinnedPrefix($remaining);
    }

    /**
     * The visible columns that close a task block, because the next column is outside the
     * block or there is none. The table draws the block's right edge on these cells.
     *
     * @param array<array-key, string> $visibleKeys
     * @param array<string, array<string, mixed>> $configByKey
     * @return array<string, true>
     */
    public static function taskBlockEnds(array $visibleKeys, array $configByKey): array
    {
        $ends = [];
        $previous = null;
        foreach ($visibleKeys as $key) {
            $inBlock = self::belongsToTaskBlock($key, $configByKey[$key] ?? []);
            if ($previous !== null && !$inBlock) {
                $ends[$previous] = true;
            }
            $previous = $inBlock ? $key : null;
        }
        if ($previous !== null) {
            $ends[$previous] = true;
        }

        return $ends;
    }

    /**
     * Identifies task columns from their markers or stored result keys.
     *
     * @param array<string, mixed> $config
     */
    public static function belongsToTaskBlock(string $key, array $config): bool
    {
        $meta = $config['meta'] ?? null;

        return ($config['task_block'] ?? false) === true
            || (is_array($meta) && ($meta['task_block'] ?? false) === true)
            || str_starts_with($key, 'task_result.');
    }

    /**
     * A sticky column after a scrolling column cannot behave as a stable table prefix.
     * Preserve the leading pinned run and demote every later pinned config.
     *
     * @param list<array<string, mixed>> $columns
     * @return list<array<string, mixed>>
     */
    private static function normalizePinnedPrefix(array $columns): array
    {
        $seenUnpinned = false;
        foreach ($columns as &$column) {
            if (($column['pinned'] ?? false) !== true) {
                $seenUnpinned = true;
                continue;
            }
            if ($seenUnpinned) {
                $column['pinned'] = false;
            }
        }
        unset($column);

        return $columns;
    }
}
