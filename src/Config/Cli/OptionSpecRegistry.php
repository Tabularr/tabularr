<?php

declare(strict_types=1);

namespace App\Config\Cli;

use App\Config\CliOptions;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/**
 * The single source of truth for every command-line option the application accepts.
 *
 * Adding an option is a one-line {@see OptionSpec} entry here, plus the matching
 * {@see CliOptions} property and setter, rather than touching four `const` tables, two
 * override methods and a hand-written help array.
 *
 * Entries are listed in the order they appear in `--help`, and the parsing and override
 * loops are order-independent. A flag is its option key with dashes, so `--delay-seconds` is
 * `delay_seconds`. Only `--dir` and `--file` differ, because each names one target of a list that
 * is no option. A parse-only option such as `list` or `run` carries a null
 * `apply` and `overrideKey` and an empty help text, so it is accepted on the command line
 * and neither pushed into {@see CliOptions} nor shown in help.
 *
 * An option belongs to the run the command line started, and the runs the process takes from the
 * queue after it never see it, see {@see RunOptions::beginRun()}. The few with `ofProcess` describe
 * the process instead: `silent`, `debug`, `errors-only`, `show-progress`, and `formatting` say what
 * its console shows, and `defines` names its database file and the pattern its scans read episode
 * ranges with, which are both read once per process.
 */
final class OptionSpecRegistry
{
    /** @var list<OptionSpec>|null */
    private ?array $specs = null;

    /** @return list<OptionSpec> */
    public function all(): array
    {
        return $this->specs ??= $this->build();
    }

