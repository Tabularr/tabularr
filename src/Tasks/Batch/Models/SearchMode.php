<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Models;

use App\Config\Cli\RunOptions;
use App\Core\ScriptTaskApi;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Contracts\ProvidesOwnFilesInterface;

#[ScriptTaskApi('What getDefaultSearchMode() answers.')]
final class SearchMode
{
    public const string FILESYSTEM = 'filesystem';
    public const string DATABASE = 'database';
    public const string QUERY = 'query';

    /** @return string[] */
    public static function values(): array
    {
        return [
            self::FILESYSTEM,
            self::DATABASE,
            self::QUERY,
        ];
    }

    public static function normalize(?string $mode): ?string
    {
        if ($mode === null || $mode === '') {
            return null;
        }

        $normalized = strtolower(trim($mode));

        if (!in_array($normalized, self::values(), true)) {
            return null;
        }

        return $normalized;
    }

    /**
     * The mode a run searches in. The run's File List Source decides between the disk and the
     * library database, and the task's default, or `filesystem`, decides the rest. Library
     * Database runs the task's query for a query-mode task and lists the live files otherwise.
     */
    public static function resolve(RunOptions $runOptions, ?string $taskDefault): string
    {
        $taskMode = self::normalize($taskDefault) ?? self::FILESYSTEM;

        return match (FileSource::effective($runOptions)) {
            FileSource::DISK => self::FILESYSTEM,
            FileSource::DATABASE => $taskMode === self::QUERY ? self::QUERY : self::DATABASE,
            default => $taskMode,
        };
    }

    /**
     * Whether the run walks its targets on disk. Named files, in a list or by pages, are always walked. Named folders
     * and run_all are walked in `filesystem` mode, and the other modes read the live files a
     * scan has listed under them.
     */
    public static function walksTargets(RunOptions $runOptions, string $mode): bool
    {
        if ($runOptions->namesFiles()) {
            return true;
        }
        if ($runOptions->getDirectories() === [] && !$runOptions->isRunAll()) {
            return false;
        }

        return $mode === self::FILESYSTEM;
    }

    /**
     * Whether the run's files come from the task's own query, so its SQL prefilter already
     * selected them. A query-mode task with no query of its own reads every live file, and a run
     * that walks where the library lacks its files ran no query, so nothing was prefiltered.
     */
    public static function filesComeFromQuery(RunOptions $runOptions, ProcessorInterface $processor): bool
    {
        if ($processor instanceof ProvidesOwnFilesInterface || $runOptions->walksWhereTheLibraryLacksFiles()) {
            return false;
        }
        $mode = self::resolve($runOptions, $processor->getDefaultSearchMode());

        return self::hasOwnQuery($mode, $processor) && !$runOptions->namesFiles();
    }

    /** Whether the task's own query selects the run's files in `$mode`. */
    public static function hasOwnQuery(string $mode, ProcessorInterface $processor): bool
    {
        return $mode === self::QUERY && $processor->getSearchQuery() !== null;
    }
}
