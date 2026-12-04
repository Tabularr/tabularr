<?php

declare(strict_types=1);

namespace App\Fake;

use App\Core\Database\SqliteResultSet;

/**
 * Fixture for NoRawFetchArrayInRepositoryRuleTest.
 *
 * This class IS in App\ namespace → the raw fetchArray() call
 * on line 18 should be flagged by the rule.
 */
class ViolatingRepo
{
    public function badRead(SqliteResultSet $result): array
    {
        $rows = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = $row;
        }
        return $rows;
    }
}
