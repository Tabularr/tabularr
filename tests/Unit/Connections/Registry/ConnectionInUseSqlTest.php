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
}
