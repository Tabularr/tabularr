<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V209TrackCountZeros;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\UnicodeLower;
use App\Library\Files\MediaWriteTransaction;
use App\Library\References\ReferenceDirectory;
use App\Library\References\ReferenceIndex;
use App\Library\TitleTags\Models\TagGroup;
use App\Library\TitleTags\Sync\TagSyncSchedule;
use App\Library\TitleTags\Sync\TagSyncSettings;
use App\Library\TitleTags\Sync\TagSyncSettingsService;
use App\MediaServer\MediaServerService;
use App\MediaTable\Presets\LibraryRuleReferences;

/**
 * The portable title tag configuration: tags, groups, rules, safety policies, links, former
 * links, sync settings and skipped app tags.
 *
 * A connection travels as its config key and type, because row ids differ between
 * installations, and a library in a rule's condition as its config key and name. A link, former link, sync setting or skip whose key names no connection of
 * the same type here is left out and named in the import's message, because a Servarr tag id
 * means a different tag on another instance.
 */
final class TitleTagConfigurationTransfer
{
    /** The file format {@see export()} writes. */
    public const int FORMAT_VERSION = 7;

    /** The first format whose rules ask for a track count of none as 0. */
    private const int TRACK_COUNTS_VERSION = 6;

    /** The oldest format {@see import()} reads. Its rules ask for a track count of none as an empty one. */
    private const int OLDEST_VERSION = 5;

    private const string CATEGORY = self::class;

    /**
     * Each exported `tag_sync_connections` column and the key the sync settings save takes for
     * it. `interval_minutes` is the own schedule's interval, read from its schedule row.
     */
    private const array SYNC_SETTING_COLUMNS = [
        'sync_kind' => 'mode',
        'direction_kind' => 'direction',
        'schedule_kind' => 'schedule',
        'interval_minutes' => 'interval_minutes',
        'scope_kind' => 'scope',
        'filters_json' => 'filters',
        'clean_separators' => 'clean_separators',
        'smart_case' => 'smart_case',
        'keep_short_upper' => 'keep_short_upper',
        'random_colors' => 'random_colors',
        'random_icons' => 'random_icons',
        'group_colors' => 'group_colors',
        'group_icons' => 'group_icons',
        'color' => 'color',
        'icon' => 'icon',
        'show_in_media_panel' => 'show_in_media_panel',
        'link_same_names' => 'link_same_names',
        'remote_delete_kind' => 'remote_delete',
    ];

    private const array SKIP_KINDS = ['unlinked', 'skipped'];

    private const array DIRECTIONS = ['inbound', 'outbound', 'bidirectional'];

    private readonly SqliteStatementRunner $runner;

    private readonly SqliteConnection $db;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaWriteTransaction $mediaWriteTransaction,
        private readonly TitleTagIntegrationService $integrationService,
        private readonly TagGroupService $tagGroupService,
        private readonly TagSyncSettingsService $tagSyncSettingsService,
        private readonly TitleTagRuleConditionValidator $ruleConditionValidator,
        private readonly ReferenceDirectory $references,
        private readonly TitleTagRuleRepository $ruleRepository,
        private readonly TitleTagStarterCopies $starterCopies,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * The configuration file, whole or narrowed to some tags.
     *
     * A narrowed file carries those tags, their groups, and the rules, policies, links and
     * former links that point at them. A rule or policy keeps only the picked tags in its tag list. Sync settings
     * and skips belong to a connection rather than a tag, so only the whole file carries them.
     *
     * @param list<int> $tagIds empty exports everything
     * @return Result<array<string, mixed>>
     */
    public function export(array $tagIds = []): Result
    {
        $whole = $tagIds === [];
        [$inList, $bindings] = $tagIds === [] ? ['', []] : self::inClause($tagIds);
        $scope = static fn(string $column): string => $whole ? '' : ' WHERE ' . $column . ' IN ' . $inList;
        $syncColumns = 's.' . implode(', s.', array_diff(array_keys(self::SYNC_SETTING_COLUMNS), ['interval_minutes']));

        $queries = [
            // An archive's connection travels as its config key and type, as a link's does.
            'tags' => 'SELECT t.*, ac.config_key AS archive_connection_key, ac.type AS archive_connection_type
                         FROM tags t LEFT JOIN connections ac ON ac.id = t.archive_connection_id'
                . $scope('t.id') . ' ORDER BY t.id',
            'tag_groups' => 'SELECT * FROM tag_groups'
                . ($whole ? '' : ' WHERE id IN (SELECT group_id FROM tags' . $scope('id') . ')')
                . ' ORDER BY sort_order, id',
            'tag_definitions' => 'SELECT * FROM tag_definitions'
                . ($whole ? '' : ' WHERE id IN (SELECT definition_id FROM tag_definition_tags' . $scope('tag_id') . ')')
                . ' ORDER BY id',
            'tag_definition_tags' => 'SELECT * FROM tag_definition_tags' . $scope('tag_id'),
            'tag_mappings' => 'SELECT c.config_key AS connection_key, c.type AS connection_type, m.remote_key,
                                      m.remote_name, m.direction, m.tag_id, m.enabled, m.created_at
                                 FROM tag_mappings m
                                 JOIN connections c ON c.id = m.connection_id'
                . $scope('m.tag_id') . ' ORDER BY m.id',
            // A former link names the tag a removed link held, which a recreated app tag
            // returns to, so it travels with the links.
            'tag_former_links' => 'SELECT c.config_key AS connection_key, c.type AS connection_type, f.remote_name,
                                          f.tag_id, f.created_at
                                     FROM tag_former_links f
                                     JOIN connections c ON c.id = f.connection_id'
                . $scope('f.tag_id') . ' ORDER BY c.id, f.remote_name',
            'tag_sync_connections' => $whole
                ? 'SELECT s.connection_id, c.config_key AS connection_key, c.type AS connection_type, ' . $syncColumns . '
                     FROM tag_sync_connections s
                     JOIN connections c ON c.id = s.connection_id
                    ORDER BY c.id'
                : null,
            'tag_remote_skips' => $whole
                ? 'SELECT c.config_key AS connection_key, c.type AS connection_type, k.remote_key,
                          k.skip_kind, k.created_at
                     FROM tag_remote_skips k
                     JOIN connections c ON c.id = k.connection_id
                    ORDER BY c.id, k.remote_key'
                : null,
        ];

        $starterCopies = $this->starterCopies->upgradedVersion();
        if ($starterCopies->isFailure()) {
            return $starterCopies;
        }
        // How far this installation upgraded its copies of the starter rules, so the import that
        // reads the file compares a rule only with the forms a person could not have left there.
        $export = [
            'version' => self::FORMAT_VERSION,
            'exported_at' => DbClock::now(),
            'starter_copies_version' => $starterCopies->getValue(),
        ];
        foreach ($queries as $section => $sql) {
            if ($sql === null) {
                $export[$section] = [];
                continue;
            }
            /* sql-identifier: the statements are the literals above, narrowed by a run of bound placeholders */
            $rows = $this->runner->fetchAll($sql, $bindings, 'export ' . $section, LogCategory::forClass(self::CATEGORY));
            if ($rows->isFailure()) {
                return $rows;
            }
            $export[$section] = $rows->getValue();
        }

        $settings = $this->withIntervals($export['tag_sync_connections']);
        if ($settings->isFailure()) {
            return $settings;
        }
        $export['tag_sync_connections'] = $settings->getValue();

        $index = $this->references->index();
        if ($index->isFailure()) {
            return $index;
        }
        $export['tag_definitions'] = self::withLibraryNames(Cast::toList($export['tag_definitions']), $index->getValue());

        return Result::successWithArray($export, 'Title tag configuration exported.', LogLevel::Debug);
    }

