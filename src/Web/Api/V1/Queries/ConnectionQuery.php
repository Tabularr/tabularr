<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Queries;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Reads connections for `/api/v1/connections`. A deleted connection is left out.
 */
final class ConnectionQuery extends KeysetQuery
{
    public const array SORT_EXPRESSIONS = [
        'key'  => 'c.config_key',
        'name' => 'c.name COLLATE NOCASE',
    ];

    /**
     * @param list<string>|null $types The types to keep, such as a role's types, or null for every type.
     * @return Result<list<array{record: ConnectionRecord, keyset: array<string, scalar|null>}>>
     */
    public function page(?array $types, ?bool $enabled, KeysetOrder $order, int $fetchLimit): Result
    {
        if ($types === []) {
            return Result::successWithArray([], 'No connection type matches.', LogLevel::Debug);
        }
        [$conditions, $bindings] = self::conditions($types, $enabled);
        $page = $this->fetchPage(ConnectionRecord::COLUMNS, 'connections c', $conditions, $bindings, $order, $fetchLimit, 'v1 connections page');
        if ($page->isFailure()) {
            return $page;
        }

        $records = [];
        foreach ($page->getValue() as $entry) {
            $records[] = ['record' => ConnectionRecord::fromRow($entry['row']), 'keyset' => $entry['keyset']];
        }

        return Result::successWithArray($records, 'Connections read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param list<string>|null $types
     * @return Result<int>
     */
    public function count(?array $types, ?bool $enabled): Result
    {
        if ($types === []) {
            return Result::successWithInt(0, 'No connection type matches.', LogLevel::Debug);
        }
        [$conditions, $bindings] = self::conditions($types, $enabled);

        return $this->countWhere('connections c', $conditions, $bindings, 'v1 connections count');
    }

    /**
     * @param list<string>|null $types
     * @return array{list<string>, array<string, array{0: mixed, 1: int}>}
     */
    private static function conditions(?array $types, ?bool $enabled): array
    {
        $conditions = ['c.deleted_at IS NULL'];
        $bindings = [];
        if ($types !== null) {
            $placeholders = [];
            foreach (array_values($types) as $index => $type) {
                $placeholders[] = ':type' . $index;
                $bindings[':type' . $index] = [$type, SQLITE3_TEXT];
            }
            $conditions[] = 'c.type IN (' . implode(', ', $placeholders) . ')';
        }
        if ($enabled !== null) {
            $conditions[] = 'c.enabled = :enabled';
            $bindings[':enabled'] = [$enabled ? 1 : 0, SQLITE3_INTEGER];
        }

        return [$conditions, $bindings];
    }

    /**
     * The connection with this key, which a settings import keeps, or null when none has it.
     *
     * @return Result<ConnectionRecord|null>
     */
    public function findByKey(string $key): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT ' . ConnectionRecord::COLUMNS . ' FROM connections c WHERE c.config_key = :key AND c.deleted_at IS NULL',
            [':key' => [$key, SQLITE3_TEXT]],
            'v1 connection',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithNullableObject(
            $found === null ? null : ConnectionRecord::fromRow($found),
            ConnectionRecord::class,
            'Connection ' . $key . ' read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
