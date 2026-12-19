<?php

declare(strict_types=1);

// Not flagged by this rule: code outside App\Core\Database\Migration is BulkReadMustBeBoundedRule's.

namespace App\Library;

use App\Core\Database\SqliteStatementRunner;

final class OutsideFixture
{
    public function read(SqliteStatementRunner $runner): void
    {
        $runner->fetchAll('SELECT id FROM task_presets', [], 'outside');
    }
}