    /**
     * The exported rules with each library their conditions hold by name and config key.
     *
     * @param list<mixed> $rows
     * @return list<mixed>
     */
    private static function withLibraryNames(array $rows, ReferenceIndex $index): array
    {
        foreach ($rows as $position => $row) {
            $config = is_array($row) ? Json::decodeArrayOrEmpty(Cast::toString($row['config_json'] ?? '')) : [];
            if (!is_array($row) || !is_array($config['conditions'] ?? null)) {
                continue;
            }
            $conditions = LibraryRuleReferences::exportRules($config['conditions'], $index, false);
            if ($conditions !== $config['conditions']) {
                $row['config_json'] = Json::encodeValue(array_replace($config, ['conditions' => $conditions])) ?? $row['config_json'];
                $rows[$position] = $row;
            }
        }

        return $rows;
    }

    /**
     * The exported sync settings rows, each with its own schedule's interval in place of the
     * connection's row id. The interval lives on the connection's schedule row.
     *
     * @param mixed $rows
     * @return Result<list<array<string, mixed>>>
     */
    private function withIntervals(mixed $rows): Result
    {
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $connection = $this->tagSyncSettingsService->connection(RowCast::int($row['connection_id'] ?? null), includeDisabled: true);
            if ($connection->isFailure()) {
                return $connection;
            }
            $ordered = [];
            foreach ($row as $column => $value) {
                if ($column === 'connection_id') {
                    continue;
                }
                $ordered[(string) $column] = $value;
                if ($column === 'schedule_kind') {
                    $ordered['interval_minutes'] = $connection->getValue()->settings->intervalMinutes;
                }
            }
            $out[] = $ordered;
        }

