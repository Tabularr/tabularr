<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Queries;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * Reads tags for `/api/v1/tags`.
 */
final class TagQuery extends KeysetQuery
{
    public const array SORT_EXPRESSIONS = [
        'key'  => 'tg.tag_key',
        'name' => 'tg.label COLLATE NOCASE',
    ];

    /**
     * @return Result<list<array{record: TagRecord, keyset: array<string, scalar|null>}>>
     */
    public function page(?bool $archived, ?int $groupId, KeysetOrder $order, int $fetchLimit): Result
    {
        [$conditions, $bindings] = self::conditions($archived, $groupId);
        $page = $this->fetchPage(TagRecord::COLUMNS, TagRecord::FROM, $conditions, $bindings, $order, $fetchLimit, 'v1 tags page');
        if ($page->isFailure()) {
            return $page;
        }

        $records = [];
        foreach ($page->getValue() as $entry) {
            $records[] = ['record' => TagRecord::fromRow($entry['row']), 'keyset' => $entry['keyset']];
        }

        return Result::successWithArray($records, 'Tags read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<int> */
    public function count(?bool $archived, ?int $groupId): Result
    {
        [$conditions, $bindings] = self::conditions($archived, $groupId);

        return $this->countWhere('tags tg', $conditions, $bindings, 'v1 tags count');
    }

    /** @return array{list<string>, array<string, array{0: mixed, 1: int}>} */
    private static function conditions(?bool $archived, ?int $groupId): array
    {
        $conditions = [];
        $bindings = [];
        if ($archived !== null) {
            $conditions[] = 'tg.is_archived = :archived';
            $bindings[':archived'] = [$archived ? 1 : 0, SQLITE3_INTEGER];
        }
        if ($groupId !== null) {
            $conditions[] = 'tg.group_id = :group_id';
            $bindings[':group_id'] = [$groupId, SQLITE3_INTEGER];
        }

        return [$conditions, $bindings];
    }

    /** @return Result<TagRecord|null> */
    public function find(int $id): Result
    {
        return $this->findWhere('tg.id = :value', [$id, SQLITE3_INTEGER], (string) $id);
    }

    /**
     * The tag with this key, which a settings import keeps, or null when none has it.
     *
     * @return Result<TagRecord|null>
     */
    public function findByKey(string $key): Result
    {
        return $this->findWhere('tg.tag_key = :value', [$key, SQLITE3_TEXT], $key);
    }

    /**
     * The id of the tag group with this name, ignoring case, or null when none has it.
     *
     * @return Result<int|null>
     */
    public function groupIdByName(string $name): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT id FROM tag_groups WHERE name = :name COLLATE NOCASE',
            [':name' => [trim($name), SQLITE3_TEXT]],
            'v1 tag group',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithNullableInt($found === null ? null : RowCast::int($found['id'] ?? null), 'Tag group looked up.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array{0: int|string, 1: int} $binding
     * @return Result<TagRecord|null>
     */
    private function findWhere(string $condition, array $binding, string $id): Result
    {
        /* sql-identifier: every caller passes a literal condition */
        $row = $this->runner->fetchOne(
            'SELECT ' . TagRecord::COLUMNS . ' FROM ' . TagRecord::FROM . ' WHERE ' . $condition,
            [':value' => $binding],
            'v1 tag',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithNullableObject(
            $found === null ? null : TagRecord::fromRow($found),
            TagRecord::class,
            'Tag ' . $id . ' read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
