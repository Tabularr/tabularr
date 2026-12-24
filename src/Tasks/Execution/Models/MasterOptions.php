<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

use App\Config\Cli\FinishedOutput;
use App\Config\Cli\RunOptions;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Core\ValueCatalog;
use App\Tasks\Batch\Models\FileSource;
use App\Tasks\Execution\TaskOptionHistory;

/**
 * The master run options are the closed set of knobs that mean the same thing for nearly
 * every batch task: targeting, filtering, safety and pacing.
 *
 * This class is the single authority. {@see \App\Tasks\Execution\TaskRegistry} appends
 * {@see SCHEMA} to every task's `options_schema` under `group => 'master'`, so the Run Task
 * panel renders one shared Run Options panel instead of around 20 tasks each hand-redeclaring
 * `skip_processed`, `check_file_use` and `file_time_limit_seconds` and drifting apart. A task
 * opts out wholesale with `#[Task(sharedOptions: false)]`, which is what a plan-driven file
 * operation does because its input is a plan rather than a filter, or drops individual fields
 * with `hiddenSharedOptions: ['update_version_tag']`.
 *
 * Every key here is an {@see \App\Config\Cli\OptionSpecRegistry} overrideKey, so a posted
 * master option reaches {@see RunOptions} through the run's `setScriptDefaults()` and every
 * existing getter keeps working untouched. Keep it that way: a master field with no spec
 * renders in the panel and then does nothing, which is what
 * `file_time_limit_seconds` did until it was given one.
 *
 * Adding a field here is a real decision, because it appears on every task panel. A knob
 * that only one task or one family cares about is a task option, declared in that task's
 * own `#[Task(optionsSchema: …)]`. See docs/TASK_ENGINE.md "Task options".
 */
final class MasterOptions
{
    /**
     * The tasks that extract tracks to a temporary file to work on, so Remove Temporary Tracks
     * means something to them. `MasterOptionsReadTest` holds the list to the code each task
     * reaches. A script task cannot reach that code, so it is never on the list.
     *
     * @var list<class-string>
     */
    public const array TEMP_TRACK_TASKS = [
        \App\Tasks\User\Subtitles\AddSrtTrackFromAssOrVtt::class,
        \App\Tasks\User\Subtitles\AddSrtTrackFromImageBasedSubtitles::class,
        \App\Tasks\User\Check\CheckSubtitleLanguages::class,
        \App\Tasks\User\Subtitles\CleanEmbeddedSubtitles::class,
        \App\Tasks\User\Subtitles\CleanSubtitleFiles::class,
        \App\Tasks\User\Subtitles\ConvertAssToSrt::class,
        \App\Tasks\User\Subtitles\AddSrtFilesFromImageBasedSubtitles::class,
        \App\Tasks\User\Subtitles\ConvertImageBasedSubtitlesToSrtFiles::class,
        \App\Tasks\User\Subtitles\ConvertImageBasedSubtitlesToSrtTracks::class,
        \App\Tasks\User\Subtitles\ConvertVttToSrt::class,
        \App\Tasks\User\Subtitles\EmbedSubtitles::class,
        \App\Tasks\User\Subtitles\ExtractSubtitles::class,
        \App\Tasks\User\Audio\FixAudioDelay::class,
        \App\Tasks\User\Subtitles\FixEmbeddedSubtitles::class,
        \App\Tasks\User\Subtitles\RemoveAssTagsFromEmbeddedSrt::class,
        \App\Tasks\User\Fix\RepairDurationMismatch::class,
        \App\Tasks\User\Subtitles\SetLanguagesOfUndeterminedSubtitleTracks::class,
        \App\Tasks\User\Subtitles\SyncEmbeddedSubtitles::class,
        \App\Tasks\User\Subtitles\TrimSubtitlesToVideoDuration::class,
    ];

    /** The reserved `group` value marking a field as master-owned. */
    public const string GROUP = 'master';

    /**
     * What a time limit of 0 reads as wherever its value shows, because 0 means the run or the
     * file has no limit. A field that declares it as its `zero_label` says it in place of
     * "0 seconds" in the Task Monitor, in Run Task's summary line, and in its own unit chip.
     */
    public const string UNLIMITED_LABEL = 'No Limit';

    /** The section of the run mode field, `dry_run`, which the Live and Dry Run switch reads. */
    public const string MODE_SECTION = 'mode';

