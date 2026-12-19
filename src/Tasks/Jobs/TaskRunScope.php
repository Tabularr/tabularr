<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Config\LibraryPathMatcher;
use App\Config\Model\Library;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;

/** Names a run's target paths and compares the scope of runs of the same task. */
final class TaskRunScope
{
    /** The scope a run over every library records when it names no path. */
    public const string EVERY_LIBRARY = 'All libraries';

    /**
     * The run's scope on one line: its first path and how many more it covered, or its first
     * library and how many more when every path is a whole library.
     *
     * @param list<Library> $libraries
     */
    public static function summary(TaskJob $job, array $libraries): string
    {
        $labels = self::labels($job, $libraries);
        $more = count($labels) - 1;
        if ($more < 1) {
            return $labels[0];
        }
        $names = array_map(static fn(Library $library): string => $library->name, $libraries);
        $rest = array_diff($labels, $names) === []
            ? CountFormatter::withNoun($more, 'more library', 'more libraries')
            : CountFormatter::format($more) . ' more';

        return $labels[0] . ' and ' . $rest;
    }

    /**
     * Every path the run covered, once each, or the one line that stands for an unrecorded scope.
     *
     * @param list<Library> $libraries
     * @return non-empty-list<string>
     */
    public static function labels(TaskJob $job, array $libraries): array
    {
        // A real run on the files a dry run found keeps the dry run's scope as its targets, and
        // its summary names the files it takes.
        if ($job->foundByDryRun() > 0 && $job->targetSummary !== null && $job->targetSummary !== '') {
            return [$job->targetSummary];
        }
        $labels = [];
        foreach ($job->targetPaths as $path) {
            $label = self::pathLabel($path, $libraries);
            if ($label !== '') {
                $labels[] = $label;
            }
        }
        if ($labels === []) {
            return [$job->targetSummary !== null && $job->targetSummary !== '' ? $job->targetSummary : 'Scope not recorded'];
        }
        return array_values(array_unique($labels));
    }

    /** Options and progress summaries do not change a run's target paths. */
    public static function sameTaskAndScope(TaskJob $left, TaskJob $right): bool
    {
        $paths = self::paths($left);
        return $paths !== [] && $left->taskKey === $right->taskKey && $paths === self::paths($right);
    }

    /** @return list<string> The scope ignores path order, duplicate paths and equivalent filesystem spellings. */
    public static function paths(TaskJob $job): array
    {
        $paths = array_values(array_unique(array_map(PathNormalizer::onDiskKey(...), $job->targetPaths)));
        sort($paths, SORT_STRING);
        return $paths;
    }

    /** @param list<Library> $libraries */
    private static function pathLabel(string $path, array $libraries): string
    {
        $match = LibraryPathMatcher::match($libraries, $path);
        if ($match === null) {
            return PathNormalizer::forDisplay($path);
        }
        foreach ($libraries as $library) {
            if (!in_array($match, $library->paths, true)) {
                continue;
            }
            // The folders under the library read as one breadcrumb with the library's name.
            $folders = array_filter(explode('/', substr(PathNormalizer::normalize($path), strlen($match->path))), static fn(string $folder): bool => $folder !== '');
            return implode(' / ', [$library->name, ...$folders]);
        }
        return PathNormalizer::forDisplay($path);
    }
}
