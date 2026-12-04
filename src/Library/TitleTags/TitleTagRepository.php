<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Library\TitleTags\Models\TitleTag;
use App\Library\TitleTags\Models\TitleTagUsage;

/** Persistence for the canonical first-party title-tag catalog. */
final class TitleTagRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /** @return Result<list<TitleTagUsage>> */
    public function listCatalog(bool $includeArchived = true): Result
    {
        $where = $includeArchived ? '' : 'WHERE t.is_archived = 0';
        $result = $this->runner->fetchAll(
            "SELECT t.*,
                    COUNT(DISTINCT mtt.media_title_id) AS effective_title_count,
                    SUM(CASE WHEN mtt.source_kind = 'manual' THEN 1 ELSE 0 END) AS manual_assignment_count,
                    SUM(CASE WHEN mtt.source_kind = 'rule' THEN 1 ELSE 0 END) AS rule_assignment_count,
                    SUM(CASE WHEN mtt.source_kind = 'integration' THEN 1 ELSE 0 END) AS integration_assignment_count
               FROM tags t
               LEFT JOIN media_title_tags mtt ON mtt.tag_id = t.id
               {$where}
              GROUP BY t.id
              ORDER BY t.is_archived, t.sort_order, t.label_normalized",
            [],
            'listCatalog',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        return Result::successWithArray(
            array_map(TitleTagUsage::fromRow(...), $result->getValue()),
            'Catalog loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<list<TitleTag>> */
    public function listAssignable(): Result
    {
        $result = $this->runner->fetchAll(
            'SELECT * FROM tags WHERE is_archived = 0 ORDER BY sort_order, label_normalized',
            [],
            'listAssignable',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        return Result::successWithArray(
            array_map(TitleTag::fromRow(...), $result->getValue()),
            'Assignable tags loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<list<TitleTag>> the archived tags, which no menu offers */
    public function listArchived(): Result
    {
        $result = $this->runner->fetchAll(
            'SELECT * FROM tags WHERE is_archived = 1 ORDER BY label_normalized',
            [],
            'listArchived',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        return Result::successWithArray(
            array_map(TitleTag::fromRow(...), $result->getValue()),
            'Archived tags loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TitleTag|null> */
    public function findById(int $id): Result
    {
        $result = $this->runner->fetchOne(
            'SELECT * FROM tags WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'findById',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }
        if ($result->getValue() === null) {
            return Result::successWithNullableObject(
                null,
                TitleTag::class,
                'Tag not found.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(
            TitleTag::fromRow($result->getValue()),
            'Tag loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TitleTag|null> */
    public function findByKey(string $tagKey): Result
    {
        $result = $this->runner->fetchOne(
            'SELECT * FROM tags WHERE tag_key = :tag_key',
            [':tag_key' => [$tagKey, SQLITE3_TEXT]],
            'findByKey',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }
        if ($result->getValue() === null) {
            return Result::successWithNullableObject(
                null,
                TitleTag::class,
                'Tag not found.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(
            TitleTag::fromRow($result->getValue()),
            'Tag loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<array<string, int>> Stable tag_key to integer id lookup. */
    public function loadKeyToIdMap(bool $includeArchived = true): Result
    {
        $where = $includeArchived ? '' : ' WHERE is_archived = 0';
        $result = $this->runner->fetchAll(
            'SELECT id, tag_key FROM tags' . $where,
            [],
            'loadKeyToIdMap',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $map = [];
        foreach ($result->getValue() as $row) {
            $key = is_string($row['tag_key'] ?? null) ? $row['tag_key'] : '';
            $id = RowCast::int($row['id'] ?? null);
            if ($key !== '' && $id > 0) {
                $map[$key] = $id;
            }
        }

        return Result::successWithArray($map, 'Tag key map loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TitleTag> */
    public function create(
        string $label,
        string $labelNormalized,
        string $description,
        ?string $color,
        ?string $icon,
        ?int $createdBySyncConnectionId = null,
        bool $followGroupColor = false,
        bool $followGroupIcon = false,
        bool $showInMediaPanel = true,
    ): Result {
        $duplicate = $this->runner->exists(
            'SELECT 1 FROM tags WHERE label_normalized = :label_normalized',
            [':label_normalized' => [$labelNormalized, SQLITE3_TEXT]],
            'create duplicate check',
            LogCategory::forClass(self::class),
        );
        if ($duplicate->isFailure()) {
            return $duplicate;
        }
        if ($duplicate->getValue()) {
            return Result::invalidArgumentFailure('A title tag with that label already exists.');
        }

        $tagKeyResult = $this->generateUniqueTagKey($label);
        if ($tagKeyResult->isFailure()) {
            return $tagKeyResult;
        }

        $now = DbClock::now();
        $insert = $this->runner->execute(
            'INSERT INTO tags
                (tag_key, label, label_normalized, description, color, icon, created_by_sync_connection_id, created_at, updated_at,
                 follow_group_color, follow_group_icon, show_in_media_panel)
             VALUES
                (:tag_key, :label, :label_normalized, :description, :color, :icon, :created_by_sync_connection_id, :created_at, :updated_at,
                 :follow_group_color, :follow_group_icon, :show_in_media_panel)',
            [
                ':tag_key'          => [$tagKeyResult->getValue(), SQLITE3_TEXT],
                ':label'            => [$label, SQLITE3_TEXT],
                ':label_normalized' => [$labelNormalized, SQLITE3_TEXT],
                ':description'      => [$description, SQLITE3_TEXT],
                ':color'            => [$color, $color === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':icon'             => [$icon, $icon === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':created_by_sync_connection_id' => [$createdBySyncConnectionId, $createdBySyncConnectionId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':follow_group_color' => [(int) $followGroupColor, SQLITE3_INTEGER],
                ':follow_group_icon' => [(int) $followGroupIcon, SQLITE3_INTEGER],
                ':show_in_media_panel' => [(int) $showInMediaPanel, SQLITE3_INTEGER],
                ':created_at'       => [$now, SQLITE3_TEXT],
                ':updated_at'       => [$now, SQLITE3_TEXT],
            ],
            'create',
            LogCategory::forClass(self::class),
        );
        if ($insert->isFailure()) {
            return $insert;
        }

        $created = $this->findById($this->db->lastInsertRowID());
        if ($created->isFailure()) {
            return $created;
        }
        if ($created->getValue() === null) {
            return Result::databaseFailure('Created tag could not be reloaded.')->withFailureReason(MessageAudience::Reader)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject($created->getValue(), 'Title tag created.');
    }

    /** @return Result<TitleTag> */
    public function update(
        int $id,
        string $label,
        string $labelNormalized,
        string $description,
        ?string $color,
        ?string $icon,
        int $sortOrder,
        ?bool $followGroupColor = null,
        ?bool $followGroupIcon = null,
        ?bool $showInMediaPanel = null,
    ): Result {
        $duplicate = $this->runner->exists(
            'SELECT 1 FROM tags WHERE label_normalized = :label_normalized AND id <> :id',
            [
                ':label_normalized' => [$labelNormalized, SQLITE3_TEXT],
                ':id'               => [$id, SQLITE3_INTEGER],
            ],
            'update duplicate check',
            LogCategory::forClass(self::class),
        );
        if ($duplicate->isFailure()) {
            return $duplicate;
        }
        if ($duplicate->getValue()) {
            return Result::invalidArgumentFailure('A title tag with that label already exists.');
        }

        $update = $this->runner->execute(
            'UPDATE tags
                SET label = :label,
                    label_normalized = :label_normalized,
                    description = :description,
                    color = CASE WHEN COALESCE(:follow_group_color, follow_group_color) = 1
                        THEN (SELECT color FROM tag_groups WHERE id = tags.group_id) ELSE :color END,
                    icon = CASE WHEN COALESCE(:follow_group_icon, follow_group_icon) = 1
                        THEN (SELECT icon FROM tag_groups WHERE id = tags.group_id) ELSE :icon END,
                    follow_group_color = COALESCE(:follow_group_color, follow_group_color),
                    follow_group_icon = COALESCE(:follow_group_icon, follow_group_icon),
                    show_in_media_panel = COALESCE(:show_in_media_panel, show_in_media_panel),
                    sort_order = :sort_order,
                    updated_at = :updated_at
              WHERE id = :id',
            [
                ':label'            => [$label, SQLITE3_TEXT],
                ':label_normalized' => [$labelNormalized, SQLITE3_TEXT],
                ':description'      => [$description, SQLITE3_TEXT],
                ':color'            => [$color, $color === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':icon'             => [$icon, $icon === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':follow_group_color' => [$followGroupColor === null ? null : (int) $followGroupColor, $followGroupColor === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':follow_group_icon' => [$followGroupIcon === null ? null : (int) $followGroupIcon, $followGroupIcon === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':show_in_media_panel' => [$showInMediaPanel === null ? null : (int) $showInMediaPanel, $showInMediaPanel === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':sort_order'       => [$sortOrder, SQLITE3_INTEGER],
                ':updated_at'       => [DbClock::now(), SQLITE3_TEXT],
                ':id'               => [$id, SQLITE3_INTEGER],
            ],
            'update',
            LogCategory::forClass(self::class),
        );
        if ($update->isFailure()) {
            return $update;
        }

        $tag = $this->findById($id);
        if ($tag->isFailure()) {
            return $tag;
        }
        if ($tag->getValue() === null) {
            return Result::invalidArgumentFailure('Title tag not found.');
        }

        return Result::successWithObject($tag->getValue(), 'Title tag updated.');
    }

    /**
     * Changes panel visibility for selected active tags.
     * @param list<int> $ids
     * @return Result<int>
     */
    public function setPanelVisibilityMany(array $ids, bool $shown): Result
    {
        $changed = 0;
        foreach (array_chunk($ids, SettingsRegistry::TITLE_TAG_SELECTION_CHUNK_SIZE) as $chunk) {
            $placeholders = [];
            $bindings = [
                ':shown' => [(int) $shown, SQLITE3_INTEGER],
                ':updated_at' => [DbClock::now(), SQLITE3_TEXT],
            ];
            foreach ($chunk as $index => $id) {
                $placeholder = ':id' . $index;
                $placeholders[] = $placeholder;
                $bindings[$placeholder] = [$id, SQLITE3_INTEGER];
            }
            /* sql-identifier: bound placeholders for selected tag ids */
            $saved = $this->runner->execute(
                'UPDATE tags SET show_in_media_panel = :shown, updated_at = :updated_at'
                . ' WHERE id IN (' . implode(', ', $placeholders) . ') AND is_archived = 0 AND show_in_media_panel <> :shown',
                $bindings,
                'setPanelVisibilityMany',
                LogCategory::forClass(self::class),
            );
            if ($saved->isFailure()) {
                return $saved;
            }
            $changed += $saved->getValue();
        }

        return Result::successWithInt($changed, 'Media Panel visibility saved.', $changed === 0 ? LogLevel::Debug : LogLevel::Info);
    }

    /** Whether a normalized label belongs to no other tag.
     * @return Result<bool>
     */
    public function labelAvailable(string $normalized, int $exceptId): Result
    {
        $taken = $this->runner->exists(
            'SELECT 1 FROM tags WHERE label_normalized = :label_normalized AND id <> :id',
            [
                ':label_normalized' => [$normalized, SQLITE3_TEXT],
                ':id' => [$exceptId, SQLITE3_INTEGER],
            ],
            'tag label availability',
            LogCategory::forClass(self::class),
        );

        return $taken->isFailure()
            ? $taken
            : Result::successWithBool(!$taken->getValue(), 'Tag label availability checked.', LogLevel::Debug);
    }

    /**
     * Writes validated bulk appearance choices while resolving group values at save time.
     *
     * @param list<int> $ids
     * @return Result<int>
     */
    public function setAppearanceMany(array $ids, string $colorAction, ?string $color, string $iconAction, ?string $icon, ?bool $showInMediaPanel = null): Result
    {
        $assignments = [];
        $values = [':updated_at' => [DbClock::now(), SQLITE3_TEXT]];
        if ($showInMediaPanel !== null) {
            $assignments[] = 'show_in_media_panel = :show_in_media_panel';
            $values[':show_in_media_panel'] = [(int) $showInMediaPanel, SQLITE3_INTEGER];
        }
        if ($colorAction !== 'keep') {
            $assignments[] = 'follow_group_color = ' . ($colorAction === 'group' ? '1' : '0');
            $assignments[] = 'color = ' . match ($colorAction) {
                'group' => '(SELECT color FROM tag_groups WHERE id = tags.group_id)',
                'set' => ':color',
                default => 'NULL',
            };
            if ($colorAction === 'set') {
                $values[':color'] = [$color, SQLITE3_TEXT];
            }
        }
        if ($iconAction !== 'keep') {
            $assignments[] = 'follow_group_icon = ' . ($iconAction === 'group' ? '1' : '0');
            $assignments[] = 'icon = ' . match ($iconAction) {
                'group' => '(SELECT icon FROM tag_groups WHERE id = tags.group_id)',
                'set' => ':icon',
                default => 'NULL',
            };
            if ($iconAction === 'set') {
                $values[':icon'] = [$icon, SQLITE3_TEXT];
            }
        }
        $assignments[] = 'updated_at = :updated_at';
        $changed = 0;
        foreach (array_chunk($ids, SettingsRegistry::TITLE_TAG_SELECTION_CHUNK_SIZE) as $chunk) {
            $placeholders = [];
            $bindings = $values;
            foreach ($chunk as $index => $id) {
                $placeholder = ':id' . $index;
                $placeholders[] = $placeholder;
                $bindings[$placeholder] = [$id, SQLITE3_INTEGER];
            }
            /* sql-identifier: bound placeholders for selected tag ids */
            $saved = $this->runner->execute(
                sprintf(
                    'UPDATE tags SET %s WHERE id IN (%s) AND is_archived = 0',
                    implode(', ', $assignments),
                    implode(', ', $placeholders),
                ),
                $bindings,
                'setAppearanceMany',
                LogCategory::forClass(self::class),
            );
            if ($saved->isFailure()) {
                return $saved;
            }
            $changed += $saved->getValue();
        }

        return Result::successWithInt($changed, sprintf('Appearance set for %s tag(s).', CountFormatter::format($changed)), $changed === 0 ? LogLevel::Debug : LogLevel::Info);
    }

    /**
     * Archives a tag as the user's choice, or restores it. A restore clears when and why the
     * tag was archived, and queues each rule that is on and gives the tag over every title,
     * because the rule gave it to no title while it was archived.
     *
     * @return Result<int>
     */
    public function setArchived(int $id, bool $archived): Result
    {
        $now = DbClock::now();

        $written = $this->runner->execute(
            'UPDATE tags
                SET is_archived = :is_archived,
                    archived_at = :archived_at,
                    archive_kind = :archive_kind,
                    archive_connection_id = NULL,
                    updated_at = :updated_at
              WHERE id = :id',
            [
                ':is_archived'  => [$archived ? 1 : 0, SQLITE3_INTEGER],
                ':archived_at'  => $archived ? [$now, SQLITE3_TEXT] : [null, SQLITE3_NULL],
                ':archive_kind' => $archived ? ['user', SQLITE3_TEXT] : [null, SQLITE3_NULL],
                ':updated_at'   => [$now, SQLITE3_TEXT],
                ':id'           => [$id, SQLITE3_INTEGER],
            ],
            'setArchived',
            LogCategory::forClass(self::class),
        );
        if ($written->isFailure() || $archived) {
            return $written;
        }
        $queued = $this->queueRulesOf([$id]);

        return $queued->isFailure() ? $queued : $written;
    }

    /**
     * Archives many tags as the user's choice, or restores them, in chunks the caller wraps
     * in one transaction.
     *
     * A tag already in the requested state is left alone, so archiving again never replaces
     * why and when an app's deletion archived it.
     *
     * @param list<int> $ids
     * @return Result<int> Tags whose state changed.
     */
    public function setArchivedMany(array $ids, bool $archived): Result
    {
        $now = DbClock::now();
        $changed = 0;
        foreach (array_chunk($ids, SettingsRegistry::TITLE_TAG_SELECTION_CHUNK_SIZE) as $chunk) {
            $placeholders = [];
            $bindings = [
                ':is_archived'  => [$archived ? 1 : 0, SQLITE3_INTEGER],
                ':archived_at'  => $archived ? [$now, SQLITE3_TEXT] : [null, SQLITE3_NULL],
                ':archive_kind' => $archived ? ['user', SQLITE3_TEXT] : [null, SQLITE3_NULL],
                ':updated_at'   => [$now, SQLITE3_TEXT],
            ];
            foreach ($chunk as $index => $id) {
                $placeholder = ':id' . $index;
                $placeholders[] = $placeholder;
                $bindings[$placeholder] = [$id, SQLITE3_INTEGER];
            }
            /* sql-identifier: a run of named placeholders, one per bound tag id */
            $result = $this->runner->execute(
                sprintf(
                    'UPDATE tags
                        SET is_archived = :is_archived,
                            archived_at = :archived_at,
                            archive_kind = :archive_kind,
                            archive_connection_id = NULL,
                            updated_at = :updated_at
                      WHERE id IN (%s) AND is_archived <> :is_archived',
                    implode(', ', $placeholders),
                ),
                $bindings,
                'setArchivedMany',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $changed += $result->getValue();
        }
        if (!$archived && $changed > 0) {
            $queued = $this->queueRulesOf($ids);
            if ($queued->isFailure()) {
                return $queued;
            }
        }

        return Result::successWithInt($changed, 'Title tags archived or restored.', LogLevel::Debug);
    }

    /**
     * Queues each rule that is on and gives one of `$tagIds` over every title, with the full
     * row of the rule queue that {@see TitleTagRuleRepository::queueFullReconcile()} writes.
     *
     * @param list<int> $tagIds
     * @return Result<int>
     */
    private function queueRulesOf(array $tagIds): Result
    {
        /* sql-identifier: TitleTagRuleRepository spells the queue key from the literal column it is given */
        return $this->runner->execute(
            "INSERT OR IGNORE INTO tag_definition_titles (definition_id, media_title_id, kind, dedupe_key, created_at)
             SELECT d.id, NULL, 'queued', " . TitleTagRuleRepository::fullQueueKeySql('d.id') . ", :created_at
               FROM tag_definitions d
              WHERE d.kind = 'rule' AND d.enabled = 1
                AND d.id IN (SELECT dt.definition_id FROM tag_definition_tags dt
                              WHERE dt.tag_id IN (SELECT value FROM json_each(:tag_ids)))",
            [
                ':created_at' => [DbClock::now(), SQLITE3_TEXT],
                ':tag_ids' => [(string) Json::encodeValue(array_values($tagIds)), SQLITE3_TEXT],
            ],
            'queue the rules of restored tags',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Archives a tag because the app behind one connection deleted its remote tag, under
     * docs/TITLE_TAG_SYNC.md "Skips, unlinking and remote deletion".
     *
     * @return Result<int>
     */
    public function archiveAsRemoteDeleted(int $id, int $connectionId): Result
    {
        $now = DbClock::now();

        return $this->runner->execute(
            "UPDATE tags
                SET is_archived = 1,
                    archived_at = :archived_at,
                    archive_kind = 'remote_deleted',
                    archive_connection_id = :connection_id,
                    updated_at = :updated_at
              WHERE id = :id",
            [
                ':archived_at'   => [$now, SQLITE3_TEXT],
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':updated_at'    => [$now, SQLITE3_TEXT],
                ':id'            => [$id, SQLITE3_INTEGER],
            ],
            'archiveAsRemoteDeleted',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<int> */
    public function delete(int $id): Result
    {
        // A caller runs this inside the shared media transaction, in TitleTagDeleteService
        // or TitleTagService::merge(), having removed or moved every row that names the tag,
        // so the tag row is all that is left.
        return $this->runner->execute(
            'DELETE FROM tags WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'delete',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<int> */
    public function moveAutomationDependencies(
        int $sourceTagId,
        int $targetTagId,
        string $sourceTagKey,
        string $targetTagKey,
    ): Result {
        // One junction serves rules and policies alike, so the merge is a single re-point
        // rather than a per-table sweep.
        $insert = $this->runner->execute(
            'INSERT OR IGNORE INTO tag_definition_tags (definition_id, tag_id)
             SELECT definition_id, :target_id FROM tag_definition_tags WHERE tag_id = :source_id',
            [
                ':source_id' => [$sourceTagId, SQLITE3_INTEGER],
                ':target_id' => [$targetTagId, SQLITE3_INTEGER],
            ],
            'move automation junction',
            LogCategory::forClass(self::class),
        );
        if ($insert->isFailure()) {
            return $insert;
        }
        $delete = $this->runner->execute(
            'DELETE FROM tag_definition_tags WHERE tag_id = :source_id',
            [':source_id' => [$sourceTagId, SQLITE3_INTEGER]],
            'delete old automation junction',
            LogCategory::forClass(self::class),
        );
        if ($delete->isFailure()) {
            return $delete;
        }
        $changed = $insert->getValue() + $delete->getValue();

        // A mapping is one remote tag on one connection, so it moves to the surviving tag
        // whole and keeps its id. Its pulled assignments already moved under their
        // `mapping:N` key. Its queued pushes were owed against the source tag's titles, so
        // they are dropped and the reconcile's difference pass queues what the target owes.
        $owedPushes = $this->runner->execute(
            'DELETE FROM tag_owed_pushes
              WHERE mapping_id IN (SELECT id FROM tag_mappings WHERE tag_id = :source_id)',
            [':source_id' => [$sourceTagId, SQLITE3_INTEGER]],
            'delete merged mapping push rows',
            LogCategory::forClass(self::class),
        );
        if ($owedPushes->isFailure()) {
            return $owedPushes;
        }
        $mappings = $this->runner->execute(
            'UPDATE tag_mappings SET tag_id = :target_id, updated_at = :updated_at WHERE tag_id = :source_id',
            [
                ':source_id' => [$sourceTagId, SQLITE3_INTEGER],
                ':target_id' => [$targetTagId, SQLITE3_INTEGER],
                ':updated_at' => [DbClock::now(), SQLITE3_TEXT],
            ],
            'move tag mappings',
            LogCategory::forClass(self::class),
        );
        if ($mappings->isFailure()) {
            return $mappings;
        }
        $formerLinks = $this->runner->execute(
            'UPDATE tag_former_links SET tag_id = :target_id WHERE tag_id = :source_id',
            [
                ':source_id' => [$sourceTagId, SQLITE3_INTEGER],
                ':target_id' => [$targetTagId, SQLITE3_INTEGER],
            ],
            'move former links',
            LogCategory::forClass(self::class),
        );
        if ($formerLinks->isFailure()) {
            return $formerLinks;
        }
        $conditions = $this->rewriteRuleConditionTagKeys($sourceTagKey, $targetTagKey);
        if ($conditions->isFailure()) {
            return $conditions;
        }

        return Result::successWithInt(
            $changed + $mappings->getValue() + $conditions->getValue(),
            'Title tag automation dependencies moved.',
            LogLevel::Debug,
        );
    }

    /**
     * A rule references its dependency tags by stable key inside `conditions_json`, so a merge
     * that retires the source key re-keys those conditions too. A rule left pointing at a
     * merged-away key compiles to a condition that matches nothing while still looking
     * configured.
     *
     * @return Result<int> Rules rewritten.
     */
    private function rewriteRuleConditionTagKeys(string $sourceTagKey, string $targetTagKey): Result
    {
        $rules = $this->runner->fetchAll(
            "SELECT id, json_extract(config_json, '$.conditions') AS conditions_json
               FROM tag_definitions
              WHERE kind = 'rule'",
            [],
            'load rule conditions for merge',
            LogCategory::forClass(self::class),
        );
        if ($rules->isFailure()) {
            return $rules;
        }

        $changed = 0;
        foreach ($rules->getValue() as $row) {
            $rewritten = false;
            $conditions = [];
            $conditionsJson = RowCast::string($row['conditions_json'] ?? null);
            $decodedConditions = trim($conditionsJson) === '' ? [] : Json::decodeValue($conditionsJson, $jsonError);
            if (!is_array($decodedConditions)) {
                $this->logger->warning(StoredJsonProblem::row('tag_definitions', 'config_json.conditions', RowCast::int($row['id'] ?? null), $jsonError ?? 'Expected an array or object.', 'no conditions'), LogCategory::forClass(self::class));
                $decodedConditions = [];
            }
            foreach ($decodedConditions as $condition) {
                if (is_array($condition)
                    && ($condition['source'] ?? null) === 'title'
                    && ($condition['field'] ?? null) === 'title_tags'
                    && is_array($condition['values'] ?? null)
                ) {
                    $original = array_map(
                        static fn(mixed $value): string => Cast::toString($value),
                        array_values($condition['values']),
                    );
                    $values = array_values(array_unique(array_map(
                        static fn(string $value): string => $value === $sourceTagKey ? $targetTagKey : $value,
                        $original,
                    )));
                    if ($values !== $original) {
                        $condition['values'] = $values;
                        $rewritten = true;
                    }
                }
                $conditions[] = $condition;
            }
            if (!$rewritten) {
                continue;
            }
            $conditionsJson = Json::encodeValue($conditions);
            if ($conditionsJson === null) {
                return Result::invalidJsonFailure('Could not encode tag_definitions.config_json as JSON: ' . json_last_error_msg());
            }

            // json_set with json(...) splices the rewritten array back in as structure rather
            // than as a string, because json_set alone stores the encoded text verbatim.
            $update = $this->runner->execute(
                "UPDATE tag_definitions
                    SET config_json = json_set(config_json, '$.conditions', json(:conditions_json)),
                        updated_at = :updated_at
                  WHERE id = :id AND kind = 'rule'",
                [
                    ':conditions_json' => [$conditionsJson, SQLITE3_TEXT],
                    ':updated_at' => [DbClock::now(), SQLITE3_TEXT],
                    ':id' => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
                ],
                'rewrite rule condition tag keys',
                LogCategory::forClass(self::class),
            );
            if ($update->isFailure()) {
                return $update;
            }
            $changed += $update->getValue();
        }

        return Result::successWithInt($changed, 'Rule conditions re-keyed for merge.', LogLevel::Debug);
    }

    /**
     * The names of the rules whose conditions match on the tag key, which a delete would widen.
     *
     * @return Result<list<string>>
     */
    public function ruleNamesMatchingTagKey(string $tagKey): Result
    {
        $rules = $this->runner->fetchAll(
            "SELECT id, name, json_extract(config_json, '$.conditions') AS conditions_json
               FROM tag_definitions
              WHERE kind = 'rule'
              ORDER BY name_normalized",
            [],
            'load rule conditions for delete',
            LogCategory::forClass(self::class),
        );
        if ($rules->isFailure()) {
            return $rules;
        }

        $names = [];
        foreach ($rules->getValue() as $row) {
            $conditionsJson = RowCast::string($row['conditions_json'] ?? null);
            $decodedConditions = trim($conditionsJson) === '' ? [] : Json::decodeValue($conditionsJson, $jsonError);
            if (!is_array($decodedConditions)) {
                $this->logger->warning(StoredJsonProblem::row('tag_definitions', 'config_json.conditions', RowCast::int($row['id'] ?? null), $jsonError ?? 'Expected an array or object.', 'no conditions'), LogCategory::forClass(self::class));
                $decodedConditions = [];
            }
            foreach ($decodedConditions as $condition) {
                if (is_array($condition)
                    && ($condition['source'] ?? null) === 'title'
                    && ($condition['field'] ?? null) === 'title_tags'
                    && is_array($condition['values'] ?? null)
                    && in_array($tagKey, $condition['values'], true)
                ) {
                    $names[] = RowCast::string($row['name'] ?? null);
                    break;
                }
            }
        }

        return Result::successWithArray($names, 'Rules matching the tag listed.', LogLevel::Debug);
    }

    /**
     * The names of the safety policies scoped to the tag, which a delete would switch off.
     *
     * @return Result<list<string>>
     */
    public function policyNamesForTag(int $tagId): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT d.name
               FROM tag_definitions d
               JOIN tag_definition_tags dt ON dt.definition_id = d.id
              WHERE d.kind = 'policy' AND dt.tag_id = :tag_id
              ORDER BY d.name_normalized",
            [':tag_id' => [$tagId, SQLITE3_INTEGER]],
            'policyNamesForTag',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(
            array_map(static fn(array $row): string => RowCast::string($row['name'] ?? null), $rows->getValue()),
            'Policies scoped to the tag listed.',
            LogLevel::Debug,
        );
    }

    /**
     * The rules that add the tag, with how many tags each adds, so a delete knows which rules
     * it empties.
     *
     * @return Result<list<array{id: int, name: string, tag_count: int}>>
     */
    public function rulesAddingTag(int $tagId): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT d.id, d.name,
                    (SELECT COUNT(*) FROM tag_definition_tags all_tags WHERE all_tags.definition_id = d.id) AS tag_count
               FROM tag_definitions d
               JOIN tag_definition_tags dt ON dt.definition_id = d.id
              WHERE d.kind = 'rule' AND dt.tag_id = :tag_id
              ORDER BY d.name_normalized",
            [':tag_id' => [$tagId, SQLITE3_INTEGER]],
            'rulesAddingTag',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(
            array_map(static fn(array $row): array => [
                'id' => RowCast::int($row['id'] ?? null),
                'name' => RowCast::string($row['name'] ?? null),
                'tag_count' => RowCast::int($row['tag_count'] ?? null),
            ], $rows->getValue()),
            'Rules adding the tag listed.',
            LogLevel::Debug,
        );
    }

    /** @return Result<int> Rows removed, for a rule that keeps adding its other tags. */
    public function removeRuleOutputTag(int $ruleId, int $tagId): Result
    {
        return $this->runner->execute(
            "DELETE FROM tag_definition_tags
              WHERE definition_id = :rule_id AND tag_id = :tag_id
                AND definition_id IN (SELECT id FROM tag_definitions WHERE kind = 'rule')",
            [
                ':rule_id' => [$ruleId, SQLITE3_INTEGER],
                ':tag_id' => [$tagId, SQLITE3_INTEGER],
            ],
            'removeRuleOutputTag',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Every link of the tag, on a deleted connection too, since each one names the tag row.
     *
     * @return Result<list<array{id: int, connection_id: int, remote_key: string}>>
     */
    public function linksOfTag(int $tagId): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT id, connection_id, remote_key FROM tag_mappings WHERE tag_id = :tag_id ORDER BY id',
            [':tag_id' => [$tagId, SQLITE3_INTEGER]],
            'linksOfTag',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(
            array_map(static fn(array $row): array => [
                'id' => RowCast::int($row['id'] ?? null),
                'connection_id' => RowCast::int($row['connection_id'] ?? null),
                'remote_key' => RowCast::string($row['remote_key'] ?? null),
            ], $rows->getValue()),
            'Tag links listed.',
            LogLevel::Debug,
        );
    }

    /** @return Result<int> Assignments removed, from every source. */
    public function deleteAssignments(int $tagId): Result
    {
        return $this->runner->execute(
            'DELETE FROM media_title_tags WHERE tag_id = :tag_id',
            [':tag_id' => [$tagId, SQLITE3_INTEGER]],
            'deleteAssignments',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<int> Titles that have the tag from any source. */
    public function countTitles(int $tagId): Result
    {
        return $this->runner->fetchScalarInt(
            'SELECT COUNT(DISTINCT media_title_id) FROM media_title_tags WHERE tag_id = :tag_id',
            [':tag_id' => [$tagId, SQLITE3_INTEGER]],
            'countTitles',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<string> */
    private function generateUniqueTagKey(string $label): Result
    {
        $base = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $label), '-'));
        if ($base === '') {
            $base = 'tag';
        }

        for ($suffix = 1; $suffix <= 10_000; $suffix++) {
            $candidate = $suffix === 1 ? $base : $base . '-' . $suffix;
            $exists = $this->runner->exists(
                'SELECT 1 FROM tags WHERE tag_key = :tag_key',
                [':tag_key' => [$candidate, SQLITE3_TEXT]],
                'generateUniqueTagKey',
                LogCategory::forClass(self::class),
            );
            if ($exists->isFailure()) {
                return $exists;
            }
            if (!$exists->getValue()) {
                return Result::successWithString($candidate, '', LogLevel::Debug);
            }
        }

        return Result::logicFailure('Could not generate a unique title tag key.');
    }
}
