<?php

declare(strict_types=1);

namespace App\Tasks\Results;

use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Execution\History\JobFileState;
use App\Tasks\Execution\History\JobListedFileRepository;

/**
 * Reads and writes calculated task results, both group-level aggregates and per-file
 * synthetic values, in the runtime schema of the attached runtime.db.
 *
 * - runtime.job_data_groups holds one row per job and group_key, storing the shared
 *   aggregate values such as a season's average bitrate.
 * - runtime.job_data_group_items holds the items of the lists a group keeps, such as the moves
 *   a rename wrote down for its Undo, one row each, so an append writes one row however long
 *   the list is.
 * - runtime.job_files.data_group_id and data_json hold the per-file synthetic values,
 *   directly on the file's row, which job creation already inserted.
 */
class TaskResultRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;
    private readonly SqliteTransactionRunner $transactionRunner;

    public function __construct(
        MainDatabase     $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface     $logger,
        private readonly JobListedFileRepository $jobListedFiles,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $this->logger,
            SqliteRetryPolicy::defaultWrite(),
        );
        $this->transactionRunner = $sqliteRunnerFactory->createTransactionRunner($this->db, $this->logger);
    }

    /**
     * Stores a group and returns its identity on insert or update.
     *
     * A unit row, which has a `seq`, keeps the label the run gave it, because the run names a unit
     * for the whole run, with its library when two units share a title, and a task that records
     * the unit's result names it only by its title.
     * @param array<string, mixed> $values
     * @return Result<int>
     */
    public function upsertGroup(int $jobId, string $groupKey, ?string $label, array $values): Result
    {
        $this->logger->debug('upsertGroup: jobId=' . $jobId . ' groupKey=' . $groupKey, LogCategory::forClass(self::class));

        $valuesJson = Json::encodeStored($values);
        if ($valuesJson === null) {
            return Result::invalidJsonFailure('Could not encode runtime.job_data_groups.data_json as JSON: ' . json_last_error_msg());
        }

        $labelValue = ($label !== null && trim($label) !== '') ? trim($label) : null;

        $result = $this->sqliteStatementRunner->executeReturning(
            'INSERT INTO "runtime"."job_data_groups" (job_id, group_key, group_label, data_json, created_at)
             VALUES (:job_id, :group_key, :label, :data_json, CURRENT_TIMESTAMP)
             ON CONFLICT(job_id, group_key) DO UPDATE SET
                 group_label = CASE WHEN job_data_groups.seq IS NOT NULL THEN job_data_groups.group_label
                                    ELSE COALESCE(excluded.group_label, job_data_groups.group_label) END,
                 data_json   = excluded.data_json,
                 created_at  = CURRENT_TIMESTAMP
             RETURNING id',
            [
                ':job_id' => [$jobId, SQLITE3_INTEGER],
                ':group_key' => [$groupKey, SQLITE3_TEXT],
                ':label' => [$labelValue, $labelValue === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':data_json' => [$valuesJson, SQLITE3_TEXT],
            ],
            'upsertGroup',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $rows = $result->getValue();
        if ($rows === []) {
            return Result::databaseFailure('Group upsert returns no identity.')->withCategory(LogCategory::forClass(self::class));
        }
        $groupId = RowCast::int($rows[0]['id']);

        return Result::successWithInt($groupId, 'Group upserted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Appends one item to the list `$listKey` of a group, creating the group on its first item.
     *
     * The item is a row of its own at the list's next position, so the append writes that row and
     * reads only the list's last position, however long the list is. The group row is made on the
     * first item, because its `created_at` says when the job began its lists. Both writes are one
     * transaction, and the position is read and written by one statement, so items from one run land
     * in the order they were appended and none is lost to a concurrent append.
     *
     * @param array<string, mixed> $item
     * @param bool $isSynced Whether the item is on the disk when this returns, see {@see SqliteConnection::withSyncedCommits()}.
     * @return Result<int> The rows written.
     */
    public function appendToGroupList(int $jobId, string $groupKey, string $listKey, array $item, bool $isSynced = false): Result
    {
        return $isSynced
            ? $this->db->withSyncedCommits(fn(): Result => $this->append($jobId, $groupKey, $listKey, $item), RuntimeDatabase::SCHEMA_ALIAS)
            : $this->append($jobId, $groupKey, $listKey, $item);
    }

    /**
     * Has the disk hold the run's row in `jobs` and all that was written to that database before, because the
     * lists of a run are in another database, and a list on the disk is found only through the run's row.
     */
    public function syncRun(int $jobId): void
    {
        $synced = $this->db->withSyncedCommits(fn(): Result => $this->sqliteStatementRunner->execute(
            'UPDATE "jobs" SET updated_at = updated_at WHERE id = :id',
            [':id' => [$jobId, SQLITE3_INTEGER]],
            'syncRun',
            LogCategory::forClass(self::class),
        ));
        if ($synced->isFailure()) {
            $this->logger->warning('syncRun failed: ' . $synced->getMessage(), LogCategory::forClass(self::class));
        }
    }

    /**
     * @param array<string, mixed> $item
     * @return Result<int>
     */
    private function append(int $jobId, string $groupKey, string $listKey, array $item): Result
    {
        $itemJson = Json::encodeStored($item);
        if ($itemJson === null) {
            return Result::invalidJsonFailure('Could not encode runtime.job_data_group_items.item_json as JSON: ' . json_last_error_msg());
        }

        $failure = null;
        $written = 0;
        $committed = $this->transactionRunner->runImmediateOn(
            RuntimeDatabase::SCHEMA_ALIAS,
            'job_data_group_items',
            function () use ($jobId, $groupKey, $listKey, $itemJson, &$failure, &$written): bool {
                $group = $this->sqliteStatementRunner->execute(
                    'INSERT INTO "runtime"."job_data_groups" (job_id, group_key, group_label, data_json, created_at)
                     VALUES (:job_id, :group_key, NULL, \'{}\', CURRENT_TIMESTAMP)
                     ON CONFLICT(job_id, group_key) DO NOTHING',
                    [
                        ':job_id' => [$jobId, SQLITE3_INTEGER],
                        ':group_key' => [$groupKey, SQLITE3_TEXT],
                    ],
                    'appendToGroupList(group)',
                    LogCategory::forClass(self::class),
                );
                if ($group->isFailure()) {
                    $failure = $group;

                    return false;
                }
                $appended = $this->sqliteStatementRunner->execute(
                    'INSERT INTO "runtime"."job_data_group_items" (job_id, group_key, list_key, position, item_json)
                     SELECT :job_id, :group_key, :list_key, COALESCE(MAX(position) + 1, 0), :item
                       FROM "runtime"."job_data_group_items"
                      WHERE group_key = :group_key AND list_key = :list_key AND job_id = :job_id',
                    [
                        ':job_id' => [$jobId, SQLITE3_INTEGER],
                        ':group_key' => [$groupKey, SQLITE3_TEXT],
                        ':list_key' => [$listKey, SQLITE3_TEXT],
                        ':item' => [$itemJson, SQLITE3_TEXT],
                    ],
                    'appendToGroupList(item)',
                    LogCategory::forClass(self::class),
                );
                if ($appended->isFailure()) {
                    $failure = $appended;

                    return false;
                }
                $written = $appended->getValue();

                return true;
            },
            'TaskResultRepository appendToGroupList',
        );
        if ($committed === false) {
            $message = 'Could not append to the list ' . $listKey . ' of the group ' . $groupKey . ': ' . $this->db->lastErrorMsg();

            return $failure === null
                ? Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class))
                : Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class))->withCause($failure);
        }

        return Result::successWithInt($written, 'Group list item appended.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Takes the last item of a group's list away, which {@see appendToGroupList()} put there.
     *
     * @return Result<int>
     */
    public function dropLastOfGroupList(int $jobId, string $groupKey, string $listKey): Result
    {
        return $this->sqliteStatementRunner->execute(
            'DELETE FROM "runtime"."job_data_group_items" WHERE id = (
                 SELECT id FROM "runtime"."job_data_group_items"
                  WHERE group_key = :group_key AND list_key = :list_key AND job_id = :job_id
                  ORDER BY position DESC LIMIT 1)',
            [
                ':job_id'    => [$jobId, SQLITE3_INTEGER],
                ':group_key' => [$groupKey, SQLITE3_TEXT],
                ':list_key'  => [$listKey, SQLITE3_TEXT],
            ],
            'dropLastOfGroupList',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Writes the item of a group's list at `$position` anew, or takes it away when `$item` is null, for
     * what a stopped run had written down before it happened and that came out otherwise.
     *
     * @param array<string, mixed>|null $item
     * @return Result<int>
     */
    public function rewriteGroupListItem(int $jobId, string $groupKey, string $listKey, int $position, ?array $item): Result
    {
        $itemJson = $item === null ? '' : Json::encodeStored($item);
        if ($itemJson === null) {
            return Result::invalidJsonFailure('Could not encode runtime.job_data_group_items.item_json as JSON: ' . json_last_error_msg());
        }

        return $this->sqliteStatementRunner->execute(
            ($item === null
                ? 'DELETE FROM "runtime"."job_data_group_items"'
                : 'UPDATE "runtime"."job_data_group_items" SET item_json = :item')
                . ' WHERE group_key = :group_key AND list_key = :list_key AND job_id = :job_id AND position = :position',
            [
                ':job_id'    => [$jobId, SQLITE3_INTEGER],
                ':group_key' => [$groupKey, SQLITE3_TEXT],
                ':list_key'  => [$listKey, SQLITE3_TEXT],
                ':position'  => [$position, SQLITE3_INTEGER],
            ] + ($item === null ? [] : [':item' => [$itemJson, SQLITE3_TEXT]]),
            'rewriteGroupListItem',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The decoded values of one group, with each of its lists after them in the order the lists were
     * begun, or an empty array when the job has no such group. A list whose every item was taken
     * away is not among them.
     *
     * @return Result<array<string, mixed>>
     */
    public function findGroupValues(int $jobId, string $groupKey): Result
    {
        $fetch = $this->sqliteStatementRunner->fetchOne(
            'SELECT id, data_json FROM "runtime"."job_data_groups" WHERE job_id = :job_id AND group_key = :group_key',
            [
                ':job_id' => [$jobId, SQLITE3_INTEGER],
                ':group_key' => [$groupKey, SQLITE3_TEXT],
            ],
            'findGroupValues',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }
        $row = $fetch->getValue();

        $valuesJson = RowCast::string($row['data_json'] ?? '');
        $values = trim($valuesJson) === '' ? [] : Json::decodeStored($valuesJson, $jsonError);
        if (!is_array($values) || array_filter(array_keys($values), is_int(...)) !== []) {
            $this->logger->warning(StoredJsonProblem::row('runtime.job_data_groups', 'data_json', RowCast::int($row['id'] ?? null), $jsonError ?? 'Expected an array or object.', 'no group values'), LogCategory::forClass(self::class));
            $values = [];
        }
        $values = Cast::toStringKeyedArray($values);
        $items = $this->sqliteStatementRunner->fetchAll(
            'SELECT list_key, item_json FROM "runtime"."job_data_group_items"
              WHERE job_id = :job_id AND group_key = :group_key ORDER BY id',
            [
                ':job_id' => [$jobId, SQLITE3_INTEGER],
                ':group_key' => [$groupKey, SQLITE3_TEXT],
            ],
            'findGroupValues(items)',
            LogCategory::forClass(self::class),
        );
        if ($items->isFailure()) {
            return $items;
        }
        $lists = [];
        foreach ($items->getValue() as $item) {
            $lists[RowCast::string($item['list_key'] ?? null)][] = Json::decodeStored(RowCast::string($item['item_json'] ?? null), $itemError);
        }
        foreach ($lists as $listKey => $list) {
            $values[$listKey] = $list;
        }

        return Result::successWithArray(
            $values,
            'Group values loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The items of the list `$listKey` in every job's group `$groupKey` whose text field `$field`
     * starts with `$prefix`, the oldest job first and each job's items in the order they were
     * appended. A rename task reads the moves earlier runs made of a path this way. `since` is when
     * the job wrote the first item of its list, as a Unix time, so no item of the list is older.
     *
     * @return Result<list<array{job_id: int, index: int, item: array<string, mixed>, since: ?int}>>
     */
    public function groupListItemsStartingWith(string $groupKey, string $listKey, string $field, string $prefix): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT i.job_id AS job_id, g.created_at AS since, i.position AS position, i.item_json AS item
               FROM "runtime"."job_data_group_items" i
               LEFT JOIN "runtime"."job_data_groups" g ON g.job_id = i.job_id AND g.group_key = i.group_key
              WHERE i.group_key = :group_key AND i.list_key = :list_key
                AND substr(CASE WHEN json_type(i.item_json) = \'object\' THEN json_extract(i.item_json, :field_path) END, 1, :length) = :prefix
              ORDER BY i.job_id, i.position',
            [
                ':group_key'  => [$groupKey, SQLITE3_TEXT],
                ':list_key'   => [$listKey, SQLITE3_TEXT],
                ':field_path' => ['$.' . $field, SQLITE3_TEXT],
                ':length'     => [mb_strlen($prefix), SQLITE3_INTEGER],
                ':prefix'     => [$prefix, SQLITE3_TEXT],
            ],
            'groupListItemsStartingWith',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(self::listItems($rows->getValue()), 'Group list items read.', LogLevel::Debug);
    }

    /**
     * The decoded values of one group without the items of its list `$exceptListKey`, as
     * {@see findGroupValues()} gives them otherwise, so a reader that pages through that list with
     * {@see groupListPageOfJob()} holds no more of it than a page.
     *
     * @return Result<array<string, mixed>>
     */
    public function findGroupValuesExceptList(int $jobId, string $groupKey, string $exceptListKey): Result
    {
        $fetch = $this->sqliteStatementRunner->fetchOne(
            'SELECT id, data_json FROM "runtime"."job_data_groups" WHERE job_id = :job_id AND group_key = :group_key',
            [
                ':job_id' => [$jobId, SQLITE3_INTEGER],
                ':group_key' => [$groupKey, SQLITE3_TEXT],
            ],
            'findGroupValuesExceptList',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }
        $row = $fetch->getValue();
        $valuesJson = RowCast::string($row['data_json'] ?? '');
        $values = trim($valuesJson) === '' ? [] : Json::decodeStored($valuesJson, $jsonError);
        if (!is_array($values) || array_filter(array_keys($values), is_int(...)) !== []) {
            $this->logger->warning(StoredJsonProblem::row('runtime.job_data_groups', 'data_json', RowCast::int($row['id'] ?? null), $jsonError ?? 'Expected an array or object.', 'no group values'), LogCategory::forClass(self::class));
            $values = [];
        }
        $values = Cast::toStringKeyedArray($values);
        unset($values[$exceptListKey]);
        $items = $this->sqliteStatementRunner->fetchAll(
            'SELECT list_key, item_json FROM "runtime"."job_data_group_items"
              WHERE job_id = :job_id AND group_key = :group_key AND list_key <> :except ORDER BY id',
            [
                ':job_id' => [$jobId, SQLITE3_INTEGER],
                ':group_key' => [$groupKey, SQLITE3_TEXT],
                ':except' => [$exceptListKey, SQLITE3_TEXT],
            ],
            'findGroupValuesExceptList(items)',
            LogCategory::forClass(self::class),
        );
        if ($items->isFailure()) {
            return $items;
        }
        $lists = [];
        foreach ($items->getValue() as $item) {
            $lists[RowCast::string($item['list_key'] ?? null)][] = Json::decodeStored(RowCast::string($item['item_json'] ?? null), $itemError);
        }
        foreach ($lists as $listKey => $list) {
            $values[$listKey] = $list;
        }

        return Result::successWithArray($values, 'Group values without one list loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One page of the items of the list `$listKey` in one job's group `$groupKey`, the newest first,
     * from the item before position `$before`, or from the newest when it is null. The position of the
     * last item of a page is where the next page starts, and a page shorter than `$limit` is the last.
     *
     * @return Result<list<array{position: int, item: array<string, mixed>}>>
     */
    public function groupListPageOfJob(int $jobId, string $groupKey, string $listKey, ?int $before, int $limit): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT position, item_json AS item FROM "runtime"."job_data_group_items"
              WHERE group_key = :group_key AND list_key = :list_key AND job_id = :job_id AND position < :before
              ORDER BY position DESC LIMIT :limit',
            [
                ':group_key' => [$groupKey, SQLITE3_TEXT],
                ':list_key'  => [$listKey, SQLITE3_TEXT],
                ':job_id'    => [$jobId, SQLITE3_INTEGER],
                ':before'    => [$before ?? PHP_INT_MAX, SQLITE3_INTEGER],
                ':limit'     => [max(1, $limit), SQLITE3_INTEGER],
            ],
            'groupListPageOfJob',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(
            static fn(array $row): array => [
                'position' => RowCast::int($row['position'] ?? null),
                'item' => Cast::toStringKeyedArray(Json::decodeArrayOrEmpty(RowCast::string($row['item'] ?? null))),
            ],
            $rows->getValue(),
        ), 'A page of a job\'s group list read.', LogLevel::Debug);
    }

    /**
     * The items of the list `$listKey` in one job's group `$groupKey`, in the order they were appended,
     * read through the list's own index without the group's other lists.
     *
     * @return Result<list<array<string, mixed>>>
     */
    public function groupListItemsOfJob(int $jobId, string $groupKey, string $listKey): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT item_json AS item FROM "runtime"."job_data_group_items"
              WHERE group_key = :group_key AND list_key = :list_key AND job_id = :job_id
              ORDER BY position',
            [
                ':group_key' => [$groupKey, SQLITE3_TEXT],
                ':list_key'  => [$listKey, SQLITE3_TEXT],
                ':job_id'    => [$jobId, SQLITE3_INTEGER],
            ],
            'groupListItemsOfJob',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(
            static fn(array $row): array => Cast::toStringKeyedArray(Json::decodeArrayOrEmpty(RowCast::string($row['item'] ?? null))),
            $rows->getValue(),
        ), 'Group list items of a job read.', LogLevel::Debug);
    }

    /**
     * The items of the list `$listKey` in the group `$groupKey` of every job after `$jobId` that hold
     * the field `$field`, in the order {@see groupListItemsStartingWith()} gives. The undo of a rename
     * reads in one read the sidecars that later runs carried onto the videos it moves back.
     *
     * @return Result<list<array{job_id: int, index: int, item: array<string, mixed>, since: ?int}>>
     */
    public function groupListItemsWithFieldAfter(string $groupKey, string $listKey, string $field, int $jobId): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT i.job_id AS job_id, g.created_at AS since, i.position AS position, i.item_json AS item
               FROM "runtime"."job_data_group_items" i
               LEFT JOIN "runtime"."job_data_groups" g ON g.job_id = i.job_id AND g.group_key = i.group_key
              WHERE i.group_key = :group_key AND i.list_key = :list_key AND i.job_id > :job_id
                AND json_type(i.item_json) = \'object\' AND json_type(i.item_json, :field_path) IS NOT NULL
              ORDER BY i.job_id, i.position',
            [
                ':group_key'  => [$groupKey, SQLITE3_TEXT],
                ':job_id'     => [$jobId, SQLITE3_INTEGER],
                ':list_key'   => [$listKey, SQLITE3_TEXT],
                ':field_path' => ['$.' . $field, SQLITE3_TEXT],
            ],
            'groupListItemsWithFieldAfter',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(self::listItems($rows->getValue()), 'Later group list items read.', LogLevel::Debug);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{job_id: int, index: int, item: array<string, mixed>, since: ?int}>
     */
    private static function listItems(array $rows): array
    {
        return array_map(static fn(array $row): array => [
            'job_id' => RowCast::int($row['job_id'] ?? null),
            'index'  => RowCast::int($row['position'] ?? null),
            'item'   => Cast::toStringKeyedArray(Json::decodeArrayOrEmpty(RowCast::string($row['item'] ?? null))),
            'since'  => DbClock::parse(RowCast::string($row['since'] ?? null)),
        ], $rows);
    }

    /**
     * The groups of a job whose key is one given or starts with the prefix, in the order they were
     * first written.
     *
     * @return Result<list<array{key: string, label: string, values: array<string, mixed>}>>
     */
    public function groupsOf(int $jobId, string $keyPrefix, string $key): Result
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT group_key, group_label, data_json FROM "runtime"."job_data_groups"
              WHERE job_id = :job_id AND (group_key = :group_key OR substr(group_key, 1, :length) = :prefix) ORDER BY id',
            [
                ':job_id'    => [$jobId, SQLITE3_INTEGER],
                ':group_key' => [$key, SQLITE3_TEXT],
                ':length'    => [mb_strlen($keyPrefix), SQLITE3_INTEGER],
                ':prefix'    => [$keyPrefix, SQLITE3_TEXT],
            ],
            'groupsOf',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(static fn(array $row): array => [
            'key'    => RowCast::string($row['group_key'] ?? null),
            'label'  => RowCast::string($row['group_label'] ?? null),
            'values' => Cast::toStringKeyedArray(Json::decodeArrayOrEmpty(RowCast::string($row['data_json'] ?? null))),
        ], $rows->getValue()), 'Groups read.', LogLevel::Debug);
    }

    /**
     * The length of the list `$listKey` in each listed job's group, keyed by job id. An item
     * that holds `$exceptKey` is not counted. A job without the group, or with nothing left
     * to count, is left out.
     *
     * @param list<int> $jobIds
     * @return Result<array<int, int>>
     */
    public function groupListLengths(array $jobIds, string $groupKey, string $listKey, ?string $exceptKey = null): Result
    {
        if ($jobIds === []) {
            return Result::successWithArray([], 'No job IDs provided.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $in = SqlFragment::placeholders($jobIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        /* sql-identifier: a run of named placeholders, one per bound id */
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT job_id, COUNT(*) AS list_length
             FROM "runtime"."job_data_group_items"
             WHERE group_key = :group_key AND list_key = :list_key AND job_id IN (' . $in->sql . ')
               AND (:except_path IS NULL OR json_type(item_json, :except_path) IS NULL)
             GROUP BY job_id',
            [
                ':group_key' => [$groupKey, SQLITE3_TEXT],
                ':list_key' => [$listKey, SQLITE3_TEXT],
                ':except_path' => $exceptKey === null ? [null, SQLITE3_NULL] : ['$.' . $exceptKey, SQLITE3_TEXT],
                ...$in->bindings,
            ],
            'groupListLengths',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }

        $lengths = [];
        foreach ($fetch->getValue() as $row) {
            $length = RowCast::int($row['list_length'] ?? 0);
            if ($length > 0) {
                $lengths[RowCast::int($row['job_id'] ?? 0)] = $length;
            }
        }

        return Result::successWithArray($lengths, 'Group list lengths loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Stores a file's result group and per-file data on its `job_files` row, which is written
     * first when the listed file has none. Clearing both leaves a file with no row alone.
     *
     * @param int $jobId The job ID.
     * @param int $mediaFileId The media file ID.
     * @param int|null $groupId Result group ID from upsertGroup().
     * @param array<string, mixed> $fileValues Per-file unique values (serialized to data_json).
     *
     * @return Result<null>
     */
    public function linkFile(int $jobId, int $mediaFileId, ?int $groupId, array $fileValues): Result
    {
        $this->logger->debug('linkFile: jobId=' . $jobId . ' mediaFileId=' . $mediaFileId . ' groupId=' . ($groupId ?? 'null'), LogCategory::forClass(self::class));
        if ($mediaFileId < 1) {
            return Result::noOp('No media file to link.')->withCategory(LogCategory::forClass(self::class));
        }

        $fileValuesJson = Json::encodeStored($fileValues);
        if ($fileValuesJson === null) {
            return Result::invalidJsonFailure('Could not encode runtime.job_files.data_json as JSON: ' . json_last_error_msg());
        }

        $valuesJson = $fileValues !== [] ? $fileValuesJson : null;

        if ($groupId === null && $valuesJson === null) {
            // The literal `media_file_id > 0` lets the planner seek idx_job_files_job_media.
            $cleared = $this->sqliteStatementRunner->execute(
                'UPDATE "runtime"."job_files" SET data_group_id = NULL, data_json = NULL
                 WHERE job_id = :job_id AND media_file_id = :media_file_id AND media_file_id > 0',
                [':job_id' => [$jobId, SQLITE3_INTEGER], ':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
                'linkFile clear',
                LogCategory::forClass(self::class),
            );

            return $cleared->isFailure() ? $cleared : Result::success('File unlinked.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $detailId = $this->jobListedFiles->detailRowId($jobId, $mediaFileId);
        if ($detailId->isFailure()) {
            return $detailId;
        }
        if ($detailId->getValue() < 1) {
            return Result::noOp('The run does not list this file.')->withCategory(LogCategory::forClass(self::class));
        }

        $linked = $this->sqliteStatementRunner->execute(
            'UPDATE "runtime"."job_files"
             SET data_group_id = :group_id,
                 data_json     = :data_json,
                 created_at    = CURRENT_TIMESTAMP
             WHERE id = :id',
            [
                ':group_id'  => [$groupId, $groupId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':data_json' => [$valuesJson, $valuesJson === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':id'        => [$detailId->getValue(), SQLITE3_INTEGER],
            ],
            'linkFile',
            LogCategory::forClass(self::class),
        );
        if ($linked->isFailure()) {
            return $linked;
        }

        return Result::success('File linked.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Return the per-file result data for the given job and media file ids, with each file's
     * group data_json merged in.
     *
     * The array is keyed by media_file_id, and each value contains:
     *   - group_values:  object decoded from the group's data_json
     *   - file_values:   object decoded from the per-file data_json
     *   - group_label:   optional display label from the group row
     *   - matched:       true/false for evaluated rows, null for unknown history
     *   - state:         the {@see TaskResultState} the Result column shows
     *   - report_summary: the file's stored report summary, empty when it has none
     *
     * The literal `media_file_id > 0` lets the lookup seek the partial index
     * idx_job_files_job_media once per id, so its cost follows the page and not the run.
     *
     * @param int[] $mediaFileIds
     * @return Result<array<mixed>> containing array<int, array{group_values:array,file_values:array,group_label:?string,matched:?bool,state:TaskResultState,report_summary:string}>
     */
    public function getResultsForJob(int $jobId, array $mediaFileIds): Result
    {
        $mediaFileIds = array_values(array_filter(
            array_map('intval', $mediaFileIds),
            static fn(int $id): bool => $id > 0,
        ));

        if ($mediaFileIds === []) {
            return Result::successWithArray([], 'No file IDs to look up.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $this->logger->debug('getResultsForJob: jobId=' . $jobId . ' fileCount=' . count($mediaFileIds), LogCategory::forClass(self::class));

        $params = [':job_id' => [$jobId, SQLITE3_INTEGER]];
        foreach ($mediaFileIds as $index => $id) {
            $key = ':fid_' . $index;
            $params[$key] = [$id, SQLITE3_INTEGER];
            $phList[] = $key;
        }
        $placeholders = implode(',', $phList);

        // The list names every file of the run with its state. A file's values, match and
        // report sit on its job_files row, and a no-op's sentence is its reason.
        /* sql-identifier: a run of named placeholders, one per bound id */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT jf.id AS job_file_id, jdg.id AS data_group_id, l.media_file_id, l.state,
                    jdg.data_json   AS group_data_json,
                    jdg.group_label,
                    jf.data_json    AS file_data_json,
                    jf.matched,
                    COALESCE(jf.report_json, CASE WHEN r.summary IS NOT NULL
                        THEN json_object(\'v\', 1, \'summary\', r.summary, \'details\', json_array()) END) AS report_json
             FROM "runtime"."job_listed_files" l
             LEFT JOIN "runtime"."job_files" jf ON jf.id = l.job_file_id
             LEFT JOIN "runtime"."job_file_reasons" r ON r.job_id = l.job_id AND r.reason_id = l.reason_id
             LEFT JOIN "runtime"."job_data_groups" jdg ON jdg.id = jf.data_group_id
             WHERE l.job_id = :job_id
               AND l.media_file_id IN (' . $placeholders . ')
               AND l.media_file_id > 0',
            $params,
            'getResultsForJob',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $rows = [];
        foreach ($fetchResult->getValue() as $row) {
            /** @var array{job_file_id?: int|null, data_group_id?: int|null, media_file_id: int, state: int, group_data_json: string|null, group_label: string|null, file_data_json: string|null, matched: int|null, report_json?: string|null} $row */
            $mId = (int) ($row['media_file_id'] ?? 0);
            if ($mId < 1) {
                continue;
            }
            $groupValuesJson = (string) ($row['group_data_json'] ?? '');
            $groupValues = trim($groupValuesJson) === '' ? [] : Json::decodeStored($groupValuesJson, $jsonError);
            if (!is_array($groupValues) || array_filter(array_keys($groupValues), is_int(...)) !== []) {
                $this->logger->warning(StoredJsonProblem::row('runtime.job_data_groups', 'data_json', RowCast::int($row['data_group_id'] ?? null), $jsonError ?? 'Expected an array or object.', 'no group values'), LogCategory::forClass(self::class));
                $groupValues = [];
            }
            $groupValues = Cast::toStringKeyedArray($groupValues);
            $fileValuesJson = (string) ($row['file_data_json'] ?? '');
            $fileValues = trim($fileValuesJson) === '' ? [] : Json::decodeStored($fileValuesJson, $jsonError);
            if (!is_array($fileValues) || array_filter(array_keys($fileValues), is_int(...)) !== []) {
                $this->logger->warning(StoredJsonProblem::row('runtime.job_files', 'data_json', RowCast::int($row['job_file_id'] ?? null), $jsonError ?? 'Expected an array or object.', 'no file values'), LogCategory::forClass(self::class));
                $fileValues = [];
            }
            $fileValues = Cast::toStringKeyedArray($fileValues);
            $matched = $row['matched'] === null ? null : RowCast::int($row['matched']) === 1;
            // Recorded matches the result-bearing test in getFileIdsForJob().
            $recorded = ($row['data_group_id'] ?? null) !== null || ($row['file_data_json'] ?? null) !== null;
            $report = FileReport::fromJson(isset($row['report_json']) ? (string) $row['report_json'] : null, $reportProblem);
            if ($reportProblem !== null) {
                $this->logger->warning(StoredJsonProblem::row('runtime.job_files', 'report_json', RowCast::int($row['job_file_id'] ?? null), $reportProblem, 'no report summary'), LogCategory::forClass(self::class));
            }
            $rows[$mId] = [
                'group_values'   => $groupValues,
                'file_values'    => $fileValues,
                'group_label'    => isset($row['group_label']) ? (string) $row['group_label'] : null,
                'matched'        => $matched,
                'state'          => TaskResultState::fromListed(
                    JobFileState::tryFrom(RowCast::int($row['state'] ?? 0)) ?? JobFileState::Queued,
                    ($row['job_file_id'] ?? null) !== null,
                    $matched,
                    $recorded,
                ),
                'report_summary' => $report === null ? '' : $report->summary,
            ];
        }

        return Result::successWithArray($rows, 'Results loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Return the set of media_file_ids that are result-bearing for the given job, which is
     * the job's collection. A row qualifies when the task recorded a true match, or when it
     * carries recorded synthetic values through a group link or per-file values. It is the
     * single definition of result-bearing, shared with the media-table results restriction
     * in MediaTableWhereBuilder::buildWhere.
     *
     * @return Result<array<mixed>> containing int[]
     */
    public function getFileIdsForJob(int $jobId): Result
    {
        $this->logger->debug('getFileIdsForJob: jobId=' . $jobId, LogCategory::forClass(self::class));

        return $this->sqliteStatementRunner->fetchColumnList(
            "SELECT DISTINCT media_file_id FROM \"runtime\".\"job_files\"
             WHERE job_id = :job_id
               AND (matched = 1 OR data_group_id IS NOT NULL OR data_json IS NOT NULL)",
            [':job_id' => [$jobId, SQLITE3_INTEGER]],
            'getFileIdsForJob',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Clears file results and groups atomically while preserving the file rows.
     * @return Result<null>
     */
    public function deleteForJob(int $jobId): Result
    {
        $this->logger->debug('deleteForJob: jobId=' . $jobId, LogCategory::forClass(self::class));

        $failure = null;
        $committed = $this->transactionRunner->runImmediateOn(
            RuntimeDatabase::SCHEMA_ALIAS,
            'job_files',
            function () use ($jobId, &$failure): bool {
                $clear = $this->sqliteStatementRunner->execute(
                    'UPDATE "runtime"."job_files" SET data_group_id = NULL, data_json = NULL, matched = NULL WHERE job_id = :job_id',
                    [':job_id' => [$jobId, SQLITE3_INTEGER]],
                    'deleteForJob(clear-file-data)',
                    LogCategory::forClass(self::class),
                );
                if ($clear->isFailure()) {
                    $failure = $clear;
                    return false;
                }

                // The run's unit rows are written before this clear, so they stay and only lose
                // the values an earlier run of the job gave them.
                $drop = $this->sqliteStatementRunner->execute(
                    'DELETE FROM "runtime"."job_data_groups" WHERE job_id = :job_id AND seq IS NULL',
                    [':job_id' => [$jobId, SQLITE3_INTEGER]],
                    'deleteForJob(drop-groups)',
                    LogCategory::forClass(self::class),
                );
                if ($drop->isFailure()) {
                    $failure = $drop;
                    return false;
                }
                $lists = $this->sqliteStatementRunner->execute(
                    'DELETE FROM "runtime"."job_data_group_items" WHERE job_id = :job_id',
                    [':job_id' => [$jobId, SQLITE3_INTEGER]],
                    'deleteForJob(drop-group-lists)',
                    LogCategory::forClass(self::class),
                );
                if ($lists->isFailure()) {
                    $failure = $lists;
                    return false;
                }
                $reset = $this->sqliteStatementRunner->execute(
                    'UPDATE "runtime"."job_data_groups" SET data_json = \'{}\' WHERE job_id = :job_id AND seq IS NOT NULL',
                    [':job_id' => [$jobId, SQLITE3_INTEGER]],
                    'deleteForJob(reset-units)',
                    LogCategory::forClass(self::class),
                );
                if ($reset->isFailure()) {
                    $failure = $reset;
                    return false;
                }

                return true;
            },
            'TaskResultRepository deleteForJob',
        );
        if ($committed === false) {
            $message = 'Failed to clear task results: ' . $this->db->lastErrorMsg();
            if ($failure === null) {
                return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class));
            }
            return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class))->withCause($failure);
        }

        return Result::success('Results cleared for job.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