    /**
     * The sections the Run Task panel groups master fields into, in render order. Keys
     * are the `section` values used in {@see SCHEMA} and values are the group titles. The
     * presenter ships this map as `master_sections`, so the JavaScript never restates a title.
     *
     * The panel places three sections itself: `mode` is the Live and Dry Run switch beside the
     * launch buttons, `filters` sits with the target under Files, and every other section is a
     * group under Run Options. The task monitor's Run Info panel uses the same titles.
     *
     * @var array<string, string>
     */
    public const array SECTIONS = [
        'mode' => 'Run Mode',
        'filters' => 'File Filters',
        'selection' => 'Selection',
        'logging' => 'Logging',
        'processing' => 'Processing',
        'pacing' => 'Pacing',
        'side_effects' => 'After the Run',
    ];

    /**
     * The master fields, in render order within each section.
     *
     * `folded` puts a field inside the panel's closed Advanced fold, which holds the
     * options most runs leave alone. `heading` names the group a filter is listed under
     * in the Add Filter menu.
     *
     * `live_only` hides a field while the run mode is Dry Run, because a dry run writes
     * nothing for it to act on.
     *
     * `depends_on` names another field this one is only meaningful alongside. The Start
     * Task panel keeps such a field folded away with its parent and reveals the pair
     * together, so a lone "matching mode" never sits on screen with nothing to match. It is
     * presentation only, and the run reads the value either way.
     *
     * `suggest` names the value catalog whose menu a list option offers. The Run Task panel
     * draws every list option as a token field, and the catalog only adds the menu.
     *
     * `earlier_keys`, `earlier_values`, and `earlier_defaults` say what a field was stored as
     * before, which {@see \App\Tasks\Execution\SavedTaskOptions} reads a saved set through. See
     * {@see \App\Tasks\Execution\TaskOptionHistory}.
     *
     * @var list<array{key: string, type: string, label: string, description: string, group: string, section: string, folded?: bool, heading?: string, suggest?: ValueCatalog, min?: int, unit?: string, options?: list<string|array{value: string, label: string}>, depends_on?: string, live_only?: bool, earlier_keys?: array<string, string|array{on: string, off: string}>, earlier_values?: array<string, string>, earlier_defaults?: list<array{version: int, value: mixed, saved: string}>}>
     */
    public const array SCHEMA = [
        [
            'key' => 'dry_run',
            'type' => 'checkbox',
            'label' => 'Dry Run',
            'description' => 'The run reports what would happen without changing, moving, or deleting any file.',
            'group' => self::GROUP,
            'section' => 'mode',
        ],
        [
            'key' => 'log_reasoning',
            'type' => 'checkbox',
            'label' => 'Log Per-File Reasoning',
            'description' => 'The log includes detailed per-file reasoning to explain why a task skips a file you expect it to process.',
            'group' => self::GROUP,
            'section' => 'logging',
            'folded' => true,
        ],
        // Only a task that declares `stagesOutput` shows it, which
        // TaskDefinition::getHiddenMasterOptions() derives.
        [
            'key' => FinishedOutput::OPTION,
            'type' => 'select',
            'label' => 'Finished Output',
            'description' => FinishedOutput::DESCRIPTION,
            'group' => self::GROUP,
            'section' => 'processing',
            'live_only' => true,
            'options' => FinishedOutput::CHOICES,
            // The Auto-accept Output switch, which installed the output when on.
            'earlier_keys' => ['auto_accept' => ['on' => FinishedOutput::Install->value, 'off' => FinishedOutput::AlwaysWait->value]],
            // Before version 5 every preset held the value the panel showed, so one that holds
            // Install, the default of the setting, follows the setting now.
            'earlier_defaults' => [['version' => 5, 'value' => FinishedOutput::Install->value, 'saved' => TaskOptionHistory::FOLLOW]],
        ],
        [
            'key' => 'skip_processed',
            'type' => 'checkbox',
            'label' => 'Skip Processed Files',
            'description' => 'Files this task has already handled are skipped. A file it failed on, skipped, or only saw in a dry run is tried again.',
            'group' => self::GROUP,
            'section' => 'selection',
        ],
        [
            'key' => 'check_file_use',
            'type' => 'checkbox',
            'label' => 'Skip Files in Use',
            'description' => 'Files another program is writing, encoding, or playing are skipped. Choose the checks in ' . NameMark::OPEN . SettingsPath::Tasks->value . NameMark::CLOSE . '.',
            'group' => self::GROUP,
            'section' => 'selection',
        ],
        // Named files are always read from disk, so File List Source decides where a run finds the
        // files in its folders. FileSource::effective() reads it with the way the run started.
        [
            'key' => 'file_source',
            'type' => 'select',
            'label' => 'File List Source',
            'description' => 'The run finds the files in its folders on disk or in the library database. Automatic uses the disk when a trigger or another app starts the run. Disk also finds files that no scan has read yet, but it is slower over a large library.',
            'group' => self::GROUP,
            'section' => 'selection',
            'folded' => true,
            'options' => FileSource::CHOICES,
        ],
        [
            'key' => 'delay_seconds',
            'type' => 'number',
            'label' => 'Delay Between Files',
            'description' => 'The run pauses between files to keep the computer responsive during a long run.',
            'group' => self::GROUP,
            'section' => 'pacing',
            'folded' => true,
            'min' => 0,
            'unit' => 'seconds',
        ],
        [
            'key' => 'file_time_limit_seconds',
            'type' => 'number',
            'label' => 'Time Limit Per File',
            'description' => 'A file still being worked on after this long is stopped and recorded as failed, and the run moves on to the next file. 0 means no limit.',
            'group' => self::GROUP,
            'section' => 'pacing',
            'folded' => true,
            'min' => 0,
            'unit' => 'seconds',
            'zero_label' => self::UNLIMITED_LABEL,
        ],
        [
            'key' => 'run_time_limit_seconds',
            'type' => 'number',
            'label' => 'Time Limit Per Run',
            'description' => 'The run stops after this long, and the file it is working on is recorded as failed. The files it did not reach wait for the next run, and 0 means no limit.',
            'group' => self::GROUP,
            'section' => 'pacing',
            'folded' => true,
            'min' => 0,
            'unit' => 'seconds',
            'zero_label' => self::UNLIMITED_LABEL,
        ],
        // The extension catalog makes a list option an extension field. Its menu offers the
        // `@group` names above the extensions, and a value loses a leading dot as it becomes
        // a token. Any other option that takes a list of extensions declares the same catalog.
        [
            'key' => 'include_extensions',
            'type' => 'tag-input',
            'suggest' => ValueCatalog::Extension,
            'label' => 'Required Extensions',
            'description' => 'Only files with these extensions are processed. The extension groups you can pick here are defined on the ' . NameMark::OPEN . SettingsPath::Scanning->value . NameMark::CLOSE . ' page. Empty means every extension.',
            'group' => self::GROUP,
            'section' => 'filters',
            'heading' => 'Extensions',
        ],
        [
            'key' => 'exclude_extensions',
            'type' => 'tag-input',
            'suggest' => ValueCatalog::Extension,
            'label' => 'Excluded Extensions',
            'description' => 'Files with these extensions are never processed. The extension groups you can pick here are defined on the ' . NameMark::OPEN . SettingsPath::Scanning->value . NameMark::CLOSE . ' page.',
            'group' => self::GROUP,
            'section' => 'filters',
            'heading' => 'Extensions',
        ],
        [
            'key' => 'include_filenames',
            'type' => 'tag-input',
            'label' => 'Required Filenames',
            'description' => 'Only files whose file name holds one of these texts, capitals included, are processed. A text between slashes, such as /sample/i, is a regular expression.',
            'group' => self::GROUP,
            'section' => 'filters',
            'heading' => 'Filenames',
        ],
        [
            'key' => 'exclude_filenames',
            'type' => 'tag-input',
            'label' => 'Excluded Filenames',
            'description' => 'Files whose file name holds one of these texts, capitals included, are never processed. A text between slashes, such as /sample/i, is a regular expression.',
            'group' => self::GROUP,
            'section' => 'filters',
            'heading' => 'Filenames',
        ],
        [
            'key' => 'include_paths',
            'type' => 'tag-input',
            'label' => 'Required Paths',
            'description' => 'Only files whose full path holds one of these texts, capitals included, are processed. A text between slashes, such as /sample/i, is a regular expression.',
            'group' => self::GROUP,
            'section' => 'filters',
            'heading' => 'Paths',
        ],
        [
            'key' => 'exclude_paths',
            'type' => 'tag-input',
            'label' => 'Excluded Paths',
            'description' => 'Files whose full path holds one of these texts, capitals included, are never processed. A text between slashes, such as /sample/i, is a regular expression.',
            'group' => self::GROUP,
            'section' => 'filters',
            'heading' => 'Paths',
        ],
        [
            'key' => 'required_title_tags',
            'type' => 'tag-input',
            'suggest' => ValueCatalog::TitleTag,
            'label' => 'Required Title Tags',
            'description' => 'Only files the library holds of titles with these tags are processed, as tagged when the run starts. ' . NameMark::OPEN . 'Required Title Tag Matching' . NameMark::CLOSE . ' decides whether a title needs any of them or all.',
            'group' => self::GROUP,
            'section' => 'filters',
            'heading' => 'Title Tags',
        ],
        [
            'key' => 'excluded_title_tags',
            'type' => 'tag-input',
            'suggest' => ValueCatalog::TitleTag,
            'label' => 'Excluded Title Tags',
            'description' => 'Titles with any of these tags are never processed, as tagged when the run starts.',
            'group' => self::GROUP,
            'section' => 'filters',
            'heading' => 'Title Tags',
        ],
        [
            'key' => 'required_title_tag_mode',
            'type' => 'select',
            'label' => 'Required Title Tag Matching',
            'description' => 'A title needs any one of the required tags, or all of them.',
            'group' => self::GROUP,
            'section' => 'filters',
            'heading' => 'Title Tags',
            'options' => ['any', 'all'],
            'depends_on' => 'required_title_tags',
        ],
        [
            'key' => 'remove_temp_tracks',
            'type' => 'checkbox',
            'label' => 'Remove Temporary Tracks',
            'description' => 'The subtitle and audio tracks a task extracts to work on are deleted as each file finishes. When this is off, they stay in the temp folder for troubleshooting until ' . NameMark::OPEN . 'Clean Up Tabularr Data' . NameMark::CLOSE . ' removes them.',
            'group' => self::GROUP,
            'section' => 'processing',
            'folded' => true,
        ],
        [
            'key' => 'update_version_tag',
            'type' => 'checkbox',
            'label' => 'Update Filename Version Tag',
            'description' => 'The filename version tag is added or increased when this task rewrites the file. ' . NameMark::OPEN . SettingsPath::FileNaming->value . NameMark::CLOSE . ' defines its style.',
            'group' => self::GROUP,
            'section' => 'side_effects',
            'folded' => true,
        ],
        [
            'key' => 'ask_connections_to_rescan',
            'type' => 'checkbox',
            'label' => 'Ask Connections to Rescan',
            'description' => 'The connections that cover the titles this run changes are asked to rescan them, when their ' . NameMark::OPEN . 'Scan Requests' . NameMark::CLOSE . ' choice permits Tabularr\'s changes.',
            'group' => self::GROUP,
            'section' => 'side_effects',
            'folded' => true,
        ],
        [
            'key' => 'rename_in_media_manager',
            'type' => 'checkbox',
            'label' => 'Rename in Media Managers',
            'description' => 'After the rescan, the files this run changed are renamed to the names Sonarr or Radarr suggests, in a ' . NameMark::OPEN . 'Rename Files in Media Manager' . NameMark::CLOSE . ' run of their own. It runs only when ' . NameMark::OPEN . 'Ask Connections to Rescan' . NameMark::CLOSE . ' is on.',
            'group' => self::GROUP,
            'section' => 'side_effects',
            'folded' => true,
            'depends_on' => 'ask_connections_to_rescan',
        ],
        [
            'key' => 'write_log_file',
            'type' => 'checkbox',
            'label' => 'Write to Log File',
            'description' => 'The run is written to its log file in the logs folder. When this is off, its warnings and errors stay out of Tabularr\'s log too, and only ' . NameMark::OPEN . 'Task Monitor' . NameMark::CLOSE . ' and ' . NameMark::OPEN . SettingsPath::Events->value . NameMark::CLOSE . ' show them.',
            'group' => self::GROUP,
            'section' => 'logging',
            'folded' => true,
        ],
    ];

