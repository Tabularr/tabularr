<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\ConnectionInUseSql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The SQL {@see ConnectionInUseSql} writes stays shallow enough for SQLite 3.45 to parse inside
 * the statements that use it.
 *
 * SQLite 3.45 parses a statement on a stack of fixed depth and refuses a deeper one with "parser
 * stack overflow", which SQLite 3.54 never does, because it grows that stack. A person filter, such
 * as Actors is not empty, and the Actors column's folder value put a title's credit rule inside
 * several subqueries of their own, and the rule ranked each provider with the saved Metadata
 * Priority read again in each of its lookups, inside `IFNULL((SELECT ...))`, which made those
 * statements too deep. The rule now reads the setting once for its list of connections, so the
 * test counts the reads of `app_settings` in each form of the rule.
 */
final class ConnectionInUseSqlTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function creditRules(): array
    {
        return [
            'the read of one title' => [ConnectionInUseSql::creditCounts('mtp')],
            'the read over many titles' => [ConnectionInUseSql::creditCountsAcrossTitles('mtp')],
        ];
    }

    #[DataProvider('creditRules')]
    public function testTheCreditRuleReadsMetadataPriorityOnce(string $rule): void
    {
        self::assertSame(1, substr_count($rule, 'FROM app_settings'), 'The rule reads the saved Metadata Priority once, rather than in each lookup of a provider\'s place.');
        self::assertStringContainsString("setting_key = 'metadata.source_precedence'", $rule);
    }

    /**
     * The three conditions agree on a real `connections` table: in use is on and not deleted, and
     * can be asked adds an API key.
     */
    public function testInUseAndCanBeAskedSelectTheRightConnections(): void
    {
        $db = new \SQLite3(':memory:');
        $db->exec("CREATE TABLE connections (id INTEGER PRIMARY KEY, enabled INTEGER NOT NULL, deleted_at TEXT, api_key TEXT NOT NULL DEFAULT '')");
        $db->exec("INSERT INTO connections (id, enabled, deleted_at, api_key) VALUES (1, 1, NULL, 'key'), (2, 1, NULL, ''), (3, 0, NULL, 'key'), (4, 1, '2026-01-01', 'key')");

        $ids = static function (string $sql) use ($db): array {
            $result = $db->query($sql);
            self::assertNotFalse($result);
            $found = [];
            while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
                self::assertIsInt($row[0]);
                $found[] = $row[0];
            }
            return $found;
        };

        self::assertSame([1, 2], $ids('SELECT id FROM connections c WHERE ' . ConnectionInUseSql::row('c') . ' ORDER BY id'));
        self::assertSame([1, 2], $ids('SELECT id FROM connections WHERE ' . ConnectionInUseSql::row('connections') . ' ORDER BY id'));
        self::assertSame([1, 2], $ids('SELECT id FROM connections x WHERE ' . ConnectionInUseSql::predicate('x.id') . ' ORDER BY id'));
        self::assertSame([1], $ids('SELECT id FROM connections c WHERE ' . ConnectionInUseSql::canBeAskedRow('c') . ' ORDER BY id'));
    }

    public function testThePredicatePatternFindsThePredicateInBuiltSql(): void
    {
        $sql = 'a.id IS NULL OR ' . ConnectionInUseSql::predicate('a.connection_id') . ')';

        self::assertSame(1, preg_match('/' . ConnectionInUseSql::predicatePattern('a.connection_id') . '/', $sql));
        self::assertSame(0, preg_match('/' . ConnectionInUseSql::predicatePattern('b.connection_id') . '/', $sql));
    }
}
