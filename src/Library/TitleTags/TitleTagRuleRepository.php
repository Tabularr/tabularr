<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\TitleTags\Models\TitleTagRule;
use App\Library\TitleTags\Remote\TitleTagMappingScopeSql;

/**
 * Persistence for the Auto Tagging rules, their reconcile queue and their exclusions.
 *
 * A rule is a `tag_definitions` row of `kind = 'rule'`. Its knobs live in `config_json`, its
 * last-run counters in `stats_json`, its output tags in `tag_definition_tags`, and both its
 * queue and its exclusions in `tag_definition_titles` under a `kind` discriminator with a
 * `dedupe_key` carrying the uniqueness.
 *
 * A rule id reaches beyond this table, because a `media_title_tags` row of
 * `source_kind = 'rule'` carries the rule id in `source_key`. Nothing here re-ids a rule.
 */
final class TitleTagRuleRepository
{
    /** An exclusion row is unique per rule and title, and a queue row per work item. */
    private const string EXCLUSION_KEY_PREFIX = 'excl:';
    private const string QUEUE_KEY_PREFIX = 'queue:';

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly ResultHandler $resultHandler,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /** @return Result<list<TitleTagRule>> */
    public function listRules(): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT * FROM tag_definitions
              WHERE kind = 'rule'
              ORDER BY enabled DESC, name_normalized, id",
            [],
            'listRules',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $tagIds = $this->outputTagIdsByRule();
        if ($tagIds->isFailure()) {
            return $tagIds;
        }

        $rules = [];
        foreach ($rows->getValue() as $row) {
            $id = RowCast::int($row['id'] ?? null);
            $decoded = TitleTagRule::fromRow($row, $tagIds->getValue()[$id] ?? [])->log($this->resultHandler, __METHOD__);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $rules[] = $decoded->getValue();
        }

