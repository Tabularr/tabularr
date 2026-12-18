<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\RowCast;
use App\Web\Query\LinkedRowFilterConditions;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * An `is_not_null` rule on an episode field reads the links of every file in one pass and looks
 * each file's item up in the set it builds. SQLite builds that set in the order the links arrive,
 * and appends to it cheaply only while each item ID is above the last. Every file of an old episode
 * that arrives later has a higher item ID than the episodes after it, so links read in the order of
 * their episodes made nearly every insert a search: on a library of 699,287 files the set took 111
 * ms where links read in the order of their items take 80, for each folder of a Folder view page.
 */
final class LinkedEntryKeyOrderTest extends LibraryMutationDatabaseTest
{
    public function testAnEpisodeRuleMostFilesMatchReadsTheLinksInTheOrderOfTheirItems(): void
    {
        $fragment = LinkedRowFilterConditions::buildAnyLinkedEntryCondition('entry', 'number', 'is_not_null', [], new SqlPlaceholderAllocator());
        self::assertNotNull($fragment);

        $plan = implode(' | ', array_map(
            static fn(array $row): string => RowCast::string($row['detail'] ?? null),
            $this->select('EXPLAIN QUERY PLAN SELECT mf.id FROM media_files mf WHERE ' . $fragment->sql, $fragment->bindings),
        ));

        self::assertStringContainsString('SCAN mei_filter USING INDEX sqlite_autoindex_media_entry_items_2', $plan);
    }

    /** The index the rule names is the one on each item's place in its episodes, whatever SQLite numbers it. */
    public function testTheIndexTheRuleNamesHoldsTheItemFirst(): void
    {
        $columns = array_map(
            static fn(array $row): string => RowCast::string($row['name'] ?? null),
            $this->select("SELECT name FROM pragma_index_info('sqlite_autoindex_media_entry_items_2') ORDER BY seqno", []),
        );

        self::assertSame(['media_item_id', 'position'], $columns);
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return list<array<string, mixed>>
     */
    private function select(string $sql, array $bindings): array
    {
        $stmt = $this->db->prepare($sql);
        self::assertNotFalse($stmt, $this->db->lastErrorMsg() . "\n" . $sql);
        foreach ($bindings as $name => [$value, $type]) {
            $stmt->bindValue($name, $value, $type);
        }
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }
}
