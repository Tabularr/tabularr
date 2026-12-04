<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;

/** The scan scope and worker limit recorded for the monitor. */
final readonly class ScanRunSettings
{
    public const string SCOPE_KEY = 'scan_scope';
    public const string MEMORY_KEY = 'effective_memory_limit_mb';

    /**
     * Explicit paths take precedence over the library selector.
     * @param array<string, mixed> $options
     * @param list<string> $targetPaths
     * @param array<int, string> $libraryPaths
     */
    public static function scope(array $options, array $targetPaths, array $libraryPaths): string
    {
        $paths = is_array($options['target_paths'] ?? null) && $options['target_paths'] !== []
            ? array_map(Cast::toString(...), $options['target_paths']) : $targetPaths;
        if ($paths === []) {
            return Cast::toBool($options['run_all'] ?? false) ? 'All libraries' : 'Selected libraries';
        }

        $selected = array_values(array_unique(array_map(PathNormalizer::normalize(...), $paths)));
        $all = array_values(array_unique(array_map(PathNormalizer::normalize(...), $libraryPaths)));
        sort($selected);
        sort($all);
        return $all !== [] && $selected === $all ? 'All libraries' : 'Selected paths';
    }
}