        return Result::successWithArray($out, 'Sync settings read with their intervals.', LogLevel::Debug);
    }

    /**
     * Merges a configuration file into this installation.
     *
     * Every row is matched on its natural key and inserted only when absent: a tag by
     * `tag_key` or label, a group by name, a rule or policy by kind and name, a link by
     * connection and remote key, a former link by connection and remote name, sync settings by
     * connection, and a skip by connection and remote key. An existing row is never overwritten, so a second import of one file adds
     * nothing. A rule or policy whose settings cannot be read is left out and named. Any other
     * row the file gets wrong refuses the whole file, and nothing is written.
     *
     * A file starts no work by itself, so a rule it adds arrives off, and so does a connection's
     * own sync schedule. A safety policy and a link keep the switch the file holds. A rule that
     * arrives on covers every title, as one a person switches on does.
     *
     * @param array<string, mixed> $payload
     * @param bool $keepSwitches Rules and own schedules keep the switches the file holds too, as
     *        those of a sealed settings file do.
     * @param TitleTagImportSwitchedOff|null $switchedOff Filled with what arrived off.
     * @return Result<int> The number of rows added.
     */
    public function import(array $payload, bool $keepSwitches = false, ?TitleTagImportSwitchedOff $switchedOff = null): Result
    {
        $version = Cast::toInt($payload['version'] ?? null);
        if ($version < self::OLDEST_VERSION || $version > self::FORMAT_VERSION || !is_array($payload['tags'] ?? null)) {
            return Result::invalidArgumentFailure(sprintf(
                'Choose a version %d title tag export. Export again from the installation that wrote this file.',
                self::FORMAT_VERSION,
            ), LogLevel::Notice)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $off = new TitleTagImportSwitchedOff();
        $outcome = $this->mediaWriteTransaction->run(function () use ($payload, $version, $keepSwitches, $off): Result {
            // A busy database runs this again.
            $off->replaceWith(new TitleTagImportSwitchedOff());
            $connections = $this->connectionsByKey();
            if ($connections->isFailure()) {
                return $connections;
            }
            $byKey = $connections->getValue();
            $index = $this->references->index();
            if ($index->isFailure()) {
                return $index;
            }
            $import = new TitleTagImportTally();

            $groupIdMap = [];
            $groups = $this->importGroups(self::rowList($payload, 'tag_groups'), $groupIdMap, $import);
            if ($groups->isFailure()) {
                return $groups;
            }
            $tagIdMap = [];
            $tags = $this->importTags(self::rowList($payload, 'tags'), $groupIdMap, $tagIdMap, $byKey, $import);
            if ($tags->isFailure()) {
                return $tags;
            }
            $definitions = $this->importDefinitions(
                $version < self::TRACK_COUNTS_VERSION
                    ? self::withTrackCountZeros(self::rowList($payload, 'tag_definitions'))
                    : self::rowList($payload, 'tag_definitions'),
                self::rowList($payload, 'tag_definition_tags'),
                $tagIdMap,
                $index->getValue(),
                $import,
                $keepSwitches,
                $off,
                Cast::toInt($payload['starter_copies_version'] ?? null),
            );
            if ($definitions->isFailure()) {
                return $definitions;
            }
            $links = $this->importLinks(self::rowList($payload, 'tag_mappings'), $tagIdMap, $byKey, $import);
            if ($links->isFailure()) {
                return $links;
            }
            $formerLinks = $this->importFormerLinks(self::rowList($payload, 'tag_former_links'), $tagIdMap, $byKey, $import);
            if ($formerLinks->isFailure()) {
                return $formerLinks;
            }
            $settings = $this->importSyncSettings(self::rowList($payload, 'tag_sync_connections'), $byKey, $import, $keepSwitches, $off);
            if ($settings->isFailure()) {
                return $settings;
            }
            $skips = $this->importSkips(self::rowList($payload, 'tag_remote_skips'), $byKey, $import);
            if ($skips->isFailure()) {
                return $skips;
            }

            return Result::successWithInt($import->total(), $import->describe());
        });

        if (!$outcome instanceof Result) {
            return Result::databaseFailure('The title tag configuration import transaction failed.');
        }
        $switchedOff?->replaceWith($outcome->isSuccess() ? $off : new TitleTagImportSwitchedOff());

        return $outcome;
    }

    /**
     * Every connection here that is not deleted, by config key.
     *
     * @return Result<array<string, array{id: int, type: string}>>
     */
    private function connectionsByKey(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT id, config_key, type FROM connections WHERE deleted_at IS NULL ORDER BY id',
            [],
            'import connections',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $byKey = [];
        foreach ($rows->getValue() as $row) {
            $byKey[RowCast::string($row['config_key'] ?? null)] = [
                'id' => RowCast::int($row['id'] ?? null),
                'type' => RowCast::string($row['type'] ?? null),
            ];
        }

        return Result::successWithArray($byKey, 'Connections loaded for the import.', LogLevel::Debug);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<int, int> $groupIdMap exported group id to local group id, by reference
     * @return Result<null>
     */
    private function importGroups(array $rows, array &$groupIdMap, TitleTagImportTally $import): Result
    {
        $listed = $this->tagGroupService->listGroups();
        if ($listed->isFailure()) {
            return $listed;
        }
        $byName = [];
        /** @var TagGroup $group */
        foreach ($listed->getValue() as $group) {
            $byName[$group->nameNormalized] = $group->id;
        }

        foreach ($rows as $row) {
            $name = trim(Cast::toString($row['name'] ?? ''));
            if ($name === '') {
                return self::refuse('The export contains a group with no name.');
            }
            $exportedId = Cast::toInt($row['id'] ?? null);
            $existing = $byName[TitleTagService::normalizeLabel($name)] ?? null;
            if ($existing !== null) {
                $groupIdMap[$exportedId] = $existing;
                continue;
            }

            $filters = self::filterRows($row['join_filters_json'] ?? null);
            if ($filters === null) {
                return self::refuse(sprintf('The join filters of the group "%s" are not a list.', $name));
            }
            $saved = $this->tagGroupService->save(null, $name, Cast::toString($row['color'] ?? ''), $filters, Cast::toString($row['icon'] ?? ''));
            if ($saved->isFailure()) {
                return self::refuse(sprintf('The group "%s" cannot be imported. %s', $name, ReaderMessage::of($saved)), $saved);
            }
            $groupId = $saved->getValue()->id;
            $groupIdMap[$exportedId] = $groupId;
            $byName[$saved->getValue()->nameNormalized] = $groupId;
            $import->added(TitleTagImportTally::GROUPS);
        }

        return Result::success('Groups imported.', LogLevel::Debug);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<int, int> $groupIdMap
     * @param array<int, int> $tagIdMap exported tag id to local tag id, by reference
     * @param array<string, array{id: int, type: string}> $connections
     * @return Result<null>
     */
    private function importTags(
        array $rows,
        array $groupIdMap,
        array &$tagIdMap,
        array $connections,
        TitleTagImportTally $import,
    ): Result {
        foreach ($rows as $row) {
            $tagKey = trim(Cast::toString($row['tag_key'] ?? ''));
            $label = trim(Cast::toString($row['label'] ?? ''));
            $labelNormalized = trim(Cast::toString($row['label_normalized'] ?? '')) ?: UnicodeLower::lower($label);
            if ($tagKey === '' || $label === '') {
                return self::refuse('The export contains a tag with no key or label.');
            }
            $iconText = trim(Cast::toString($row['icon'] ?? ''));
            $icon = $iconText === '' ? null : $iconText;
            $iconError = TitleTagService::iconValidationError($icon);
            if ($iconError !== null) {
                return self::refuse('The export contains an invalid tag icon. ' . $iconError);
            }
            // A color becomes CSS in a style attribute, so one the picker does not offer is left out.
            $color = trim(Cast::toString($row['color'] ?? ''));
            $color = TitleTagService::isValidColor($color) ? $color : null;

            // Both tag_key and label_normalized are UNIQUE, so either one taken means the tag
            // is already here, and it is reused rather than failing on a hidden constraint.
            $existing = $this->runner->fetchOne(
                'SELECT id FROM tags WHERE tag_key = :tag_key OR label_normalized = :label_normalized',
                [
                    ':tag_key' => [$tagKey, SQLITE3_TEXT],
                    ':label_normalized' => [$labelNormalized, SQLITE3_TEXT],
                ],
                'import find tag',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($existing->isFailure()) {
                return $existing;
            }
            $existingId = RowCast::int($existing->getValue()['id'] ?? null);
            if ($existingId > 0) {
                $tagIdMap[Cast::toInt($row['id'] ?? null)] = $existingId;
                continue;
            }

            $groupId = $groupIdMap[Cast::toInt($row['group_id'] ?? null)] ?? null;
            $now = DbClock::now();
            $archived = Cast::toInt($row['is_archived'] ?? null) === 1;
            [$archiveKind, $archiveConnectionId] = $archived ? self::archiveReason($row, $connections) : [null, null];
            $insert = $this->runner->execute(
                'INSERT INTO tags (tag_key, label, label_normalized, description, color, icon,
                                   sort_order, is_archived, archived_at, archive_kind,
                                   archive_connection_id, group_id, created_at, updated_at, follow_group_color, follow_group_icon, show_in_media_panel)
                 VALUES (:tag_key, :label, :label_normalized, :description, :color, :icon,
                         :sort_order, :is_archived, :archived_at, :archive_kind,
                         :archive_connection_id, :group_id, :created_at, :updated_at, :follow_group_color, :follow_group_icon, :show_in_media_panel)',
                [
                    ':tag_key' => [$tagKey, SQLITE3_TEXT],
                    ':label' => [$label, SQLITE3_TEXT],
                    ':label_normalized' => [$labelNormalized, SQLITE3_TEXT],
                    ':description' => [Cast::toString($row['description'] ?? ''), SQLITE3_TEXT],
                    ':color' => self::nullableTextBinding($color),
                    ':icon' => self::nullableTextBinding($icon),
                    ':sort_order' => [Cast::toInt($row['sort_order'] ?? null), SQLITE3_INTEGER],
                    ':is_archived' => [$archived ? 1 : 0, SQLITE3_INTEGER],
                    ':archived_at' => $archived ? self::nullableTextBinding($row['archived_at'] ?? null) : [null, SQLITE3_NULL],
                    ':archive_kind' => $archiveKind === null ? [null, SQLITE3_NULL] : [$archiveKind, SQLITE3_TEXT],
                    ':archive_connection_id' => $archiveConnectionId === null
                        ? [null, SQLITE3_NULL]
                        : [$archiveConnectionId, SQLITE3_INTEGER],
                    ':group_id' => $groupId === null ? [null, SQLITE3_NULL] : [$groupId, SQLITE3_INTEGER],
                    ':follow_group_color' => [Cast::toInt($row['follow_group_color'] ?? null) === 1 ? 1 : 0, SQLITE3_INTEGER],
                    ':follow_group_icon' => [Cast::toInt($row['follow_group_icon'] ?? null) === 1 ? 1 : 0, SQLITE3_INTEGER],
                    ':show_in_media_panel' => [Cast::toInt($row['show_in_media_panel'] ?? 1) === 1 ? 1 : 0, SQLITE3_INTEGER],
                    ':created_at' => [Cast::toString($row['created_at'] ?? '') ?: $now, SQLITE3_TEXT],
                    ':updated_at' => [$now, SQLITE3_TEXT],
                ],
                'import tag',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($insert->isFailure()) {
                return $insert;
            }
            $tagIdMap[Cast::toInt($row['id'] ?? null)] = (int) $this->db->lastInsertRowID();
            $import->added(TitleTagImportTally::TAGS);
        }

        return Result::success('Tags imported.', LogLevel::Debug);
    }

    /**
     * The rules of a file written before a track count of none was 0, as schema step 209 rewrote
     * the stored ones.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function withTrackCountZeros(array $rows): array
    {
        foreach ($rows as $index => $row) {
            $config = Json::decodeArrayOrEmpty(Cast::toString($row['config_json'] ?? ''));
            if (($row['kind'] ?? '') !== 'rule' || !is_array($config['conditions'] ?? null)) {
                continue;
            }
            $conditions = V209TrackCountZeros::tagConditions($config['conditions'], Cast::toString($config['file_match_mode'] ?? ''));
            $row['config_json'] = Json::encodeValue(array_replace($config, ['conditions' => $conditions])) ?? $row['config_json'];
            $rows[$index] = $row;
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $definitionRows
     * @param list<array<string, mixed>> $junctionRows
     * @param array<int, int> $tagIdMap
     * @return Result<null>
     */
    private function importDefinitions(
        array $definitionRows,
        array $junctionRows,
        array $tagIdMap,
        ReferenceIndex $references,
        TitleTagImportTally $import,
        bool $keepSwitches,
        TitleTagImportSwitchedOff $switchedOff,
        int $starterCopiesVersion,
    ): Result {
        $definitionIdMap = [];
        foreach ($definitionRows as $row) {
            $kind = Cast::toString($row['kind'] ?? '');
            $name = trim(Cast::toString($row['name'] ?? ''));
            $nameNormalized = trim(Cast::toString($row['name_normalized'] ?? '')) ?: UnicodeLower::lower($name);
            if (!in_array($kind, ['rule', 'policy'], true) || $name === '') {
                return self::refuse('The export contains a rule or policy with no kind or name.');
            }

            $existing = $this->runner->fetchOne(
                'SELECT id FROM tag_definitions WHERE kind = :kind AND name_normalized = :name_normalized',
                [
                    ':kind' => [$kind, SQLITE3_TEXT],
                    ':name_normalized' => [$nameNormalized, SQLITE3_TEXT],
                ],
                'import find definition',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($existing->isFailure()) {
                return $existing;
            }
            if (RowCast::int($existing->getValue()['id'] ?? null) > 0) {
                // An existing rule keeps its own conditions and tag list, because two rules of
                // one name have no safe merge.
                continue;
            }
            $configJson = Cast::toString($row['config_json'] ?? '') ?: '{}';
            ['config' => $configJson, 'problem' => $problem] = self::withLocalLibraries($configJson, $references);
            if ($problem !== null) {
                $import->refused(sprintf('The %s "%s" was left out. %s', $kind, $name, $problem));
                continue;
            }
            $unreadable = $this->unreadableSettings($kind, $configJson);
            if ($unreadable !== null) {
                $import->refused(sprintf('The %s "%s" was left out, because %s', $kind, $name, $unreadable));
                continue;
            }
            if ($kind === 'rule') {
                $present = $this->presentStarterForm($name, $configJson, $starterCopiesVersion);
                if ($present->isFailure()) {
                    return $present;
                }
                $configJson = $present->getValue();
            }
            $enabled = Cast::toInt($row['enabled'] ?? null) !== 0;
            $arrivesOff = $enabled && $kind === 'rule' && !$keepSwitches;

            $now = DbClock::now();
            $insert = $this->runner->execute(
                'INSERT INTO tag_definitions (kind, name, name_normalized, enabled, config_json,
                                              stats_json, created_at, updated_at)
                 VALUES (:kind, :name, :name_normalized, :enabled, :config_json, :stats_json,
                         :created_at, :updated_at)',
                [
                    ':kind' => [$kind, SQLITE3_TEXT],
                    ':name' => [$name, SQLITE3_TEXT],
                    ':name_normalized' => [$nameNormalized, SQLITE3_TEXT],
                    ':enabled' => [$enabled && !$arrivesOff ? 1 : 0, SQLITE3_INTEGER],
                    ':config_json' => [$configJson, SQLITE3_TEXT],
                    // The last-run counters describe runs on the exporting installation.
                    ':stats_json' => ['{}', SQLITE3_TEXT],
                    ':created_at' => [Cast::toString($row['created_at'] ?? '') ?: $now, SQLITE3_TEXT],
                    ':updated_at' => [$now, SQLITE3_TEXT],
                ],
                'import definition',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($insert->isFailure()) {
                return $insert;
            }
            $definitionId = (int) $this->db->lastInsertRowID();
            $definitionIdMap[Cast::toInt($row['id'] ?? null)] = $definitionId;
            if ($arrivesOff) {
                $switchedOff->addRule($definitionId, $name);
            } elseif ($enabled && $kind === 'rule') {
                $queued = $this->ruleRepository->queueFullReconcile($definitionId);
                if ($queued->isFailure()) {
                    return $queued;
                }
            }
            $import->added(TitleTagImportTally::DEFINITIONS);
        }

        foreach ($junctionRows as $row) {
            $definitionId = $definitionIdMap[Cast::toInt($row['definition_id'] ?? null)] ?? null;
            $tagId = $tagIdMap[Cast::toInt($row['tag_id'] ?? null)] ?? null;
            if ($definitionId === null || $tagId === null) {
                continue; // belongs to a definition this import did not create, or a tag outside the file
            }
            $link = $this->runner->execute(
                'INSERT OR IGNORE INTO tag_definition_tags (definition_id, tag_id)
                 VALUES (:definition_id, :tag_id)',
                [
                    ':definition_id' => [$definitionId, SQLITE3_INTEGER],
                    ':tag_id' => [$tagId, SQLITE3_INTEGER],
                ],
                'import definition tag',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($link->isFailure()) {
                return $link;
            }
        }

        return Result::success('Rules and policies imported.', LogLevel::Debug);
    }

    /**
     * The settings to store for an imported rule: the starter's present form for an unchanged copy
     * of an earlier form of a starter rule, and the file's own settings for any other rule.
     *
     * This installation upgraded its own copies at the first start after the starter changed, and
     * no later start upgrades them again, so a copy a file written before that brings would keep
     * the earlier form for good. The file's `starter_copies_version` says how far the installation
     * that wrote it had upgraded, and a file from before it was recorded counts as 0.
     *
     * @return Result<string>
     */
    private function presentStarterForm(string $name, string $configJson, int $starterCopiesVersion): Result
    {
        $present = $this->starterCopies->presentFormOf($name, Cast::toStringKeyedArray(Json::decodeArrayOrEmpty($configJson)), $starterCopiesVersion);
        if ($present->isFailure()) {
            return $present;
        }
        $form = $present->getValue();
        $encoded = is_array($form) ? Json::encodeValue($form) : null;

        return Result::successWithString($encoded ?? $configJson, 'The imported rule\'s settings were read.', LogLevel::Debug);
    }

    /**
     * A rule's settings with the ids here of the libraries its conditions name, and why they cannot
     * be used. The rule without such a condition tags more titles.
     *
     * @return array{config: string, problem: string|null}
     */
    private static function withLocalLibraries(string $configJson, ReferenceIndex $index): array
    {
        $config = Json::decodeArrayOrEmpty($configJson);
        if (!is_array($config['conditions'] ?? null)) {
            return ['config' => $configJson, 'problem' => null];
        }
        ['rules' => $conditions, 'problem' => $problem] = LibraryRuleReferences::readRules($config['conditions'], $index, true);

        return [
            'config' => $conditions === $config['conditions'] ? $configJson : Json::encodeValue(array_replace($config, ['conditions' => $conditions])) ?? $configJson,
            'problem' => $problem,
        ];
    }

    /**
     * Why a rule's conditions or a policy's settings cannot be read, as the end of a sentence, or
     * null when they can.
     */
    private function unreadableSettings(string $kind, string $configJson): ?string
    {
        $config = Json::decodeValue($configJson, $jsonError);
        if ($jsonError !== null || !is_array($config)) {
            return $kind === 'rule' ? 'its conditions cannot be read.' : 'its settings cannot be read.';
        }
        if ($kind !== 'rule') {
            return null;
        }
        if (!in_array($config['assignment_mode'] ?? null, TitleTagRuleService::ASSIGNMENT_MODES, true)
            || !in_array($config['file_match_mode'] ?? null, TitleTagRuleService::FILE_MATCH_MODES, true)) {
            return 'it does not say which files it matches or what it does with them.';
        }
        $read = $this->ruleConditionValidator->validateStored($config['conditions'] ?? null);

        return $read->isFailure() ? 'its conditions cannot be read. ' . ReaderMessage::of($read) : null;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<int, int> $tagIdMap
     * @param array<string, array{id: int, type: string}> $connections
     * @return Result<null>
     */
    private function importLinks(array $rows, array $tagIdMap, array $connections, TitleTagImportTally $import): Result
    {
        foreach ($rows as $row) {
            $tagId = $tagIdMap[Cast::toInt($row['tag_id'] ?? null)] ?? null;
            if ($tagId === null) {
                continue; // its local tag is outside the file
            }
            $direction = strtolower(trim(Cast::toString($row['direction'] ?? '')));
            if (!in_array($direction, self::DIRECTIONS, true)) {
                return self::refuse(sprintf('The export contains a link with an unknown direction "%s".', $direction));
            }
            $remoteKey = trim(Cast::toString($row['remote_key'] ?? ''));
            if ($remoteKey === '') {
                return self::refuse('The export contains a link with no connection tag.');
            }
            $connection = $this->connectionFor($row, TitleTagImportTally::LINKS, $connections, $import);
            if ($connection->isFailure()) {
                return $connection;
            }
            $connectionId = $connection->getValue();
            if ($connectionId === null) {
                continue;
            }
            $type = self::connectionType($row);

            $canonical = $this->integrationService->canonicalRemoteKey($type, $connectionId, $remoteKey);
            if ($canonical->isFailure()) {
                return $canonical;
            }
            $key = $canonical->getValue();
            $linked = $this->integrationService->mappingIdFor($connectionId, $key);
            if ($linked->isFailure()) {
                return $linked;
            }
            if ($linked->getValue() > 0) {
                continue;
            }
            // A Sonarr, Radarr, or Lidarr link keeps the name the file gives it, so a catalog
            // that names the number otherwise holds the link until a person keeps the new name
            // or links another connection tag, as HeldTagLink says. A Plex link is keyed by its name
            // and takes the catalog's spelling of it, and a link with no name in the file takes
            // the catalog's name.
            $known = $this->integrationService->remoteNameFor($type, $connectionId, $key);
            if ($known->isFailure()) {
                return $known;
            }
            $catalogName = $known->getValue();
            $fileName = trim(Cast::toString($row['remote_name'] ?? ''));
            $remoteName = match (true) {
                MediaServerService::tryFrom($type) === null && $fileName !== '' => $fileName,
                $catalogName !== '' && $catalogName !== $key => $catalogName,
                default => $fileName ?: $catalogName,
            };

            $now = DbClock::now();
            $insert = $this->runner->execute(
                'INSERT INTO tag_mappings (direction, connection_id, remote_key, remote_name,
                                           tag_id, enabled, created_at, updated_at)
                 VALUES (:direction, :connection_id, :remote_key, :remote_name,
                         :tag_id, :enabled, :created_at, :updated_at)',
                [
                    ':direction' => [$direction, SQLITE3_TEXT],
                    ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                    ':remote_key' => [$key, SQLITE3_TEXT],
                    ':remote_name' => [$remoteName, SQLITE3_TEXT],
                    ':tag_id' => [$tagId, SQLITE3_INTEGER],
                    ':enabled' => [Cast::toInt($row['enabled'] ?? null) === 0 ? 0 : 1, SQLITE3_INTEGER],
                    ':created_at' => [Cast::toString($row['created_at'] ?? '') ?: $now, SQLITE3_TEXT],
                    ':updated_at' => [$now, SQLITE3_TEXT],
                ],
                'import link',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($insert->isFailure()) {
                return $insert;
            }
            $import->added(TitleTagImportTally::LINKS);
        }

        return Result::success('Links imported.', LogLevel::Debug);
    }

    /**
     * Adds each former link whose connection here holds no former link under the same name.
     * A former link here was written by this installation, so it wins over the file's.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<int, int> $tagIdMap
     * @param array<string, array{id: int, type: string}> $connections
     * @return Result<null>
     */
    private function importFormerLinks(array $rows, array $tagIdMap, array $connections, TitleTagImportTally $import): Result
    {
        foreach ($rows as $row) {
            $tagId = $tagIdMap[Cast::toInt($row['tag_id'] ?? null)] ?? null;
            if ($tagId === null) {
                continue; // its local tag is outside the file
            }
            $remoteName = trim(Cast::toString($row['remote_name'] ?? ''));
            if ($remoteName === '') {
                return self::refuse('The export contains an earlier tag with no connection tag name.');
            }
            $connection = $this->connectionFor($row, TitleTagImportTally::FORMER_LINKS, $connections, $import);
            if ($connection->isFailure()) {
                return $connection;
            }
            $connectionId = $connection->getValue();
            if ($connectionId === null) {
                continue;
            }

            $insert = $this->runner->execute(
                'INSERT OR IGNORE INTO tag_former_links (connection_id, remote_name, tag_id, created_at)
                 SELECT :connection_id, :remote_name, :tag_id, :created_at
                  WHERE NOT EXISTS (SELECT 1 FROM tag_former_links
                      WHERE connection_id = :connection_id
                        AND UNICODE_LOWER(remote_name) = UNICODE_LOWER(:remote_name))',
                [
                    ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                    ':remote_name' => [$remoteName, SQLITE3_TEXT],
                    ':tag_id' => [$tagId, SQLITE3_INTEGER],
                    ':created_at' => [Cast::toString($row['created_at'] ?? '') ?: DbClock::now(), SQLITE3_TEXT],
                ],
                'import former link',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($insert->isFailure()) {
                return $insert;
            }
            if ($insert->getValue() > 0) {
                $import->added(TitleTagImportTally::FORMER_LINKS);
            }
        }

        return Result::success('Former links imported.', LogLevel::Debug);
    }

    /**
     * Saves the file's sync settings for each connection here whose settings are the defaults.
     *
     * A connection a reconcile has run over holds a row of the defaults, so the row alone does
     * not mean the user chose them.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, array{id: int, type: string}> $connections
     * @return Result<null>
     */
    private function importSyncSettings(
        array $rows,
        array $connections,
        TitleTagImportTally $import,
        bool $keepSwitches,
        TitleTagImportSwitchedOff $switchedOff,
    ): Result {
        foreach ($rows as $row) {
            $connection = $this->connectionFor($row, TitleTagImportTally::SETTINGS, $connections, $import);
            if ($connection->isFailure()) {
                return $connection;
            }
            $connectionId = $connection->getValue();
            if ($connectionId === null) {
                continue;
            }
            $current = $this->tagSyncSettingsService->connection($connectionId, includeDisabled: true);
            if ($current->isFailure()) {
                return $current;
            }
            if (!$current->getValue()->settings->sameSettingsAs(TagSyncSettings::defaults($connectionId))) {
                continue;
            }

            $input = [];
            foreach (self::SYNC_SETTING_COLUMNS as $column => $key) {
                if (array_key_exists($column, $row)) {
                    $input[$key] = $row[$column];
                }
            }
            $connectionKey = Cast::toString($row['connection_key'] ?? '');
            if (array_key_exists('filters', $input)) {
                $filters = self::filterRows($input['filters']);
                if ($filters === null) {
                    return self::refuse(sprintf('The sync filters of the connection %s are not a list.', $connectionKey));
                }
                $input['filters'] = $filters;
            }
            $saved = $this->tagSyncSettingsService->saveImported($connectionId, $input, !$keepSwitches);
            if ($saved->isFailure()) {
                return self::refuse(sprintf(
                    'The sync settings of the connection %s cannot be imported. %s',
                    $connectionKey,
                    ReaderMessage::of($saved),
                ), $saved);
            }
            if (!$keepSwitches && $saved->getValue()->schedule === TagSyncSchedule::Own) {
                $switchedOff->addOwnSchedule($connectionId, $current->getValue()->name);
            }
            $import->added(TitleTagImportTally::SETTINGS);
        }

        return Result::success('Sync settings imported.', LogLevel::Debug);
    }

    /**
     * Adds each skipped app tag that is neither skipped nor linked on its connection here.
     * A link here is the user's explicit choice, so it wins over a skip from the file.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, array{id: int, type: string}> $connections
     * @return Result<null>
     */
    private function importSkips(array $rows, array $connections, TitleTagImportTally $import): Result
    {
        foreach ($rows as $row) {
            $kind = Cast::toString($row['skip_kind'] ?? '');
            if (!in_array($kind, self::SKIP_KINDS, true)) {
                return self::refuse(sprintf('The export contains a skipped connection tag with an unknown reason "%s".', $kind));
            }
            $remoteKey = trim(Cast::toString($row['remote_key'] ?? ''));
            if ($remoteKey === '') {
                return self::refuse('The export contains a skipped connection tag with no key.');
            }
            $connection = $this->connectionFor($row, TitleTagImportTally::SKIPS, $connections, $import);
            if ($connection->isFailure()) {
                return $connection;
            }
            $connectionId = $connection->getValue();
            if ($connectionId === null) {
                continue;
            }
            $type = self::connectionType($row);

            $canonical = $this->integrationService->canonicalRemoteKey($type, $connectionId, $remoteKey);
            if ($canonical->isFailure()) {
                return $canonical;
            }
            $key = $canonical->getValue();
            $linked = $this->integrationService->mappingIdFor($connectionId, $key);
            if ($linked->isFailure()) {
                return $linked;
            }
            if ($linked->getValue() > 0) {
                continue;
            }

            $insert = $this->runner->execute(
                'INSERT OR IGNORE INTO tag_remote_skips (connection_id, remote_key, skip_kind, created_at)
                 SELECT :connection_id, :remote_key, :skip_kind, :created_at
                  WHERE NOT EXISTS (SELECT 1 FROM tag_remote_skips
                      WHERE connection_id = :connection_id
                        AND UNICODE_LOWER(remote_key) = UNICODE_LOWER(:remote_key))',
                [
                    ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                    ':remote_key' => [$key, SQLITE3_TEXT],
                    ':skip_kind' => [$kind, SQLITE3_TEXT],
                    ':created_at' => [Cast::toString($row['created_at'] ?? '') ?: DbClock::now(), SQLITE3_TEXT],
                ],
                'import skip',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($insert->isFailure()) {
                return $insert;
            }
            if ($insert->getValue() > 0) {
                $import->added(TitleTagImportTally::SKIPS);
            }
        }

        return Result::success('Skipped connection tags imported.', LogLevel::Debug);
    }

    /**
     * The id of the connection here with the row's config key and type, or null when there
     * is none. A key held by a connection of another type is no match, because the remote key
     * names a different tag in another app.
     *
     * @param array<string, mixed> $row
     * @param array<string, array{id: int, type: string}> $connections
     * @return Result<int|null>
     */
    private function connectionFor(array $row, string $section, array $connections, TitleTagImportTally $import): Result
    {
        $what = TitleTagImportTally::rowNoun($section);
        $type = self::connectionType($row);
        if (!in_array($type, $this->integrationService->providers(), true)) {
            return self::refuse(sprintf('The export contains %s for an unknown kind of connection, "%s".', $what, $type));
        }
        $key = trim(Cast::toString($row['connection_key'] ?? ''));
        if ($key === '') {
            return self::refuse(sprintf('The export contains %s with no connection.', $what));
        }

        $connection = $connections[$key] ?? null;
        if ($connection === null || $connection['type'] !== $type) {
            $import->leftOut($section, $key);

            return Result::successWithNullableInt(null, 'No connection here takes ' . $key . '.', LogLevel::Debug);
        }

        return Result::successWithNullableInt($connection['id'], 'Connection found for ' . $key . '.', LogLevel::Debug);
    }

    /**
     * Why an imported archived tag was archived. A tag its app deleted keeps that reason and
     * names the connection here with the same config key and type, or none when no connection
     * here matches. Any other archive, or one from a file that records no reason, is the user's.
     *
     * @param array<string, mixed> $row
     * @param array<string, array{id: int, type: string}> $connections
     * @return array{0: string, 1: int|null}
     */
    private static function archiveReason(array $row, array $connections): array
    {
        if (Cast::toString($row['archive_kind'] ?? '') !== 'remote_deleted') {
            return ['user', null];
        }
        $connection = $connections[trim(Cast::toString($row['archive_connection_key'] ?? ''))] ?? null;
        $type = strtolower(trim(Cast::toString($row['archive_connection_type'] ?? '')));

        return ['remote_deleted', $connection !== null && $connection['type'] === $type ? $connection['id'] : null];
    }

    /** @param array<string, mixed> $row */
    private static function connectionType(array $row): string
    {
        return strtolower(trim(Cast::toString($row['connection_type'] ?? '')));
    }

    /**
     * Filter rows stored as a JSON list, or null when the value is not one. Empty text is no
     * filters.
     *
     * @return array<int|string, mixed>|null
     */
    private static function filterRows(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value;
        }
        $text = trim(Cast::toString($value ?? ''));
        if ($text === '') {
            return [];
        }
        if (!Json::isValid($text)) {
            return null;
        }
        $decoded = Json::decodeArrayOrEmpty($text);

        return $decoded === [] && $text !== '[]' && $text !== '{}' ? null : $decoded;
    }

    /**
     * @param Result<mixed>|null $cause
     * @return Result<never>
     */
    private static function refuse(string $message, ?Result $cause = null): Result
    {
        if ($cause === null) {
            return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        // A failure under the refusal that is no refusal itself keeps its row.
        $level = $cause->isInvalidArgumentFailure() ? LogLevel::Notice : LogLevel::Error;

        return Result::invalidArgumentFailure($message, $level)->withCause($cause)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * An `IN (…)` list of bound placeholders for a set of integer ids.
     *
     * @param non-empty-list<int> $ids
     * @return array{0: string, 1: array<string, array{0: mixed, 1: int}>}
     */
    private static function inClause(array $ids): array
    {
        $in = SqlFragment::placeholders($ids, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        return ['(' . $in->sql . ')', $in->bindings];
    }

    /**
     * A section's rows, keeping only the array-shaped ones.
     *
     * @param array<array-key, mixed> $payload
     * @return list<array<string, mixed>>
     */
    private static function rowList(array $payload, string $section): array
    {
        $rows = $payload[$section] ?? [];
        if (!is_array($rows)) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * A binding for a column whose empty state is NULL. A NULL `tags.color` means the accent
     * and a NULL `tags.icon` means no icon, where an empty string would read as a choice.
     *
     * @return array{0: mixed, 1: int}
     */
    private static function nullableTextBinding(mixed $value): array
    {
        $text = trim(Cast::toString($value ?? ''));

        return $text === '' ? [null, SQLITE3_NULL] : [$text, SQLITE3_TEXT];
    }
}