    /** @return list<OptionSpec> */
    private function build(): array
    {
        $bool = static fn(callable $set): \Closure => static function (CliOptions $o, mixed $v) use ($set): void {
            $set($o, Cast::toBool($v));
        };
        $int = static fn(callable $set): \Closure => static function (CliOptions $o, mixed $v) use ($set): void {
            $set($o, Cast::toInt($v));
        };
        $string = static fn(callable $set): \Closure => static function (CliOptions $o, mixed $v) use ($set): void {
            $set($o, Cast::toString($v));
        };

        return [
            // Repeatable path/list sources.
            new OptionSpec(
                'dir',
                'directories',
                OptionSpec::TYPE_PATH_REPEATABLE,
                static function (CliOptions $o, mixed $v): void {
                    // Coerce a parsed repeatable value into a clean list of strings, for the array setters
                    // on {@see CliOptions}.
                    $o->setDirectories(Cast::toStringListFromScalarOrArray($v));
                },
                '<path>',
                'Base folder to scan (repeatable)',
            ),
            new OptionSpec(
                'file',
                'files',
                OptionSpec::TYPE_PATH_REPEATABLE,
                static function (CliOptions $o, mixed $v): void {
                    $o->setFiles(Cast::toStringListFromScalarOrArray($v));
                },
                '<path>',
                'Process specific file(s) (repeatable)',
            ),
            new OptionSpec(
                'include-paths',
                'include_paths',
                OptionSpec::TYPE_REPEATABLE,
                static function (CliOptions $o, mixed $v): void {
                    $o->setIncludePaths(Cast::toStringListFromScalarOrArray($v));
                },
                '<regex>',
                'Include paths holding this text, or matching it between slashes as a regex (repeatable)',
            ),
            new OptionSpec(
                'exclude-paths',
                'exclude_paths',
                OptionSpec::TYPE_REPEATABLE,
                static function (CliOptions $o, mixed $v): void {
                    $o->setExcludePaths(Cast::toStringListFromScalarOrArray($v));
                },
                '<regex>',
                'Exclude paths holding this text, or matching it between slashes as a regex (repeatable)',
            ),
            new OptionSpec(
                'include-filenames',
                'include_filenames',
                OptionSpec::TYPE_REPEATABLE,
                static function (CliOptions $o, mixed $v): void {
                    $o->setIncludeFilenames(Cast::toStringListFromScalarOrArray($v));
                },
                '<regex>',
                'Include filenames holding this text, or matching it between slashes as a regex (repeatable)',
            ),
            new OptionSpec(
                'exclude-filenames',
                'exclude_filenames',
                OptionSpec::TYPE_REPEATABLE,
                static function (CliOptions $o, mixed $v): void {
                    $o->setExcludeFilenames(Cast::toStringListFromScalarOrArray($v));
                },
                '<regex>',
                'Exclude filenames holding this text, or matching it between slashes as a regex (repeatable)',
            ),
            new OptionSpec(
                'include-extensions',
                'include_extensions',
                OptionSpec::TYPE_REPEATABLE,
                static function (CliOptions $o, mixed $v): void {
                    $o->setIncludeExtensions(Cast::toStringListFromScalarOrArray($v));
                },
                '<ext>',
                'Include files with this extension or @group (no dot, repeatable)',
            ),
            new OptionSpec(
                'exclude-extensions',
                'exclude_extensions',
                OptionSpec::TYPE_REPEATABLE,
                static function (CliOptions $o, mixed $v): void {
                    $o->setExcludeExtensions(Cast::toStringListFromScalarOrArray($v));
                },
                '<ext>',
                'Exclude files with this extension or @group (repeatable)',
            ),
            new OptionSpec(
                'required-title-tags',
                'required_title_tags',
                OptionSpec::TYPE_REPEATABLE,
                static function (CliOptions $o, mixed $v): void {
                    $o->setRequiredTitleTags(Cast::toStringListFromScalarOrArray($v));
                },
                '<tag-key>',
                'Only process titles with these tags (repeatable)',
            ),
            new OptionSpec(
                'excluded-title-tags',
                'excluded_title_tags',
                OptionSpec::TYPE_REPEATABLE,
                static function (CliOptions $o, mixed $v): void {
                    $o->setExcludedTitleTags(Cast::toStringListFromScalarOrArray($v));
                },
                '<tag-key>',
                'Exclude titles with these tags (repeatable)',
            ),
            new OptionSpec(
                'filters',
                'filters',
                OptionSpec::TYPE_REPEATABLE,
                static function (CliOptions $o, mixed $v): void {
                    $o->setFilters(Cast::toStringListFromScalarOrArray($v));
                },
                '<string>',
                'Apply action only to files that match (repeatable). Operators: !== == >= <= != !~ > < = ~',
            ),
            new OptionSpec(
                'defines',
                'defines',
                OptionSpec::TYPE_REPEATABLE,
                static function (CliOptions $o, mixed $v): void {
                    $o->setDefines(Cast::toStringListFromScalarOrArray($v));
                },
                '<string>',
                'Custom all-purpose parameter (repeatable)',
                ofProcess: true,
            ),

            // Single-value string options.
            new OptionSpec(
                'batch-mode',
                'batch_mode',
                OptionSpec::TYPE_STRING,
                $string(static fn(CliOptions $o, string $v) => $o->setBatchMode($v)),
                '<mode>',
                'Batch mode: single|season|title|directory|all',
            ),
            new OptionSpec(
                'file-source',
                'file_source',
                OptionSpec::TYPE_STRING,
                $string(static fn(CliOptions $o, string $v) => $o->setFileSource($v)),
                '<source>',
                'Where the run finds the files in its folders: automatic|disk|database',
            ),
            new OptionSpec(
                'required-title-tag-mode',
                'required_title_tag_mode',
                OptionSpec::TYPE_STRING,
                $string(static fn(CliOptions $o, string $v) => $o->setRequiredTitleTagMode($v)),
                '<any|all>',
                'How required title tags combine',
            ),

            // Boolean flags.
            new OptionSpec(
                'log-reasoning',
                'log_reasoning',
                OptionSpec::TYPE_BOOL,
                $bool(static fn(CliOptions $o, bool $v) => $o->setLogReasoning($v)),
                '<bool>',
                'Show detailed output (console output only; file/task logs follow Tabularr\'s minimum_log_level)',
            ),
            new OptionSpec(
                'dry-run',
                'dry_run',
                OptionSpec::TYPE_BOOL,
                $bool(static fn(CliOptions $o, bool $v) => $o->setDryRun($v)),
                '<bool>',
                'Show what would be done without making changes',
            ),
            new OptionSpec(
                'ignore-errors',
                'ignore_errors',
                OptionSpec::TYPE_BOOL,
                $bool(static fn(CliOptions $o, bool $v) => $o->setIgnoreErrors($v)),
                '<bool>',
                'Continue processing even if errors occur',
            ),
            new OptionSpec(
                'silent',
                'silent',
                OptionSpec::TYPE_BOOL,
                $bool(static fn(CliOptions $o, bool $v) => $o->setSilent($v)),
                '<bool>',
                'Suppress most output (console output only; file/task logs follow Tabularr\'s minimum_log_level)',
                ofProcess: true,
            ),
            new OptionSpec(
                'debug',
                'debug',
                OptionSpec::TYPE_BOOL,
                $bool(static fn(CliOptions $o, bool $v) => $o->setDebug($v)),
                '<bool>',
                'Enable debug level logging/output (console output only; file/task logs follow Tabularr\'s minimum_log_level)',
                ofProcess: true,
            ),
            new OptionSpec(
                'errors-only',
                'errors_only',
                OptionSpec::TYPE_BOOL,
                $bool(static fn(CliOptions $o, bool $v) => $o->setErrorsOnly($v)),
                '<bool>',
                'Only show error messages',
                ofProcess: true,
            ),
            new OptionSpec(
                'skip-hidden',
                'skip_hidden',
                OptionSpec::TYPE_BOOL,
                $bool(static fn(CliOptions $o, bool $v) => $o->setSkipHidden($v)),
                '<bool>',
                'Skip hidden files and folders (starting with .)',
            ),
            new OptionSpec(
                'skip-processed',
                'skip_processed',
                OptionSpec::TYPE_BOOL,
                $bool(static fn(CliOptions $o, bool $v) => $o->setSkipProcessed($v)),
                '<bool>',
                'Skip files this task has already handled',
            ),
            new OptionSpec(
                'remove-temp-tracks',
                'remove_temp_tracks',
                OptionSpec::TYPE_BOOL,
                $bool(static fn(CliOptions $o, bool $v) => $o->setRemoveTempTracks($v)),
                '<bool>',
                'Delete the tracks a task extracts to work on as each file finishes',
            ),
            new OptionSpec(
                'show-progress',
                'show_progress',
                OptionSpec::TYPE_BOOL,
                $bool(static fn(CliOptions $o, bool $v) => $o->setShowProgress($v)),
                '<bool>',
                'Show progress bar',
                ofProcess: true,
            ),
            new OptionSpec(
                'perf-trace',
                'perf_trace',
                OptionSpec::TYPE_BOOL,
                $bool(static fn(CliOptions $o, bool $v) => $o->setPerfTrace($v)),
                '<bool>',
                'Collect and print the per-segment performance breakdown at run end',
            ),
            new OptionSpec(
                'check-file-use',
                'check_file_use',
                OptionSpec::TYPE_BOOL,
                $bool(static fn(CliOptions $o, bool $v) => $o->setCheckFileUse($v)),
                '<bool>',
                'Skip files another program is writing, encoding, or playing (the checks in ' . NameMark::of(SettingsPath::Tasks->value) . ')',
            ),
            new OptionSpec(
                'update-version-tag',
                'update_version_tag',
                OptionSpec::TYPE_BOOL,
                $bool(static fn(CliOptions $o, bool $v) => $o->setUpdateVersionTag($v)),
                '<bool>',
                'Add or update the version tag in filenames',
            ),
            new OptionSpec(
                'ask-connections-to-rescan',
                'ask_connections_to_rescan',
                OptionSpec::TYPE_BOOL,
                $bool(static fn(CliOptions $o, bool $v) => $o->setAskConnectionsToRescan($v)),
                '<bool>',
                'Ask the connections that cover the changed titles to rescan them after the run',
            ),
            new OptionSpec(
                'rename-in-media-manager',
                'rename_in_media_manager',
                OptionSpec::TYPE_BOOL,
                $bool(static fn(CliOptions $o, bool $v) => $o->setRenameInMediaManager($v)),
                '<bool>',
                'Rename changed files to the names Sonarr or Radarr suggests after the rescan',
            ),
            new OptionSpec(
                'finished-output',
                'finished_output',
                OptionSpec::TYPE_STRING,
                $string(static fn(CliOptions $o, string $v) => $o->setFinishedOutput($v)),
                '<value>',
                'What happens to verified output: install|always-wait|wait-when-unsure',
            ),
            new OptionSpec(
                'write-log-file',
                'write_log_file',
                OptionSpec::TYPE_BOOL,
                $bool(static fn(CliOptions $o, bool $v) => $o->setWriteLogFile($v)),
                '<bool>',
                'Write to log file',
            ),
            new OptionSpec(
                'formatting',
                'formatting',
                OptionSpec::TYPE_BOOL,
                $bool(static fn(CliOptions $o, bool $v) => $o->setFormatting($v)),
                '<bool>',
                'Format output for clarity',
                ofProcess: true,
            ),
            new OptionSpec(
                'run-all',
                'run_all',
                OptionSpec::TYPE_BOOL,
                $bool(static fn(CliOptions $o, bool $v) => $o->setRunAll($v)),
                '<bool>',
                'Explicitly run across all configured library paths',
            ),

            // Numeric options.
            new OptionSpec(
                'delay-seconds',
                'delay_seconds',
                OptionSpec::TYPE_INT,
                $int(static fn(CliOptions $o, int $v) => $o->setDelaySeconds($v)),
                '<seconds>',
                'Delay between files (default: 0)',
            ),
            // Both limits are master options. The engine reads their merged values at run start.
            new OptionSpec(
                'file-time-limit-seconds',
                'file_time_limit_seconds',
                OptionSpec::TYPE_INT,
                $int(static fn(CliOptions $o, int $v) => $o->setFileTimeLimitSeconds($v)),
                '<seconds>',
                'Time limit per file (0 = unlimited)',
            ),
            new OptionSpec(
                'run-time-limit-seconds',
                'run_time_limit_seconds',
                OptionSpec::TYPE_INT,
                $int(static fn(CliOptions $o, int $v) => $o->setRunTimeLimitSeconds($v)),
                '<seconds>',
                'Time limit per run (0 = unlimited)',
            ),
            new OptionSpec(
                'mediainfo-workers',
                'mediainfo_workers',
                OptionSpec::TYPE_INT,
                $int(static fn(CliOptions $o, int $v) => $o->setMediaInfoWorkers($v)),
                '<count>',
                'Number of MediaInfo processes reading files at once (default: 1)',
            ),

            // Parse-only options (accepted, not applied to CliOptions).
            // `option` must be listed even though nothing here consumes it. The parser
            // exits with 1 on an unknown flag, so without an entry `--option x=1` could not
            // be typed at all. CliTaskRunner reads it separately through getopt and
            // TaskOptionArgParser parses it. A task-specific option is not a CliOptions
            // key, so it deliberately has no apply or overrideKey.
            new OptionSpec(
                'option',
                null,
                OptionSpec::TYPE_REPEATABLE,
                null,
                '<key=value>',
                'Task-specific option (repeatable; read by the type the task declares for it)',
            ),
            // Per run, and read by CliTaskRunner alone. It stands in for the
            // `tasks_outside_libraries` setting, which the CLI does not read.
            new OptionSpec(
                'outside-library',
                null,
                OptionSpec::TYPE_BOOL,
                null,
                '',
                'Allow a --dir or --file outside every library; the folder becomes a work folder',
            ),
            new OptionSpec('list', null, OptionSpec::TYPE_BOOL, null, '', ''),
            new OptionSpec('run', null, OptionSpec::TYPE_STRING, null, '', ''),
        ];
    }

}
