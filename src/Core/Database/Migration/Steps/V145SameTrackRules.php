<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * v144 to v145: the filter rules that relied on sharing one track become Same rules.
 *
 * Up to v144 every positive rule on any track of one video, audio or text source in one AND
 * run had to hold on one track row. From v145 a rule on any track checks every track by
 * itself, and only Same rules share a track. Each such rule set keeps its results by getting
 * `track: "same"` on every rule that pooled. Filter presets and title tag rules are rewritten.
 */
final class V145SameTrackRules implements MigrationStep
{
    private const string CATEGORY = self::class;

    /** The sources whose positive rules on any track shared one track row up to v144. */
    private const array TRACK_SOURCES = ['video', 'audio', 'text'];

    /** The operators v144 compiled as NOT EXISTS, outside the shared track. */
    private const array NEGATED_OPERATORS = ['neq', 'not_contains'];

    /** The highest track position v144 read; a higher one meant any track. */
    private const int MAX_POSITION = 99;

    public function targetVersion(): int
    {
        return 145;
    }

    public function describe(): string
    {
        return 'Marking the filter and title tag rules that shared one track as Same';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin the Same track migration: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $error = null;
        if ($ddl->columnExists('ui_presets', 'config_json')) {
            $error = $this->rewrite($db, $logger, "SELECT json_group_array(json_array(id, name, json_extract(config_json, '$.rules'))) FROM ui_presets WHERE kind = 'filter' AND json_valid(config_json)", 'ui_presets', '$.rules', 'Filter preset');
        }
        if ($error === null && $ddl->columnExists('tag_definitions', 'config_json')) {
            $error = $this->rewrite($db, $logger, "SELECT json_group_array(json_array(id, name, json_extract(config_json, '$.conditions'))) FROM tag_definitions WHERE kind = 'rule' AND json_valid(config_json)", 'tag_definitions', '$.conditions', 'Title tag rule');
        }
        if ($error !== null) {
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not mark the rules that shared one track: ' . $error)
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit the Same track migration: ' . $error)
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Rules that shared one track are Same rules.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The rules with `track: "same"` on every rule that shared one track up to v144: in each
     * AND run, the enabled positive rules on any track of one source, when there are two or
     * more of them. The video resolution had its own EXISTS and never shared a track. Nothing
     * else changes, so a second pass returns the rules as given. The settings bundle import
     * calls this for a bundle written before v145.
     *
     * @param array<int, mixed> $rules
     * @return array<int, mixed>
     */
    public static function tiePooledRules(array $rules): array
    {
        $run = [];
        foreach ($rules as $index => $rule) {
            if (!is_array($rule)) {
                continue;
            }
            if (self::pooled($rule)) {
                $run[Cast::toString($rule['source'] ?? '')][] = $index;
            }
            if (strtolower(Cast::toString($rule['connector'] ?? 'and')) === 'or') {
                $rules = self::tie($rules, $run);
                $run = [];
            }
        }

        return self::tie($rules, $run);
    }

    /**
     * @param array<int, mixed> $rules
     * @param array<string, list<int>> $run
     * @return array<int, mixed>
     */
    private static function tie(array $rules, array $run): array
    {
        foreach ($run as $indexes) {
            if (count($indexes) < 2) {
                continue;
            }
            foreach ($indexes as $index) {
                $rule = $rules[$index];
                if (is_array($rule)) {
                    $rule['track'] = 'same';
                    $rules[$index] = $rule;
                }
            }
        }

        return $rules;
    }

    /**
     * Whether `$rule` is an enabled positive rule on any track of a track source, as v144 read it.
     *
     * @param array<array-key, mixed> $rule
     */
    private static function pooled(array $rule): bool
    {
        if ((isset($rule['enabled']) && !$rule['enabled']) || array_key_exists('compare_to', $rule)) {
            return false;
        }
        $source = Cast::toString($rule['source'] ?? '');
        $field = Cast::toString($rule['field'] ?? '');
        $operator = Cast::toString($rule['operator'] ?? '');
        if (!in_array($source, self::TRACK_SOURCES, true) || $field === '' || $operator === ''
            || ($source === 'video' && $field === 'resolution')
            || in_array($operator, self::NEGATED_OPERATORS, true)
        ) {
            return false;
        }

        return !self::namesTrack($rule['track'] ?? null);
    }

    /** Whether a raw `track` value names a position, the last track or Same rather than any track. */
    private static function namesTrack(mixed $raw): bool
    {
        if (is_string($raw)) {
            $raw = strtolower(trim($raw));
            if ($raw === 'last' || $raw === 'same') {
                return true;
            }
            if (preg_match('/^[1-9][0-9]*$/', $raw) !== 1) {
                return false;
            }
            $raw = (int) $raw;
        }

        return is_int($raw) && $raw >= 1 && $raw <= self::MAX_POSITION;
    }

    /**
     * Marks every pooled rule of each row `$select` reads by setting its one `track` key
     * with json_set, and leaves a row with no pooled rule untouched. Returns the database
     * error, or null.
     */
    private function rewrite(SqliteConnection $db, LoggerInterface $logger, string $select, string $table, string $path, string $noun): ?string
    {
        $found = $db->querySingle($select);
        if ($found === false) {
            return $db->lastErrorMsg();
        }
        $pending = [];
        foreach (Json::decodeArrayOrEmpty(Cast::toString($found)) as $row) {
            if (!is_array($row)) {
                continue;
            }
            [$id, $name, $rules] = array_values($row) + [0, '', null];
            if (!is_array($rules) || !array_is_list($rules)) {
                continue;
            }
            foreach (self::tiePooledRules($rules) as $index => $rule) {
                if ($rule !== $rules[$index]) {
                    $pending[] = [Cast::toInt($id), Cast::toString($name), $index];
                }
            }
        }
        if ($pending === []) {
            return null;
        }

        $statement = $db->prepare("UPDATE {$table} SET config_json = json_set(config_json, :path, 'same') WHERE id = :id");
        if ($statement === false) {
            $logger->error('Could not prepare the Same track migration: ' . $db->lastErrorMsg(), LogCategory::forClass(self::CATEGORY));
            return $db->lastErrorMsg();
        }
        $named = [];
        foreach ($pending as [$id, $name, $index]) {
            $statement->bindValue(':path', $path . '[' . $index . '].track', SQLITE3_TEXT);
            $statement->bindValue(':id', $id, SQLITE3_INTEGER);
            $result = $statement->execute();
            if ($result === false) {
                $error = $db->lastErrorMsg();
                $statement->close();
                return $error;
            }
            $result->finalize();
            $statement->reset();
            $named[] = $name;
        }
        $statement->close();

        foreach (array_unique($named) as $name) {
            $logger->info($noun . ' "' . LogText::name($name) . '" now ties its rules on one track with Same.', LogCategory::forClass(self::CATEGORY));
        }

        return null;
    }
}
