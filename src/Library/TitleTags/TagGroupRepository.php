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
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\Library\TitleTags\Models\TagGroup;
use App\Library\TitleTags\Models\TagGroupCounts;

/**
 * Persistence for tag groups and for the group of each tag.
 *
 * No method opens a transaction, so the sync engine can call one inside its own apply.
 * `TagGroupService` wraps the multi-statement changes. Group order is `sort_order`, then id.
 */
final class TagGroupRepository
{
    private const string CATEGORY = self::class;

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /** @return Result<list<TagGroup>> Every group in group order. */
    public function listGroups(): Result
    {
        $result = $this->runner->fetchAll(
            'SELECT * FROM tag_groups ORDER BY sort_order, id',
            [],
            'listGroups',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($result->isFailure()) {
            return $result;
        }

        return Result::successWithArray(
            array_map(TagGroup::fromRow(...), $result->getValue()),
            'Tag groups loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<TagGroup|null> */
    public function findById(int $id): Result
    {
        $result = $this->runner->fetchOne(
            'SELECT * FROM tag_groups WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'findById',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($result->isFailure()) {
            return $result;
        }
        $row = $result->getValue();

        return Result::successWithNullableObject(
            $row === null ? null : TagGroup::fromRow($row),
            TagGroup::class,
            $row === null ? 'Tag group not found.' : 'Tag group loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<bool> Whether another group holds this normalized name. */
    public function nameTaken(string $nameNormalized, ?int $exceptId): Result
    {
        return $this->runner->exists(
            'SELECT 1 FROM tag_groups WHERE name_normalized = :name_normalized AND id <> :id',
            [
                ':name_normalized' => [$nameNormalized, SQLITE3_TEXT],
                ':id'              => [$exceptId ?? 0, SQLITE3_INTEGER],
            ],
            'nameTaken',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * Inserts a group after every existing one.
     *
     * @return Result<int> The new group id.
     */
    public function create(string $name, string $nameNormalized, ?string $color, string $joinFiltersJson, ?string $icon = null): Result
    {
        $now = DbClock::now();
        $insert = $this->runner->execute(
            'INSERT INTO tag_groups
                (name, name_normalized, color, sort_order, join_filters_json, created_at, updated_at, icon)
             VALUES
                (:name, :name_normalized, :color,
                 (SELECT COALESCE(MAX(sort_order), -1) + 1 FROM tag_groups),
                 :join_filters_json, :created_at, :updated_at, :icon)',
            [
                ':name'              => [$name, SQLITE3_TEXT],
                ':name_normalized'   => [$nameNormalized, SQLITE3_TEXT],
                ':color'             => [$color, $color === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':join_filters_json' => [$joinFiltersJson, SQLITE3_TEXT],
                ':icon' => [$icon, $icon === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':created_at'        => [$now, SQLITE3_TEXT],
                ':updated_at'        => [$now, SQLITE3_TEXT],
            ],
            'create',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($insert->isFailure()) {
            return $insert;
        }

        return Result::successWithInt($this->db->lastInsertRowID(), 'Tag group created.', LogLevel::Debug);
    }

    /** @return Result<int> Rows changed, 0 when the group no longer exists. */
    public function update(int $id, string $name, string $nameNormalized, ?string $color, string $joinFiltersJson, ?string $icon = null): Result
    {
        return $this->runner->execute(
            'UPDATE tag_groups
                SET name = :name,
                    name_normalized = :name_normalized,
                    color = :color,
                    icon = :icon,
                    join_filters_json = :join_filters_json,
                    updated_at = :updated_at
              WHERE id = :id',
            [
                ':name'              => [$name, SQLITE3_TEXT],
                ':name_normalized'   => [$nameNormalized, SQLITE3_TEXT],
                ':color'             => [$color, $color === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':icon' => [$icon, $icon === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':join_filters_json' => [$joinFiltersJson, SQLITE3_TEXT],
                ':updated_at'        => [DbClock::now(), SQLITE3_TEXT],
                ':id'                => [$id, SQLITE3_INTEGER],
            ],
            'update',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /** @return Result<int> Rows changed, 0 when the group already sits at that position. */
    public function setSortOrder(int $id, int $sortOrder): Result
    {
        return $this->runner->execute(
            'UPDATE tag_groups
                SET sort_order = :sort_order, updated_at = :updated_at
              WHERE id = :id AND sort_order <> :sort_order',
            [
                ':sort_order' => [$sortOrder, SQLITE3_INTEGER],
                ':updated_at' => [DbClock::now(), SQLITE3_TEXT],
                ':id'         => [$id, SQLITE3_INTEGER],
            ],
            'setSortOrder',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * Clears the group of every tag in it, archived tags included, since the foreign key has
     * no delete action.
     *
     * @return Result<int> Tags ungrouped.
     */
    public function ungroupTags(int $groupId): Result
    {
        return $this->runner->execute(
            'UPDATE tags SET group_id = NULL, updated_at = :updated_at WHERE group_id = :group_id',
            [
                ':group_id'   => [$groupId, SQLITE3_INTEGER],
                ':updated_at' => [DbClock::now(), SQLITE3_TEXT],
            ],
            'ungroupTags',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /** @return Result<int> Rows deleted, 0 when the group no longer exists. */
    public function delete(int $id): Result
    {
        return $this->runner->execute(
            'DELETE FROM tag_groups WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'delete',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * Sets the group of many tags, or clears it with null, one statement per chunk of
     * `TITLE_TAG_SELECTION_CHUNK_SIZE` ids. A tag already in that group is not counted.
     *
     * @param list<int> $tagIds
     * @return Result<int> Tags whose group changed.
     */
    public function assignTags(array $tagIds, ?int $groupId): Result
    {
        $now = DbClock::now();
        $changed = 0;
        foreach (array_chunk($tagIds, SettingsRegistry::TITLE_TAG_SELECTION_CHUNK_SIZE) as $chunk) {
            $placeholders = [];
            $bindings = [
                ':group_id'   => [$groupId, $groupId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':updated_at' => [$now, SQLITE3_TEXT],
            ];
            foreach ($chunk as $index => $tagId) {
                $placeholder = ':id' . $index;
                $placeholders[] = $placeholder;
                $bindings[$placeholder] = [$tagId, SQLITE3_INTEGER];
            }
            /* sql-identifier: a run of named placeholders, one per bound tag id */
            $result = $this->runner->execute(
                sprintf(
                    'UPDATE tags SET group_id = :group_id, updated_at = :updated_at
                      WHERE id IN (%s) AND group_id IS NOT :group_id',
                    implode(', ', $placeholders),
                ),
                $bindings,
                'assignTags',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $changed += $result->getValue();
        }

        return Result::successWithInt($changed, 'Tag groups set.', LogLevel::Debug);
    }

    /**
     * Counts the tags of each group and the ungrouped tags, leaving archived tags out.
     *
     * @return Result<TagGroupCounts>
     */
    public function countTags(): Result
    {
        $groups = $this->listGroups();
        if ($groups->isFailure()) {
            return $groups;
        }
        // One pass over tags answers every group, and the NULL group is Ungrouped.
        $rows = $this->runner->fetchAll(
            'SELECT group_id, COUNT(*) AS tag_count FROM tags WHERE is_archived = 0 GROUP BY group_id',
            [],
            'countTags',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $tagCounts = [];
        $ungrouped = 0;
        foreach ($rows->getValue() as $row) {
            $count = RowCast::int($row['tag_count'] ?? null);
            $groupId = RowCast::nullableInt($row['group_id'] ?? null);
            if ($groupId === null) {
                $ungrouped = $count;
                continue;
            }
            $tagCounts[$groupId] = $count;
        }

        return Result::successWithObject(
            new TagGroupCounts($groups->getValue(), $tagCounts, $ungrouped),
            'Tag group counts loaded.',
            LogLevel::Debug,
        );
    }
}
