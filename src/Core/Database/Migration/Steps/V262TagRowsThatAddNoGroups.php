<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * v261 to v262: a database that ran step 254 before it was repaired gets what step 254 does now.
 *
 * Step 254 first split Add Locking Tags without looking at its Add Release Group Tags switch, so
 * a schedule or trigger that only removed duplicate tags became one that adds release group
 * tags in Sonarr and Radarr. That step dropped the switch from the options, so this step reads
 * it from the last run of each row before the split. A schedule's own last run says what it ran
 * with, when its first preset is the one that run read and was not changed after it. Otherwise
 * the last run its first preset took part in says what the preset held, when the preset was not
 * changed after it. A row whose run says the switch was off is turned off, and `off_reason`
 * holds the sentence its row shows. A row with no such run, such as one that never ran before
 * the update, is left as it is, because nothing kept says what it ran with.
 *
 * Only a database without `off_reason` ran the old step 254, because the step adds the column
 * now and reads the switch itself, so a database that has the column is left to what it decided.
 *
 * Step 254 also left a schedule or trigger linked to a preset of the other of its two tasks,
 * which a run refuses. Each such link goes to the preset of the same name in the row's own task,
 * as step 254 named a twin, or else to a new preset of its own task that holds the options both
 * tasks read, such as the opt-out tag, or is removed when that preset set none. No schedule,
 * trigger, or preset is deleted.
 */
final class V262TagRowsThatAddNoGroups implements MigrationStep
{
    /** The options only one of the two tasks reads, before and after step 254 renamed them. */
    private const array HALF_OPTIONS = [
        'release_groups', 'remove_duplicate_release_group_tags', 'streaming_platforms', 'streaming_services',
        'add_release_group_tags', 'add_platform_tags',
    ];

    public function targetVersion(): int
    {
        return 262;
    }

    public function describe(): string
    {
        return 'Turning off the tag schedules and triggers that would now add release group tags they did not add before';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $ranOldStep = false;
        foreach (['schedules', 'triggers'] as $table) {
            if (!$ddl->columnExists($table, 'task_key')) {
                continue;
            }
            $ranOldStep = $ranOldStep || !$ddl->columnExists($table, 'off_reason');
            if (!$ddl->addColumnIfMissing($table, 'off_reason', CurrentSchema::OFF_REASON)) {
                return Result::databaseFailure('Could not add ' . $table . '.off_reason: ' . $db->lastErrorMsg())->withCategory($category);
            }
        }
        if (!$ddl->columnExists('task_presets', 'task_key')) {
            return self::nothingToDo();
        }
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $turnedOff = ['off' => 0, 'unknown' => 0];
        if ($ranOldStep) {
            $done = $this->turnOffFromHistory($db, $ddl);
            if ($done->isFailure()) {
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not finish the split of Add Locking Tags: ' . $done->getMessage())->withCategory($category);
            }
            $turnedOff = Cast::toStringKeyedArray($done->getValue()) + $turnedOff;
        }
        $done = $this->relink($db, $ddl);
        if ($done->isFailure()) {
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not finish the split of Add Locking Tags: ' . $done->getMessage())->withCategory($category);
        }
        $relinked = Cast::toInt($done->getValue());
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }
        if (Cast::toInt($turnedOff['off']) > 0) {
            $logger->notice(sprintf('%s of Add Release Group Tags ran with that switch off before the update, so they are off now, and each row says why.', CountFormatter::withNoun(Cast::toInt($turnedOff['off']), 'schedule or trigger', 'schedules and triggers')), $category);
        }
        if (Cast::toInt($turnedOff['unknown']) > 0) {
            $logger->info(sprintf('%s of Add Release Group Tags have no run from before the update that says whether that switch was off, so they are left as they are.', CountFormatter::withNoun(Cast::toInt($turnedOff['unknown']), 'schedule or trigger', 'schedules and triggers')), $category);
        }
        if ($relinked > 0) {
            $logger->info(sprintf('%s of the two tag tasks were linked to a preset of the other task, and each is linked only to presets of its own task now.', CountFormatter::withNoun($relinked, 'schedule or trigger', 'schedules and triggers')), $category);
        }

