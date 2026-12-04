<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatement;
use Override;

/**
 * A connection that keeps every statement it prepares, so a test can ask SQLite for the plan of
 * each statement a piece of code ran.
 */
final class RecordingSqliteConnection extends SqliteConnection
{
    /** @var list<string> */
    public array $prepared = [];

    #[Override]
    public function prepare(string $query): SqliteStatement|false
    {
        $this->prepared[] = $query;

        return parent::prepare($query);
    }
}