    /** @return list<string> Every master key, in schema order. */
    public static function keys(): array
    {
        return array_map(static fn(array $field): string => $field['key'], self::SCHEMA);
    }

    /**
     * The inverse of {@see schemaFor()}: the named master fields alone.
     *
     * It serves a task whose master section is off but which still honors individual master
     * knobs, declared as `#[Task(acceptedSharedOptions: [...])]`. Naming the few that apply
     * beats listing the fifteen that do not, and a master option added later then stays out
     * of such a task by default.
     *
     * @param list<string> $keys
     * @return list<array<string, mixed>>
     */
    public static function schemaForOnly(array $keys): array
    {
        return array_values(TaskOptionHistory::shown(array_filter(
            self::SCHEMA,
            static fn(array $field): bool => in_array($field['key'], $keys, true),
        )));
    }

    /**
     * The fields a given task accepts: the schema minus its `hiddenSharedOptions`, with the
     * task's own description where it states one.
     *
     * @param list<string> $hidden
     * @param array<string, string> $descriptions
     * @return list<array<string, mixed>>
     */
    public static function schemaFor(array $hidden, array $descriptions = []): array
    {
        $fields = [];
        foreach (self::SCHEMA as $field) {
            $key = $field['key'];
            if (in_array($key, $hidden, true)) {
                continue;
            }
            if (isset($descriptions[$key])) {
                $field['description'] = $descriptions[$key];
            }
            $fields[] = $field;
        }

        return array_values(TaskOptionHistory::shown($fields));
    }