        return Result::successWithArray($rules, 'Title tag rules loaded.', LogLevel::Debug);
    }

    /**
     * @param list<string> $titlePaths
     * @return Result<list<int>>
     */
    public function titleIdsForPaths(array $titlePaths): Result
    {
        $paths = array_values(array_unique(array_filter(
            array_map(trim(...), $titlePaths),
            static fn(string $path): bool => $path !== '',
        )));
        if ($paths === []) {
            return Result::successWithArray([], 'No changed title paths.', LogLevel::Debug);
        }

        $titleIds = [];
        foreach (array_chunk($paths, SettingsRegistry::TITLE_TAG_SELECTION_CHUNK_SIZE) as $chunkIndex => $chunk) {
            $placeholders = [];
            $bindings = [];
            foreach ($chunk as $index => $path) {
                $placeholder = ':path_' . $chunkIndex . '_' . $index;
                $placeholders[] = $placeholder;
                $bindings[$placeholder] = [$path, SQLITE3_TEXT];
            }
            /* sql-identifier: a run of named placeholders, one per bound path */
            $rows = $this->runner->fetchColumnList(
                'SELECT id FROM media_titles WHERE title_path IN (' . implode(',', $placeholders) . ')',
                $bindings,
                'titleIdsForPaths',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $id = RowCast::int($row);
                if ($id > 0) {
                    $titleIds[$id] = $id;
                }
            }
        }

        return Result::successWithArray(array_values($titleIds), 'Changed title IDs resolved.', LogLevel::Debug);
    }

    /** @return Result<TitleTagRule|null> */
    public function findById(int $id): Result
    {
        $row = $this->runner->fetchOne(
            "SELECT * FROM tag_definitions WHERE id = :id AND kind = 'rule'",
            [':id' => [$id, SQLITE3_INTEGER]],
            'findById',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        if ($row->getValue() === null) {
            return Result::successWithNullableObject(
                null,
                TitleTagRule::class,
                'Title tag rule not found.',
                LogLevel::Debug,
            );
        }

        $tagIds = $this->outputTagIdsForRule($id);
        if ($tagIds->isFailure()) {
            return $tagIds;
        }

        $decoded = TitleTagRule::fromRow($row->getValue(), $tagIds->getValue())->log($this->resultHandler, __METHOD__);
        if ($decoded->isFailure()) {
            return $decoded;
        }
        return Result::successWithObject(
            $decoded->getValue(),
            'Title tag rule loaded.',
            LogLevel::Debug,
        );
    }

    /**
     * Persists the rule row. The output tags are replaced separately inside the caller's
     * shared transaction. An empty description leaves the key out of `config_json`, and empty file
     * extensions are stored as they are, so the rule looks at every file.
     *
     * @param list<array<string, mixed>> $conditions
     * @return Result<int> Rule id.
     */
    public function saveRow(
        ?int $id,
        string $name,
        string $nameNormalized,
        bool $enabled,
        string $assignmentMode,
        string $fileMatchMode,
        string $fileExtensions,
        array $conditions,
        string $description = '',
    ): Result {
        $now = DbClock::now();
        $configJson = Json::encodeValue([
            'assignment_mode' => $assignmentMode,
            'file_match_mode' => $fileMatchMode,
            'file_extensions' => $fileExtensions,
            'conditions' => $conditions,
        ] + ($description === '' ? [] : ['description' => $description]));
        if ($configJson === null) {
            return Result::invalidJsonFailure('Could not encode tag_definitions.config_json as JSON: ' . json_last_error_msg());
        }

        if ($id === null) {
            $insert = $this->runner->execute(
                "INSERT INTO tag_definitions
                    (kind, name, name_normalized, enabled, config_json, created_at, updated_at)
                 VALUES
                    ('rule', :name, :name_normalized, :enabled, :config_json, :created_at, :updated_at)",
                [
                    ':name' => [$name, SQLITE3_TEXT],
                    ':name_normalized' => [$nameNormalized, SQLITE3_TEXT],
                    ':enabled' => [$enabled ? 1 : 0, SQLITE3_INTEGER],
                    ':config_json' => [$configJson, SQLITE3_TEXT],
                    ':created_at' => [$now, SQLITE3_TEXT],
                    ':updated_at' => [$now, SQLITE3_TEXT],
                ],
                'saveRow insert',
                LogCategory::forClass(self::class),
            );
            if ($insert->isFailure()) {
                return $insert;
            }
            return Result::successWithInt($this->db->lastInsertRowID(), 'Title tag rule created.', LogLevel::Debug);
        }

        // stats_json is untouched, because an edit is not a run and clobbering the counters
        // would erase the last reconcile's outcome the moment a name changed.
        $update = $this->runner->execute(
            "UPDATE tag_definitions
                SET name = :name,
                    name_normalized = :name_normalized,
                    enabled = :enabled,
                    config_json = :config_json,
                    updated_at = :updated_at
              WHERE id = :id AND kind = 'rule'",
            [
                ':name' => [$name, SQLITE3_TEXT],
                ':name_normalized' => [$nameNormalized, SQLITE3_TEXT],
                ':enabled' => [$enabled ? 1 : 0, SQLITE3_INTEGER],
                ':config_json' => [$configJson, SQLITE3_TEXT],
                ':updated_at' => [$now, SQLITE3_TEXT],
                ':id' => [$id, SQLITE3_INTEGER],
            ],
            'saveRow update',
            LogCategory::forClass(self::class),
        );
        if ($update->isFailure()) {
            return $update;
        }
        if ($update->getValue() === 0) {
            return Result::invalidArgumentFailure('The title tag rule no longer exists.');
        }

        return Result::successWithInt($id, 'Title tag rule updated.', LogLevel::Debug);
    }

    /**
     * Writes the rule's output tags. A tag that is archived now becomes an output only when the
     * rule already held it, so an edit, Enable All, or the On switch keeps a tag archived after
     * the rule was saved, which {@see reconcileAssignments()} leaves inert until it is restored,
     * and no save makes an archived tag a new output.
     *
     * @param list<int> $tagIds
     * @return Result<int>
     */
    public function replaceOutputTags(int $ruleId, array $tagIds): Result
    {
        $held = $this->outputTagIdsForRule($ruleId);
        if ($held->isFailure()) {
            return $held;
        }
        $delete = $this->runner->execute(
            'DELETE FROM tag_definition_tags WHERE definition_id = :definition_id',
            [':definition_id' => [$ruleId, SQLITE3_INTEGER]],
            'replaceOutputTags delete',
            LogCategory::forClass(self::class),
        );
        if ($delete->isFailure()) {
            return $delete;
        }

        $changed = $delete->getValue();
        foreach (array_values(array_unique($tagIds)) as $tagId) {
            // The SELECT-guarded insert is the archive filter, so an archived tag the rule did
            // not hold contributes no row rather than becoming a new rule output.
            $insert = $this->runner->execute(
                'INSERT INTO tag_definition_tags (definition_id, tag_id)
                 SELECT :definition_id, id FROM tags WHERE id = :tag_id AND (is_archived = 0 OR :held = 1)',
                [
                    ':definition_id' => [$ruleId, SQLITE3_INTEGER],
                    ':tag_id' => [$tagId, SQLITE3_INTEGER],
                    ':held' => [in_array($tagId, $held->getValue(), true) ? 1 : 0, SQLITE3_INTEGER],
                ],
                'replaceOutputTags insert',
                LogCategory::forClass(self::class),
            );
            if ($insert->isFailure()) {
                return $insert;
            }
            $changed += $insert->getValue();
        }

        return Result::successWithInt($changed, 'Title tag rule outputs saved.', LogLevel::Debug);
    }

    /**
     * The name of the rule other than `$exceptId` that holds this normalized name, or '' when
     * no rule holds it.
     *
     * @return Result<string>
     */
    public function nameHolder(string $nameNormalized, ?int $exceptId): Result
    {
        $row = $this->runner->fetchOne(
            "SELECT name FROM tag_definitions
              WHERE kind = 'rule' AND name_normalized = :name_normalized AND id <> :except_id",
            [
                ':name_normalized' => [$nameNormalized, SQLITE3_TEXT],
                ':except_id' => [$exceptId ?? 0, SQLITE3_INTEGER],
            ],
            'nameHolder',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithString(
            is_array($found) ? RowCast::string($found['name'] ?? null) : '',
            'Rule name looked up.',
            LogLevel::Debug,
        );
    }

    /**
     * Turns the rule off and changes nothing else, so a rule that no longer saves still stops.
     *
     * @return Result<int> the rows changed, 0 when the rule is gone
     */
    public function switchOff(int $ruleId): Result
    {
        return $this->runner->execute(
            "UPDATE tag_definitions SET enabled = 0, updated_at = :updated_at WHERE id = :id AND kind = 'rule'",
            [
                ':updated_at' => [DbClock::now(), SQLITE3_TEXT],
                ':id' => [$ruleId, SQLITE3_INTEGER],
            ],
            'switchOff',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<int> */
    public function queueFullReconcile(int $ruleId): Result
    {
        return $this->queue($ruleId, null);
    }

    /**
     * @param list<int> $mediaTitleIds
     * @return Result<int>
     */
    public function queueTitles(int $ruleId, array $mediaTitleIds): Result
    {
        $changed = 0;
        foreach (array_values(array_unique($mediaTitleIds)) as $mediaTitleId) {
            if ($mediaTitleId <= 0) {
                continue;
            }
            $queued = $this->queue($ruleId, $mediaTitleId);
            if ($queued->isFailure()) {
                return $queued;
            }
            $changed += $queued->getValue();
        }

        return Result::successWithInt($changed, 'Changed titles queued for tag evaluation.', LogLevel::Debug);
    }

    /** @return Result<array{full: bool, title_ids: list<int>, queue_ids: list<int>}> */
    public function queuedScope(int $ruleId, int $limit): Result
    {
        $rows = $this->runner->fetchAll(
            // A full-reconcile row, which carries a NULL title, sorts first, then the rest
            // sort FIFO by surrogate id, because a pending full pass makes the queued per-title
            // work redundant.
            "SELECT id, media_title_id
               FROM tag_definition_titles
              WHERE definition_id = :definition_id AND kind = 'queued'
              ORDER BY media_title_id IS NULL DESC, id
              LIMIT :limit",
            [
                ':definition_id' => [$ruleId, SQLITE3_INTEGER],
                ':limit' => [max(1, $limit), SQLITE3_INTEGER],
            ],
            'queuedScope',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $full = false;
        $titleIds = [];
        $queueIds = [];
        foreach ($rows->getValue() as $row) {
            $queueIds[] = RowCast::int($row['id'] ?? null);
            $titleId = RowCast::nullableInt($row['media_title_id'] ?? null);
            if ($titleId === null) {
                $full = true;
            } elseif ($titleId > 0) {
                $titleIds[$titleId] = $titleId;
            }
        }

        return Result::successWithArray([
            'full' => $full,
            'title_ids' => array_values($titleIds),
            'queue_ids' => $queueIds,
        ], 'Queued title-tag rule scope loaded.', LogLevel::Debug);
    }

    /**
     * @param list<int> $queueIds
     * @return Result<int>
     */
    public function deleteQueueItems(array $queueIds): Result
    {
        if ($queueIds === []) {
            return Result::successWithInt(0, 'Nothing to delete.', LogLevel::Debug);
        }
        $run = SqlFragment::placeholders($queueIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        // The `kind` filter is not redundant, because exclusions share this table and a
        // drained-queue delete trusting the id alone could retire an exclusion the user set,
        // re-tagging a title they had opted out of.
        return $this->runner->execute(
            "DELETE FROM tag_definition_titles
              WHERE kind = 'queued' AND id IN ({$run->sql})",
            $run->bindings,
            'deleteQueueItems',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Deletes one rule's queued rows of these titles, and leaves its full-reconcile row.
     *
     * @param list<int> $mediaTitleIds
     * @return Result<int>
     */
    public function deleteQueuedTitles(int $ruleId, array $mediaTitleIds): Result
    {
        if ($mediaTitleIds === []) {
            return Result::successWithInt(0, 'Nothing to delete.', LogLevel::Debug);
        }
        $run = SqlFragment::placeholders($mediaTitleIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        return $this->runner->execute(
            "DELETE FROM tag_definition_titles
              WHERE kind = 'queued' AND definition_id = :definition_id AND media_title_id IN ({$run->sql})",
            [':definition_id' => [$ruleId, SQLITE3_INTEGER], ...$run->bindings],
            'deleteQueuedTitles',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<list<int>> */
    public function exclusionTitleIds(int $ruleId): Result
    {
        $rows = $this->runner->fetchColumnList(
            "SELECT media_title_id
               FROM tag_definition_titles
              WHERE definition_id = :definition_id AND kind = 'exclusion'",
            [':definition_id' => [$ruleId, SQLITE3_INTEGER]],
            'exclusionTitleIds',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(
            array_values(array_filter(array_map(RowCast::int(...), $rows->getValue()))),
            'Rule exclusions loaded.',
            LogLevel::Debug,
        );
    }

    /** @return Result<int> */
    public function setExclusion(int $ruleId, int $mediaTitleId, bool $excluded, string $reason = ''): Result
    {
        $dedupeKey = self::exclusionKey($ruleId, $mediaTitleId);

        if (!$excluded) {
            return $this->runner->execute(
                'DELETE FROM tag_definition_titles WHERE dedupe_key = :dedupe_key',
                [':dedupe_key' => [$dedupeKey, SQLITE3_TEXT]],
                'setExclusion delete',
                LogCategory::forClass(self::class),
            );
        }

        // dedupe_key carries the uniqueness, so re-excluding an already-excluded title
        // refreshes the reason.
        return $this->runner->execute(
            "INSERT INTO tag_definition_titles
                (definition_id, media_title_id, kind, dedupe_key, reason, created_at)
             VALUES (:definition_id, :media_title_id, 'exclusion', :dedupe_key, :reason, :created_at)
             ON CONFLICT(dedupe_key) DO UPDATE SET reason = excluded.reason",
            [
                ':definition_id' => [$ruleId, SQLITE3_INTEGER],
                ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':dedupe_key' => [$dedupeKey, SQLITE3_TEXT],
                ':reason' => [trim($reason), SQLITE3_TEXT],
                ':created_at' => [DbClock::now(), SQLITE3_TEXT],
            ],
            'setExclusion insert',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * @param list<int> $titleIds
     * @return Result<int>
     */
    public function removeAssignmentsForRule(TitleTagRule $rule, array $titleIds): Result
    {
        return $this->removeAssignmentsForRuleTags($rule, $rule->tagIds, $titleIds);
    }

    /**
     * @param list<int> $tagIds
     * @param list<int> $titleIds
     * @return Result<int>
     */
    public function removeAssignmentsForRuleTags(
        TitleTagRule $rule,
        array $tagIds,
        array $titleIds,
    ): Result {
        $changed = 0;
        foreach ($tagIds as $tagId) {
            $removed = $this->deleteRuleAssignments($rule, $tagId, $titleIds);
            if ($removed->isFailure()) {
                return $removed;
            }
            $changed += $removed->getValue();
        }
        return Result::successWithInt($changed, 'Excluded automatic assignments removed.', $changed === 0 ? LogLevel::Debug : LogLevel::Verbose);
    }

    /**
     * @param list<int> $tagIds
     * @return Result<list<int>>
     */
    public function assignedTitleIds(int $ruleId, array $tagIds = []): Result
    {
        $tags = array_values(array_unique(array_filter($tagIds, static fn(int $tagId): bool => $tagId > 0)));
        $tagWhere = SqlFragment::raw('');
        $tagHaving = SqlFragment::raw('');
        if ($tags !== []) {
            $run = SqlFragment::placeholders($tags, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            $tagWhere = new SqlFragment("AND tag_id IN ({$run->sql})", $run->bindings);
            $tagHaving = new SqlFragment(
                'HAVING COUNT(DISTINCT tag_id) = :tag_count',
                [':tag_count' => [count($tags), SQLITE3_INTEGER]],
            );
        }
        $rows = $this->runner->fetchColumnList(
            "SELECT media_title_id
               FROM media_title_tags
              WHERE source_kind = 'rule' AND source_key = :source_key
                {$tagWhere->sql}
              GROUP BY media_title_id
                {$tagHaving->sql}",
            $tagWhere->bindings + $tagHaving->bindings + [':source_key' => [(string) $ruleId, SQLITE3_TEXT]],
            'assignedTitleIds',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(
            array_values(array_filter(array_map(RowCast::int(...), $rows->getValue()))),
            'Rule assignments loaded.',
            LogLevel::Debug,
        );
    }

    /**
     * The titles that hold the rule's own row of every output tag that is not archived, and
     * those that hold it of any, with whether the rule has such a tag at all. An archived tag
     * counts for neither, because {@see reconcileAssignments()} neither gives nor takes it.
     *
     * @param list<int> $tagIds the rule's output tags
     * @return Result<array{live: bool, every: list<int>, any: list<int>}>
     */
    public function titleIdsHoldingLiveTags(int $ruleId, array $tagIds): Result
    {
        $live = $this->liveTagIds(array_values(array_unique(array_filter($tagIds, static fn(int $tagId): bool => $tagId > 0))));
        if ($live->isFailure()) {
            return $live;
        }
        if ($live->getValue() === []) {
            return Result::successWithArray(['live' => false, 'every' => [], 'any' => []], 'The rule has no output tag that is not archived.', LogLevel::Debug);
        }
        $run = SqlFragment::placeholders($live->getValue(), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        /* sql-identifier: the placeholder run is SqlFragment::placeholders() over bound tag ids */
        $rows = $this->runner->fetchAll(
            "SELECT media_title_id, COUNT(DISTINCT tag_id) AS held
               FROM media_title_tags
              WHERE source_kind = 'rule' AND source_key = :source_key
                AND tag_id IN ({$run->sql})
              GROUP BY media_title_id
              ORDER BY media_title_id",
            $run->bindings + [':source_key' => [(string) $ruleId, SQLITE3_TEXT]],
            'titleIdsHoldingLiveTags',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $every = [];
        $any = [];
        foreach ($rows->getValue() as $row) {
            $titleId = RowCast::int($row['media_title_id'] ?? null);
            if ($titleId < 1) {
                continue;
            }
            $any[] = $titleId;
            if (RowCast::int($row['held'] ?? null) === count($live->getValue())) {
                $every[] = $titleId;
            }
        }

        return Result::successWithArray(['live' => true, 'every' => $every, 'any' => $any], 'Rule assignments loaded.', LogLevel::Debug);
    }

    /**
     * @param list<int> $mediaTitleIds
     * @return Result<list<array{id: int, title: string}>>
     */
    public function titleSamples(array $mediaTitleIds, int $limit): Result
    {
        $ids = array_slice(array_values(array_unique($mediaTitleIds)), 0, max(0, $limit));
        if ($ids === []) {
            return Result::successWithArray([], 'No title samples requested.', LogLevel::Debug);
        }
        $run = SqlFragment::placeholders($ids, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $rows = $this->runner->fetchAll(
            "SELECT id, COALESCE(NULLIF(title, ''), title_path) AS title
               FROM media_titles
              WHERE id IN ({$run->sql})
              ORDER BY title COLLATE NOCASE, id",
            $run->bindings,
            'titleSamples',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $samples = [];
        foreach ($rows->getValue() as $row) {
            $samples[] = [
                'id' => RowCast::int($row['id'] ?? null),
                'title' => RowCast::string($row['title'] ?? null),
            ];
        }

        return Result::successWithArray($samples, 'Title samples loaded.', LogLevel::Debug);
    }

    /**
     * @param list<int> $matchingTitleIds
     * @param list<int> $removalTitleIds
     * @return Result<array{added: int, removed: int}>
     */
    public function reconcileAssignments(
        TitleTagRule $rule,
        array $matchingTitleIds,
        array $removalTitleIds,
    ): Result {
        $live = $this->liveTagIds($rule->tagIds);
        if ($live->isFailure()) {
            return $live;
        }
        $added = 0;
        $removed = 0;
        // An archived output tag stays on the rule and is neither added nor removed until a
        // person restores it.
        foreach ($live->getValue() as $tagId) {
            $inserted = $this->insertRuleAssignments($rule, $tagId, $matchingTitleIds);
            if ($inserted->isFailure()) {
                return $inserted;
            }
            $added += $inserted->getValue();

            if ($rule->assignmentMode !== 'maintain') {
                continue;
            }
            $deleted = $this->deleteRuleAssignments($rule, $tagId, $removalTitleIds);
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $removed += $deleted->getValue();
        }

        $assignments = static fn(int $count): string => match ($count) {
            0 => 'none',
            1 => '1 assignment',
            default => CountFormatter::format($count) . ' assignments',
        };

        return Result::successWithArray(
            ['added' => $added, 'removed' => $removed],
            sprintf('The rule added %s and removed %s.', $assignments($added), $assignments($removed)),
            LogLevel::Debug,
        );
    }

    /** @return Result<int> */
    public function updateRunStats(
        int $ruleId,
        string $status,
        string $message,
        int $matches,
        int $unknown,
        int $added,
        int $removed,
    ): Result {
        $now = DbClock::now();

        // A whole-object overwrite rather than a read-modify-write, because this is the only
        // writer of stats_json and it supplies every key.
        return $this->runner->execute(
            "UPDATE tag_definitions
                SET stats_json = json_object(
                        'status', :status,
                        'message', :message,
                        'matches', :matches,
                        'unknown', :unknown,
                        'added', :added,
                        'removed', :removed,
                        'reconciled_at', :last_reconciled_at
                    ),
                    updated_at = :updated_at
              WHERE id = :id AND kind = 'rule'",
            [
                ':status' => [$status, SQLITE3_TEXT],
                ':message' => [$message, SQLITE3_TEXT],
                ':matches' => [$matches, SQLITE3_INTEGER],
                ':unknown' => [$unknown, SQLITE3_INTEGER],
                ':added' => [$added, SQLITE3_INTEGER],
                ':removed' => [$removed, SQLITE3_INTEGER],
                ':last_reconciled_at' => [$now, SQLITE3_TEXT],
                ':updated_at' => [$now, SQLITE3_TEXT],
                ':id' => [$ruleId, SQLITE3_INTEGER],
            ],
            'updateRunStats',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<int> */
    public function deleteRule(int $ruleId): Result
    {
        $rule = $this->findById($ruleId);
        if ($rule->isFailure()) {
            return $rule;
        }
        // The id is not a rule, being absent or belonging to a policy, so this stops before
        // the shared-table sweep. `tag_definition_tags` and `tag_definition_titles` are shared
        // across kinds, so deleting by a raw id would strip a policy's tag scope and report
        // success.
        if ($rule->getValue() === null) {
            return Result::successWithInt(0, 'No such rule — nothing deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $assigned = $this->assignedTitleIds($ruleId);
        if ($assigned->isFailure()) {
            return $assigned;
        }
        foreach ($rule->getValue()->tagIds as $tagId) {
            $removed = $this->deleteRuleAssignments(
                $rule->getValue(),
                $tagId,
                $assigned->getValue(),
            );
            if ($removed->isFailure()) {
                return $removed;
            }
        }

        foreach (['tag_definition_titles', 'tag_definition_tags'] as $table) {
            $deleted = $this->runner->execute(
                "DELETE FROM {$table} WHERE definition_id = :definition_id",
                [':definition_id' => [$ruleId, SQLITE3_INTEGER]],
                'deleteRule dependency ' . $table,
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
        }

        $assignments = $this->runner->execute(
            "DELETE FROM media_title_tags WHERE source_kind = 'rule' AND source_key = :source_key",
            [':source_key' => [(string) $ruleId, SQLITE3_TEXT]],
            'deleteRule assignments',
            LogCategory::forClass(self::class),
        );
        if ($assignments->isFailure()) {
            return $assignments;
        }

        return $this->runner->execute(
            "DELETE FROM tag_definitions WHERE id = :id AND kind = 'rule'",
            [':id' => [$ruleId, SQLITE3_INTEGER]],
            'deleteRule row',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<array<int, list<int>>> */
    private function outputTagIdsByRule(): Result
    {
        // Scoped to rule definitions, because the junction is shared with policies and an
        // unfiltered read would hand a policy's tags to a rule with the same id.
        $rows = $this->runner->fetchAll(
            "SELECT dt.definition_id, dt.tag_id
               FROM tag_definition_tags dt
               JOIN tag_definitions d ON d.id = dt.definition_id AND d.kind = 'rule'
              ORDER BY dt.definition_id, dt.tag_id",
            [],
            'outputTagIdsByRule',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $byRule = [];
        foreach ($rows->getValue() as $row) {
            $ruleId = RowCast::int($row['definition_id'] ?? null);
            $tagId = RowCast::int($row['tag_id'] ?? null);
            if ($ruleId > 0 && $tagId > 0) {
                $byRule[$ruleId][] = $tagId;
            }
        }

        return Result::successWithArray($byRule, 'Rule output tags loaded.', LogLevel::Debug);
    }

    /**
     * The tags of `$tagIds` that are not archived, in their order.
     *
     * @param list<int> $tagIds
     * @return Result<list<int>>
     */
    private function liveTagIds(array $tagIds): Result
    {
        if ($tagIds === []) {
            return Result::successWithArray([], 'No output tags.', LogLevel::Debug);
        }
        $rows = $this->runner->fetchColumnList(
            'SELECT id FROM tags WHERE is_archived = 0 AND id IN (SELECT value FROM json_each(:ids))',
            [':ids' => [(string) Json::encodeValue(array_values($tagIds)), SQLITE3_TEXT]],
            'liveTagIds',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $live = array_map(RowCast::int(...), $rows->getValue());

        return Result::successWithArray(
            array_values(array_filter($tagIds, static fn(int $id): bool => in_array($id, $live, true))),
            'Live output tags read.',
            LogLevel::Debug,
        );
    }

    /** @return Result<list<int>> */
    private function outputTagIdsForRule(int $ruleId): Result
    {
        $rows = $this->runner->fetchColumnList(
            'SELECT tag_id FROM tag_definition_tags WHERE definition_id = :definition_id ORDER BY tag_id',
            [':definition_id' => [$ruleId, SQLITE3_INTEGER]],
            'outputTagIdsForRule',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(
            array_values(array_filter(array_map(RowCast::int(...), $rows->getValue()))),
            'Rule output tags loaded.',
            LogLevel::Debug,
        );
    }

    /** @return Result<int> */
    private function queue(int $ruleId, ?int $mediaTitleId): Result
    {
        $queueKey = self::queueKey($ruleId, $mediaTitleId);

        // INSERT OR IGNORE against the dedupe_key is what dedupes the queue, so the same
        // title changing twice before a drain enqueues one work item.
        return $this->runner->execute(
            "INSERT OR IGNORE INTO tag_definition_titles
                (definition_id, media_title_id, kind, dedupe_key, created_at)
             VALUES (:definition_id, :media_title_id, 'queued', :dedupe_key, :created_at)",
            [
                ':dedupe_key' => [$queueKey, SQLITE3_TEXT],
                ':definition_id' => [$ruleId, SQLITE3_INTEGER],
                ':media_title_id' => [
                    $mediaTitleId,
                    $mediaTitleId === null ? SQLITE3_NULL : SQLITE3_INTEGER,
                ],
                ':created_at' => [DbClock::now(), SQLITE3_TEXT],
            ],
            'queue',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * @param list<int> $titleIds
     * @return Result<int>
     */
    private function insertRuleAssignments(TitleTagRule $rule, int $tagId, array $titleIds): Result
    {
        $changed = 0;
        foreach (array_chunk($titleIds, SettingsRegistry::TITLE_TAG_SELECTION_CHUNK_SIZE) as $chunkIndex => $chunk) {
            $now = DbClock::now();
            $run = SqlFragment::placeholders($chunk, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            $bindings = $run->bindings;
            $bindings[':tag_id'] = [$tagId, SQLITE3_INTEGER];
            $bindings[':source_key'] = [(string) $rule->id, SQLITE3_TEXT];
            $bindings[':reason'] = [$rule->name, SQLITE3_TEXT];
            $bindings[':now'] = [$now, SQLITE3_TEXT];
            $insert = $this->runner->execute(
                "INSERT OR IGNORE INTO media_title_tags
                    (media_title_id, tag_id, source_kind, source_key, reason, created_at, updated_at)
                 SELECT id, :tag_id, 'rule', :source_key, :reason, :now, :now
                   FROM media_titles
                  WHERE id IN ({$run->sql})
                    AND NOT EXISTS (
                        SELECT 1 FROM tag_definition_titles tdt
                         WHERE tdt.definition_id = :rule_id
                           AND tdt.kind = 'exclusion'
                           AND tdt.media_title_id = media_titles.id
                    )",
                $bindings + [':rule_id' => [$rule->id, SQLITE3_INTEGER]],
                'insertRuleAssignments',
                LogCategory::forClass(self::class),
            );
            if ($insert->isFailure()) {
                return $insert;
            }
            $changed += $insert->getValue();
        }

        return Result::successWithInt($changed, 'Rule assignments added.', LogLevel::Debug);
    }

    /**
     * @param list<int> $titleIds
     * @return Result<int>
     */
    private function deleteRuleAssignments(TitleTagRule $rule, int $tagId, array $titleIds): Result
    {
        $changed = 0;
        foreach (array_chunk($titleIds, SettingsRegistry::TITLE_TAG_SELECTION_CHUNK_SIZE) as $chunkIndex => $chunk) {
            $run = SqlFragment::placeholders($chunk, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            $bindings = $run->bindings;
            $bindings[':tag_id'] = [$tagId, SQLITE3_INTEGER];
            $bindings[':source_key'] = [(string) $rule->id, SQLITE3_TEXT];
            // A link that sends pulls the tag it sent back as the app's own, and that echo would
            // keep the tag here and in the app once the rule lets go. An app tag pulled before
            // the rule gave the tag is the app's, and stays. Times are whole seconds, so within
            // one second the row written first came first. A link the app's own rule stops
            // never sent the tag, so its pull stays too.
            /* sql-identifier: the placeholder run is SqlFragment::placeholders() over bound ids, and appRuleAddsTag() is a fixed fragment */
            $echo = $this->runner->execute(
                "DELETE FROM media_title_tags
                  WHERE source_kind = 'integration'
                    AND tag_id = :tag_id
                    AND media_title_id IN ({$run->sql})
                    AND EXISTS (
                        SELECT 1 FROM tag_mappings m
                         WHERE 'mapping:' || m.id = media_title_tags.source_key
                           AND m.tag_id = media_title_tags.tag_id
                           AND m.enabled = 1
                           AND m.direction IN ('bidirectional', 'outbound')
                           AND NOT " . TitleTagMappingScopeSql::appRuleAddsTag() . ")
                    AND EXISTS (
                        SELECT 1 FROM media_title_tags given
                         WHERE given.source_kind = 'rule'
                           AND given.source_key = :source_key
                           AND given.tag_id = media_title_tags.tag_id
                           AND given.media_title_id = media_title_tags.media_title_id
                           AND (given.created_at < media_title_tags.created_at
                                OR (given.created_at = media_title_tags.created_at AND given.rowid < media_title_tags.rowid)))",
                $bindings,
                'deleteRuleAssignments echo',
                LogCategory::forClass(self::class),
            );
            if ($echo->isFailure()) {
                return $echo;
            }
            $delete = $this->runner->execute(
                "DELETE FROM media_title_tags
                  WHERE source_kind = 'rule'
                    AND source_key = :source_key
                    AND tag_id = :tag_id
                    AND media_title_id IN ({$run->sql})",
                $bindings,
                'deleteRuleAssignments',
                LogCategory::forClass(self::class),
            );
            if ($delete->isFailure()) {
                return $delete;
            }
            $changed += $delete->getValue();
        }

        return Result::successWithInt($changed, 'Rule assignments removed.', LogLevel::Debug);
    }

    /** The stable identity of one rule excluding one title. */
    private static function exclusionKey(int $ruleId, int $mediaTitleId): string
    {
        return self::EXCLUSION_KEY_PREFIX . $ruleId . ':' . $mediaTitleId;
    }

    /** The stable identity of one queued unit of work, a whole rule or one title. */
    /**
     * The SQL that spells the queue key of a full reconcile of the rule whose id `$idColumn`
     * holds, which {@see queueKey()} spells in PHP.
     *
     * @param literal-string $idColumn
     * @return literal-string
     */
    public static function fullQueueKeySql(string $idColumn): string
    {
        return "'" . self::QUEUE_KEY_PREFIX . "' || {$idColumn} || ':full'";
    }

    private static function queueKey(int $ruleId, ?int $mediaTitleId): string
    {
        return $mediaTitleId === null
            ? self::QUEUE_KEY_PREFIX . $ruleId . ':full'
            : self::QUEUE_KEY_PREFIX . $ruleId . ':title:' . $mediaTitleId;
    }
}
