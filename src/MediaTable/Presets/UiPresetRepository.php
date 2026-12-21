<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\JsonEquality;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Core\Utils\VisibleText;
use App\Library\Rename\RenameRules;
use App\Library\TitleTags\TitleTagReferenceStore;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;

/**
 * Reads and writes presets from the ui_presets table.
 *
 * The return shape is the one MediaTableService reads:
 *   getColumnPresets() returns ['presets' => [['id' => '3', 'name' => 'Default', 'is_system' => true, 'columns' => [...]], ...]]
 *   getFilterPresets() returns ['presets' => [['id' => '5', 'name' => 'Default', 'is_system' => true, 'rules' => [...], 'additional_files' => 'title'], ...]]
 *
 * IDs are the SQLite AUTOINCREMENT integers cast to strings.
 *
 * `is_hidden` says only that the Media Table's toolbar menus leave a preset out. No read
 * filters on it, because a filtered read breaks every tab, link, and workspace that names
 * the preset.
 *
 * @phpstan-import-type PresetFileArray from PresetFile
 */
class UiPresetRepository implements TitleTagReferenceStore
{
    private const string TYPE_COLUMN = 'column';
    private const string TYPE_FILTER = 'filter';
    private const string TYPE_STYLE = 'style';
    public const string TYPE_RENAME = 'rename';
    private const string TYPE_TAG_WORKSPACE = 'tag_workspace';
    public const string TYPE_TRACK_TITLE_FORMAT = 'track_title_format';