        return Result::success('The split of Add Locking Tags is finished.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Turns off each schedule and trigger of Add Release Group Tags whose last run before the
     * split had the switch off.
     *
     * @return Result<mixed> the counts `off` and `unknown`
     */
    private function turnOffFromHistory(SqliteConnection $db, SchemaDdlOperations $ddl): Result
    {
        $category = LogCategory::forClass(self::class);
        $groups = V254TaskCatalogNames::RELEASE_GROUPS;
        $history = $ddl->columnExists('jobs', 'options_json') && $ddl->columnExists('job_preset_snapshots', 'source_preset_id');
        $presets = $this->fetch($db, 'SELECT id, preset_name, updated_at FROM task_presets', []);
        if ($presets->isFailure()) {
            return $presets;
        }
        /** @var array<int, array<string, mixed>> $presetRows */
        $presetRows = [];
        foreach ($presets->getValue() as $row) {
            $presetRows[RowCast::int($row['id'] ?? null)] = $row;
        }
        $counts = ['off' => 0, 'unknown' => 0];
        foreach ([
            ['schedules', 'schedule_task_presets', 'schedule_id', 'schedule_name', 'enabled', "kind = 'user'"],
            ['triggers', 'trigger_task_presets', 'trigger_id', 'name', 'is_enabled', '1 = 1'],
        ] as [$table, $links, $linkKey, $nameColumn, $switch, $owned]) {
            if (!$ddl->columnExists($table, 'task_key') || !$ddl->columnExists($links, 'preset_id')) {
                continue;
            }
            /* sql-identifier: every interpolated value comes from this method's own list */
            $rows = $this->fetch($db, "SELECT o.id, o.{$switch} AS is_on, (SELECT l.preset_id FROM {$links} l WHERE l.{$linkKey} = o.id ORDER BY l.position LIMIT 1) AS first_preset
                FROM {$table} o WHERE o.task_key = :task AND o.off_reason IS NULL AND {$owned} ORDER BY o.id", [':task' => [$groups, SQLITE3_TEXT]]);
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $id = RowCast::int($row['id'] ?? null);
                $firstPreset = RowCast::nullableInt($row['first_preset'] ?? null);
                $preset = $firstPreset === null ? null : ($presetRows[$firstPreset] ?? null);
                $read = $history ? $this->switchBeforeTheSplit($db, $table === 'schedules' ? $id : null, $preset) : Result::successWithArray(['known' => false, 'off' => false, 'source' => ''])->withCategory($category);
                if ($read->isFailure()) {
                    return $read;
                }
                $said = Cast::toStringKeyedArray($read->getValue());
                if ($said['known'] !== true) {
                    // A trigger without presets runs the task's defaults, which had the switch on.
                    $counts['unknown'] += $table === 'triggers' && $firstPreset === null ? 0 : 1;
                    continue;
                }
                if ($said['off'] !== true) {
                    continue;
                }
                $done = V254TaskCatalogNames::turnOff($db, $table, $id, V254TaskCatalogNames::offReason(Cast::toString($said['source']), RowCast::bool($row['is_on'] ?? null)));
                if ($done->isFailure()) {
                    return $done;
                }
                $counts['off']++;
            }
        }

        return Result::successWithArray($counts, 'Rows read from their runs.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * What the last run before the split says of a row's Add Release Group Tags switch. A
     * schedule's own run comes first, then the last run its first preset took part in, and a
     * run is read only when the preset it read was not changed after it.
     *
     * @param int|null $scheduleId the schedule whose own runs are read, or null for a trigger
     * @param array<string, mixed>|null $preset the row's first preset as stored now, or null
     * @return Result<mixed> `known`, `off`, and `source`, what switched it off
     */
    private function switchBeforeTheSplit(SqliteConnection $db, ?int $scheduleId, ?array $preset): Result
    {
        $category = LogCategory::forClass(self::class);
        $groups = V254TaskCatalogNames::RELEASE_GROUPS;
        $presetId = $preset === null ? null : RowCast::int($preset['id'] ?? null);
        $changedAt = $preset === null ? '' : RowCast::string($preset['updated_at'] ?? null);
        $presetSaid = null;
        if ($presetId !== null) {
            $snapshots = $this->fetch($db, 'SELECT options_json, created_at FROM job_preset_snapshots WHERE source_preset_id = :preset AND task_key = :task ORDER BY created_at DESC, job_id DESC', [
                ':preset' => [$presetId, SQLITE3_INTEGER], ':task' => [$groups, SQLITE3_TEXT],
            ]);
            if ($snapshots->isFailure()) {
                return $snapshots;
            }
            $presetSaid = self::switchOf($snapshots->getValue(), $changedAt);
        }
        if ($scheduleId !== null) {
            $runs = $this->fetch($db, 'SELECT j.options_json, j.created_at, s.source_preset_id AS first_preset FROM jobs j
                LEFT JOIN job_preset_snapshots s ON s.job_id = j.id AND s.position = 0
                WHERE j.schedule_id = :schedule AND j.task_key = :task ORDER BY j.created_at DESC, j.id DESC', [
                ':schedule' => [$scheduleId, SQLITE3_INTEGER], ':task' => [$groups, SQLITE3_TEXT],
            ]);
            if ($runs->isFailure()) {
                return $runs;
            }
            $lastRun = self::switchOf($runs->getValue(), $changedAt, true);
            if ($lastRun !== null && $lastRun['first_preset'] === $presetId) {
                $source = $presetSaid === false ? 'its preset "' . RowCast::string($preset['preset_name'] ?? null) . '"' : 'its own options';

                return Result::successWithArray(['known' => true, 'off' => !$lastRun['on'], 'source' => $source])->withCategory($category);
            }
        }
        if ($presetSaid === null) {
            return Result::successWithArray(['known' => $preset === null && $scheduleId === null, 'off' => false, 'source' => ''])->withCategory($category);
        }

        return Result::successWithArray(['known' => true, 'off' => !$presetSaid, 'source' => 'its preset "' . RowCast::string($preset['preset_name'] ?? null) . '"'])->withCategory($category);
    }

    /**
     * The switch of the newest run that carries it, when that run is not older than the
     * preset's last change. A run after the split carries no switch, so it is passed over.
     *
     * @param list<array<string, mixed>> $runs newest first
     * @return ($withPreset is true ? array{on: bool, first_preset: int|null}|null : bool|null)
     */
    private static function switchOf(array $runs, string $changedAt, bool $withPreset = false): array|bool|null
    {
        foreach ($runs as $run) {
            $options = Json::decodeObjectOrEmpty(RowCast::string($run['options_json'] ?? null));
            if (!array_key_exists('add_release_group_tags', $options)) {
                continue;
            }
            if (RowCast::string($run['created_at'] ?? null) < $changedAt) {
                return null;
            }
            $on = Cast::toBool($options['add_release_group_tags'], true);

            return $withPreset ? ['on' => $on, 'first_preset' => RowCast::nullableInt($run['first_preset'] ?? null)] : $on;
        }

        return null;
    }

    /**
     * Links each schedule and trigger of the two tag tasks only to presets of its own task.
     *
     * @return Result<int> how many rows were linked again
     */
    private function relink(SqliteConnection $db, SchemaDdlOperations $ddl): Result
    {
        $category = LogCategory::forClass(self::class);
        $tasks = [V254TaskCatalogNames::RELEASE_GROUPS, V254TaskCatalogNames::STREAMING_SERVICES];
        $made = [];
        $relinked = 0;
        foreach ([['schedules', 'schedule_task_presets', 'schedule_id'], ['triggers', 'trigger_task_presets', 'trigger_id']] as [$table, $links, $linkKey]) {
            if (!$ddl->columnExists($table, 'task_key') || !$ddl->columnExists($links, 'preset_id')) {
                continue;
            }
            /* sql-identifier: every interpolated value comes from this method's own list */
            $owners = $this->fetch($db, "SELECT DISTINCT o.id, o.task_key FROM {$table} o JOIN {$links} l ON l.{$linkKey} = o.id JOIN task_presets p ON p.id = l.preset_id
                WHERE o.task_key IN (:groups, :services) AND p.task_key IN (:groups, :services) AND p.task_key <> o.task_key ORDER BY o.id", [
                ':groups' => [$tasks[0], SQLITE3_TEXT], ':services' => [$tasks[1], SQLITE3_TEXT],
            ]);
            if ($owners->isFailure()) {
                return $owners;
            }
            foreach ($owners->getValue() as $owner) {
                $ownerId = RowCast::int($owner['id'] ?? null);
                $task = RowCast::string($owner['task_key'] ?? null);
                /* sql-identifier: every interpolated value comes from this method's own list */
                $linked = $this->fetch($db, "SELECT p.id, p.task_key, p.preset_name, p.description, p.options_json FROM {$links} l JOIN task_presets p ON p.id = l.preset_id
                    WHERE l.{$linkKey} = :owner ORDER BY l.position", [':owner' => [$ownerId, SQLITE3_INTEGER]]);
                if ($linked->isFailure()) {
                    return $linked;
                }
                $own = [];
                foreach ($linked->getValue() as $preset) {
                    $under = RowCast::string($preset['task_key'] ?? null) === $task ? Result::successWithInt(RowCast::int($preset['id'] ?? null)) : $this->presetUnder($db, $task, $preset, $made);
                    if ($under->isFailure()) {
                        return $under;
                    }
                    $presetId = Cast::toInt($under->getValue());
                    if ($presetId > 0 && !in_array($presetId, $own, true)) {
                        $own[] = $presetId;
                    }
                }
                /* sql-identifier: $links and $linkKey come from this method's own list */
                $done = $this->write($db, "DELETE FROM {$links} WHERE {$linkKey} = :owner", [':owner' => [$ownerId, SQLITE3_INTEGER]]);
                if ($done->isFailure()) {
                    return $done;
                }
                foreach ($own as $position => $presetId) {
                    /* sql-identifier: $links and $linkKey come from this method's own list */
                    $done = $this->write($db, "INSERT INTO {$links} ({$linkKey}, position, preset_id) VALUES (:owner, :position, :preset)", [
                        ':owner' => [$ownerId, SQLITE3_INTEGER], ':position' => [$position, SQLITE3_INTEGER], ':preset' => [$presetId, SQLITE3_INTEGER],
                    ]);
                    if ($done->isFailure()) {
                        return $done;
                    }
                }
                $relinked++;
            }
        }

        return Result::successWithInt($relinked)->withCategory($category);
    }

    /**
     * The preset of `$task` that stands for a preset of the other tag task: the one of the same
     * name, or else a new one with the options both tasks read, made once, or 0 when there are none.
     *
     * @param array<string, mixed> $preset
     * @param array<string, int> $made
     * @return Result<int>
     */
    private function presetUnder(SqliteConnection $db, string $task, array $preset, array &$made): Result
    {
        $category = LogCategory::forClass(self::class);
        $name = RowCast::string($preset['preset_name'] ?? null);
        $key = $task . ':' . RowCast::int($preset['id'] ?? null);
        if (isset($made[$key])) {
            return Result::successWithInt($made[$key])->withCategory($category);
        }
        $twin = $this->fetch($db, 'SELECT id FROM task_presets WHERE task_key = :task AND preset_name = :name COLLATE NOCASE', [':task' => [$task, SQLITE3_TEXT], ':name' => [$name, SQLITE3_TEXT]]);
        if ($twin->isFailure()) {
            return $twin;
        }
        if ($twin->getValue() !== []) {
            $made[$key] = RowCast::int($twin->getValue()[0]['id'] ?? null);

            return Result::successWithInt($made[$key])->withCategory($category);
        }
        $shared = array_filter(
            Json::decodeObjectOrEmpty(RowCast::string($preset['options_json'] ?? null)),
            static fn(string $option): bool => !in_array($option, self::HALF_OPTIONS, true),
            ARRAY_FILTER_USE_KEY,
        );
        if ($shared === []) {
            $made[$key] = 0;

            return Result::successWithInt(0)->withCategory($category);
        }
        $insert = $this->write($db, 'INSERT INTO task_presets (preset_name, task_key, description, options_json, uid)
            VALUES (:name, :task, :description, :options, lower(hex(randomblob(16))))', [
            ':name'        => [$name, SQLITE3_TEXT],
            ':task'        => [$task, SQLITE3_TEXT],
            ':description' => [RowCast::nullableString($preset['description'] ?? null), SQLITE3_TEXT],
            ':options'     => [Json::encodeValue($shared) ?? '{}', SQLITE3_TEXT],
        ]);
        if ($insert->isFailure()) {
            return $insert;
        }
        $made[$key] = $db->lastInsertRowID();

        return Result::successWithInt($made[$key])->withCategory($category);
    }

    /**
     * @param array<string, array{mixed, int}> $bindings
     * @return Result<mixed>
     */
    private function write(SqliteConnection $db, string $sql, array $bindings): Result
    {
        $statement = $db->prepare($sql);
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare a statement for the tag tasks: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $done = $statement->execute();
        $statement->close();

        return $done === false
            ? Result::databaseFailure('Could not write for the tag tasks: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class))
            : self::nothingToDo();
    }

    /**
     * @param array<string, array{mixed, int}> $bindings
     * @return Result<list<array<string, mixed>>>
     */
    private function fetch(SqliteConnection $db, string $sql, array $bindings): Result
    {
        $statement = $db->prepare($sql);
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare a read for the tag tasks: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $rows = $statement->execute();
        if ($rows === false) {
            $statement->close();

            return Result::databaseFailure('Could not read for the tag tasks: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $fetched = $rows->fetchAll(SQLITE3_ASSOC);
        $rows->finalize();
        $statement->close();
        $read = [];
        foreach ($fetched === false ? [] : $fetched as $row) {
            $read[] = Cast::toStringKeyedArray($row);
        }

        return Result::successWithArray($read, 'Read for the tag tasks.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<null> */
    private static function nothingToDo(): Result
    {
        return Result::success('Done.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
