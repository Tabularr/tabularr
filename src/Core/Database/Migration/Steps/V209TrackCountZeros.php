<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;

/**
 * v208 to v209: a track count of none is 0, and a saved rule that asked for an empty count asks
 * for 0.
 *
 * MediaInfo leaves out the count of a kind of track a file has none of, so up to v208 the six
 * counts of an analyzed file were either above 0 or empty. A row no reader could read keeps its
 * empty counts, as a file with no row has none.
 *
 * A calculated count of a file that was not analyzed, or of a film's season, was 0 and is empty.
 * *Is not 0* would then find those files, so it becomes *> 0*. A list that holds 0, and a
 * comparison of two fields for a difference, keep their files with *is not empty* beside them.
 *
 * *Is not empty* becomes *> 0*, which finds what it found. *Is empty* becomes *= 0*, which leaves
 * out the files that were never analyzed. A title tag rule for titles no file of which matches
 * keeps its empty rule beside the new one, because there fewer files would be more titles.
 */
final class V209TrackCountZeros implements MigrationStep
{
    /** The counts MediaInfo leaves out when there are none. */
    private const array COUNTS = ['video_count', 'audio_count', 'text_count', 'image_count', 'menu_count', 'other_count'];

    /** The calculated fields that were 0, and are empty, where there is nothing to count in. */
    private const array CALCULATED = [
        'calc_volume' => ['file_count', 'entry_count', 'missing_entry_count', 'total_file_size', 'distinct_audio_language_count', 'distinct_resolution_count'],
        'calc_general' => ['track_count_total', 'language_count_all'],
        'calc_video' => ['track_count', 'hdr_track_count'],
        'calc_audio' => ['language_count', 'undefined_language_count', 'format_count', 'default_count', 'forced_count', 'commentary_count'],
        'calc_text' => ['language_count', 'undefined_language_count', 'format_count', 'forced_count', 'default_count', 'sdh_count'],
    ];

    /** The counts a file history snapshot keeps. */
    private const array SNAPSHOT_COUNTS = ['video_count', 'audio_count', 'text_count', 'menu_count'];

    /** The task key of Export as CSV, whose run keeps the table's view with its temporary filter. */
    private const string EXPORT_TASK_KEY = '09d9afa7';

    public function targetVersion(): int
    {
        return 209;
    }

