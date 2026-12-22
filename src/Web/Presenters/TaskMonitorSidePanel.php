<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\SettingsRegistry;
use App\Core\RowReference;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\PathNormalizer;
use App\Library\References\ReferenceIndex;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\Models\RunSettingSource;
use App\Tasks\Execution\ScanRunSettings;
use App\Tasks\Execution\TaskOptionReferences;
use App\Tasks\Jobs\TaskHistorySearch;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\System\UpdateLibraryStatisticsSystemTask;

/**
 * The task monitor's Run Info panel: the options a run used, grouped the way the Run Task
 * panel groups them, what it ran over, and who started it.
 *
 * A value counts as a change only when it differs from the default the run would otherwise
 * have had, because the Run Task panel sends every field, including the ones left alone.
 * That default comes from the run's settings record, since Settings → Tasks and a task's
 * defaults can change after the run, and from today's defaults for a run older than the
 * record. A change that equals the preset's value came from the preset.
 */
final readonly class TaskMonitorSidePanel
{
    /** The units that end in an s and are no plural. The Run Task panel's list is in `app/control-affix`. */
    private const array ABBREVIATED_UNITS = ['ms', 'fps', 'kbps'];

    /** The heading of the group holding the task's own options. */
    public const string TASK_GROUP = 'Task Options';

    /**
     * The most characters a value holds while it still shares the line with its name, because a
     * longer one beside its name leaves the name no room in the Settings card.
     */
    public const int LONG_VALUE_CHARS = 32;

    /** Whether a value is too long to share the line with its name, so it takes a line under it. */
    public static function isLongValue(string $value): bool
    {
        return mb_strlen($value) > self::LONG_VALUE_CHARS;
    }

    /**
     * @param array<string, mixed> $definition The task definition's `toArray()`, or [].
     * @param array<string, array{value: mixed, source: RunSettingSource}> $recorded The run's
     *        settings record, or [] for a run that has none.
     * @param array<string, mixed> $presetOptions The options of the preset the run was
     *        started with, as it was frozen at launch, or [].
     * @param array<string, array{value: mixed, source: RunSettingSource}> $currentDefaults
     *        Today's defaults, the fallback for a key the record does not hold.
     * @param string $scanScope Scope inferred from current libraries for a run without a record.
     * @param ReferenceIndex|null $references What the row ids of an option name, or null to show
     *        the ids.
     * @param StagedCopyNames|null $copies The video of each copy the run takes that waits in Staged
     *        Files, which the scope names in the copy's place with its label marked for `OptionName::marked()`.
     * @param array<string, list<string>> $recordNames The names of the rows the run's options hold
     *        by their ids, by option key, as {@see \App\Web\Repositories\RunInfoRecordNames} reads
     *        them, which an option shows in place of its ids.
     * @return array{
     *     groups: list<array{title: string, rows: list<array{label: string, value: string, tags: list<string>, source: RunSettingSource, hint: string, folded: bool}>}>,
     *     markers: list<RunSettingSource>,
     *     unlisted: bool,
     *     presets: list<string>,
     *     scope: list<array{label: string, path: string, marked: bool}>,
     *     scopeFolded: list<array{label: string, path: string, marked: bool}>,
     *     scopeUnlisted: int
     * }
     */
    public static function build(
        TaskJob $job,
        array   $definition,
        array   $recorded = [],
        array   $presetOptions = [],
        array   $currentDefaults = [],
        string  $scanScope = '',
        ?ReferenceIndex $references = null,
        ?StagedCopyNames $copies = null,
        array $recordNames = [],
    ): array {
        $schema = is_array($definition['options_schema'] ?? null) ? $definition['options_schema'] : [];
        $taskDefaults = is_array($definition['default_options'] ?? null) ? $definition['default_options'] : [];

        /** @var array<string, list<array{label: string, value: string, tags: list<string>, source: RunSettingSource, hint: string, folded: bool}>> $grouped */
        $grouped = [MasterOptions::SECTIONS['filters'] => [], self::TASK_GROUP => []];
        foreach (MasterOptions::SECTIONS as $title) {
            $grouped[$title] ??= [];
        }
        $markers = [];
        $unlisted = false;
        /** @var array<string, true> $shownKeys */
        $shownKeys = [];
        $isScan = ($definition['scan_preset'] ?? null) !== null;
        // A field that names another as `shown_as` shows that option's words in its own row when
        // the run carries them, as Export Table View as CSV's Table View shows its filter, sort,
        // and columns rather than the query string, so the named option gets no row of its own.
        $shownAs = [];
        foreach ($schema as $field) {
            if (is_array($field) && Cast::toString($field['shown_as'] ?? '') !== '') {
                $shownAs[Cast::toString($field['key'] ?? '')] = Cast::toString($field['shown_as']);
            }
        }
        if ($isScan) {
            $scope = Cast::toString($recorded[ScanRunSettings::SCOPE_KEY]['value'] ?? $scanScope);
            $scope = $scope !== '' ? $scope : ScanRunSettings::scope($job->options, $job->targetPaths, []);
            $scopeRow = self::row(['label' => 'Library scope'], $scope, RunSettingSource::Task, null);
            $scopeRow['hint'] = isset($recorded[ScanRunSettings::SCOPE_KEY])
                ? 'Effective scan scope recorded when this run started.'
                : 'Scope inferred from this run\'s paths and current library roots.';
            $grouped[self::TASK_GROUP][] = $scopeRow;
        }

        foreach ($schema as $field) {
            if (!is_array($field)) {
                continue;
            }
            $key = Cast::toString($field['key'] ?? '');
            if ($key === '' || in_array($key, $shownAs, true)) {
                continue;
            }
            if ($isScan && ($key === 'run_all'
                || ($key === 'library_ids' && ($job->targetPaths !== [] || !empty($job->options['target_paths']))))) {
                continue;
            }
            $isMaster = Cast::toString($field['group'] ?? '') === MasterOptions::GROUP;

            $default = $recorded[$key] ?? null;
            if ($default === null && $recorded === [] && !$isMaster && array_key_exists($key, $taskDefaults)) {
                $default = ['value' => $taskDefaults[$key], 'source' => RunSettingSource::Task];
            }
            $default ??= $currentDefaults[$key] ?? null;

            if (array_key_exists($key, $job->options)) {
                $value = $job->options[$key];
                if ($default !== null && self::same($field, $value, $default['value'])) {
                    $source = $default['source'];
                } elseif (array_key_exists($key, $presetOptions) && self::same($field, $value, $presetOptions[$key])) {
                    $source = RunSettingSource::Preset;
                } else {
                    $source = RunSettingSource::Run;
                }
            } elseif ($default !== null && (array_key_exists($key, $recorded) || !$isMaster)) {
                $value = $default['value'];
                $source = $default['source'];
            } else {
                $unlisted = $unlisted || $isMaster;
                continue;
            }

            // An empty list, and a field that only qualifies one, say nothing unless the
            // run changed them.
            $dependsOn = Cast::toString($field['depends_on'] ?? '');
            $isEmptyList = is_array($value) && self::listItems($value) === [];
            if (!$source->isChange() && ($isEmptyList || ($dependsOn !== '' && !isset($shownKeys[$dependsOn])))) {
                continue;
            }
            $shownKeys[$key] = true;

            if ($source->isChange() && !in_array($source, $markers, true)) {
                $markers[] = $source;
            }

            $title = $isMaster
                ? (MasterOptions::SECTIONS[Cast::toString($field['section'] ?? '')] ?? self::TASK_GROUP)
                : self::TASK_GROUP;
            $words = isset($shownAs[$key]) ? trim(Cast::toString($job->options[$shownAs[$key]] ?? '')) : '';
            // The names of the rows the run's own value holds stand in its place, and a default
            // keeps its ids, because the names were read for the run's value alone.
            $records = array_key_exists($key, $job->options) ? ($recordNames[$key] ?? null) : null;
            $shown = match (true) {
                $words !== ''     => $words,
                $records !== null => is_array($value) ? $records : implode(', ', $records),
                default           => self::named($field, $value, $references),
            };
            $row = self::row($field, $shown, $source, $default === null
                ? null
                : ['value' => self::named($field, $default['value'], $references)] + $default);
            if ($isScan && $key === 'memory_limit_mb') {
                $row['label'] = 'Requested memory limit';
                $row['value'] = self::display(['unit' => 'MB'], 'number', $value);
                $row['hint'] .= ' The effective worker limit was not recorded for this run.';
                if (array_key_exists(ScanRunSettings::MEMORY_KEY, $recorded)) {
                    $effective = $recorded[ScanRunSettings::MEMORY_KEY]['value'];
                    $row['label'] = 'Worker Memory Limit';
                    $row['value'] = $effective === null ? 'Unlimited' : self::display(['unit' => 'MB'], 'number', $effective);
                    $row['hint'] = 'Effective PHP worker limit. Requested limit: ' . Cast::toString($value) . ' MB.';
                }
            }
            $grouped[$title][] = $row;
        }

        $groups = [];
        foreach ($grouped as $title => $rows) {
            if ($rows !== []) {
                $groups[] = ['title' => $title, 'rows' => $rows];
            }
        }
        // The legend names a change for this run before a preset's.
        usort($markers, static fn(RunSettingSource $a, RunSettingSource $b): int => ($a === RunSettingSource::Run ? 0 : 1) <=> ($b === RunSettingSource::Run ? 0 : 1));

        // The first paths show, the next ones up to the listed limit fold under a disclosure,
        // and the rest are only counted.
        $scopeEntry = static function (string $path) use ($job, $copies): array {
            $video = $copies?->videoOf($job->id, $path);

            return $video === null
                ? ['label' => self::scopeLabel($path), 'path' => $path, 'marked' => false]
                : ['label' => StagedCopyNames::labelFor($video), 'path' => $video, 'marked' => true];
        };
        $listed = array_slice($job->listedTargetPaths(), 0, SettingsRegistry::TASK_TARGET_PATHS_LISTED);
        $scope = array_map($scopeEntry, array_slice($listed, 0, SettingsRegistry::TASK_MONITOR_SCOPE_ENTRIES));
        $scopeFolded = array_map($scopeEntry, array_slice($listed, SettingsRegistry::TASK_MONITOR_SCOPE_ENTRIES));

        return [
            'groups' => $groups,
            'markers' => $markers,
            'unlisted' => $unlisted,
            'presets' => array_values(array_filter($job->presetNames, static fn(string $name): bool => $name !== '')),
            'scope' => $scope,
            'scopeFolded' => $scopeFolded,
            'scopeUnlisted' => max(0, count($job->listedTargetPaths()) - count($listed)),
        ];
    }

    /**
     * The names a view was handed for the rows a run's options hold, by option key, without any
     * entry that is not a list of names.
     *
     * @return array<string, list<string>>
     */
    public static function recordNamesOf(mixed $value): array
    {
        $names = [];
        foreach (is_array($value) ? $value : [] as $key => $list) {
            if (is_string($key) && is_array($list)) {
                $names[$key] = array_values(array_map(static fn(mixed $name): string => Cast::toString($name), $list));
            }
        }

        return $names;
    }

    /**
     * The value with each row id as the name of its row. One that names no row stays as it is.
     *
     * @param array<array-key, mixed> $field
     */
    private static function named(array $field, mixed $value, ?ReferenceIndex $references): mixed
    {
        $kind = RowReference::ofField($field);
        $names = $kind === null || $references === null ? [] : TaskOptionReferences::namesOf($field, $kind, $value, $references);

        return match (true) {
            $names === []    => $value,
            is_array($value) => $names,
            default          => implode(', ', $names),
        };
    }

    /**
     * The target's recorded reason, and the start of a run that waits for a later start, in the
     * configured timezone. A run that has started, or ended, no longer says when it starts.
     */
    public static function targetDescription(TaskJob $job, ?DateFormatter $formatter): string
    {
        $parts = [];
        if ($job->targetSummary !== null && $job->targetSummary !== '') {
            $parts[] = $job->targetSummary;
        }
        if ($job->notBefore !== null && $job->notBefore !== '' && $formatter !== null && $job->status === 'queued') {
            $parts[] = 'Starts ' . self::startText($job->notBefore, $formatter);
        }
        return implode(' ', $parts);
    }

    /**
     * When a delayed run starts, in the app's date format, as the line a waiting run writes to its
     * log reads, such as "at 9:01 PM" for a start later today and "Dec 12, 2026 at 6:00 AM" for one
     * on another day. A start that cannot be read keeps the stored text.
     */
    private static function startText(string $notBefore, DateFormatter $formatter): string
    {
        $at = $formatter->dateAndTime($notBefore);
        if ($at === null) {
            return $formatter->absolute($notBefore);
        }

        return ($at['date'] === ($formatter->dateAndTime(time())['date'] ?? '') ? '' : $at['date'] . ' ') . 'at ' . $at['time'];
    }

    /** How a run started and from where, such as "Started manually by Scan Libraries". */
    public static function startedLabel(TaskJob $job): string
    {
        return TaskHistorySearch::startedLabel($job->origin, $job->triggerSource);
    }

    /**
     * @param array<array-key, mixed> $field
     * @param array{value: mixed, source: RunSettingSource}|null $default
     * @return array{label: string, value: string, tags: list<string>, source: RunSettingSource, hint: string, folded: bool}
     */
    private static function row(array $field, mixed $value, RunSettingSource $source, ?array $default): array
    {
        $label = Cast::toString($field['label'] ?? $field['key'] ?? '');
        // An Advanced option folds under More Options only while it holds its default, so an
        // option the run or its preset changed shows in the open list, which says what the run did.
        $folded = ($field['folded'] ?? false) === true && ($field['required'] ?? false) !== true && !$source->isChange();

        $hint = $source->label() . '.';
        if ($source->isChange() && $default !== null) {
            $hint .= ' The default is ' . self::plain($field, $default['value']) . '.';
        }

        if (is_array($value)) {
            $tags = self::listItems($value);
            return ['label' => $label, 'value' => $tags === [] ? 'None' : '', 'tags' => $tags, 'source' => $source, 'hint' => $hint, 'folded' => $folded];
        }

        $display = self::display($field, Cast::toString($field['type'] ?? ''), $value);
        return ['label' => $label, 'value' => $display, 'tags' => [], 'source' => $source, 'hint' => $hint, 'folded' => $folded];
    }

    /** The run's duration from its stored start and finish, or the current time while active. */
    public static function durationLabel(TaskJob $job): string
    {
        $start = $job->startedAt !== null ? DbClock::parse($job->startedAt) : null;
        if ($start === null) {
            return '—';
        }
        $end = $job->finishedAt !== null ? DbClock::parse($job->finishedAt) : null;

        return DurationFormatter::elapsed(($end ?? time()) - $start);
    }

    /**
     * Whether a value the job holds is the same setting as another, compared as the panel
     * shows them, because a job stores `'1'` where a default says `true`.
     *
     * @param array<array-key, mixed> $field
     */
    private static function same(array $field, mixed $value, mixed $other): bool
    {
        if (is_array($value) || is_array($other)) {
            $left = self::listItems(is_array($value) ? $value : [$value]);
            $right = self::listItems(is_array($other) ? $other : [$other]);
            sort($left);
            sort($right);
            return $left === $right;
        }

        $type = Cast::toString($field['type'] ?? '');
        return self::display($field, $type, $value) === self::display($field, $type, $other);
    }

    /**
     * A value as one line of text, for the tooltip naming the default a change replaced.
     *
     * @param array<array-key, mixed> $field
     */
    private static function plain(array $field, mixed $value): string
    {
        if (!is_array($value)) {
            return self::display($field, Cast::toString($field['type'] ?? ''), $value);
        }
        $items = self::listItems($value);
        return $items === [] ? 'none' : implode(', ', $items);
    }

    /**
     * @param array<array-key, mixed> $value
     * @return list<string>
     */
    private static function listItems(array $value): array
    {
        return array_values(array_filter(
            array_map(static fn(mixed $item): string => trim(Cast::toString($item)), $value),
            static fn(string $item): bool => $item !== '',
        ));
    }

    /** @param array<array-key, mixed> $field */
    private static function display(array $field, string $type, mixed $value): string
    {
        if ($type === 'checkbox' || is_bool($value)) {
            return Cast::toBool($value) ? 'On' : 'Off';
        }

        $text = trim(Cast::toString($value));
        // A field whose 0 means something of its own names it as its zero label, as a time limit
        // whose 0 means no limit says No Limit, and no value at all says the same.
        $zeroLabel = Cast::toString($field['zero_label'] ?? '');
        if ($zeroLabel !== '' && ($text === '' || (is_numeric($text) && (float) $text === 0.0))) {
            return $zeroLabel;
        }
        if ($text === '') {
            return 'None';
        }
        // A list of IDs a field declares `count_of` for says how many it holds, because a run that
        // names thousands of checked titles would otherwise fill the panel with their numbers.
        $countOf = $field['count_of'] ?? null;
        if (is_array($countOf) && count($countOf) === 2) {
            $count = count(array_filter(explode(',', $text), static fn(string $id): bool => trim($id) !== ''));

            return CountFormatter::format($count) . ' ' . Cast::toString($count === 1 ? $countOf[0] : $countOf[1]);
        }

        if (($field['key'] ?? '') === UpdateLibraryStatisticsSystemTask::LIBRARY_ID_OPTION
            && $text === (string) UpdateLibraryStatisticsSystemTask::ALL_LIBRARIES) {
            return 'All';
        }

        if ($type === 'select' && is_array($field['options'] ?? null)) {
            foreach ($field['options'] as $option) {
                if (is_array($option) && Cast::toString($option['value'] ?? '') === $text) {
                    $optionLabel = Cast::toString($option['label'] ?? '');
                    return $optionLabel !== '' ? $optionLabel : $text;
                }
            }
        }

        if ($type === 'tag-input') {
            return $text;
        }

        $unit = Cast::toString($field['unit'] ?? '');
        return $unit !== '' && is_numeric($text) ? self::withUnit($text, $unit) : $text;
    }

    /** A number with its unit, such as "1 second" or "90%". A unit that is a phrase or an abbreviation has one form. */
    private static function withUnit(string $number, string $unit): string
    {
        if (str_starts_with($unit, '%')) {
            return $number . $unit;
        }
        if ((float) $number === 1.0 && preg_match('/\A[a-z]+s\z/', $unit) === 1 && !\in_array($unit, self::ABBREVIATED_UNITS, true)) {
            $unit = substr($unit, 0, -1);
        }

        return $number . ' ' . $unit;
    }

    /**
     * The last two segments of a scope path: the title folder and what sits in it, which is
     * what tells two scopes apart. The full path rides along for the tooltip.
     */
    private static function scopeLabel(string $path): string
    {
        $segments = PathNormalizer::segments($path);
        if ($segments === []) {
            return $path;
        }

        return implode(' / ', array_slice($segments, -2));
    }
}