    /**
     * The effective master defaults for one task, so the panel opens showing what the run
     * would do rather than a hardcoded guess.
     *
     * It follows the precedence chain's lower three tiers, from the engine baseline through
     * the `app_settings` master defaults to the task's own `#[Task(defaults: …)]`. The
     * hydrator already resolved the first two on `$runOptions`, so reading the getters gives
     * both at once. The attribute defaults then win where the task states one.
     *
     * @param array<int|string, mixed> $attributeDefaults The task's `#[Task]` defaults.
     * @param list<string> $hidden
     * @return array<string, mixed>
     */
    public static function resolveDefaults(array $attributeDefaults, RunOptions $runOptions, array $hidden = []): array
    {
        $attributeDefaults = FinishedOutput::underSetting($attributeDefaults, $runOptions->getFinishedOutputSettingValue());
        $resolved = [];
        foreach (self::schemaFor($hidden) as $field) {
            /** @var string $key */
            $key = $field['key'];
            $resolved[$key] = array_key_exists($key, $attributeDefaults)
                ? $attributeDefaults[$key]
                : self::baselineFor($key, $runOptions);
        }

        return $resolved;
    }

    /**
     * The baseline and settings value for a master key, read through the same getters the
     * running task uses, so the panel cannot show one thing and the run do another.
     */
    private static function baselineFor(string $key, RunOptions $runOptions): mixed
    {
        return match ($key) {
            'dry_run' => $runOptions->isDryRun(),
            'log_reasoning' => $runOptions->isLogReasoning(),
            'skip_processed' => $runOptions->isSkipProcessed(),
            'file_source' => $runOptions->getFileSource(),
            'check_file_use' => $runOptions->isCheckFileUse(),
            'delay_seconds' => $runOptions->getDelaySeconds(),
            'file_time_limit_seconds' => $runOptions->getFileTimeLimitSeconds(),
            'run_time_limit_seconds' => $runOptions->getRunTimeLimitSeconds(),
            'include_extensions' => $runOptions->getIncludeExtensions(),
            'exclude_extensions' => $runOptions->getExcludeExtensions(),
            'include_filenames' => $runOptions->getIncludeFilenames(),
            'exclude_filenames' => $runOptions->getExcludeFilenames(),
            'include_paths' => $runOptions->getIncludePaths(),
            'exclude_paths' => $runOptions->getExcludePaths(),
            'required_title_tags' => $runOptions->getRequiredTitleTags(),
            'excluded_title_tags' => $runOptions->getExcludedTitleTags(),
            'required_title_tag_mode' => $runOptions->getRequiredTitleTagMode(),
            'remove_temp_tracks' => $runOptions->isRemoveTempTracks(),
            'update_version_tag' => $runOptions->isUpdateVersionTag(),
            'ask_connections_to_rescan' => $runOptions->isAskConnectionsToRescan(),
            'rename_in_media_manager' => $runOptions->isRenameInMediaManager(),
            FinishedOutput::OPTION => (FinishedOutput::fromStored($runOptions->getFinishedOutputValue()) ?? FinishedOutput::registered())->value,
            'write_log_file' => $runOptions->isWriteLogFile(),
            default => null,
        };
    }
}