    public function describe(): string
    {
        return 'Storing 0 for a kind of track a file has none of';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $counted = $ddl->columnExists('mediainfo_general_tracks', 'text_count') ? $this->fillCounts($db, $logger) : 0;
        if (is_string($counted)) {
            return Result::databaseFailure('Could not store the track counts of none: ' . $counted)->withCategory($category);
        }
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin the track count migration: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $rewritten = 0;
        foreach ($this->rewrites($ddl) as [$select, $update, $convert]) {
            $changed = $this->rewrite($db, $logger, $select, $update, $convert);
            if (is_string($changed)) {
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not rewrite the rules on an empty track count: ' . $changed)->withCategory($category);
            }
            $rewritten += $changed;
        }
        $snapshots = $ddl->columnExists('media_file_snapshots', 'snapshot_json') ? $this->fillSnapshots($db) : true;
        if (!$snapshots || !$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not finish the track count migration: ' . $error)->withCategory($category);
        }
        if ($counted > 0 || $rewritten > 0) {
            $logger->info(sprintf(
                'Track counts of none are stored as 0: %s rewritten, and %s with a rule on them.',
                CountFormatter::withNoun($counted, 'file', 'files'),
                CountFormatter::withNoun($rewritten, 'preset, tag rule, or export', 'presets, tag rules, and exports'),
            ), $category);
        }

        return Result::success('A track count of none is 0.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Filter rules with each rule on an empty or present track count as a comparison with 0, and
     * each rule that a calculated count of 0 left out leaving out an empty one. The settings
     * import calls this for a file written before v209. A second pass changes nothing.
     *
     * @param array<array-key, mixed> $rules
     * @return list<mixed>
     */
    public static function filterRules(array $rules): array
    {
        $converted = [];
        $group = [];
        foreach ($rules as $rule) {
            $group[] = is_array($rule) ? self::rule($rule) : $rule;
            if (is_array($rule) && strtolower(Cast::toString($rule['connector'] ?? 'and')) === 'or') {
                array_push($converted, ...self::withPresence($group));
                $group = [];
            }
        }
        array_push($converted, ...self::withPresence($group));

        return $converted;
    }

    /**
     * A style preset's config with the same change in each style's condition and its Only When
     * rules. A style that also decorates other columns becomes two, one for the counts.
     *
     * @param array<array-key, mixed> $config
     * @return array<array-key, mixed>
     */
    public static function styleConfig(array $config): array
    {
        if (!is_array($config['styles'] ?? null)) {
            return $config;
        }
        $styles = [];
        foreach ($config['styles'] as $style) {
            if (!is_array($style)) {
                $styles[] = $style;
                continue;
            }
            if (is_array($style['when'] ?? null)) {
                $style['when'] = self::filterRules($style['when']);
            }
            $columns = is_array($style['columns'] ?? null) ? array_values($style['columns']) : [];
            $counts = array_values(array_filter($columns, static fn(mixed $column): bool => is_array($column) && self::readsCount($column)));
            $operator = Cast::toString($style['operator'] ?? '');
            $converted = self::comparison($operator);
            if ($converted === null && $operator === 'neq' && self::isZero($style['values'] ?? null)) {
                $counts = array_values(array_filter($columns, static fn(mixed $column): bool => is_array($column) && self::isCalculated($column)));
                $converted = ['operator' => 'gt', 'values' => ['0']];
            }
            if ($counts === [] || $converted === null) {
                $styles[] = $style;
                continue;
            }
            if (count($counts) < count($columns)) {
                $others = array_values(array_filter($columns, static fn(mixed $column): bool => !in_array($column, $counts, true)));
                $styles[] = array_replace($style, ['columns' => $others]);
                $style['id'] = Cast::toString($style['id'] ?? '') . '_counts';
            }
            $styles[] = array_replace($style, ['columns' => $counts] + $converted);
        }
        $config['styles'] = $styles;

        return $config;
    }

    /**
     * A title tag rule's conditions with the same change. Where the rule tags the titles no file
     * of which matches, an AND group that asked for an empty count is kept beside the new one, so
     * a file that was never analyzed still matches it.
     *
     * @param array<array-key, mixed> $conditions
     * @return array<array-key, mixed>
     */
    public static function tagConditions(array $conditions, string $fileMatchMode): array
    {
        if ($fileMatchMode !== 'no_file') {
            return self::filterRules($conditions);
        }
        // A rule an empty count also matches finds more files, and so fewer titles, as it stands.
        $converted = [];
        foreach (self::andGroups($conditions) as $group) {
            $empty = array_filter($group, static fn(mixed $rule): bool => is_array($rule)
                && ($rule['enabled'] ?? true) && ($rule['operator'] ?? '') === 'is_null' && self::isCountRule($rule));
            $last = end($group);
            $changed = array_map(static fn(mixed $rule): mixed => is_array($rule) ? self::rule($rule) : $rule, $group);
            if ($empty !== [] && is_array($last)) {
                $end = array_pop($changed);
                $changed[] = array_replace(is_array($end) ? $end : [], ['connector' => 'or']);
                array_push($changed, ...array_map(self::copied(...), $group));
            }
            array_push($converted, ...$changed);
        }

        return $converted;
    }

    /**
     * The table view an export run keeps, with the same change in its temporary filter.
     *
     * @param array<array-key, mixed> $options
     * @return array<array-key, mixed>
     */
    public static function exportOptions(array $options): array
    {
        parse_str(Cast::toString($options['view'] ?? ''), $view);
        $rules = Json::decodeArrayOrEmpty(Cast::toString($view['temp_filters'] ?? ''));
        $converted = self::filterRules($rules);
        $encoded = $converted === $rules ? null : Json::encodeValue($converted);
        if ($encoded === null) {
            return $options;
        }

        return array_replace($options, ['view' => http_build_query(array_replace($view, ['temp_filters' => $encoded]))]);
    }

    /**
     * @param array<array-key, mixed> $rule
     * @return array<array-key, mixed>
     */
    private static function rule(array $rule): array
    {
        $operator = Cast::toString($rule['operator'] ?? '');
        $comparison = self::comparison($operator);
        if ($comparison !== null && self::isCountRule($rule)) {
            return array_replace($rule, $comparison);
        }

        return $operator === 'neq' && self::isCalculated($rule) && !array_key_exists('compare_to', $rule) && self::isZero($rule['values'] ?? null)
            ? array_replace($rule, ['operator' => 'gt', 'values' => ['0']])
            : $rule;
    }

    /**
     * An AND group with *is not empty* on each calculated count that a rule for a difference reads
     * and whose 0 the rule left out, so an empty one stays left out.
     *
     * @param list<mixed> $group
     * @return list<mixed>
     */
    private static function withPresence(array $group): array
    {
        $fields = [];
        $present = [];
        foreach ($group as $rule) {
            if (!is_array($rule) || (isset($rule['enabled']) && !$rule['enabled'])) {
                continue;
            }
            if (($rule['operator'] ?? '') === 'is_not_null') {
                $present[self::key($rule)] = true;
            }
            if (($rule['operator'] ?? '') !== 'neq') {
                continue;
            }
            $compared = is_array($rule['compare_to'] ?? null);
            $listsZero = array_any(is_array($rule['values'] ?? null) ? $rule['values'] : [], static fn(mixed $value): bool => is_numeric($value) && (float) $value === 0.0);
            foreach ([$rule, $rule['compare_to'] ?? null] as $operand) {
                if (($compared || $listsZero) && is_array($operand) && self::isCalculated($operand)) {
                    $fields[self::key($operand)] = ['source' => $operand['source'], 'field' => $operand['field'], 'operator' => 'is_not_null', 'values' => [], 'connector' => 'and', 'enabled' => true];
                }
            }
        }
        $added = array_values(array_diff_key($fields, $present));
        $last = end($group);
        $lastAdded = array_pop($added);
        if ($lastAdded === null || !is_array($last)) {
            return $group;
        }
        // The group's last rule ends it, so its connector moves to the last rule added.
        array_pop($group);
        $group[] = array_replace($last, ['connector' => 'and']);
        $lastAdded['connector'] = Cast::toString($last['connector'] ?? 'and');

        return [...$group, ...$added, $lastAdded];
    }

    /** @param array<array-key, mixed> $operand */
    private static function key(array $operand): string
    {
        return Cast::toString($operand['source'] ?? '') . '.' . Cast::toString($operand['field'] ?? '');
    }

    /** @param array<array-key, mixed> $operand */
    private static function isCalculated(array $operand): bool
    {
        return in_array($operand['field'] ?? null, self::CALCULATED[Cast::toString($operand['source'] ?? '')] ?? [], true);
    }

    /** Whether a rule's values are 0 alone. */
    private static function isZero(mixed $values): bool
    {
        return is_array($values) && $values !== []
            && array_all($values, static fn(mixed $value): bool => is_numeric($value) && (float) $value === 0.0);
    }

    /** @return array{operator: string, values: list<string>}|null */
    private static function comparison(string $operator): ?array
    {
        return match ($operator) {
            'is_null'     => ['operator' => 'eq', 'values' => ['0']],
            'is_not_null' => ['operator' => 'gt', 'values' => ['0']],
            default       => null,
        };
    }

    /** @param array<array-key, mixed> $rule */
    private static function isCountRule(array $rule): bool
    {
        return self::readsCount($rule) && !array_key_exists('compare_to', $rule);
    }

    /** @param array<array-key, mixed> $operand */
    private static function readsCount(array $operand): bool
    {
        return ($operand['source'] ?? null) === 'general' && in_array($operand['field'] ?? null, self::COUNTS, true);
    }

    /**
     * A second copy of a rule, with an id of its own.
     *
     * @return array<array-key, mixed>
     */
    private static function copied(mixed $rule): array
    {
        if (!is_array($rule)) {
            return [];
        }
        $id = Cast::toString($rule['id'] ?? '');

        return $id === '' ? $rule : array_replace($rule, ['id' => $id . '_unread']);
    }

    /**
     * @param array<array-key, mixed> $rules
     * @return list<list<mixed>>
     */
    private static function andGroups(array $rules): array
    {
        $groups = [];
        $group = [];
        foreach ($rules as $rule) {
            $group[] = $rule;
            if (is_array($rule) && strtolower(Cast::toString($rule['connector'] ?? 'and')) === 'or') {
                $groups[] = $group;
                $group = [];
            }
        }

        return $group === [] ? $groups : [...$groups, $group];
    }

    /** Stores 0 in the empty counts of every row a reader could read. Returns the rows or the error. */
    private function fillCounts(SqliteConnection $db, LoggerInterface $logger): int|string
    {
        $range = $db->querySingle('SELECT MIN(id) AS lowest, MAX(id) AS highest FROM mediainfo_general_tracks', true);
        if (!is_array($range)) {
            return $db->lastErrorMsg();
        }
        $lowest = Cast::toInt($range['lowest'] ?? 0);
        $highest = Cast::toInt($range['highest'] ?? 0);
        $set = implode(', ', array_map(static fn(string $column): string => "{$column} = COALESCE({$column}, 0)", self::COUNTS));
        $empty = implode(' OR ', array_map(static fn(string $column): string => "{$column} IS NULL", self::COUNTS));
        $statement = $db->prepare(
            "UPDATE mediainfo_general_tracks SET {$set}
              WHERE id BETWEEN :from AND :to AND ({$empty})
                AND NOT (COALESCE(format, '') = '' AND duration IS NULL AND instr(COALESCE(misc_json, ''), '\"_ffprobe\"') > 0)",
        );
        if ($statement === false) {
            $logger->error('Could not prepare the track count migration: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));

            return $db->lastErrorMsg();
        }
        $changed = 0;
        // One transaction rewrites this many rows, so the write-ahead log stays small.
        $rows = 20_000;
        for ($from = $lowest; $from <= $highest && $highest > 0; $from += $rows) {
            $statement->bindValue(':from', $from, SQLITE3_INTEGER);
            $statement->bindValue(':to', $from + $rows - 1, SQLITE3_INTEGER);
            $result = $statement->execute();
            if ($result === false) {
                $error = $db->lastErrorMsg();
                $statement->close();

                return $error;
            }
            $changed += $db->changes();
            $result->finalize();
            $statement->reset();
        }
        $statement->close();

        return $changed;
    }

    /** Gives every kept snapshot of a file a reader could read the counts its row now stores. */
    private function fillSnapshots(SqliteConnection $db): bool
    {
        $paths = implode(', ', array_map(static fn(string $column): string => "'$.general.{$column}', 0", self::SNAPSHOT_COUNTS));

        return $db->exec(
            "UPDATE media_file_snapshots SET snapshot_json = json_insert(snapshot_json, {$paths})
              WHERE json_valid(snapshot_json)
                AND (json_extract(snapshot_json, '$.general.format') IS NOT NULL OR json_extract(snapshot_json, '$.general.duration') IS NOT NULL)",
        );
    }

    /**
     * Each stored document that may hold a rule: how its rows are read, how one is written, and
     * what changes in it.
     *
     * @return list<array{0: string, 1: string, 2: \Closure(array<array-key, mixed>): array<array-key, mixed>}>
     */
    private function rewrites(SchemaDdlOperations $ddl): array
    {
        $rewrites = [];
        if ($ddl->columnExists('ui_presets', 'config_json')) {
            $update = 'UPDATE ui_presets SET config_json = :document WHERE id = :id';
            $rewrites[] = [
                "SELECT json_group_array(json_array(id, json(config_json))) FROM ui_presets WHERE kind = 'filter' AND json_valid(config_json)",
                $update,
                static fn(array $config): array => is_array($config['rules'] ?? null) ? array_replace($config, ['rules' => self::filterRules($config['rules'])]) : $config,
            ];
            $rewrites[] = [
                "SELECT json_group_array(json_array(id, json(config_json))) FROM ui_presets WHERE kind = 'style' AND json_valid(config_json)",
                $update,
                self::styleConfig(...),
            ];
        }
        if ($ddl->columnExists('tag_definitions', 'config_json')) {
            $rewrites[] = [
                "SELECT json_group_array(json_array(id, json(config_json))) FROM tag_definitions WHERE kind = 'rule' AND json_valid(config_json)",
                'UPDATE tag_definitions SET config_json = :document WHERE id = :id',
                static fn(array $config): array => is_array($config['conditions'] ?? null)
                    ? array_replace($config, ['conditions' => self::tagConditions($config['conditions'], Cast::toString($config['file_match_mode'] ?? ''))])
                    : $config,
            ];
        }
        if ($ddl->columnExists('jobs', 'task_key') && $ddl->columnExists('jobs', 'options_json')) {
            $rewrites[] = [
                "SELECT json_group_array(json_array(id, json(options_json))) FROM jobs WHERE task_key = '" . self::EXPORT_TASK_KEY . "' AND json_valid(options_json)",
                'UPDATE jobs SET options_json = :document WHERE id = :id',
                self::exportOptions(...),
            ];
        }

        return $rewrites;
    }

    /**
     * Rewrites the documents `$convert` changes, and returns how many, or the error.
     *
     * @param \Closure(array<array-key, mixed>): array<array-key, mixed> $convert
     */
    private function rewrite(SqliteConnection $db, LoggerInterface $logger, string $select, string $update, \Closure $convert): int|string
    {
        $found = $db->querySingle($select);
        if ($found === false) {
            return $db->lastErrorMsg();
        }
        $statement = $db->prepare($update);
        if ($statement === false) {
            $logger->error('Could not prepare the rewrite of the rules on a track count: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));

            return $db->lastErrorMsg();
        }
        $rewritten = 0;
        foreach (Json::decodeArrayOrEmpty(Cast::toString($found)) as $row) {
            [$id, $document] = (is_array($row) ? array_values($row) : []) + [0, null];
            $converted = is_array($document) ? $convert($document) : null;
            if ($converted === null || $converted === $document) {
                continue;
            }
            $encoded = Json::encodeValue($converted);
            if ($encoded === null) {
                $statement->close();

                return 'row ' . Cast::toInt($id) . ' could not be encoded';
            }
            $statement->bindValue(':document', $encoded, SQLITE3_TEXT);
            $statement->bindValue(':id', Cast::toInt($id), SQLITE3_INTEGER);
            $result = $statement->execute();
            if ($result === false) {
                $error = $db->lastErrorMsg();
                $statement->close();

                return $error;
            }
            $result->finalize();
            $statement->reset();
            $rewritten++;
        }
        $statement->close();

        return $rewritten;
    }
}
