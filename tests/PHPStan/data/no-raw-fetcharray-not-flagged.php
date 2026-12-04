<?php

declare(strict_types=1);

/**
 * Negative fixture for NoRawFetchArrayInRepositoryRuleTest.
 *
 * Every fetchArray() call below must be IGNORED by the rule. The file is
 * analyzed alongside the violating fixture and the test's expected-error list
 * names none of these lines. That absence is the assertion, so each class here
 * covers one branch that lets a call through.
 */

namespace App\Fake\Allowed {

use App\Core\Database\SqliteResultSet;

    /** Let through by an exact allowlist match. */
    class ExactlyAllowlistedRepo
    {
        /** @return list<array<string, mixed>> */
        public function read(SqliteResultSet $result): array
        {
            $rows = [];
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                $rows[] = $row;
            }
            return $rows;
        }
    }
}

namespace App\Fake\AllowedNamespace\Nested {

use App\Core\Database\SqliteResultSet;

    /** Let through by an allowlisted namespace prefix (App\Fake\AllowedNamespace). */
    class NestedRepo
    {
        /** @return list<array<string, mixed>> */
        public function read(SqliteResultSet $result): array
        {
            $rows = [];
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                $rows[] = $row;
            }
            return $rows;
        }
    }
}

namespace Vendor\Lib {

use App\Core\Database\SqliteResultSet;

    /** Not an App\ class → outside the rule's scope entirely. */
    class ThirdPartyReader
    {
        /** @return list<array<string, mixed>> */
        public function read(SqliteResultSet $result): array
        {
            $rows = [];
            while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                $rows[] = $row;
            }
            return $rows;
        }
    }
}

namespace App\Fake\Other {

use App\Core\Database\SqliteResultSet;

    /** An App\ class whose calls are simply not fetchArray(). */
    class FinalizingRepo
    {
        public function read(SqliteResultSet $result): void
        {
            $result->finalize();
        }
    }
}
