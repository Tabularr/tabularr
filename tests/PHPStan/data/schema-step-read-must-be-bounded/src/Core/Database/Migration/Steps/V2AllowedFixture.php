<?php

declare(strict_types=1);

// Not flagged: the test names this class in the rule's list of allowed classes.

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\SqliteStatementRunner;

final class V2AllowedFixture
{
    public function read(SqliteStatementRunner $runner): void
    {
        $runner->fetchAll('SELECT id FROM task_presets', [], 'allowed');
    }
}
