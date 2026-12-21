<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteBusyRetry;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\JsonEquality;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\MediaTable\Presets\PresetLimits;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\Models\TaskPresetUsage;
use App\Tasks\Naming\GeneratedName;

class TaskPresetRepository
{
    private const int SQLITE_CONSTRAINT = 19;

    /** The refusal of an edit to a preset a task declares. */
    public const string BUILT_IN_REFUSAL = 'A built-in preset is read-only. Duplicate it to change a copy.';

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        private readonly MainDatabase     $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly TaskRegistry $taskRegistry,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /** @return Result<TaskPreset> */

    public function getById(int $id): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT tp.*,
                NULL AS last_run_status,
                NULL AS last_run_at
             FROM task_presets tp WHERE tp.id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'getById',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::fileNotFoundFailure('Preset not found: ' . $id, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $decoded = $this->readPreset($row, __METHOD__);
        if ($decoded->isFailure()) {
            return $decoded;
        }
        /** @var Result<TaskPreset> $presetResult */
        $presetResult = Result::successWithObject($decoded->getValue(), 'Preset loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $presetResult;
    }

    /**
     * Load presets in the exact order supplied by the caller.
     *
     * @param list<int> $presetIds
     * @return Result<list<TaskPreset>>
     */
    public function getByIdsOrdered(array $presetIds, string $taskKey = ''): Result
    {
        if (count($presetIds) !== count(array_unique($presetIds))) {
            return Result::invalidArgumentFailure('Duplicate preset IDs are not allowed.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        if ($presetIds === []) {
            /** @var Result<list<TaskPreset>> $empty */
            $empty = Result::successWithArray([], 'No presets selected.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            return $empty;
        }

        $in = SqlFragment::placeholders(array_values($presetIds), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $result = $this->sqliteStatementRunner->fetchAll(
            'SELECT tp.*, NULL AS last_run_status, NULL AS last_run_at
             FROM task_presets tp WHERE tp.id IN (' . $in->sql . ')',
            $in->bindings,
            'getByIdsOrdered',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $byId = [];
        foreach ($result->getValue() as $row) {
            $decoded = $this->readPreset($row, __METHOD__);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $preset = $decoded->getValue();
            $byId[$preset->id] = $preset;
        }
        $ordered = [];
        $resolvedTaskKey = $taskKey;
        foreach ($presetIds as $presetId) {
            if (!isset($byId[$presetId])) {
                return Result::fileNotFoundFailure('Preset not found: ' . $presetId, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
            $preset = $byId[$presetId];
            if ($resolvedTaskKey === '') {
                $resolvedTaskKey = $preset->taskKey;
            } elseif ($preset->taskKey !== $resolvedTaskKey) {
                return Result::invalidArgumentFailure(
                    'Selected presets must belong to one task.',
                    LogLevel::Warning,
                )->withCategory(LogCategory::forClass(self::class));
            }
            if ($taskKey !== '' && $preset->taskKey !== $taskKey) {
                return Result::invalidArgumentFailure(
                    'Preset ' . $presetId . ' belongs to another task.',
                    LogLevel::Warning,
                )->withCategory(LogCategory::forClass(self::class));
            }
            $ordered[] = $preset;
        }
        /** @var Result<list<TaskPreset>> $success */
        $success = Result::successWithArray($ordered, 'Presets loaded in requested order.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $success;
    }

    /**
     * Every preset, the built-ins first and each part in name order, as every preset menu
     * lists them.
     *
     * @return Result<list<TaskPreset>>
     */
    public function listAll(): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT tp.*,
                NULL AS last_run_status,
                NULL AS last_run_at
             FROM task_presets tp ORDER BY tp.builtin_key IS NULL, tp.preset_name COLLATE NOCASE ASC',
            [],
            'listAll',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $rows = [];
        foreach ($fetchResult->getValue() as $row) {
            $decoded = $this->readPreset($row, __METHOD__);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $rows[] = $decoded->getValue();
        }

        /** @var Result<list<TaskPreset>> $listResult */
        $listResult = Result::successWithArray($rows, 'Presets listed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $listResult;
    }

    /**
     * Stores a new preset. `$generatedName` is the name Tabularr made from the task's label,
     * which {@see \App\Tasks\Naming\GeneratedNameSync} gives a renamed task's label, and null
     * for a name a person gave.
     *
     * @param array<string, mixed> $options
     * @return Result<int>
     */
    public function createPreset(string $presetName, string $taskKey, string $description = '', array $options = [], ?GeneratedName $generatedName = null): Result
    {
        $name = trim($presetName);
        $taskKey = trim($taskKey);
        if ($name === '' || $taskKey === '') {
            return Result::invalidArgumentFailure('A preset needs a name and a task.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $available = $this->checkNameAvailable($name, $taskKey)->log($this->resultHandler, __METHOD__);
        if ($available->isFailure()) {
            return $available;
        }

        $optionsJson = Json::encodeValue($options, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($optionsJson === null) {
            return Result::invalidJsonFailure('Could not encode task preset options for storage.');
        }

        $stmt = $this->db->prepare('INSERT INTO task_presets (preset_name, task_key, description, options_json, options_version, uid, name_kind, name_prefix, name_suffix, created_at, updated_at)
            VALUES (:preset_name, :task_key, :description, :options_json, :options_version, :uid, :name_kind, :name_prefix, :name_suffix, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)');
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare createPreset.')->withCategory(LogCategory::forClass(self::class));
        }

        $stmt->bindValue(':preset_name', $name, SQLITE3_TEXT);
        $stmt->bindValue(':uid', TaskPresetUid::generate(), SQLITE3_TEXT);
        $stmt->bindValue(':task_key', $taskKey, SQLITE3_TEXT);
        $stmt->bindValue(':description', trim($description), SQLITE3_TEXT);
        $stmt->bindValue(':options_json', $optionsJson, SQLITE3_TEXT);
        $stmt->bindValue(':options_version', TaskOptionHistory::VERSION, SQLITE3_INTEGER);
        $stmt->bindValue(':name_kind', $generatedName?->kind->value, $generatedName === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':name_prefix', $generatedName->prefix ?? '', SQLITE3_TEXT);
        $stmt->bindValue(':name_suffix', $generatedName->suffix ?? '', SQLITE3_TEXT);

        $written = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'TaskPresetRepository createPreset')
            ->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return $this->presetWriteFailure($written->getMessage(), $name, $taskKey);
        }

        return Result::successWithInt((int) $this->db->lastInsertRowID(), 'Preset created.')->withCategory(LogCategory::forClass(self::class));
    }

    /** @param array<string, mixed> $payload *
     * @return Result<null>
     */
    public function updatePreset(int $presetId, array $payload): Result
    {
        $presetName = trim(Cast::toString($payload['preset_name'] ?? ''));
        $taskKey = trim(Cast::toString($payload['task_key'] ?? ''));
        if ($presetId <= 0 || $presetName === '' || $taskKey === '') {
            return Result::invalidArgumentFailure('A preset needs a name and a task.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $editable = $this->refuseBuiltIn($presetId);
        if ($editable->isFailure()) {
            return $editable;
        }

        $available = $this->checkNameAvailable($presetName, $taskKey, $presetId)->log($this->resultHandler, __METHOD__);
        if ($available->isFailure()) {
            return $available;
        }

        $options = is_array($payload['options'] ?? null) ? $payload['options'] : [];
        /** @var array<string, mixed> $options */
        $optionsJson = Json::encodeValue($options, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($optionsJson === null) {
            return Result::invalidJsonFailure('Could not encode task preset options for storage.');
        }

        // A name Tabularr made stays its own while the name is the same, and a name a person
        // writes is theirs. A copy of a template keeps its record of the template only while the
        // save leaves its name, description, and options as they were, so a change makes it the
        // person's own for good. SQLite reads every column here as the row held it before the update.
        $stmt = $this->db->prepare("UPDATE task_presets
            SET template_json = CASE WHEN preset_name = :preset_name AND description = :description AND options_json = :options_json THEN template_json ELSE '' END,
                name_kind = CASE WHEN preset_name = :preset_name THEN name_kind END,
                name_prefix = CASE WHEN preset_name = :preset_name THEN name_prefix ELSE '' END,
                name_suffix = CASE WHEN preset_name = :preset_name THEN name_suffix ELSE '' END,
                preset_name = :preset_name,
                task_key = :task_key,
                description = :description,
                options_json = :options_json,
                options_version = :options_version,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = :id");
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare updatePreset.')->withCategory(LogCategory::forClass(self::class));
        }

        $stmt->bindValue(':preset_name', $presetName, SQLITE3_TEXT);
        $stmt->bindValue(':task_key', $taskKey, SQLITE3_TEXT);
        $stmt->bindValue(':description', trim(Cast::toString($payload['description'] ?? '')), SQLITE3_TEXT);
        $stmt->bindValue(':options_json', $optionsJson, SQLITE3_TEXT);
        $stmt->bindValue(':options_version', TaskOptionHistory::VERSION, SQLITE3_INTEGER);
        $stmt->bindValue(':id', $presetId, SQLITE3_INTEGER);

        $written = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'TaskPresetRepository updatePreset')
            ->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return $this->presetWriteFailure($written->getMessage(), $presetName, $taskKey, $presetId);
        }

        return Result::success('Preset updated.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The presets of a task that keep a record of the template they are a copy of, each ID with its record
     * as stored.
     *
     * @return Result<array<int, string>>
     */
    public function templateCopies(string $taskKey): Result
    {
        $read = $this->sqliteStatementRunner->fetchAll(
            "SELECT id, template_json FROM task_presets WHERE task_key = :task_key AND template_json <> '' ORDER BY id",
            [':task_key' => [$taskKey, SQLITE3_TEXT]],
            'TaskPresetRepository templateCopies',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        $copies = [];
        foreach ($read->getValue() as $row) {
            $copies[RowCast::int($row['id'] ?? null)] = RowCast::string($row['template_json'] ?? null);
        }

        return Result::successWithArray(
            $copies,
            'Template copies listed.',
            LogLevel::Debug,
        );
    }

    /**
     * A preset as it is stored, for a copy of a template: its record of the template, empty for a
     * preset that keeps none or is gone, and the name, description, and options a fingerprint of
     * the copy reads.
     *
     * @return Result<array{template_json: string, name: string, description: string, options: array<array-key, mixed>}>
     */
    public function storedCopy(int $presetId): Result
    {
        $read = $this->sqliteStatementRunner->fetchOne(
            'SELECT template_json, preset_name, description, options_json FROM task_presets WHERE id = :id',
            [':id' => [$presetId, SQLITE3_INTEGER]],
            'TaskPresetRepository storedCopy',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        $row = $read->getValue();
        $row ??= [];
        $options = Json::decodeValue(RowCast::string($row['options_json'] ?? null), $problem);

        return Result::successWithArray([
            'template_json' => RowCast::string($row['template_json'] ?? null),
            'name'          => RowCast::string($row['preset_name'] ?? null),
            'description'   => RowCast::string($row['description'] ?? null),
            'options'       => is_array($options) ? $options : [],
        ], 'The preset was read.', LogLevel::Debug);
    }

    /**
     * Keeps a preset's record of the template it is a copy of, empty for none.
     *
     * @return Result<null>
     */
    public function noteTemplateRecord(int $presetId, string $templateJson): Result
    {
        $written = $this->sqliteStatementRunner->execute(
            'UPDATE task_presets SET template_json = :template_json WHERE id = :id',
            [':template_json' => [$templateJson, SQLITE3_TEXT], ':id' => [$presetId, SQLITE3_INTEGER]],
            'TaskPresetRepository noteTemplateRecord',
            LogCategory::forClass(self::class),
        );

        return $written->isFailure() ? $written : Result::success('The template of the preset was noted.', LogLevel::Debug);
    }

    /** @return Result<null> */

    public function deletePreset(int $presetId): Result
    {
        $presetResult = $this->getById($presetId);
        if ($presetResult->isFileNotFoundFailure()) {
            return Result::fileNotFoundFailure('Preset not found: ' . $presetId, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        if ($presetResult->isFailure()) {
            return $presetResult;
        }

        // A refusal the dialog shows logs at notice, because a warning adds an Events row.
        if ($presetResult->getValue()->isBuiltIn()) {
            return Result::invalidArgumentFailure(self::BUILT_IN_REFUSAL, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $usage = $this->usageOf($presetId);
        if ($usage->isFailure()) {
            return $usage;
        }
        if ($usage->getValue()->isInUse()) {
            return Result::invalidArgumentFailure(
                $usage->getValue()->refusal($presetResult->getValue()->presetName),
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $stmt = $this->db->prepare('DELETE FROM task_presets WHERE id = :id');
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare deletePreset.')->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':id', $presetId, SQLITE3_INTEGER);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'TaskPresetRepository deletePreset') === false) {
            return Result::databaseFailure($this->writeError('delete preset'));
        }

        return Result::success('Preset deleted.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The presets {@see importPresets()} would give other options. A preset the import adds, or
     * leaves with the options it has, is not one.
     *
     * @param array<int, mixed> $presets
     * @return Result<list<int>>
     */
    public function presetIdsTheImportChanges(array $presets): Result
    {
        $changed = [];
        foreach ($presets as $preset) {
            $row = $this->importRow($preset);
            if ($row === null) {
                continue;
            }
            $target = $this->importTarget($row['uid'], $row['task_key'], $row['preset_name']);
            if ($target->isFailure()) {
                return $target;
            }
            $existing = $target->getValue();
            if ($existing === null
                || RowCast::string($existing['task_key'] ?? null) !== $row['task_key']
                || RowCast::nullableString($existing['builtin_key'] ?? null) !== null) {
                continue;
            }
            $here = $this->storedOptions($existing, $problem);
            if ($problem !== null || !JsonEquality::same($here, $row['options'])) {
                $changed[RowCast::int($existing['id'] ?? null)] = true;
            }
        }

        /** @var Result<list<int>> $result */
        $result = Result::successWithArray(array_keys($changed), 'Presets compared with the file.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Imports presets matched on their `uid`, then on their task and name, and reports a `uid`
     * of another task, a built-in's name, and a track preset above the limits of a preset. A
     * preset matched on its `uid` keeps its own name. An unmatched preset is inserted with the
     * bundle's `uid`. A bundle carries no built-ins, because each install writes its own.
     * @param array<int, mixed> $presets
     * @param list<string> $skipped
     * @param list<array{preset_name: string, task_key: string, uid: string}> $refused each preset it reports
     * @param list<string> $replaced each preset here that a preset of the file replaced, by its
     *        name here and its task, and by the file's name too when the two differ
     * @return Result<int>
     */
    public function importPresets(array $presets, array &$skipped = [], array &$refused = [], array &$replaced = []): Result
    {
        $imported = 0;

        foreach ($presets as $preset) {
            $row = $this->importRow($preset);
            if ($row === null) {
                continue;
            }
            ['preset_name' => $presetName, 'task_key' => $taskKey, 'uid' => $uid] = $row;
            $optionsJson = Json::encodeValue($row['options'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($optionsJson === null) {
                return Result::invalidJsonFailure('Could not encode task preset options for storage.');
            }
            $tooLarge = array_key_exists('track_recipe', $row['options']) ? PresetLimits::tooLarge($presetName, $optionsJson) : null;
            if ($tooLarge !== null) {
                $skipped[] = 'The preset "' . mb_strimwidth($presetName, 0, PresetLimits::NAME_LENGTH, '…') . '" was skipped. ' . $tooLarge;
                continue;
            }

            $target = $this->importTarget($uid, $taskKey, $presetName);
            if ($target->isFailure()) {
                return $target;
            }
            $existingRow = $target->getValue();
            if ($existingRow !== null && RowCast::string($existingRow['task_key'] ?? null) !== $taskKey) {
                $skipped[] = 'The preset "' . $presetName . '" was skipped, because its ID belongs to a preset of '
                    . $this->taskLabel(RowCast::string($existingRow['task_key'] ?? null)) . ' here.';
                $refused[] = ['preset_name' => $presetName, 'task_key' => $taskKey, 'uid' => $uid];
                continue;
            }
            if ($existingRow !== null && RowCast::nullableString($existingRow['builtin_key'] ?? null) !== null) {
                $skipped[] = 'A preset named "' . $presetName . '" is built in here.';
                $refused[] = ['preset_name' => $presetName, 'task_key' => $taskKey, 'uid' => $uid];
                continue;
            }

            if ($existingRow !== null) {
                $stmt = $this->db->prepare('UPDATE task_presets
                       SET task_key = :task_key,
                           description = :description,
                           options_json = :options_json,
                           options_version = :options_version,
                           updated_at = CURRENT_TIMESTAMP
                     WHERE id = :id');
                if ($stmt === false) {
                    return Result::databaseFailure('Failed to prepare preset import update.')->withCategory(LogCategory::forClass(self::class));
                }
                $stmt->bindValue(':id', RowCast::int($existingRow['id'] ?? null), SQLITE3_INTEGER);
            } else {
                $stmt = $this->db->prepare('INSERT INTO task_presets
                        (preset_name, task_key, description, options_json, options_version, uid, name_kind, name_prefix, name_suffix, created_at, updated_at)
                     VALUES (:preset_name, :task_key, :description, :options_json, :options_version, :uid, :name_kind, :name_prefix, :name_suffix, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)');
                if ($stmt === false) {
                    return Result::databaseFailure('Failed to prepare preset import insert.')->withCategory(LogCategory::forClass(self::class));
                }
                $stmt->bindValue(':preset_name', $presetName, SQLITE3_TEXT);
                $stmt->bindValue(':uid', $uid !== '' ? $uid : TaskPresetUid::generate(), SQLITE3_TEXT);
                $generated = $row['generated_name'];
                $stmt->bindValue(':name_kind', $generated?->kind->value, $generated === null ? SQLITE3_NULL : SQLITE3_TEXT);
                $stmt->bindValue(':name_prefix', $generated->prefix ?? '', SQLITE3_TEXT);
                $stmt->bindValue(':name_suffix', $generated->suffix ?? '', SQLITE3_TEXT);
            }

            $stmt->bindValue(':task_key', $taskKey, SQLITE3_TEXT);
            $stmt->bindValue(':description', $row['description'], SQLITE3_TEXT);
            $stmt->bindValue(':options_json', $optionsJson, SQLITE3_TEXT);
            $stmt->bindValue(':options_version', TaskOptionHistory::VERSION, SQLITE3_INTEGER);

            $written = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'TaskPresetRepository importPresets upsert')
                ->log($this->resultHandler, __METHOD__);
            if ($written->isFailure()) {
                return $written;
            }
            $imported++;
            if ($existingRow !== null && $this->importChanges($existingRow, $row)) {
                $replaced[] = $this->replacedLabel(RowCast::string($existingRow['preset_name'] ?? null), $taskKey, $presetName);
            }
        }

        return Result::successWithInt($imported, 'Imported ' . CountFormatter::withNoun($imported, 'preset', 'presets') . '.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a bundle row gives the preset here other options or another description. A
     * person who imports their own export changes neither, so Import Complete does not name it.
     *
     * @param array<string, mixed> $existing the preset here, as {@see importTarget()} reads it
     * @param array{description: string, options: array<string, mixed>} $row
     */
    private function importChanges(array $existing, array $row): bool
    {
        $here = $this->storedOptions($existing, $problem);

        return $problem !== null
            || !JsonEquality::same($here, $row['options'])
            || (RowCast::nullableString($existing['description'] ?? null) ?? '') !== $row['description'];
    }

    /**
     * How Import Complete names a preset here that the import replaced, such as
     * `Task preset "Nightly" of Library Scan`. A preset matched on its `uid` keeps its own name,
     * so a file that calls it something else says so, because the person knows it by its name here.
     */
    private function replacedLabel(string $nameHere, string $taskKey, string $fileName): string
    {
        $label = 'Task preset "' . $nameHere . '" of ' . $this->taskLabel($taskKey);

        return mb_strtolower($nameHere) === mb_strtolower($fileName) ? $label : $label . ', which the file calls "' . $fileName . '"';
    }

    /**
     * The options of a preset here as {@see importTarget()} read it, as this version names them.
     *
     * @param array<string, mixed> $existing
     * @return array<string, mixed>
     */
    private function storedOptions(array $existing, ?string &$problem): array
    {
        return SavedTaskOptions::forRun(
            $this->taskRegistry->get(RowCast::string($existing['task_key'] ?? null)),
            RowCast::jsonToMap($existing['options_json'] ?? null, $problem),
            RowCast::int($existing['options_version'] ?? null),
        );
    }

    /**
     * One bundle row as the import reads it, or null for a row with no name or task. Its options
     * are read as this version names them, from the version the file says it saved them in, and
     * a file from before that version saved them in the first. Its name is one Tabularr made
     * when the file says so, or, for a file that does not say, when it has the shape of one.
     *
     * @return array{preset_name: string, task_key: string, uid: string, description: string, options: array<string, mixed>, generated_name: GeneratedName|null}|null
     */
    private function importRow(mixed $preset): ?array
    {
        if (!is_array($preset)) {
            return null;
        }
        $presetName = trim(Cast::toString($preset['preset_name'] ?? ''));
        $taskKey = trim(Cast::toString($preset['task_key'] ?? ''));
        if ($presetName === '' || $taskKey === '') {
            return null;
        }
        /** @var array<string, mixed> $options */
        $options = is_array($preset['options'] ?? null) ? $preset['options'] : (is_array($preset['config'] ?? null) ? $preset['config'] : []);
        $uid = trim(Cast::toString($preset['uid'] ?? ''));

        $definition = $this->taskRegistry->get($taskKey);
        $generated = array_key_exists('name_kind', $preset)
            ? GeneratedName::fromStored($preset['name_kind'], $preset['name_prefix'] ?? '', $preset['name_suffix'] ?? '')
            : GeneratedName::ofPreset($presetName, $definition === null ? [] : GeneratedName::labelsOf($taskKey, $definition->getLabel()));
        // A name Tabularr made in the file reads with the task's name here, so it finds the
        // preset here that holds the same name.
        if ($generated !== null && $definition !== null) {
            $presetName = $generated->draw($definition->getLabel());
        }

        return [
            'preset_name'    => $presetName,
            'task_key'       => $taskKey,
            'uid'            => TaskPresetUid::isValid($uid) ? $uid : '',
            'description'    => Cast::toString($preset['description'] ?? ''),
            'options'        => SavedTaskOptions::forRun($definition, $options, Cast::toInt($preset['options_version'] ?? 0)),
            'generated_name' => $generated,
        ];
    }

    /**
     * The preset here a bundle row matches, by its `uid` and then by its task and name, or null
     * when the row is a new one. A `uid` of another task still matches, so the import reports it.
     *
     * @return Result<array<string, mixed>|null>
     */
    private function importTarget(string $uid, string $taskKey, string $presetName): Result
    {
        if ($uid !== '') {
            $byUid = $this->sqliteStatementRunner->fetchOne(
                'SELECT id, preset_name, task_key, builtin_key, description, options_json, options_version FROM task_presets WHERE uid = :uid',
                [':uid' => [$uid, SQLITE3_TEXT]],
                'importPresets uid lookup',
                LogCategory::forClass(self::class),
            );
            if ($byUid->isFailure() || $byUid->getValue() !== null) {
                return $byUid;
            }
        }

        return $this->sqliteStatementRunner->fetchOne(
            'SELECT id, preset_name, task_key, builtin_key, description, options_json, options_version FROM task_presets WHERE task_key = :task_key AND preset_name = :preset_name COLLATE NOCASE',
            [':task_key' => [$taskKey, SQLITE3_TEXT], ':preset_name' => [$presetName, SQLITE3_TEXT]],
            'importPresets name lookup',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The schedules and triggers that use each preset, keyed by preset id. A preset nothing
     * uses has no entry.
     *
     * @return Result<array<int, TaskPresetUsage>>
     */
    public function usageByPreset(): Result
    {
        return $this->readUsage(0);
    }

    /**
     * The schedules and triggers that use one preset.
     *
     * @return Result<TaskPresetUsage>
     */
    public function usageOf(int $presetId): Result
    {
        $usage = $this->readUsage($presetId);
        if ($usage->isFailure()) {
            return $usage;
        }

        return Result::successWithObject($usage->getValue()[$presetId] ?? new TaskPresetUsage(), 'Preset usage read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A free name in $taskKey for a copy of the preset named $name: "$name (Copy)", then
     * "$name (Copy 2)" and counting up, compared ignoring case as the unique index does.
     *
     * @return Result<string>
     */
    public function copyName(string $name, string $taskKey): Result
    {
        $base = trim($name) . ' (Copy';
        $candidate = $base . ')';
        for ($suffix = 2; ; $suffix++) {
            $taken = $this->sqliteStatementRunner->exists(
                'SELECT 1 FROM task_presets WHERE task_key = :task_key AND preset_name = :name COLLATE NOCASE',
                [':task_key' => [$taskKey, SQLITE3_TEXT], ':name' => [$candidate, SQLITE3_TEXT]],
                'copyName',
                LogCategory::forClass(self::class),
            )->log($this->resultHandler, __METHOD__);
            if ($taken->isFailure()) {
                return $taken;
            }
            if (!$taken->getValue()) {
                return Result::successWithString($candidate, 'Copy name chosen.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
            $candidate = $base . ' ' . $suffix . ')';
        }
    }

    /**
     * $name when no preset of $taskKey holds it, else the first free "$name (2)", "$name (3)"
     * and counting up, compared ignoring case as the unique index does.
     *
     * @return Result<string>
     */
    public function freeName(string $name, string $taskKey): Result
    {
        $base = trim($name);
        $candidate = $base;
        for ($suffix = 2; ; $suffix++) {
            $taken = $this->sqliteStatementRunner->exists(
                'SELECT 1 FROM task_presets WHERE task_key = :task_key AND preset_name = :name COLLATE NOCASE',
                [':task_key' => [$taskKey, SQLITE3_TEXT], ':name' => [$candidate, SQLITE3_TEXT]],
                'freeName',
                LogCategory::forClass(self::class),
            )->log($this->resultHandler, __METHOD__);
            if ($taken->isFailure()) {
                return $taken;
            }
            if (!$taken->getValue()) {
                return Result::successWithString($candidate, 'Free name chosen.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
            $candidate = $base . ' (' . $suffix . ')';
        }
    }

    /**
     * Reads the schedule and trigger names bound to one preset, or to every preset when
     * $presetId is 0. Schedule names may repeat, so each schedule keeps its own entry.
     *
     * @return Result<array<int, TaskPresetUsage>>
     */
    private function readUsage(int $presetId): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            "SELECT stp.preset_id, 'schedule' AS kind, s.schedule_name AS name
               FROM schedule_task_presets stp
               INNER JOIN schedules s ON s.id = stp.schedule_id
              WHERE :preset_id = 0 OR stp.preset_id = :preset_id
             UNION ALL
             SELECT ttp.preset_id, 'trigger' AS kind, t.name AS name
               FROM trigger_task_presets ttp
               INNER JOIN triggers t ON t.id = ttp.trigger_id
              WHERE :preset_id = 0 OR ttp.preset_id = :preset_id
             ORDER BY name COLLATE NOCASE",
            [':preset_id' => [$presetId, SQLITE3_INTEGER]],
            'readUsage',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        /** @var array<int, array{schedules: list<string>, triggers: list<string>}> $names */
        $names = [];
        foreach ($rows->getValue() as $row) {
            $id = RowCast::int($row['preset_id'] ?? null);
            $names[$id] ??= ['schedules' => [], 'triggers' => []];
            $names[$id][RowCast::string($row['kind'] ?? null) === 'trigger' ? 'triggers' : 'schedules'][] = RowCast::string($row['name'] ?? null);
        }
        $usage = array_map(static fn(array $entry): TaskPresetUsage => new TaskPresetUsage($entry['schedules'], $entry['triggers']), $names);

        /** @var Result<array<int, TaskPresetUsage>> $result */
        $result = Result::successWithArray($usage, 'Preset usage read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Refuses an edit to a built-in preset. A missing preset passes, and the write that
     * follows finds nothing to change.
     *
     * @return Result<null>
     */
    private function refuseBuiltIn(int $presetId): Result
    {
        $builtIn = $this->sqliteStatementRunner->exists(
            'SELECT 1 FROM task_presets WHERE id = :id AND builtin_key IS NOT NULL',
            [':id' => [$presetId, SQLITE3_INTEGER]],
            'refuseBuiltIn',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
        if ($builtIn->isFailure()) {
            return $builtIn;
        }
        if ($builtIn->getValue()) {
            return Result::invalidArgumentFailure(self::BUILT_IN_REFUSAL, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        return Result::success();
    }

    /**
     * Whether another preset of the task has the name, ignoring case, so that a copy that follows its
     * template cannot take it.
     *
     * @return Result<bool>
     */
    public function isNameTakenByAnother(string $taskKey, string $name, int $presetId): Result
    {
        $available = $this->checkNameAvailable($name, $taskKey, $presetId);
        if ($available->isInvalidArgumentFailure()) {
            return Result::successWithBool(true, 'Another preset has the name.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $available->isFailure()
            ? $available
            : Result::successWithBool(false, 'No other preset has the name.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Refuses a name another preset of $taskKey holds, ignoring case.
     *
     * @return Result<null>
     */
    private function checkNameAvailable(string $name, string $taskKey, int $exceptId = 0): Result
    {
        $found = $this->sqliteStatementRunner->fetchOne(
            'SELECT task_key FROM task_presets WHERE task_key = :task_key AND preset_name = :name COLLATE NOCASE AND id <> :id',
            [':task_key' => [$taskKey, SQLITE3_TEXT], ':name' => [$name, SQLITE3_TEXT], ':id' => [$exceptId, SQLITE3_INTEGER]],
            'checkNameAvailable',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return $found;
        }
        $row = $found->getValue();
        if ($row !== null) {
            return Result::invalidArgumentFailure($this->takenNameMessage($name, RowCast::string($row['task_key'])), LogLevel::Notice);
        }
        return Result::success();
    }

    /**
     * Reports a name claimed between the availability check and the indexed write.
     * @return Result<never>
     */
    private function presetWriteFailure(string $error, string $name, string $taskKey, int $exceptId = 0): Result
    {
        if (($this->db->lastErrorCode() & 0xff) === self::SQLITE_CONSTRAINT) {
            $available = $this->checkNameAvailable($name, $taskKey, $exceptId)->log($this->resultHandler, __METHOD__);
            if ($available->isInvalidArgumentFailure()) {
                return Result::invalidArgumentFailure($available->getMessage(), LogLevel::Notice);
            }
        }
        return Result::databaseFailure($error);
    }

    /** Names the task that already holds a preset name. */
    private function takenNameMessage(string $name, string $taskKey): string
    {
        return 'A preset named "' . $name . '" already exists for ' . $this->taskLabel($taskKey) . '.';
    }

    private function taskLabel(string $taskKey): string
    {
        $label = $this->taskRegistry->labelFor($taskKey);
        return $label !== '' ? $label : 'an unavailable task';
    }

    private function writeError(string $operation): string
    {
        $dbPath = $this->mainDatabase->getDatabasePath();
        return SqliteBusyRetry::formatUserError(
            $this->db->lastErrorCode(),
            $this->db->lastErrorMsg(),
            $dbPath,
            $operation,
        );
    }

    /**
     * The preset a row holds, with its options read as this version names them. See
     * {@see SavedTaskOptions::forRun()}.
     *
     * @param array<string, mixed> $row
     * @return Result<TaskPreset>
     */
    private function readPreset(array $row, string $context): Result
    {
        $decoded = TaskPreset::fromRow($row)->log($this->resultHandler, $context);
        if ($decoded->isFailure()) {
            return $decoded;
        }
        $preset = $decoded->getValue();
        $version = array_key_exists('options_version', $row) ? RowCast::int($row['options_version']) : TaskOptionHistory::VERSION;
        $options = SavedTaskOptions::forRun($this->taskRegistry->get($preset->taskKey), $preset->options, $version);

        /** @var Result<TaskPreset> */
        return Result::successWithObject($options === $preset->options ? $preset : $preset->withOptions($options), 'Preset read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
