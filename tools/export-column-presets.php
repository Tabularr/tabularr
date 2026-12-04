<?php

declare(strict_types=1);

/**
 * Writes one column preset per column builder source, each holding every column that source
 * offers, in the format the column builder's Import takes.
 *
 * A developer imports a file to see every field of one source side by side and to spot a cell
 * that renders unreadably. Each preset pins the filename first, so a row names its file.
 * `ColumnPresetExportTest` imports every preset through the save path's normalizer.
 *
 *     php tools/export-column-presets.php <folder>
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\Cast;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;

/**
 * Every source's preset, keyed by the file name the column builder's Export would give it.
 *
 * @return array<string, array{version: int, preset_type: string, name: string, config: list<array<string, bool|string>>}>
 */
function column_presets_by_source(): array
{
    $presets = [];
    foreach (MediaColumnReferenceCatalog::groupedBuilderOptions() as $group) {
        $config = [['key' => 'file.filename', 'pinned' => true]];
        foreach (Cast::toList($group['options'] ?? []) as $option) {
            $config[] = ['key' => Cast::toString(Cast::toStringKeyedArray($option)['column_key'] ?? '')];
        }
        $name = 'All ' . Cast::toString($group['label'] ?? '') . ' Columns';
        $presets[column_preset_file_name($name)] = [
            'version'     => 1,
            'preset_type' => 'column',
            'name'        => $name,
            'config'      => array_values(MediaColumnReferenceCatalog::normalizePresetColumns($config, false)),
        ];
    }

    return $presets;
}

/** The file name the column builder's Export gives a preset named `$name`. */
function column_preset_file_name(string $name): string
{
    $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');

    return 'column-preset-' . $slug . '.json';
}

$invokedAs = $_SERVER['argv'] ?? [];
$isDirectRun = PHP_SAPI === 'cli'
    && is_array($invokedAs)
    && isset($invokedAs[0])
    && is_string($invokedAs[0])
    && realpath($invokedAs[0]) === realpath(__FILE__);

if ($isDirectRun) {
    $target = isset($invokedAs[1]) && is_string($invokedAs[1]) ? rtrim($invokedAs[1], '/\\') : '';
    if ($target === '') {
        fwrite(STDERR, "Usage: php tools/export-column-presets.php <folder>\n");
        exit(2);
    }
    if (!is_dir($target) && !mkdir($target, 0o777, true) && !is_dir($target)) {
        fwrite(STDERR, "Failed to create {$target}\n");
        exit(1);
    }

    // This script boots no container, so it installs the connection types Bootstrap would.
    ConnectionTypes::install(ConnectionsDefinitions::MODULES);
    $columns = 0;
    $presets = column_presets_by_source();
    foreach ($presets as $file => $preset) {
        $json = json_encode($preset, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        if (file_put_contents($target . '/' . $file, $json) === false) {
            fwrite(STDERR, "Failed to write {$target}/{$file}\n");
            exit(1);
        }
        $columns += count($preset['config']);
    }

    printf("Wrote %d column presets holding %d columns to %s\n", count($presets), $columns, $target);
}
