<?php

declare(strict_types=1);

namespace App\Tasks\Cli;

use App\Config\Cli\RunOptions;
use App\Config\Model\Library;

/**
 * Resolve target paths from Config for task execution.
 *
 * It is the one place the directories and files a run was given become its target paths,
 * shared by BatchTaskCliExecutor, CliTaskRunner and LibraryScanCliRunner.
 */
final class CliTargetPathResolver
{
    /**
     * Build target paths from Config: the directories, or the parent directories of the
     * files when no directory was given.
     *
     * @return list<string>
     */
    public static function fromRunOptions(RunOptions $runOptions): array
    {
        $dirs = $runOptions->getDirectories();

        if (!empty($dirs)) {
            return array_values(array_filter(
                array_map('trim', $dirs),
                static fn(string $p): bool => $p !== '',
            ));
        }

        $files = $runOptions->getFiles();
        if (!empty($files)) {
            $fileDirs = array_filter(
                array_map(static fn(mixed $f): string => dirname(trim((string) $f)), $files),
                static fn(string $p): bool => $p !== '',
            );

            return array_values(array_unique($fileDirs));
        }

        return [];
    }

    /**
     * The target paths a batch run records on its job. A run over every library records
     * each library's folders, as choosing every folder in the Run Task dialog does, so its
     * scope reads by library name and a later run over the same libraries is comparable.
     *
     * @param list<Library> $libraries
     * @return list<string>
     */
    public static function recordedScope(RunOptions $runOptions, array $libraries): array
    {
        $paths = self::fromRunOptions($runOptions);
        if ($paths !== [] || !$runOptions->isRunAll()) {
            return $paths;
        }

        foreach ($libraries as $library) {
            foreach ($library->paths as $libraryPath) {
                $paths[] = $libraryPath->path;
            }
        }
        return array_values(array_unique($paths));
    }

    /**
     * Build target paths from Config using directories only, with no file-path fallback.
     *
     * @return list<string>
     */
    public static function dirsOnly(RunOptions $runOptions): array
    {
        $dirs = $runOptions->getDirectories();

        return array_values(array_filter(
            array_map('trim', $dirs),
            static fn(string $p): bool => $p !== '',
        ));
    }
}