    /**
     * The types with a toolbar menu a preset can be hidden from.
     *
     * @var list<string>
     */
    public const array HIDEABLE_TYPES = [self::TYPE_COLUMN, self::TYPE_FILTER, self::TYPE_STYLE];

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase     $mainDatabase,
        private readonly LoggerInterface     $logger,
        private readonly ResultHandler       $resultHandler,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $this->logger,
            SqliteRetryPolicy::defaultWrite(),
        );
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    // -------------------------------------------------------------------------
    // Column presets
    // -------------------------------------------------------------------------
    /** @return Result<array<mixed>> */

    public function getColumnPresets(): Result
    {
        return $this->fetchPresetState(self::TYPE_COLUMN);
    }

    /** @param array<int, array<string, string>> $columns
     * @return Result<array<mixed>>
     */
    public function saveColumnPreset(string $name, array $columns, ?string $presetId = null, ?PresetSourceNote $source = null, ?string $description = null): Result
    {
        $name = VisibleText::clean($name);
        if ($name === '') {
            return Result::invalidArgumentFailure('Preset name is required.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $this->logger->debug('Normalizing columns, input: ' . Json::encodeDisplayValue(array_map(static fn($c) => is_array($c) ? ($c['key'] ?? '?') : $c, $columns)), LogChannel::COLUMN_PRESET_SAVE);

        $tooLarge = ColumnPresetCheck::tooLarge($columns);
        if ($tooLarge !== null) {
            return Result::invalidArgumentFailure($tooLarge, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        // A preset with no column cannot draw a table, so an empty list is refused, as a filter
        // with no rule is, rather than stored as the default layout over the preset it edits.
        if ($columns === []) {
            return Result::invalidArgumentFailure('A column preset needs at least one column, so add a column before you save it.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }

        // A list whose keys all normalize to nothing names no column this version knows, so it is
        // refused below rather than saved as the default layout. The fallback stays on for
        // rendering. See MediaColumnReferenceCatalog::normalizePresetColumns().
        $sanitized = MediaColumnReferenceCatalog::normalizePresetColumns($columns, fallbackToDefault: false);

        $this->logger->debug('After normalize, columns: ' . Json::encodeDisplayValue(array_column($sanitized, 'key')) . ' count=' . count($sanitized) . ' (input count=' . count($columns) . ')', LogChannel::COLUMN_PRESET_SAVE);

        if ($sanitized === []) {
            return Result::invalidArgumentFailure(
                'Preset "' . LogText::name($name) . '" has no known columns; nothing was saved.',
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return $this->upsertPreset(self::TYPE_COLUMN, $name, $sanitized, $presetId, $source, $description);
    }

    /** @return Result<array<mixed>> */
    public function duplicateColumnPreset(string $presetId): Result
    {
        return $this->duplicatePreset(self::TYPE_COLUMN, $presetId);
    }

    /** @return Result<array<mixed>> */
    public function deleteColumnPreset(string $presetId): Result
    {
        return $this->deletePreset(self::TYPE_COLUMN, $presetId);
    }

    /** @return Result<array<mixed>> */
    public function setColumnPresetHidden(string $presetId, bool $hidden): Result
    {
        return $this->setPresetHidden(self::TYPE_COLUMN, $presetId, $hidden);
    }

    // -------------------------------------------------------------------------
    // Filter presets
    // -------------------------------------------------------------------------
    /** @return Result<array<mixed>> */
    public function getFilterPresets(): Result
    {
        return $this->fetchPresetState(self::TYPE_FILTER);
    }

    /**
     * Stores a filter preset as `{rules, additional_files}`. A rule {@see FilterRuleCheck} cannot
     * apply refuses the preset, and so does a list with no rule filled in. The default Also Show
     * mode is stored by its request value, so Matching files is ''.
     *
     * @param array<int|string, mixed> $rules
     * @param FilterValueChoices|null $choices What a value can name here, or null to take every name.
     * @param string|null $description The preset's description, or null to keep the stored one.
     * @return Result<array<mixed>>
     */
    public function saveFilterPreset(
        string $name,
        array $rules,
        ?string $presetId = null,
        AdditionalFiles $additionalFiles = AdditionalFiles::MatchingFiles,
        ?FilterValueChoices $choices = null,
        ?PresetSourceNote $source = null,
        ?string $description = null,
    ): Result {
        $name = VisibleText::clean($name);
        if ($name === '') {
            return Result::invalidArgumentFailure('Filter preset name is required.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $checked = FilterRuleCheck::filter($rules, $choices);
        if ($checked->isFailure()) {
            return $checked;
        }
        if ($checked->getValue() === [] && $rules !== []) {
            return Result::invalidArgumentFailure('The filter has no rule. Choose a source and a field.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $config = [
            UiPreset::FILTER_RULES_KEY => $checked->getValue(),
            UiPreset::ADDITIONAL_FILES_KEY => $additionalFiles->value,
        ];

        return $this->upsertPreset(self::TYPE_FILTER, $name, $config, $presetId, $source, $description);
    }

    /**
     * Saves an imported filter preset, whose config must be the stored `{rules, additional_files}`
     * object. A filter with a part the app does not know is refused.
     *
     * @param array<int|string, mixed> $config
     * @param list<PresetNote> $notes The choices changed.
     * @param-out list<PresetNote> $notes
     * @return Result<array<mixed>>
     */
    private function importFilterPreset(string $name, array $config, ?string $presetId, array &$notes, ?string $description): Result
    {
        if (!is_array($config[UiPreset::FILTER_RULES_KEY] ?? null)) {
            return Result::invalidArgumentFailure('The filter preset has no rules list.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $checked = FilterRuleCheck::forImport($config);
        if ($checked->isFailure()) {
            return $checked;
        }
        ['config' => $stored, 'notes' => $notes] = $checked->getValue();

        return $this->saveFilterPreset(
            $name,
            Cast::toList($stored[UiPreset::FILTER_RULES_KEY] ?? null),
            $presetId,
            AdditionalFiles::fromRequestValue(Cast::toString($stored[UiPreset::ADDITIONAL_FILES_KEY] ?? '')),
            description: $description,
        );
    }

    /**
     * Saves an imported column preset without the columns the app does not know. A preset of the
     * file that holds no list of columns, which is also what one that cannot be read arrives as,
     * is refused, so it never replaces the preset of its name here.
     *
     * @param array<int|string, mixed> $config
     * @param list<PresetNote> $notes The columns left out.
     * @param-out list<PresetNote> $notes
     * @return Result<array<mixed>>
     */
    private function importColumnPreset(string $name, array $config, ?string $presetId, array &$notes, ?string $description): Result
    {
        if ($config === []) {
            return Result::invalidArgumentFailure('The preset has no list of columns.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $checked = ColumnPresetCheck::forImport($config);
        if ($checked->isFailure()) {
            return $checked;
        }
        ['columns' => $columns, 'notes' => $notes] = $checked->getValue();

        return $this->saveColumnPreset($name, self::rowList($columns), $presetId, description: $description);
    }

    /**
     * Saves an imported style preset without the parts the app cannot use.
     *
     * @param array<int|string, mixed> $config
     * @param list<PresetNote> $notes The parts left out.
     * @param-out list<PresetNote> $notes
     * @return Result<array<mixed>>
     */
    private function importStylePreset(string $name, array $config, ?string $presetId, array &$notes, ?string $description): Result
    {
        $checked = StylePresetCheck::forImport($config);
        if ($checked->isFailure()) {
            return $checked;
        }
        ['config' => $stored, 'notes' => $notes] = $checked->getValue();

        return $this->upsertPreset(self::TYPE_STYLE, $name, $stored, $presetId, description: $description);
    }

    /** @return Result<array<mixed>> */
    public function duplicateFilterPreset(string $presetId): Result
    {
        return $this->duplicatePreset(self::TYPE_FILTER, $presetId);
    }

    /** @return Result<array<mixed>> */
    public function deleteFilterPreset(string $presetId): Result
    {
        return $this->deletePreset(self::TYPE_FILTER, $presetId);
    }

    /** @return Result<array<mixed>> */
    public function setFilterPresetHidden(string $presetId, bool $hidden): Result
    {
        return $this->setPresetHidden(self::TYPE_FILTER, $presetId, $hidden);
    }

    // -------------------------------------------------------------------------
    // Style presets
    // -------------------------------------------------------------------------
    /** @return Result<array<mixed>> */
    public function getStylePresets(): Result
    {
        return $this->fetchPresetState(self::TYPE_STYLE);
    }

    /**
     * Stores a style preset. A part {@see StylePresetCheck} cannot use refuses it.
     *
     * @param array<int|string, mixed> $configData Raw config array with 'version' and 'styles' keys.
     * @param FilterValueChoices|null $choices What a value can name here, or null to take every name.
     * @return Result<array<mixed>>
     */
    public function saveStylePreset(string $name, array $configData, ?string $presetId = null, ?FilterValueChoices $choices = null, ?PresetSourceNote $source = null, ?string $description = null): Result
    {
        $name = VisibleText::clean($name);
        if ($name === '') {
            return Result::invalidArgumentFailure('Style preset name is required.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $checked = StylePresetCheck::forSave($configData, $choices);
        if ($checked->isFailure()) {
            return $checked;
        }

        return $this->upsertPreset(self::TYPE_STYLE, $name, $checked->getValue(), $presetId, $source, $description);
    }

    /** @return Result<array<mixed>> */
    public function duplicateStylePreset(string $presetId): Result
    {
        return $this->duplicatePreset(self::TYPE_STYLE, $presetId);
    }

    /** @return Result<array<mixed>> */
    public function deleteStylePreset(string $presetId): Result
    {
        return $this->deletePreset(self::TYPE_STYLE, $presetId);
    }

    /** @return Result<array<mixed>> */
    public function setStylePresetHidden(string $presetId, bool $hidden): Result
    {
        return $this->setPresetHidden(self::TYPE_STYLE, $presetId, $hidden);
    }

    // -------------------------------------------------------------------------
    // Copies of templates
    // -------------------------------------------------------------------------

    /**
     * The column, filter, and style presets that hold what they were saved with as a copy of a template,
     * each with its stored source.
     *
     * @return Result<list<array{id: string, type: string, name: string, source: PresetSource}>>
     */
    public function listTemplateCopies(): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT id, kind, name, source_json FROM ui_presets WHERE kind IN ('column', 'filter', 'style') AND is_system = 0 AND source_json LIKE :record ORDER BY id",
            [':record' => ['%"' . TemplateRecord::KEY . '"%', SQLITE3_TEXT]],
            'listTemplateCopies',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $copies = [];
        foreach ($rows->getValue() as $row) {
            $source = PresetSource::stored(RowCast::string($row['source_json'] ?? null));
            if ($source?->templateRecord !== null) {
                $copies[] = ['id' => RowCast::string($row['id'] ?? null), 'type' => RowCast::string($row['kind'] ?? null), 'name' => RowCast::string($row['name'] ?? null), 'source' => $source];
            }
        }

        return Result::successWithArray($copies, 'Listed the copies of templates.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Runs `$work` in one write transaction that `BEGIN IMMEDIATE` opens, so that what it reads of a copy of a
     * template is still what is stored when it writes, because a save of the same preset in another worker
     * waits for it and then reads what it wrote. A failed `$work` writes nothing.
     *
     * @template T
     * @param callable(): Result<T> $work
     * @return Result<T>
     */
    public function inOneWrite(callable $work, string $context): Result
    {
        return $this->transactions->runSavepoint($work, $context);
    }

    /**
     * {@see TemplateRecord::fingerprintOf()} of a preset as it is stored.
     *
     * @return Result<string>
     */
    public function storedFingerprint(string $presetId): Result
    {
        $state = $this->storedState($this->parseNumericId($presetId) ?? 0);
        if ($state->isFailure()) {
            return $state;
        }
        ['config' => $config, 'description' => $description, 'name' => $name] = $state->getValue();

        return Result::successWithString(TemplateRecord::fingerprintOf(Json::decodeArrayOrEmpty($config), $description, $name), 'Read the stored preset.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Notes where a preset of this install came from, such as the template a copy was saved from.
     *
     * @return Result<null>
     */
    public function noteSource(string $type, string $presetId, PresetSource $source): Result
    {
        return $this->notePresetSource($type, $presetId, $source);
    }

    /**
     * Gives a copy of a template its template's new config, description, and name through the save an
     * import takes, so the new config is checked as an imported one is. Whether it is hidden stays.
     *
     * @param array<int|string, mixed> $config
     * @return Result<array<mixed>>
     */
    public function replaceTemplateCopy(string $type, string $presetId, array $config, string $description, string $name): Result
    {
        $notes = [];

        return match ($type) {
            self::TYPE_COLUMN => $this->importColumnPreset($name, $config, $presetId, $notes, $description),
            self::TYPE_FILTER => $this->importFilterPreset($name, $config, $presetId, $notes, $description),
            self::TYPE_STYLE  => $this->importStylePreset($name, $config, $presetId, $notes, $description),
            default           => Result::invalidArgumentFailure('A ' . $type . ' preset is no copy of a template.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class)),
        };
    }

    /**
     * Whether another preset of the kind has the name, so that a copy cannot take it.
     *
     * @return Result<bool>
     */
    public function isNameTakenByAnother(string $type, string $name, string $presetId): Result
    {
        $found = $this->runner->fetchOne(
            'SELECT id FROM ui_presets WHERE kind = :type AND name = :name AND id != :id',
            [':type' => [$type, SQLITE3_TEXT], ':name' => [$name, SQLITE3_TEXT], ':id' => [$this->parseNumericId($presetId) ?? 0, SQLITE3_INTEGER]],
            'isNameTakenByAnother',
            LogCategory::forClass(self::class),
        );

        return $found->isFailure()
            ? $found
            : Result::successWithBool($found->getValue() !== null, 'Looked for the name.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    // -------------------------------------------------------------------------
    // Tag workspaces
    // -------------------------------------------------------------------------

    /** @return Result<list<UiPreset>> */
    public function getTagWorkspaces(): Result
    {
        $result = $this->runner->fetchAll(
            'SELECT * FROM ui_presets
              WHERE kind = :type
              ORDER BY name COLLATE NOCASE, id',
            [':type' => [self::TYPE_TAG_WORKSPACE, SQLITE3_TEXT]],
            'getTagWorkspaces',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $decodedRows = [];
        foreach ($result->getValue() as $row) {
            $decoded = UiPreset::fromRow($row)->log($this->resultHandler, __METHOD__);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $decodedRows[] = $decoded->getValue();
        }
        return Result::successWithArray(
            $decodedRows,
            'Tag workspaces loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param list<string> $stylePresetIds
     * @return Result<array<mixed>>
     */
    public function saveTagWorkspace(
        string $name,
        string $tagKey,
        ?string $columnPresetId,
        array $stylePresetIds,
        string $view,
        ?string $presetId = null,
    ): Result {
        $name = VisibleText::clean($name);
        $tagKey = trim($tagKey);
        if ($name === '' || $tagKey === '') {
            return Result::invalidArgumentFailure(
                'Workspace name and title tag are required.',
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        // Every view of the Media Table, under the browser's own names. `folder`
        // is the app's default first view, so omitting it would leave the view a user is
        // most likely looking at unsavable into a workspace.
        $view = array_key_exists($view, MediaControlRegistry::VIEWS) ? $view : 'flat';
        $columnPresetId = trim((string) $columnPresetId);
        $requestedStyleIds = array_map('trim', $stylePresetIds);
        // "All styles" is a sentinel {@see \App\Web\Models\MediaQueryState} understands
        // rather than an id, so the digits-only filter below would drop it and the option
        // could never be stored. It is exclusive, because everything plus two more is the
        // same set as everything, and storing both would make the row wrong on re-open.
        $stylePresetIds = in_array('__all__', $requestedStyleIds, true)
            ? ['__all__']
            : array_values(array_unique(array_filter(
                $requestedStyleIds,
                static fn(string $id): bool => ctype_digit($id) && (int) $id > 0,
            )));
        $config = [
            'version' => 1,
            'tag_key' => $tagKey,
            'filter_rules' => [[
                'source' => 'title',
                'field' => 'title_tags',
                'operator' => 'has_any',
                'values' => [$tagKey],
                'connector' => 'and',
                'enabled' => true,
            ]],
            'column_preset_id' => ctype_digit($columnPresetId) && (int) $columnPresetId > 0
                ? $columnPresetId
                : '',
            'style_preset_ids' => $stylePresetIds,
            'view' => $view,
        ];

        return $this->upsertPreset(self::TYPE_TAG_WORKSPACE, $name, $config, $presetId);
    }

    /** @return Result<array<mixed>> */
    public function deleteTagWorkspace(string $presetId): Result
    {
        $numericId = $this->parseNumericId($presetId);
        if ($numericId === null) {
            return Result::invalidArgumentFailure(
                'Invalid tag workspace id: ' . $presetId,
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $stmt = $this->db->prepare(
            'DELETE FROM ui_presets
              WHERE id = :id AND kind = :type AND is_system = 0',
        );
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare tag workspace DELETE.')->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':id', $numericId, SQLITE3_INTEGER);
        $stmt->bindValue(':type', self::TYPE_TAG_WORKSPACE, SQLITE3_TEXT);
        $exec = $this->runner->executeWrite($stmt, 'UiPresetRepository deleteTagWorkspace');
        if ($exec === false) {
            return Result::databaseFailure('Failed to delete tag workspace id=' . $presetId)->withCategory(LogCategory::forClass(self::class));
        }
        if ($this->db->changes() === 0) {
            return Result::invalidArgumentFailure(
                'Unknown tag workspace id: ' . $presetId,
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $workspaces = $this->getTagWorkspaces();
        if ($workspaces->isFailure()) {
            return $workspaces;
        }

        return Result::successWithArray(
            ['presets' => $workspaces->getValue()],
            'Tag workspace deleted.',
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<int> Number of saved presets and workspaces that reference the tag. */
    public function countTitleTagReferences(string $tagKey): Result
    {
        $counts = $this->titleTagReferenceCounts();
        if ($counts->isFailure()) {
            return $counts;
        }

        return Result::successWithInt(
            $counts->getValue()[$tagKey] ?? 0,
            'Counted saved title-tag references.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The saved filters and styles whose conditions match on the tag key, which a tag delete
     * would widen. A workspace names its tag without matching on it, so it is not listed.
     *
     * @return Result<list<array{kind: 'filter'|'style', name: string}>>
     */
    public function presetsMatchingTitleTag(string $tagKey): Result
    {
        $presets = $this->titleTagReferencePresets();
        if ($presets->isFailure()) {
            return $presets;
        }

        $matching = [];
        foreach ($presets->getValue() as $preset) {
            if ($preset->type === self::TYPE_TAG_WORKSPACE) {
                continue;
            }
            if (in_array($tagKey, self::titleTagKeysInConfig($preset->config), true)) {
                $matching[] = [
                    'kind' => $preset->type === self::TYPE_STYLE ? 'style' : 'filter',
                    'name' => $preset->name,
                ];
            }
        }

        return Result::successWithArray($matching, 'Listed presets matching the title tag.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<int> Workspaces deleted, which is the tag's own one or none. */
    public function deleteTitleTagWorkspaces(string $tagKey): Result
    {
        return $this->runner->execute(
            "DELETE FROM ui_presets
              WHERE kind = :type AND is_system = 0 AND json_extract(config_json, '$.tag_key') = :tag_key",
            [
                ':type' => [self::TYPE_TAG_WORKSPACE, SQLITE3_TEXT],
                ':tag_key' => [$tagKey, SQLITE3_TEXT],
            ],
            'deleteTitleTagWorkspaces',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<array<string, int>> Stable tag key to referencing preset count. */
    private function titleTagReferenceCounts(): Result
    {
        $presets = $this->titleTagReferencePresets();
        if ($presets->isFailure()) {
            return $presets;
        }

        $counts = [];
        foreach ($presets->getValue() as $preset) {
            foreach (self::titleTagKeysInConfig($preset->config) as $tagKey) {
                $counts[$tagKey] = ($counts[$tagKey] ?? 0) + 1;
            }
        }

        return Result::successWithArray(
            $counts,
            'Counted saved title-tag references by key.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<int> Number of saved presets and workspaces rewritten. */
    public function replaceTitleTagReferences(string $sourceTagKey, string $targetTagKey): Result
    {
        $presets = $this->titleTagReferencePresets();
        if ($presets->isFailure()) {
            return $presets;
        }

        $changed = 0;
        foreach ($presets->getValue() as $preset) {
            $config = self::replaceTitleTagInConfig($preset->config, $sourceTagKey, $targetTagKey);
            if ($config === $preset->config) {
                continue;
            }

            $configJson = Json::encodeValue(
                $config,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
            if ($configJson === null) {
                return Result::invalidJsonFailure('Could not encode UI preset configuration for storage.');
            }
            $updated = $this->runner->execute(
                'UPDATE ui_presets
                    SET config_json = :config_json, updated_at = CURRENT_TIMESTAMP
                  WHERE id = :id',
                [
                    ':config_json' => [$configJson, SQLITE3_TEXT],
                    ':id' => [$preset->id, SQLITE3_INTEGER],
                ],
                'replaceTitleTagReferences',
                LogCategory::forClass(self::class),
            );
            if ($updated->isFailure()) {
                return $updated;
            }
            $changed++;
        }

        return Result::successWithInt(
            $changed,
            'Rewrote saved title-tag references.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    // -------------------------------------------------------------------------
    // Rename presets (bulk-rename dialog)
    // -------------------------------------------------------------------------
    /** @return Result<array<mixed>> */
    public function getRenamePresets(): Result
    {
        return $this->fetchPresetState(self::TYPE_RENAME);
    }

    /**
     * One rename preset by id.
     *
     * @return Result<UiPreset>
     */
    public function getRenamePresetById(int $id): Result
    {
        if ($id <= 0) {
            return Result::invalidArgumentFailure('Invalid rename preset ID.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $fetchResult = $this->runner->fetchOne(
            'SELECT * FROM ui_presets WHERE id = :id AND kind = :type',
            [
                ':id' => [$id, SQLITE3_INTEGER],
                ':type' => [self::TYPE_RENAME, SQLITE3_TEXT],
            ],
            'getRenamePresetById',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if (!is_array($row) || $row === []) {
            return Result::invalidArgumentFailure('Unknown rename preset.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $decoded = UiPreset::fromRow($row)->log($this->resultHandler, __METHOD__);
        if ($decoded->isFailure()) {
            return $decoded;
        }
        return Result::successWithObject(
            $decoded->getValue(),
            'Loaded rename preset.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Save (INSERT when $presetId is null, UPDATE otherwise) a rename preset.
     * The rules are allowlisted and clamped as a request body is, and stored as
     * `{version: 1, mode, rules, template?}`, so loading one back into the modal is a
     * key-to-control copy. Mode is required. Template mode also stores the template
     * string.
     *
     * @param array<int|string, mixed> $rules Form-keyed rule values (snake_case).
     * @param string|null $description The preset's description, or null to keep the stored one.
     * @return Result<array<mixed>>
     */
    public function saveRenamePreset(
        string $name,
        array $rules,
        ?string $presetId = null,
        string $mode = 'current_name',
        string $template = '',
        ?string $description = null,
    ): Result {
        $name = VisibleText::clean($name);
        if ($name === '') {
            return Result::invalidArgumentFailure('Rename preset name is required.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $mode = trim($mode);
        if ($mode !== 'current_name' && $mode !== 'template') {
            return Result::invalidArgumentFailure(
                'Rename preset mode must be current_name or template.',
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }
        if ($mode === 'template' && trim($template) === '') {
            return Result::invalidArgumentFailure(
                'A template preset needs a template string.',
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $config = [
            'version' => 1,
            'mode'    => $mode,
            'rules'   => $this->normalizeRenameRules($rules),
        ];
        if ($mode === 'template') {
            $config['template'] = $template;
        }
        return $this->upsertPreset(self::TYPE_RENAME, $name, $config, $presetId, description: $description);
    }

    /**
     * Saves an imported rename preset with its rules and template.
     *
     * @param array<int|string, mixed> $config
     * @return Result<array<mixed>>
     */
    private function importRenamePreset(string $name, array $config, ?string $presetId, ?string $description): Result
    {
        return $this->saveRenamePreset(
            $name,
            Cast::toStringKeyedArray(is_array($config['rules'] ?? null) ? $config['rules'] : [], castIntegerKeys: true),
            $presetId,
            Cast::toString($config['mode'] ?? 'current_name'),
            Cast::toString($config['template'] ?? ''),
            $description,
        );
    }

    /** @return Result<array<mixed>> */
    public function deleteRenamePreset(string $presetId): Result
    {
        return $this->deletePreset(self::TYPE_RENAME, $presetId);
    }

    // -------------------------------------------------------------------------
    // Track title formats (Edit Tracks title-format feature)
    // -------------------------------------------------------------------------
    // Dedicated methods rather than the shared fetch/upsert path: this type has
    // NO system presets, so fetchPresetState()'s seed-and-retry would fail on an
    // empty list, and there is no "at least one must remain" rule to enforce.

    /**
     * Every saved title format, alphabetical by name, as {id, name, template}.
     * An empty list is a success (unlike the seeded preset types).
     *
     * @return Result<list<array{id:string,name:string,template:string}>>
     */
    public function getTrackTitleFormats(): Result
    {
        $fetch = $this->runner->fetchAll(
            'SELECT id, name, config_json FROM ui_presets
              WHERE kind = :type
              ORDER BY name COLLATE NOCASE ASC',
            [':type' => [self::TYPE_TRACK_TITLE_FORMAT, SQLITE3_TEXT]],
            'getTrackTitleFormats',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }
        $out = [];
        foreach ($fetch->getValue() as $row) {
            $config = Json::decodeValue(Cast::toString($row['config_json'] ?? ''), $jsonError);
            if ($jsonError !== null || !is_array($config)) {
                $this->logger->warning(StoredJsonProblem::row('ui_presets', 'config_json', RowCast::int($row['id'] ?? null), $jsonError ?? 'Expected an array or object.', 'no template'), LogCategory::forClass(self::class));
            }
            $template = is_array($config) ? Cast::toString($config['template'] ?? '') : '';
            if ($template === '') {
                continue;
            }
            $out[] = [
                'id'       => (string) RowCast::int($row['id'] ?? 0),
                'name'     => Cast::toString($row['name'] ?? ''),
                'template' => $template,
            ];
        }
        /** @var Result<list<array{id:string,name:string,template:string}>> $result */
        $result = Result::successWithArray($out, 'Loaded ' . CountFormatter::withNoun(count($out), 'title format', 'title formats') . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * INSERT (new) or UPDATE (existing) a saved title format. Returns the fresh
     * list plus the saved id.
     *
     * @return Result<array{saved_preset_id:string, formats: list<array{id:string,name:string,template:string}>}>
     */
    public function saveTrackTitleFormat(string $name, string $template, ?string $presetId = null): Result
    {
        $name = VisibleText::clean($name);
        if ($name === '') {
            return Result::invalidArgumentFailure('Title format name is required.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $template = trim($template);
        if ($template === '') {
            return Result::invalidArgumentFailure('Title format template is required.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $configJson = Json::encodeValue(['version' => 1, 'template' => $template], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($configJson === null) {
            return Result::invalidJsonFailure('Could not encode UI preset configuration for storage.');
        }
        $tooLarge = PresetLimits::tooLarge($name, $configJson);
        if ($tooLarge !== null) {
            return Result::invalidArgumentFailure($tooLarge, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $numericId = $this->parseNumericId($presetId);

        if ($numericId !== null) {
            $stmt = $this->db->prepare(
                'UPDATE ui_presets SET name=:name, config_json=:config_json, updated_at=CURRENT_TIMESTAMP
                  WHERE id=:id AND kind=:type',
            );
            if ($stmt === false) {
                return Result::databaseFailure('Failed to prepare title-format UPDATE: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
            $stmt->bindValue(':name', $name, SQLITE3_TEXT);
            $stmt->bindValue(':config_json', $configJson, SQLITE3_TEXT);
            $stmt->bindValue(':id', $numericId, SQLITE3_INTEGER);
            $stmt->bindValue(':type', self::TYPE_TRACK_TITLE_FORMAT, SQLITE3_TEXT);
            if ($this->runner->executeWrite($stmt, 'UiPresetRepository saveTrackTitleFormat UPDATE') === false) {
                return Result::databaseFailure('Failed to UPDATE title format id=' . $numericId)->withCategory(LogCategory::forClass(self::class));
            }
            if ($this->db->changes() === 0) {
                return Result::invalidArgumentFailure('Cannot save: no such title format (id=' . $numericId . ').', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            $savedId = (string) $numericId;
        } else {
            $stmt = $this->db->prepare(
                'INSERT INTO ui_presets (kind, name, is_system, is_hidden, config_json, created_at, updated_at)
                 VALUES (:type, :name, 0, 0, :config_json, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
            );
            if ($stmt === false) {
                return Result::databaseFailure('Failed to prepare title-format INSERT: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
            $stmt->bindValue(':type', self::TYPE_TRACK_TITLE_FORMAT, SQLITE3_TEXT);
            $stmt->bindValue(':name', $name, SQLITE3_TEXT);
            $stmt->bindValue(':config_json', $configJson, SQLITE3_TEXT);
            if ($this->runner->executeWrite($stmt, 'UiPresetRepository saveTrackTitleFormat INSERT') === false) {
                return Result::databaseFailure('Failed to INSERT title format: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
            $savedId = (string) $this->db->lastInsertRowID();
        }

        $list = $this->getTrackTitleFormats();
        if ($list->isFailure()) {
            return $list;
        }
        /** @var Result<array{saved_preset_id:string, formats: list<array{id:string,name:string,template:string}>}> $result */
        $result = Result::successWithArray(
            ['saved_preset_id' => $savedId, 'formats' => $list->getValue()],
            'Title format saved.',
        )->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Delete a saved title format. Returns the fresh list.
     *
     * @return Result<array{formats: list<array{id:string,name:string,template:string}>}>
     */
    public function deleteTrackTitleFormat(string $presetId): Result
    {
        $numericId = $this->parseNumericId($presetId);
        if ($numericId === null) {
            return Result::invalidArgumentFailure('Invalid title format id: ' . $presetId, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $stmt = $this->db->prepare('DELETE FROM ui_presets WHERE id=:id AND kind=:type');
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare title-format DELETE.')->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':id', $numericId, SQLITE3_INTEGER);
        $stmt->bindValue(':type', self::TYPE_TRACK_TITLE_FORMAT, SQLITE3_TEXT);
        if ($this->runner->executeWrite($stmt, 'UiPresetRepository deleteTrackTitleFormat') === false) {
            return Result::databaseFailure('Failed to DELETE title format id=' . $numericId)->withCategory(LogCategory::forClass(self::class));
        }
        $list = $this->getTrackTitleFormats();
        if ($list->isFailure()) {
            return $list;
        }
        /** @var Result<array{formats: list<array{id:string,name:string,template:string}>}> $result */
        $result = Result::successWithArray(['formats' => $list->getValue()], 'Title format deleted.')->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    // -------------------------------------------------------------------------
    // Portable export / import (settings bundle)
    // -------------------------------------------------------------------------

    /**
     * The preset types that travel in a settings bundle.
     *
     * `tag_workspace` is absent. Its config stores `column_preset_id` and
     * `style_preset_ids` as this installation's `ui_presets` row ids, and on another
     * installation those ids resolve to different presets, so a wrong workspace is worse
     * than no workspace. It can join the list once those references are keyed by name.
     *
     * @var list<string>
     */
    public const array PORTABLE_TYPES = [
        self::TYPE_COLUMN,
        self::TYPE_FILTER,
        self::TYPE_STYLE,
        self::TYPE_RENAME,
        self::TYPE_TRACK_TITLE_FORMAT,
    ];

    /**
     * Every user-authored preset of a portable type, hidden ones included.
     *
     * System presets are excluded, because the receiving installation seeds them from
     * code. Importing them would duplicate a row that exists or overwrite that
     * installation's own definition of a built-in.
     *
     * @return Result<list<UiPreset>>
     */
    public function exportUserPresets(): Result
    {
        $placeholders = [];
        $bindings = [];
        foreach (self::PORTABLE_TYPES as $index => $type) {
            $placeholder = ':type' . $index;
            $placeholders[] = $placeholder;
            $bindings[$placeholder] = [$type, SQLITE3_TEXT];
        }

        $fetchResult = $this->runner->fetchAll(
            'SELECT * FROM ui_presets
              WHERE is_system = 0
                AND kind IN (' . implode(', ', $placeholders) . ')
              ORDER BY kind ASC, name COLLATE NOCASE ASC',
            $bindings,
            'exportUserPresets',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $presets = [];
        foreach ($fetchResult->getValue() as $row) {
            $decoded = UiPreset::fromRow($row)->log($this->resultHandler, __METHOD__);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $presets[] = $decoded->getValue();
        }

        /** @var Result<list<UiPreset>> $result */
        $result = Result::successWithArray(
            $presets,
            'Exported ' . CountFormatter::withNoun(count($presets), 'user preset', 'user presets') . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Every preset as `{id, type, name}`, system and hidden ones included.
     *
     * The settings bundle reads it to carry a preset selection by name. The settings
     * {@see PresetSelectionSettings} lists store `ui_presets` AUTOINCREMENT ids, and on
     * another installation id 1 is a different preset, which is why `tag_workspace` presets
     * do not travel at all. System presets are included,
     * because a selection can point at a built-in, whose name is stable across
     * installations. A hidden preset can be the remembered one too.
     *
     * @return Result<list<array{id:int, type:string, name:string}>>
     */
    public function listPresetIdentities(): Result
    {
        $fetchResult = $this->runner->fetchAll(
            'SELECT id, kind, name FROM ui_presets ORDER BY kind ASC, id ASC',
            [],
            'listPresetIdentities',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $out = [];
        foreach ($fetchResult->getValue() as $row) {
            $out[] = [
                'id'   => RowCast::int($row['id'] ?? 0),
                'type' => Cast::toString($row['kind'] ?? ''),
                'name' => Cast::toString($row['name'] ?? ''),
            ];
        }

        /** @var Result<list<array{id:int, type:string, name:string}>> $result */
        $result = Result::successWithArray(
            $out,
            'Loaded ' . count($out) . ' preset identity/identities.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Upsert presets from a bundle, keyed on (type, name).
     *
     * A file can hold several presets of one name, because Duplicate names a second copy as it
     * named the first. Each row goes to a preset of its own, the next one of its name that this
     * import has not written yet, or a new one, so no row of a file overwrites another.
     *
     * Each type goes back in through its own `save*Preset()` method rather than as raw
     * JSON, so an imported preset passes the normalization and validation an interactively
     * saved one does, and a hand-edited bundle cannot plant a config shape the rest of the
     * app cannot read.
     *
     * A row that fails validation is skipped, logged, and named in `$skipped`, because one
     * malformed preset must not cost the user the other forty. A part of a style preset the app
     * cannot use is left out and named there too.
     *
     * A row's `hidden` decides whether the imported preset is hidden. A row without it, such
     * as one from an older bundle, leaves a preset it overwrites as it was. A row's `source` is noted
     * as what a file says, and a row without one takes the note of the preset it overwrites away.
     *
     * A preset here that a row of the file replaced is named in `$replaced`, such as
     * `Column preset "Mine"`, so the report can say which presets the import wrote over.
     *
     * @param array<int|string, mixed> $rows
     * @param list<string> $skipped
     * @param array<string, list<string>> $refused the names that were left out, by type
     * @param list<string> $replaced each preset here that a preset of the file replaced
     * @param-out list<string> $skipped
     * @param-out array<string, list<string>> $refused
     * @param-out list<string> $replaced
     * @return Result<int> the number of presets written
     */
    public function importUserPresets(array $rows, array &$skipped = [], array &$refused = [], array &$replaced = []): Result
    {
        $imported = 0;
        /** @var array<string, list<int>> $written the presets this import wrote, by type */
        $written = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                $skipped[] = 'A preset was left out. It could not be read.';
                continue;
            }

            $type = trim(Cast::toString($row['type'] ?? ''));
            $givenName = Cast::toString($row['name'] ?? '');
            $name = VisibleText::clean($givenName);
            if (!in_array($type, self::PORTABLE_TYPES, true)) {
                $skipped[] = 'Preset ' . PresetNote::quote($givenName) . ' was left out. This version has no presets of its kind.';
                continue;
            }
            if ($name === '') {
                $skipped[] = 'A preset was left out. It has no name.';
                continue;
            }

            /** @var array<int|string, mixed> $config */
            $config = is_array($row['config'] ?? null) ? $row['config'] : [];

            $existingIdResult = $this->findUserPresetIdByName($type, $name, $written[$type] ?? []);
            if ($existingIdResult->isFailure()) {
                return $existingIdResult;
            }
            $existingId = $existingIdResult->getValue();
            $presetId = $existingId > 0 ? (string) $existingId : null;
            $before = $existingId > 0 ? $this->storedState($existingId) : Result::successWithArray(['config' => '[]', 'description' => '', 'name' => ''], '', LogLevel::Debug);
            if ($before->isFailure()) {
                return $before;
            }

            $notes = [];
            $descriptionNotes = [];
            $description = self::importedDescription($row, $descriptionNotes);
            $saved = match ($type) {
                self::TYPE_COLUMN => $this->importColumnPreset($name, $config, $presetId, $notes, $description),
                self::TYPE_FILTER => $this->importFilterPreset($name, $config, $presetId, $notes, $description),
                self::TYPE_STYLE => $this->importStylePreset($name, $config, $presetId, $notes, $description),
                self::TYPE_RENAME => $this->importRenamePreset($name, $config, $presetId, $description),
                // No `default` arm: the guard above narrows $type to PORTABLE_TYPES, so this
                // match is total. Adding a type there without a save path here then fails
                // static analysis rather than throwing an UnhandledMatchError at runtime.
                self::TYPE_TRACK_TITLE_FORMAT => $this->saveTrackTitleFormat(
                    $name,
                    Cast::toString($config['template'] ?? ''),
                    $presetId,
                ),
            };

            if ($saved->isFailure()) {
                $this->logger->warning(
                    'Import skipped ' . $type . ' preset "' . LogText::name($name) . '": ' . $saved->getMessage(),
                    LogCategory::forClass(self::class),
                );
                $skipped[] = self::importLabel($type, $name) . ' was left out. ' . ReaderMessage::of($saved);
                $refused[$type][] = $name;
                continue;
            }
            $imported++;
            if ($presetId !== null) {
                // A copy of the preset here, as a person's own export holds, changes nothing, so it is
                // not named. A new description is a change a person sees in every preset menu.
                $after = $this->storedState($existingId);
                if ($after->isFailure()) {
                    return $after;
                }
                $was = $before->getValue();
                $now = $after->getValue();
                if (!JsonEquality::same(self::asImported($type, Json::decodeArrayOrEmpty($was['config'])), Json::decodeArrayOrEmpty($now['config']))
                    || $was['description'] !== $now['description']) {
                    $replaced[] = self::importLabel($type, $name);
                }
            }
            $notes = [...$notes, ...$descriptionNotes];
            if (VisibleText::hidesCharacters($givenName)) {
                $notes = [new PresetNote('Its name has characters that do not show.', 'They were removed.'), ...$notes];
            }
            if ($notes !== []) {
                $changes = implode(' ', PresetNote::sentences($notes));
                $this->logger->warning('Import changed ' . $type . ' preset "' . LogText::name($name) . '": ' . $changes, LogCategory::forClass(self::class));
                $skipped[] = self::importLabel($type, $name) . ' was changed. ' . $changes;
            }

            $savedId = Cast::toString($saved->getValue()['saved_preset_id'] ?? '');
            $written[$type][] = Cast::toInt($savedId);
            if ($presetId === null) {
                $adopted = $this->adoptUid($savedId, Cast::toString($row['uid'] ?? ''));
                if ($adopted->isFailure()) {
                    return $adopted;
                }
            }
            if (in_array($type, self::HIDEABLE_TYPES, true)) {
                $noted = $this->notePresetSource($type, $savedId, PresetSource::claimed($row[PresetSource::KEY] ?? null));
                if ($noted->isFailure()) {
                    return $noted;
                }
            }
            if (array_key_exists('hidden', $row) && in_array($type, self::HIDEABLE_TYPES, true)) {
                $hidden = $this->setPresetHidden($type, $savedId, Cast::toBool($row['hidden']));
                if ($hidden->isFailure()) {
                    return $hidden;
                }
            }
        }

        return Result::successWithInt(
            $imported,
            'Imported ' . CountFormatter::withNoun($imported, 'user preset', 'user presets') . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Gives a preset an import just made the uid the file carries, while no preset here holds it,
     * so a script that names the preset by uid reaches it on this installation too.
     *
     * @return Result<null>
     */
    private function adoptUid(string $presetId, string $uid): Result
    {
        if (preg_match('/^[0-9a-f]{32}$/D', $uid) !== 1) {
            return Result::success('The file carries no uid.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $stmt = $this->db->prepare('UPDATE ui_presets SET uid = :uid WHERE id = :id AND NOT EXISTS (SELECT 1 FROM ui_presets other WHERE other.uid = :uid)');
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare preset uid UPDATE: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':uid', $uid, SQLITE3_TEXT);
        $stmt->bindValue(':id', $this->parseNumericId($presetId) ?? 0, SQLITE3_INTEGER);
        if ($this->runner->executeWrite($stmt, 'UiPresetRepository adoptUid UPDATE') === false) {
            return Result::databaseFailure('Failed to UPDATE the uid of preset id=' . $presetId)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Preset uid kept from the file.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Notes where an imported preset came from, or that it came from nowhere else.
     *
     * @return Result<null>
     */
    private function notePresetSource(string $type, string $presetId, ?PresetSource $source): Result
    {
        $stmt = $this->db->prepare('UPDATE ui_presets SET source_json = :source_json WHERE id = :id AND kind = :type');
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare preset source UPDATE: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':source_json', $source?->json() ?? '', SQLITE3_TEXT);
        $stmt->bindValue(':id', $this->parseNumericId($presetId) ?? 0, SQLITE3_INTEGER);
        $stmt->bindValue(':type', $type, SQLITE3_TEXT);
        if ($this->runner->executeWrite($stmt, 'UiPresetRepository notePresetSource UPDATE') === false) {
            return Result::databaseFailure('Failed to UPDATE the source of preset id=' . $presetId)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Preset source noted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The description a row of a settings file gives its preset, or null for a row from before
     * presets had one, which leaves the description of a preset it overwrites as it was. One past
     * the limit is cut to it and noted, because one long text must not cost the preset.
     *
     * @param array<array-key, mixed> $row
     * @param list<PresetNote> $notes
     * @param-out list<PresetNote> $notes
     */
    private static function importedDescription(array $row, array &$notes): ?string
    {
        if (!array_key_exists('description', $row)) {
            return null;
        }
        $description = VisibleText::clean(Cast::toString($row['description']));
        if (PresetLimits::descriptionTooLong($description) === null) {
            return $description;
        }
        $notes[] = new PresetNote(
            'Its description was longer than ' . PresetLimits::DESCRIPTION_LENGTH . ' characters.',
            'It was cut to ' . PresetLimits::DESCRIPTION_LENGTH . '.',
        );

        return PresetLimits::fitDescription($description);
    }

    /** How an import report names a preset, such as `Style preset "Flags"`. */
    private static function importLabel(string $type, string $name): string
    {
        return ucfirst(str_replace('_', ' ', $type)) . ' preset "' . $name . '"';
    }

    /**
     * A stored preset's settings as an import of them would store them. A style preset saved
     * before a field had a default gains it on import, which changes nothing a person sees.
     *
     * @param array<int|string, mixed> $config
     * @return array<int|string, mixed>
     */
    private static function asImported(string $type, array $config): array
    {
        if ($type !== self::TYPE_STYLE) {
            return $config;
        }
        $checked = StylePresetCheck::forImport($config);

        return $checked->isSuccess() ? $checked->getValue()['config'] : $config;
    }

    /**
     * A stored preset's config as JSON, its description, and its name, which an import compares before
     * and after it writes the preset, to tell whether it changed anything a person sees.
     *
     * @return Result<array{config: string, description: string, name: string}>
     */
    private function storedState(int $id): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT config_json, description, name FROM ui_presets WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'storedState',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithArray(
            [
                'config' => is_array($found) ? RowCast::string($found['config_json'] ?? null) : '[]',
                'description' => is_array($found) ? RowCast::string($found['description'] ?? null) : '',
                'name' => is_array($found) ? RowCast::string($found['name'] ?? null) : '',
            ],
            'Read the stored preset.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The id of the oldest non-system preset of this type and name that is not among `$written`,
     * or 0 when there is none. Scoped to `is_system = 0` so an import can never retarget a
     * built-in.
     *
     * @param list<int> $written The presets the running import has written, which it writes once.
     * @return Result<int>
     */
    private function findUserPresetIdByName(string $type, string $name, array $written = []): Result
    {
        $fetchResult = $this->runner->fetchAll(
            'SELECT id FROM ui_presets WHERE kind = :type AND name = :name COLLATE NOCASE AND is_system = 0 ORDER BY id ASC',
            [':type' => [$type, SQLITE3_TEXT], ':name' => [$name, SQLITE3_TEXT]],
            'findUserPresetIdByName',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $ids = array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $fetchResult->getValue());

        return Result::successWithInt(
            array_find($ids, static fn(int $id): bool => !in_array($id, $written, true)) ?? 0,
            'Looked up preset by name.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A bundle's JSON arrives with `int|string` keys; the column saver wants a plain list
     * of row arrays.
     *
     * @param array<int|string, mixed> $config
     * @return array<int, array<string, string>>
     */
    private static function rowList(array $config): array
    {
        $rows = [];
        foreach (array_values($config) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $row = [];
            foreach ($entry as $key => $value) {
                if (is_scalar($value) || $value === null) {
                    $row[Cast::toString($key)] = Cast::toString($value);
                }
            }
            $rows[] = $row;
        }

        return $rows;
    }

    // -------------------------------------------------------------------------
    // Seed (called from WebRuntimeBootstrapper after migration)
    // -------------------------------------------------------------------------

    /**
     * The built-in presets a type ships with, or `[]` for a type whose built-in is a
     * sentinel rather than a row, which covers column, filter, and style. See
     * {@see UiPresetDefaults}.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function systemPresetsFor(string $type): array
    {
        return match ($type) {
            self::TYPE_RENAME => UiPresetDefaults::systemRenamePresets(),
            default           => [],
        };
    }

    /**
     * Inserts the built-in system presets for a type that has any. It is idempotent, so it
     * is safe to call on every boot and from several processes at once.
     *
     * Each INSERT carries its own existence check. Reading a COUNT first and returning
     * early when it is non-zero races under FrankenPHP worker mode, where the app boots
     * several worker processes against one database. On a fresh install every worker's
     * COUNT returns 0 before any of them has inserted, each seeds a full set, and the
     * brand-new install shows two or three identical built-in presets.
     *
     * `INSERT … SELECT … WHERE NOT EXISTS` moves the check inside the statement, where
     * SQLite's write serialization makes it atomic, and the loser of the race writes
     * nothing.
     */
    public function seedSystemPresetsIfMissing(string $type): void
    {
        $defaults = self::systemPresetsFor($type);
        if ($defaults === []) {
            $this->logger->debug('type=' . $type . ' has no built-in presets to seed.', LogCategory::forClass(self::class));
            return;
        }

        $seeded = 0;
        foreach ($defaults as $def) {
            /** @var array{name: string} $def */
            $name = (string) ($def['name'] ?? 'Default');
            $configJson = Json::encodeValue((array) ($def['config_json'] ?? []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($configJson === null) {
                Result::invalidJsonFailure('Could not encode built-in UI preset configuration for storage.')->log($this->resultHandler, __METHOD__);
                continue;
            }
            $stmt = $this->db->prepare(
                "INSERT INTO ui_presets (kind, name, is_system, is_hidden, config_json, created_at, updated_at)
                 SELECT :type, :name, 1, 0, :config_json, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
                  WHERE NOT EXISTS (
                        SELECT 1 FROM ui_presets WHERE kind = :type AND name = :name AND is_system = 1
                  )",
            );
            if ($stmt === false) {
                $this->logger->error('Failed to prepare seed statement for type=' . $type, LogCategory::forClass(self::class));
                continue;
            }
            $stmt->bindValue(':type', $type, SQLITE3_TEXT);
            $stmt->bindValue(':name', $name, SQLITE3_TEXT);
            $stmt->bindValue(':config_json', $configJson, SQLITE3_TEXT);
            if ($this->runner->executeWrite($stmt, 'UiPresetRepository seedSystemPresetsIfMissing') !== false) {
                $seeded += $this->db->changes();
            }
        }

        if ($seeded > 0) {
            $this->logger->debug('Seeded ' . CountFormatter::withNoun($seeded, 'system preset', 'system presets') . ' for type=' . $type, LogCategory::forClass(self::class));
            return;
        }

        $this->logger->debug('System presets for type=' . $type . ' already exist; nothing seeded.', LogCategory::forClass(self::class));
    }

    // -------------------------------------------------------------------------
    // Private shared logic
    // -------------------------------------------------------------------------

    /**
     * Loads every preset of the given type, hidden ones included, as the canonical state array.
     *
     * An empty list is a legitimate state rather than a failure. Column, filter, and style
     * presets are the user's own, because their built-in is the `__none__` sentinel rather
     * than a row, so an install can have none and the browser renders the built-in layout,
     * "Show All", or "None". Only a type that ships built-ins, meaning rename, self-seeds
     * here, as a safety net for an installation that reached this code before worker boot
     * ran.
     *
     * @param bool $afterSeed Set on the retry that follows self-seeding, so a type whose
     *                        seeding inserts nothing returns empty instead of recursing
     *                        forever.
     * @return Result<array<mixed>>
     */
    private function fetchPresetState(string $type, bool $afterSeed = false): Result
    {
        $fetchResult = $this->runner->fetchAll(
            "SELECT * FROM ui_presets
              WHERE kind = :type
              ORDER BY is_system DESC, id ASC",
            [':type' => [$type, SQLITE3_TEXT]],
            'fetchPresetState',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $presets = [];

        foreach ($fetchResult->getValue() as $row) {
            $decoded = UiPreset::fromRow($row)->log($this->resultHandler, __METHOD__);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $preset = $decoded->getValue();

            $presets[] = $preset;
        }

        if ($presets === [] && !$afterSeed && self::systemPresetsFor($type) !== []) {
            // A type that ships built-ins is never empty, so seed now and retry once.
            $this->seedSystemPresetsIfMissing($type);
            return $this->fetchPresetState($type, true);
        }

        /** @var array{presets: list<UiPreset>} $state */
        $state = ['presets' => $presets];
        /** @var Result<array{presets: list<UiPreset>}> $result */
        $result = Result::successWithArray(
            $state,
            'Loaded ' . CountFormatter::withNoun(count($presets), $type . ' preset', $type . ' presets') . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * INSERT (new preset) or UPDATE (existing preset) a ui_presets row.
     *
     * @param array<int|string, mixed> $configData
     * @param PresetSourceNote|null $source Where the preset came from, for one that has no source yet. A stored one says from then on that it was changed.
     * @param string|null $description What its menus show under its name, or null to keep the stored one, which a new preset has none of.
     * @return Result<array<mixed>>
     */
    private function upsertPreset(string $type, string $name, array $configData, ?string $presetId, ?PresetSourceNote $source = null, ?string $description = null): Result
    {
        $description = $description === null ? null : VisibleText::clean($description);
        $tooLong = $description === null ? null : PresetLimits::descriptionTooLong($description);
        if ($tooLong !== null) {
            return Result::invalidArgumentFailure($tooLong, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $configJson = Json::encodeValue($configData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($configJson === null) {
            return Result::invalidJsonFailure('Could not encode UI preset configuration for storage.');
        }
        $tooLarge = PresetLimits::tooLarge($name, $configJson);
        if ($tooLarge !== null) {
            return Result::invalidArgumentFailure($tooLarge, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $numericId = $this->parseNumericId($presetId);

        if ($numericId !== null) {
            $rowResult = $this->runner->fetchOne(
                'SELECT is_system, config_json, source_json, name, description FROM ui_presets WHERE id = :id AND kind = :type',
                [':id' => [$numericId, SQLITE3_INTEGER], ':type' => [$type, SQLITE3_TEXT]],
                'upsertPreset lookup',
                LogCategory::forClass(self::class),
            );
            if ($rowResult->isFailure()) {
                return $rowResult;
            }
            $row = $rowResult->getValue();
            if ($row !== null && RowCast::int($row['is_system'] ?? 0) === 1 && self::systemPresetsFor($type) !== []) {
                return Result::invalidArgumentFailure('Cannot save a built-in system preset.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            $kept = $source !== null && $source->replaces ? $source->of($configData) : self::sourceAfterSave($row, $name, $description, $configData) ?? $source?->of($configData);

            $stmt = $this->db->prepare(
                "UPDATE ui_presets
                    SET name=:name, config_json=:config_json, updated_at=CURRENT_TIMESTAMP, source_json=:source_json,
                        description=COALESCE(:description, description)
                  WHERE id=:id AND kind=:type",
            );
            if ($stmt === false) {
                return Result::databaseFailure('Failed to prepare UPDATE: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
            $stmt->bindValue(':name', $name, SQLITE3_TEXT);
            $stmt->bindValue(':config_json', $configJson, SQLITE3_TEXT);
            $stmt->bindValue(':source_json', $kept?->json() ?? '', SQLITE3_TEXT);
            $stmt->bindValue(':description', $description, $description === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $stmt->bindValue(':id', $numericId, SQLITE3_INTEGER);
            $stmt->bindValue(':type', $type, SQLITE3_TEXT);
            $exec = $this->runner->executeWrite($stmt, 'UiPresetRepository upsertPreset UPDATE');
            if ($exec === false) {
                return Result::databaseFailure('Failed to UPDATE preset id=' . $numericId)->withCategory(LogCategory::forClass(self::class));
            }

            // A zero-row UPDATE is a successful write to SQLite, so `$exec !== false` says
            // nothing about whether the row existed. Without this check an unknown id, or
            // one belonging to another type, which `AND kind=:type` excludes, returns
            // success while the user's edit goes nowhere.
            //
            // changes() counts the rows the UPDATE matched rather than the rows whose
            // values differ, so re-saving a preset unchanged still reports 1 and does not
            // trip this.
            if ($this->db->changes() === 0) {
                return Result::invalidArgumentFailure(
                    'Cannot save: no such ' . $type . ' preset (id=' . $numericId . ').',
                    LogLevel::Notice,
                )->withCategory(LogCategory::forClass(self::class));
            }

            $savedId = (string) $numericId;
        } else {
            $stmt = $this->db->prepare(
                "INSERT INTO ui_presets (kind, name, is_system, is_hidden, config_json, created_at, updated_at, source_json, description)
                 VALUES (:type, :name, 0, 0, :config_json, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, :source_json, :description)",
            );
            if ($stmt === false) {
                return Result::databaseFailure('Failed to prepare INSERT: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
            $stmt->bindValue(':description', $description ?? '', SQLITE3_TEXT);
            $stmt->bindValue(':type', $type, SQLITE3_TEXT);
            $stmt->bindValue(':name', $name, SQLITE3_TEXT);
            $stmt->bindValue(':config_json', $configJson, SQLITE3_TEXT);
            $stmt->bindValue(':source_json', $source?->of($configData)->json() ?? '', SQLITE3_TEXT);
            $exec = $this->runner->executeWrite($stmt, 'UiPresetRepository upsertPreset INSERT');
            if ($exec === false) {
                return Result::databaseFailure('Failed to INSERT preset: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
            $savedId = (string) $this->db->lastInsertRowID();
        }

        $stateResult = $this->fetchPresetState($type)->log($this->resultHandler, __METHOD__);
        if ($stateResult->isFailure()) {
            return Result::databaseFailure('Failed to fetch preset state.')->withCategory(LogCategory::forClass(self::class));
        }

        $state = $stateResult->getValue();
        $state['saved_preset_id'] = $savedId;

        return Result::successWithArray($state, ucfirst($type) . ' preset saved.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The stored source of a preset after a person's save. A save that changes the config marks it changed,
     * and so does one that changes the name or the description of a copy of a template, because any change
     * makes such a copy the person's own for good, and a change set back by hand later is still theirs.
     *
     * @param array<array-key, mixed>|null $row
     * @param array<int|string, mixed> $configData
     */
    private static function sourceAfterSave(?array $row, string $name, ?string $description, array $configData): ?PresetSource
    {
        $stored = PresetSource::stored(RowCast::string($row['source_json'] ?? null));
        if ($stored === null) {
            return null;
        }
        $config = Json::decodeArrayOrEmpty(RowCast::string($row['config_json'] ?? null));
        $after = $stored->after(PresetSource::fingerprint($config), $configData);
        $storedName = RowCast::string($row['name'] ?? null);
        $storedDescription = RowCast::string($row['description'] ?? null);
        if ($stored->templateRecord === null || ($name === $storedName && ($description === null || $description === $storedDescription))) {
            return $after;
        }

        return $after->changed();
    }

    /**
     * Hides a preset from its toolbar menu or shows it there again. Nothing else about the
     * preset changes, so whatever names it keeps working.
     *
     * @return Result<array<mixed>>
     */
    private function setPresetHidden(string $type, string $presetId, bool $hidden): Result
    {
        $numericId = $this->parseNumericId($presetId);
        if ($numericId === null) {
            return Result::invalidArgumentFailure('Invalid preset id: ' . $presetId, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        // A built-in row of a type that ships one is listed nowhere, so it has no menu to leave.
        $builtInGuard = self::systemPresetsFor($type) !== [] ? ' AND is_system = 0' : '';
        $stmt = $this->db->prepare('UPDATE ui_presets SET is_hidden = :hidden WHERE id = :id AND kind = :type' . $builtInGuard);
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare preset hide UPDATE.')->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':hidden', $hidden ? 1 : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':id', $numericId, SQLITE3_INTEGER);
        $stmt->bindValue(':type', $type, SQLITE3_TEXT);
        if ($this->runner->executeWrite($stmt, 'UiPresetRepository setPresetHidden') === false) {
            return Result::databaseFailure('Failed to UPDATE preset id=' . $numericId)->withCategory(LogCategory::forClass(self::class));
        }
        if ($this->db->changes() === 0) {
            return Result::invalidArgumentFailure('Unknown preset id: ' . $presetId, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $stateResult = $this->fetchPresetState($type);
        if ($stateResult->isFailure()) {
            return $stateResult;
        }

        return Result::successWithArray(
            $stateResult->getValue(),
            ucfirst($type) . ($hidden ? ' preset hidden.' : ' preset shown.'),
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Copies a preset under a new name, with its description and the note of where it came from. The copy of a
     * hidden preset is shown, because it is made to be used.
     *
     * @return Result<array<mixed>>
     */
    private function duplicatePreset(string $type, string $presetId): Result
    {
        $numericId = $this->parseNumericId($presetId);
        if ($numericId === null) {
            return Result::invalidArgumentFailure('Invalid preset id: ' . $presetId, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $fetchResult = $this->runner->fetchOne(
            "SELECT * FROM ui_presets WHERE id=:id AND kind=:type",
            [':id' => [$numericId, SQLITE3_INTEGER], ':type' => [$type, SQLITE3_TEXT]],
            'duplicatePreset',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::invalidArgumentFailure('Unknown preset id: ' . $presetId, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $decoded = UiPreset::fromRow($row)->log($this->resultHandler, __METHOD__);
        if ($decoded->isFailure()) {
            return $decoded;
        }
        $source = $decoded->getValue();
        $newName = mb_substr($source->name, 0, PresetLimits::NAME_LENGTH - strlen(' (Copy)')) . ' (Copy)';
        $configJson = Json::encodeValue($source->config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($configJson === null) {
            return Result::invalidJsonFailure('Could not encode UI preset configuration for storage.');
        }

        $insert = $this->db->prepare(
            "INSERT INTO ui_presets (kind, name, is_system, is_hidden, config_json, created_at, updated_at, source_json, description)
             VALUES (:type, :name, 0, 0, :config_json, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, :source_json, :description)",
        );
        if ($insert === false) {
            return Result::databaseFailure('Failed to prepare INSERT for duplicate.')->withCategory(LogCategory::forClass(self::class));
        }
        $insert->bindValue(':type', $type, SQLITE3_TEXT);
        $insert->bindValue(':name', $newName, SQLITE3_TEXT);
        $insert->bindValue(':config_json', $configJson, SQLITE3_TEXT);
        // A duplicate is the person's own to change, so it does not follow a template as the copy it was made of does.
        $insert->bindValue(':source_json', $source->source?->withTemplateRecord(null)->json() ?? '', SQLITE3_TEXT);
        $insert->bindValue(':description', $source->description, SQLITE3_TEXT);
        $exec = $this->runner->executeWrite($insert, 'UiPresetRepository duplicatePreset');
        if ($exec === false) {
            return Result::databaseFailure('Failed to INSERT duplicate preset.')->withCategory(LogCategory::forClass(self::class));
        }

        $newId = (string) $this->db->lastInsertRowID();

        $stateResult = $this->fetchPresetState($type);
        if ($stateResult->isFailure()) {
            return $stateResult;
        }

        /** @var array{presets: list<UiPreset>, saved_preset_id?: string} $state */
        $state = $stateResult->getValue();
        $state['saved_preset_id'] = $newId;

        /** @var Result<array{presets: list<UiPreset>, saved_preset_id?: string}> $result */
        $result = Result::successWithArray($state, ucfirst($type) . ' preset duplicated.')->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /** @return Result<array<mixed>> */

    private function deletePreset(string $type, string $presetId): Result
    {
        $numericId = $this->parseNumericId($presetId);
        if ($numericId === null) {
            return Result::invalidArgumentFailure('Invalid preset id: ' . $presetId, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $rowResult = $this->runner->fetchOne(
            'SELECT is_system FROM ui_presets WHERE id = :id AND kind = :type',
            [':id' => [$numericId, SQLITE3_INTEGER], ':type' => [$type, SQLITE3_TEXT]],
            'deletePreset lookup',
            LogCategory::forClass(self::class),
        );
        if ($rowResult->isFailure()) {
            return $rowResult;
        }
        $row = $rowResult->getValue();
        if ($row === null) {
            return Result::invalidArgumentFailure('Unknown preset id: ' . $presetId, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        // The is_system guard protects a type that ships a built-in row. Column, filter, and
        // style do not, because their built-in is the `__none__` sentinel, so an is_system row
        // a long-lived database carries from earlier seeding is an ordinary preset, the ones
        // users renamed and filled with their own rules included. Refusing to delete those
        // strands an undeletable "Default" in every upgraded install.
        if (RowCast::int($row['is_system'] ?? 0) === 1 && self::systemPresetsFor($type) !== []) {
            return Result::invalidArgumentFailure('Cannot delete a built-in system preset.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        // No "at least one must remain" rule: deleting the last column, filter, or style preset
        // is legal and lands the browser on its built-in.

        $stmt = $this->db->prepare("DELETE FROM ui_presets WHERE id=:id AND kind=:type");
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare DELETE.')->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':id', $numericId, SQLITE3_INTEGER);
        $stmt->bindValue(':type', $type, SQLITE3_TEXT);
        $exec = $this->runner->executeWrite($stmt, 'UiPresetRepository deletePreset');
        if ($exec === false) {
            return Result::databaseFailure('Failed to DELETE preset id=' . $presetId)->withCategory(LogCategory::forClass(self::class));
        }

        $stateResult = $this->fetchPresetState($type);
        if ($stateResult->isFailure()) {
            return $stateResult;
        }

        $state = $stateResult->getValue();

        return Result::successWithArray($state, ucfirst($type) . ' preset deleted.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Parses a preset ID string to a positive integer, or null if invalid/empty.
     */
    private function parseNumericId(?string $id): ?int
    {
        if ($id === null || $id === '') {
            return null;
        }
        $trimmed = trim($id);
        if (!ctype_digit($trimmed)) {
            return null;
        }
        $int = (int) $trimmed;
        return $int > 0 ? $int : null;
    }

    /** @return Result<list<UiPreset>> */
    private function titleTagReferencePresets(): Result
    {
        $result = $this->runner->fetchAll(
            'SELECT * FROM ui_presets
              WHERE kind IN (:filter_type, :style_type, :workspace_type)',
            [
                ':filter_type' => [self::TYPE_FILTER, SQLITE3_TEXT],
                ':style_type' => [self::TYPE_STYLE, SQLITE3_TEXT],
                ':workspace_type' => [self::TYPE_TAG_WORKSPACE, SQLITE3_TEXT],
            ],
            'titleTagReferencePresets',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $decodedRows = [];
        foreach ($result->getValue() as $row) {
            $decoded = UiPreset::fromRow($row)->log($this->resultHandler, __METHOD__);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $decodedRows[] = $decoded->getValue();
        }
        return Result::successWithArray(
            $decodedRows,
            'Loaded possible title-tag references.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Saved filters and styles carry tag keys in title.title_tags rule values;
     * workspaces additionally carry their anchor in tag_key.
     *
     * @param array<int|string, mixed> $config
     * @return list<string>
     */
    private static function titleTagKeysInConfig(array $config): array
    {
        $keys = [];
        if (is_string($config['tag_key'] ?? null) && $config['tag_key'] !== '') {
            $keys[$config['tag_key']] = $config['tag_key'];
        }
        if (self::readsTitleTags($config)) {
            foreach (Cast::toStringList($config['values'] ?? null, stringsOnly: true) as $tagKey) {
                if ($tagKey !== '') {
                    $keys[$tagKey] = $tagKey;
                }
            }
        }

        foreach ($config as $value) {
            if (!is_array($value)) {
                continue;
            }
            foreach (self::titleTagKeysInConfig($value) as $tagKey) {
                $keys[$tagKey] = $tagKey;
            }
        }

        return array_values($keys);
    }

    /**
     * Whether a filter rule reads the title tags, or a style lists the title tags column.
     *
     * @param array<int|string, mixed> $config
     */
    private static function readsTitleTags(array $config): bool
    {
        $titleTags = static fn(mixed $column): bool => is_array($column)
            && ($column['source'] ?? null) === 'title'
            && ($column['field'] ?? null) === 'title_tags';
        $columns = $config['columns'] ?? null;

        return $titleTags($config) || (is_array($columns) && array_any($columns, $titleTags));
    }

    /**
     * @param array<int|string, mixed> $config
     * @return array<int|string, mixed>
     */
    private static function replaceTitleTagInConfig(
        array $config,
        string $sourceTagKey,
        string $targetTagKey,
    ): array {
        if (($config['tag_key'] ?? null) === $sourceTagKey) {
            $config['tag_key'] = $targetTagKey;
        }
        if (self::readsTitleTags($config) && is_array($config['values'] ?? null)) {
            $values = array_map(
                static fn(mixed $value): mixed => $value === $sourceTagKey ? $targetTagKey : $value,
                $config['values'],
            );
            $config['values'] = array_values(array_unique($values, SORT_REGULAR));
        }

        foreach ($config as $key => $value) {
            if (is_array($value)) {
                $config[$key] = self::replaceTitleTagInConfig($value, $sourceTagKey, $targetTagKey);
            }
        }

        return $config;
    }

    /**
     * Allowlists and clamps a rename rule set to the fields the engine knows, dropping an
     * unknown key and validating the enums and positions. It delegates to
     * {@see RenameRules::fromArray()}, the one owner of that validation, then projects the
     * typed object back to the stored snake_case form shape.
     *
     * @param array<int|string, mixed> $rules
     * @return array<string, mixed>
     */
    private function normalizeRenameRules(array $rules): array
    {
        $r = RenameRules::fromArray($rules);

        return [
            'find'                   => $r->find,
            'replace_with'           => $r->replaceWith,
            'case_sensitive'         => $r->caseSensitive,
            'match_mode'             => $r->matchMode,
            'occurrence'             => $r->occurrence,
            'remove_position'        => $r->removePosition,
            'remove_count'           => $r->removeCount,
            'remove_from'            => $r->removeFrom,
            'prefix'                 => $r->prefix,
            'suffix'                 => $r->suffix,
            'insert_text'            => $r->insertText,
            'insert_pos'             => $r->insertPos,
            'insert_from'            => $r->insertFrom,
            'cleanup_problematic_chars' => $r->cleanupProblematicChars,
            'cleanup_problematic_replacement' => $r->cleanupProblematicReplacement,
            'cleanup_empty_brackets' => $r->cleanupEmptyBrackets,
            'cleanup_collapse_spaces' => $r->cleanupCollapseSpaces,
            'cleanup_trim'           => $r->cleanupTrim,
            'normalize_diacritics'   => $r->normalizeDiacritics,
            'replace_symbols'        => $r->replaceSymbols,
            'symbol_replacement'     => $r->symbolReplacement,
            'case_transform'         => $r->caseTransform,
            'number_enabled'         => $r->numberEnabled,
            'number_start'           => $r->numberStart,
            'number_increment'       => $r->numberIncrement,
            'number_padding'         => $r->numberPadding,
            'number_separator'       => $r->numberSeparator,
            'number_placement'       => $r->numberPlacement,
            'number_pos'             => $r->numberPos,
            'number_pos_from'        => $r->numberPosFrom,
            'number_restart_per_folder' => $r->numberRestartPerFolder,
            'number_order'           => $r->numberOrder,
            'pad_numbers'            => $r->padNumbers,
            'pad_numbers_width'      => $r->padNumbersWidth,
            'include_extension'      => $r->includeExtension,
            'ext_transform'          => $r->extTransform,
            'ext_replace'            => $r->extReplace,
        ];
    }

    /**
     * A column, filter, or style preset's config as an import stores it, with what the app does
     * not know left out. A filter with a rule the app cannot apply has no rules.
     *
     * @param array<int|string, mixed> $config
     * @return array<int|string, mixed>
     */
    public static function sanitizedConfig(string $type, array $config): array
    {
        return match ($type) {
            self::TYPE_COLUMN => MediaColumnReferenceCatalog::normalizePresetColumns(self::columnList($config), fallbackToDefault: false),
            self::TYPE_FILTER => [UiPreset::FILTER_RULES_KEY => self::sanitizedRules($config)],
            self::TYPE_STYLE  => self::sanitizedStyles($config),
            default           => [],
        };
    }

    /**
     * @param array<int|string, mixed> $config
     * @return list<array<string, mixed>>
     */
    private static function sanitizedRules(array $config): array
    {
        $checked = FilterRuleCheck::filter(Cast::toList($config[UiPreset::FILTER_RULES_KEY] ?? null));

        return $checked->isFailure() ? [] : $checked->getValue();
    }

    /**
     * @param array<int|string, mixed> $config
     * @return array<string, mixed>
     */
    private static function sanitizedStyles(array $config): array
    {
        $checked = StylePresetCheck::forImport($config);

        return $checked->isFailure() ? ['version' => UiPreset::STYLE_VERSION, 'styles' => []] : $checked->getValue()['config'];
    }

    /**
     * The columns of a column preset's config, each with its text and its flags alone.
     *
     * @param array<int|string, mixed> $config
     * @return list<array<string, bool|string>|string>
     */
    private static function columnList(array $config): array
    {
        $columns = [];
        foreach ($config as $column) {
            $columns[] = is_string($column) ? $column : array_map(
                static fn(mixed $value): bool|string => is_bool($value) ? $value : Cast::toString($value),
                Cast::toStringKeyedArray($column),
            );
        }

        return $columns;
    }

    // -------------------------------------------------------------------------
    // Export
    // -------------------------------------------------------------------------

    /**
     * One preset by its kind and its id.
     *
     * @return Result<UiPreset>
     */
    public function findPreset(string $type, string $presetId): Result
    {
        $numericId = $this->parseNumericId($presetId);
        if ($numericId === null) {
            return Result::invalidArgumentFailure('Invalid preset id: ' . $presetId, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $fetchResult = $this->runner->fetchOne(
            'SELECT * FROM ui_presets WHERE id=:id AND kind=:type',
            [':id' => [$numericId, SQLITE3_INTEGER], ':type' => [$type, SQLITE3_TEXT]],
            'findPreset',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();

        return $row === null
            ? Result::invalidArgumentFailure('Unknown preset id: ' . $presetId, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class))
            : UiPreset::fromRow($row);
    }

    /**
     * A single preset as the file Export writes.
     *
     * @return Result<PresetFileArray>
     */
    public function exportPreset(string $type, string $presetId): Result
    {
        $found = $this->findPreset($type, $presetId);
        if ($found->isFailure()) {
            return $found;
        }
        $preset = $found->getValue();
        $export = PresetFile::of($preset->type, $preset->name, $preset->config, description: $preset->description);

        return Result::successWithArray($export, 'Preset exported (id=' . $presetId . ').', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
